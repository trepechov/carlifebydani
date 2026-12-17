<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class ENA_Podcast {

    // Spacing between OpenRouter calls so a full batch doesn't burst past the account's rate limit.
    private const REQUEST_DELAY_SECONDS = 2;

    private ENA_Sheets     $storage;
    private ENA_Votes      $votes;
    private ENA_OpenRouter $openrouter;
    private ENA_Scraper    $scraper;
    private ENA_Docs       $docs;
    private ENA_Logger     $logger;
    private ENA_Settings   $settings;

    public function __construct(
        ENA_Sheets     $storage,
        ENA_Votes      $votes,
        ENA_OpenRouter $openrouter,
        ENA_Scraper    $scraper,
        ENA_Docs       $docs,
        ENA_Logger     $logger,
        ENA_Settings   $settings
    ) {
        $this->storage    = $storage;
        $this->votes      = $votes;
        $this->openrouter = $openrouter;
        $this->scraper    = $scraper;
        $this->docs       = $docs;
        $this->logger     = $logger;
        $this->settings   = $settings;
    }

    public function run(): array {
        // The podcast covers the session whose collection window has CLOSED — not the
        // one the collector is currently filling. During the 18h freeze window before
        // recording, those are different tabs (the collector has already rolled over to
        // next week's fresh tab), so every operation below targets the source tab
        // explicitly rather than defaulting to the active/newest tab.
        $source = ENA_Cron::podcast_source_tab_name();
        $this->logger->step( 'podcast_source', 'ok', "reading session tab: {$source}" );

        // Steps 1–2: copy local clicks/votes (ENA_Votes) into the sheet and physically re-sort it —
        // identical to the collection pipeline (ENA_Cron::run_pipeline()) — so the
        // script is always built from the exact same order the spreadsheet ends up in.
        ENA_Cron::refresh_engagement( $this->storage, $this->votes, $this->logger, $source );
        $sort_result = ENA_Cron::sort_sheet( $this->storage, $this->logger, $source );
        if ( is_wp_error( $sort_result ) ) {
            $this->logger->log( 'podcast', 'error', $sort_result->get_error_message() );
            return [ 'doc_url' => '', 'count' => 0 ];
        }

        // Step 3: read the now-sorted sheet and take the top N off the top —
        // same order the spreadsheet shows.
        $rows = $this->storage->read_data_rows( $source );
        if ( is_wp_error( $rows ) ) {
            $this->logger->log( 'podcast', 'error', $rows->get_error_message() );
            return [ 'doc_url' => '', 'count' => 0 ];
        }
        $top_n = max( 1, (int) $this->settings->get( 'max_script_articles', 10 ) );
        $top   = array_slice( $rows, 0, $top_n );

        // Step 4: generate the AEO «Резюме» brief per article from the scraped article body
        // (falls back to the sheet title + description when the page can't be fetched).
        $sections      = [];
        $total         = count( $top );
        $stopped_early = false; // set once a 429/401 hits, so remaining articles skip the API call too.

        foreach ( $top as $i => $row ) {
            // Placeholder shown in the doc itself whenever no AI summary was generated, so
            // reading the script later makes it obvious this isn't "nothing extra to add" —
            // it's a failure the next run should be expected to fill in.
            $summary = '[AI резюме не е генерирано — генерирането спря по-рано в тази партида]';

            if ( ! $stopped_early ) {
                if ( $i > 0 ) {
                    sleep( self::REQUEST_DELAY_SECONDS );
                }
                $body      = $this->scraper->extract_body( $row['link'] );
                $body_text = is_wp_error( $body ) ? '' : $body;
                if ( $body_text === '' ) {
                    $this->logger->step( 'podcast_body', 'warn', "article " . ( $i + 1 ) . "/{$total} — body unavailable, brief uses title + description: {$row['link']}" );
                }
                $generated = $this->openrouter->podcast_summary( $row['title'], $row['description'], $body_text, (string) ( $row['pub_date'] ?? '' ) );

                if ( is_wp_error( $generated ) ) {
                    if ( ENA_OpenRouter::is_fatal_batch_error( $generated ) ) {
                        $stopped_early = true;
                        $left          = $total - ( $i + 1 );
                        $reason        = ENA_OpenRouter::fatal_batch_reason( $generated );
                        $this->logger->step(
                            'podcast_summary',
                            'skip',
                            "article " . ( $i + 1 ) . "/{$total} — {$reason} — {$left} article(s) will be written with description only: " . $generated->get_error_message()
                        );
                        $summary = "[AI резюме не е генерирано — {$reason}]";
                    } else {
                        $this->logger->step( 'podcast_summary', 'error', $generated->get_error_message() );
                        $summary = "[AI резюме неуспешно: {$generated->get_error_message()}]";
                    }
                } else {
                    $summary = $generated;
                    $this->logger->step( 'podcast_summary', 'ok', "generated for: {$row['title']}" );
                }
            }

            $sections[] = [
                'bg_title'    => $row['title'],
                'url'         => $row['link'],
                'off_topic'   => $row['off_topic'] ?? '', // "yes"/"no" off-topic flag (yes = NOT about EVs)
                'tags'        => $row['tags'] ?? '',    // comma-separated Bulgarian tags from analyze()
                'region'      => $row['region'] ?? '',  // ISO region code(s) the article is about
                'description' => $row['description'], // copied verbatim from the sheet
                'summary'     => $summary,             // AEO brief: "Въпрос: …?\nОтговор: …" (or a failure placeholder)
            ];
        }

        // Step 5: write the script document.
        // WHY MANUAL DOC ID: Google service accounts have no Drive storage quota of their own.
        // Calling ENA_Docs::create_doc() via the Docs API returns PERMISSION_DENIED, and
        // calling Drive Files.create returns storageQuotaExceeded — even for zero-byte
        // Google Docs format files. This is a Google API limitation for non-Workspace accounts:
        // service accounts cannot create new Drive files on a personal Google account without
        // domain-wide delegation (Workspace only). Writing to an EXISTING document works fine.
        // Workaround: the user creates a Google Doc manually before each recording session
        // and pastes its ID in Settings → Podcast Script Document ID. The plugin then appends
        // the generated script to that document via ENA_Docs::append_sections().
        $doc_id = $this->settings->podcast_doc_id();
        if ( empty( $doc_id ) ) {
            $this->logger->log( 'podcast', 'error', 'podcast_doc_id not configured — create a Google Doc, paste its ID in plugin settings.' );
            return [ 'doc_url' => '', 'count' => 0 ];
        }

        $this->docs->append_sections( $doc_id, $sections );

        $url        = $this->docs->doc_url( $doc_id );
        $count      = count( $sections );
        $top_clicks = array_sum( array_column( $top, 'clicks' ) );

        $this->logger->set_status( ENA_OPT_STATUS_PODCAST, [
            'timestamp'  => ( new DateTimeImmutable() )->format( 'c' ),
            'doc_url'    => $url,
            'count'      => $count,
            'top_clicks' => $top_clicks,
        ] );

        return [ 'doc_url' => $url, 'count' => $count ];
    }
}
