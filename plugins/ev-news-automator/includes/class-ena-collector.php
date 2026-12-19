<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class ENA_Collector {

    // analyze() reads the scraped article body (not just the ≤500-char RSS excerpt) so AEO titles and
    // summaries carry the real numbers/dates. Cap it to keep the prompt/cost bounded — 1500 chars is
    // the input the AEO output was reviewed on (tests/test-05). Shared by run() and add_manual().
    private const ARTICLE_BODY_CAP = 1500;

    private ENA_Sheets     $storage;
    private ENA_Scraper    $scraper;
    private ENA_OpenRouter $openrouter;
    private ENA_Logger     $logger;
    private ENA_Settings   $settings;
    private ?ENA_Story_Dedup $story_dedup;

    public function __construct(
        ENA_Sheets     $storage,
        ENA_Scraper    $scraper,
        ENA_OpenRouter $openrouter,
        ENA_Logger     $logger,
        ENA_Settings   $settings,
        ?ENA_Story_Dedup $story_dedup = null
    ) {
        $this->storage    = $storage;
        $this->scraper    = $scraper;
        $this->openrouter = $openrouter;
        $this->logger     = $logger;
        $this->settings   = $settings;
        $this->story_dedup = $story_dedup;
    }

    public function run(): array {
        $sources       = $this->settings->sources();
        $existing_urls = $this->storage->existing_urls();
        // URLs the same-story filter dropped earlier: never re-judge them (see ENA_Story_Dedup).
        if ( $this->story_dedup ) $existing_urls += ENA_Story_Dedup::dropped_urls();
        $new_articles  = [];
        $batch_seen    = [];

        $this->logger->step( 'existing_urls', 'ok', count( $existing_urls ) . ' URLs already in the recent session tabs (used for dedup)' );

        $cutoff   = $this->settings->article_age_cutoff();
        $html_cap = 5; // HTML pages carry no dates; top N items are assumed most recent.

        foreach ( $sources as $source ) {
            $items = $this->scraper->fetch_source( $source );
            $count = count( $items );

            if ( $source['method'] === 'html' ) {
                $items    = array_slice( $items, 0, $html_cap );
                $filtered = $count - count( $items );
                $msg      = "{$source['url']} — {$count} articles found";
                if ( $filtered > 0 ) $msg .= ", capped to {$html_cap} (HTML source, no pub dates)";
            } else {
                $items    = array_values( array_filter(
                    $items,
                    fn ( $i ) => $i['published_at'] > 0 && $i['published_at'] >= $cutoff
                ) );
                $filtered = $count - count( $items );
                $msg      = "{$source['url']} — {$count} articles found";
                if ( $filtered > 0 ) $msg .= ", {$filtered} before cutoff or undated skipped";
            }

            $this->logger->step( 'scrape_source', 'ok', $msg );

            foreach ( $items as $item ) {
                $url = $item['url'];
                if ( isset( $existing_urls[ $url ] ) || isset( $batch_seen[ $url ] ) ) continue;
                $batch_seen[ $url ] = true;
                $new_articles[]     = $item;
            }
        }

        $this->logger->step( 'dedupe', 'ok', count( $new_articles ) . ' new after deduplication' );

        // Same-story filter: drop candidates that repeat a story already in the recent tabs or earlier in this batch.
        if ( $this->story_dedup && $this->story_dedup->mode() !== 'off' && ! empty( $new_articles ) ) {
            $new_articles = $this->story_dedup->filter( $new_articles, $this->storage->recent_rows() );
        }

        // Sort by published_at DESC so articles are appended in recency order within each batch.
        usort( $new_articles, fn ( $a, $b ) => $b['published_at'] <=> $a['published_at'] );

        $rows          = [];
        $total         = count( $new_articles );
        $skip_reasons  = []; // WP_Error code => count, so any systematic failure is visible, not just 429s.
        $stopped_early = 0;  // articles never attempted because we bailed out on a 429/401.

        foreach ( $new_articles as $i => $article ) {
            $num      = $i + 1;
            $pub_date = $article['published_at'] > 0 ? gmdate( 'Y-m-d', $article['published_at'] ) : '';
            [ $text, $text_source ] = $this->article_text( $article['url'], $article['excerpt'] ?? '' );
            $analysis = $this->openrouter->analyze( $article['title'], $text, $pub_date );

            if ( is_wp_error( $analysis ) ) {
                $code = $analysis->get_error_code();
                $skip_reasons[ $code ] = ( $skip_reasons[ $code ] ?? 0 ) + 1;

                if ( ENA_OpenRouter::is_fatal_batch_error( $analysis ) ) {
                    $stopped_early = $total - $num;
                    $reason = ENA_OpenRouter::fatal_batch_reason( $analysis );
                    $this->logger->step(
                        'openrouter_call',
                        'skip',
                        "article {$num}/{$total} — {$reason} — {$stopped_early} article(s) left for the next run: " . $analysis->get_error_message()
                    );
                    break;
                }

                $this->logger->step( 'openrouter_call', 'skip', "article {$num}/{$total} — skipped, will retry next run: " . $analysis->get_error_message() );
                continue;
            }

            $this->logger->step( 'openrouter_call', 'ok', "article {$num}/{$total} — bg_title generated from {$text_source} (" . self::describe_analysis( $analysis ) . ')' );

            $rows[] = $this->build_row( $analysis, [
                'link'     => $article['url'],
                'author'   => $article['source'],
                'pub_date' => $pub_date,
            ] );
        }

        $added = 0;

        if ( ! empty( $rows ) ) {
            $result = $this->storage->append_rows( $rows );
            if ( ! is_wp_error( $result ) ) {
                $added = count( $rows );
                $this->logger->step( 'sheets_append', 'ok', "{$added} rows appended" );
            } else {
                $this->logger->log_error( 'sheets_append', $result->get_error_message() );
            }
        }

        $skipped = array_sum( $skip_reasons );
        $skip_summary = implode( ', ', array_map(
            fn ( $code, $n ) => "{$n}× " . self::describe_error_code( $code ),
            array_keys( $skip_reasons ),
            $skip_reasons
        ) );
        if ( $stopped_early > 0 ) {
            $skip_summary .= ( $skip_summary ? ', ' : '' ) . "{$stopped_early}× not attempted (run stopped early)";
        }

        if ( $skipped > 0 || $stopped_early > 0 ) {
            $this->logger->step(
                'openrouter_failures',
                'warn',
                ( $skipped + $stopped_early ) . "/{$total} articles skipped — {$skip_summary}"
            );
        }

        // Sorting and trimming happen in ENA_Cron::run_pipeline() AFTER this returns,
        // so they operate on the full set (existing + newly appended) rows.
        return [ 'added' => $added, 'skipped' => $skipped, 'skip_summary' => $skip_summary ];
    }

    /**
     * Turn a single admin-submitted URL into a sheet row, using the exact same
     * extraction + house-style summarization the automatic pipeline uses per article.
     * Returns the row (not yet appended) or a WP_Error for an unsafe/duplicate URL
     * or a scrape/OpenRouter failure. Caller is responsible for append/sort/trim/sync.
     */
    public function add_manual( string $url ): array|WP_Error {
        $url = esc_url_raw( $url );
        if ( empty( $url ) ) {
            return new WP_Error( 'invalid_url', 'Please enter a valid URL.' );
        }

        $existing_urls = $this->storage->existing_urls();
        if ( isset( $existing_urls[ $url ] ) ) {
            return new WP_Error( 'duplicate_url', 'This article is already in one of the recent session tabs.' );
        }

        $body = $this->scraper->extract_body( $url );
        if ( is_wp_error( $body ) ) return $body;
        if ( trim( $body ) === '' ) {
            return new WP_Error( 'empty_body', 'Could not extract any article text from that URL.' );
        }
        $body = mb_substr( $body, 0, self::ARTICLE_BODY_CAP );

        // Publication date unknown for an ad-hoc URL: pass '' so the model omits relative dates
        // rather than resolving "вчера" against today (the sheet's pub_date column still gets today).
        $analysis = $this->openrouter->analyze( '', $body, '' );
        if ( is_wp_error( $analysis ) ) return $analysis;

        $this->logger->step( 'manual_add', 'ok', "bg_title generated for {$url} (" . self::describe_analysis( $analysis ) . ')' );

        return $this->build_row( $analysis, [
            'link'     => $url,
            'author'   => (string) wp_parse_url( $url, PHP_URL_HOST ),
            'pub_date' => gmdate( 'Y-m-d' ),
        ] );
    }

    /**
     * Source text for analyze(): the scraped article body (capped), falling back to the RSS excerpt
     * when extraction fails or comes back empty (paywall, bot block, HTML source without a body).
     * Returns [ text, 'body'|'excerpt' ] so the run transcript shows which one was used.
     */
    private function article_text( string $url, string $excerpt ): array {
        $body = $this->scraper->extract_body( $url );
        if ( ! is_wp_error( $body ) && trim( $body ) !== '' ) {
            return [ mb_substr( $body, 0, self::ARTICLE_BODY_CAP ), 'body' ];
        }
        return [ $excerpt, 'excerpt' ];
    }

    /**
     * Assemble a sheet row from an analyze() result + per-article metadata (link/author/pub_date).
     * Single source of truth shared by run() and add_manual() so every row — automatic or manual —
     * carries the same shape and the same off_topic/tags/region signals.
     *
     * upvote/downvote/clicks are real counters seeded at 0 on insert and updated from the
     * local ENA_Votes table on every run. added_date is written by the storage adapter automatically.
     * off_topic is stored as human-readable "yes"/"no" (yes = NOT about EVs) so the sheet stays
     * scannable during the observation phase; tags are joined into one comma-separated Bulgarian string.
     */
    private function build_row( array $analysis, array $meta ): array {
        return [
            'title'       => $analysis['bg_title'],
            'description' => $analysis['bg_summary'],
            'link'        => $meta['link'],
            'author'      => self::normalize_source( (string) $meta['author'] ),
            'upvote'      => 0,
            'downvote'    => 0,
            'clicks'      => 0,
            'pub_date'    => $meta['pub_date'],
            'off_topic'   => empty( $analysis['on_topic'] ) ? 'yes' : 'no',
            'tags'        => implode( ', ', $analysis['tags'] ?? [] ),
            'region'      => $analysis['region'] ?? '',
        ];
    }

    /**
     * Normalize the source host written to column D (author): trim whitespace and strip a leading
     * "www." so the sheet shows the bare domain (e.g. "www.electrek.co" → "electrek.co"). Harmless
     * for automatic-collection sources that are already bare hosts or outlet names.
     */
    private static function normalize_source( string $author ): string {
        return preg_replace( '/^www\./i', '', trim( $author ) );
    }

    /** Compact one-line summary of an analyze() result for the run transcript. */
    private static function describe_analysis( array $analysis ): string {
        $topic  = ! empty( $analysis['on_topic'] ) ? 'on-topic' : 'OFF-TOPIC';
        $reason = trim( (string) ( $analysis['topic_reason'] ?? '' ) );
        if ( $reason !== '' ) $topic .= " ({$reason})";
        $region = $analysis['region'] ?? '';
        $tags   = ! empty( $analysis['tags'] ) ? implode( ', ', $analysis['tags'] ) : '—';
        return "{$topic}; region: " . ( $region !== '' ? $region : '—' ) . "; tags: {$tags}";
    }

    /** Human-readable explanation for a WP_Error code coming out of ENA_OpenRouter::summarize(). */
    private static function describe_error_code( string $code ): string {
        return match ( $code ) {
            'http_401'         => 'authentication failed (401) — check your OpenRouter API key in Settings',
            'http_429'         => 'rate limited (429) — check your OpenRouter account credits/limits',
            'openrouter_key'   => 'no OpenRouter API key configured',
            'openrouter_parse' => 'invalid response from OpenRouter',
            'openrouter_empty' => 'empty response from OpenRouter',
            default            => "OpenRouter error ({$code})",
        };
    }
}
