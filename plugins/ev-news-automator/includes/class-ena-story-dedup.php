<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Same-story filter (docs/STORY_DEDUP_PLAN.md). Runs in ENA_Collector::run() after the exact-URL dedup
 * and before analyze(): a candidate that reports the same real-world event as an article already in the
 * recent tabs (or as another candidate) is dropped, so it never reaches the sheet.
 *
 * Pipeline per run:  batched LLM match (prompts/story-dedup.md)  →  per-pair verifier
 * (prompts/story-dedup-verify.md; a pair is only acted on when the verifier confirms it)  →  resolve
 * groups (existing row always wins; between candidates the earliest pub_date wins).
 *
 * Every decision is stored in {prefix}ena_dup_skips: it stops a dropped URL being re-judged every run,
 * and it is the audit trail / undo ("Add anyway" on the dashboard). Fails open: any API/parse error
 * means the candidates are added exactly as before.
 *
 * Offline eval of the same logic: tests/test-08-story-dedup.php (+ tests/lib-dedup.php).
 */
class ENA_Story_Dedup {

    public const DB_VERSION     = '1';
    public const OPT_DB_VERSION = 'ena_dup_skips_db_version';

    private const PRUNE_DAYS    = 7;
    private const WINDOW_DAYS   = 3;   // existing rows considered: pub_date within ±3 days of the candidates
    private const EXISTING_CAP  = 150;
    private const CHUNK         = 40;  // candidates per match call (large days broke JSON output)
    private const TRIES         = 3;

    private ENA_OpenRouter $openrouter;
    private ENA_Logger     $logger;
    private ENA_Settings   $settings;

    public function __construct( ENA_OpenRouter $openrouter, ENA_Logger $logger, ENA_Settings $settings ) {
        $this->openrouter = $openrouter;
        $this->logger     = $logger;
        $this->settings   = $settings;
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ena_dup_skips';
    }

    /** 'off' | 'log' (decide + record, drop nothing) | 'filter' (default). */
    public function mode(): string {
        $m = (string) $this->settings->get( 'dedup_mode', 'filter' );
        return in_array( $m, [ 'off', 'log', 'filter' ], true ) ? $m : 'filter';
    }

    // ── Schema (installed from plugins_loaded: deploys replace files without firing activation) ──

    public function register(): void {
        $this->maybe_install();
    }

    public function maybe_install(): void {
        if ( get_option( self::OPT_DB_VERSION ) === self::DB_VERSION ) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table   = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
  url_hash char(32) NOT NULL,
  url text NOT NULL,
  title text NOT NULL,
  source varchar(190) NOT NULL,
  same_as_link text NOT NULL,
  same_as_title text NOT NULL,
  reason text NOT NULL,
  status varchar(10) NOT NULL,
  decided_at datetime NOT NULL,
  PRIMARY KEY  (url_hash),
  KEY decided_at (decided_at)
) {$charset};" );
        update_option( self::OPT_DB_VERSION, self::DB_VERSION );
    }

    // ── Skip table ───────────────────────────────────────────────────────────

    /** URLs dropped earlier (status 'dropped'), as [url => true]; treated like existing URLs by the collector. */
    public static function dropped_urls(): array {
        global $wpdb;
        $rows = $wpdb->get_col( "SELECT url FROM " . self::table() . " WHERE status = 'dropped'" );
        return $rows ? array_fill_keys( $rows, true ) : [];
    }

    /** Most recent decisions for the dashboard. */
    public static function recent( int $limit = 30 ): array {
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' ORDER BY decided_at DESC LIMIT %d', $limit
        ), ARRAY_A );
    }

    /** Forget a URL (used by "Add anyway" once the article has been added manually). */
    public static function remove( string $url ): void {
        global $wpdb;
        $wpdb->delete( self::table(), [ 'url_hash' => md5( $url ) ] );
    }

    private function record( array $cand, array $target, string $reason, string $status ): void {
        global $wpdb;
        $wpdb->replace( self::table(), [
            'url_hash'      => md5( $cand['url'] ),
            'url'           => $cand['url'],
            'title'         => (string) $cand['title'],
            'source'        => mb_substr( (string) $cand['source'], 0, 190 ),
            'same_as_link'  => (string) ( $target['url'] ?? '' ),
            'same_as_title' => (string) $target['title'],
            'reason'        => $reason,
            'status'        => $status,
            'decided_at'    => gmdate( 'Y-m-d H:i:s' ),
        ] );
    }

    private function prune(): void {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - self::PRUNE_DAYS * DAY_IN_SECONDS );
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE decided_at < %s', $cutoff ) );
    }

    // ── Filter ───────────────────────────────────────────────────────────────

    /**
     * @param array[] $articles scraped items (url, title, excerpt, source, published_at)
     * @param array[] $existing rows from the recent tabs (read_data_rows shape: title, description, link, author, pub_date)
     * @return array[] the articles that should continue to analyze()
     */
    public function filter( array $articles, array $existing ): array {
        $mode = $this->mode();
        if ( $mode === 'off' || empty( $articles ) ) return $articles;

        try {
            return $this->filter_inner( $articles, $existing, $mode );
        } catch ( \Throwable $e ) {
            $this->logger->step( 'story_dedup', 'warn', 'filter failed, adding everything: ' . $e->getMessage() );
            return $articles;
        }
    }

    private function filter_inner( array $articles, array $existing, string $mode ): array {
        $this->prune();

        // Candidates keyed n1..nN, kept in the collector's order (recency DESC is applied later, not here).
        $cands = [];
        foreach ( array_values( $articles ) as $i => $a ) {
            $ts   = (int) ( $a['published_at'] ?? 0 );
            $cands[ 'n' . ( $i + 1 ) ] = [
                'url'      => $a['url'],
                'source'   => (string) ( $a['source'] ?? '' ),
                'pub_date' => $ts > 0 ? gmdate( 'Y-m-d', $ts ) : gmdate( 'Y-m-d' ),
                'title'    => trim( (string) $a['title'] ),
                'summary'  => trim( wp_strip_all_tags( (string) ( $a['excerpt'] ?? '' ) ) ),
            ];
        }

        $ex = $this->select_existing( $cands, $existing );
        if ( count( $cands ) < 2 && empty( $ex ) ) return $articles;

        $matches = [];
        foreach ( array_chunk( $cands, self::CHUNK, true ) as $chunk ) {
            $raw = $this->match_chunk( $chunk, $ex );
            if ( $raw === null ) {
                $this->logger->step( 'story_dedup', 'warn', 'match call failed after ' . self::TRIES . ' tries — ' . count( $chunk ) . ' candidates added unchecked' );
                continue;
            }
            foreach ( self::edges( $chunk, $ex, $raw ) as $e ) $matches[] = $e;
        }

        // Only pairs the verifier confirms are acted on; verifier error = not confirmed = no drop.
        $confirmed = [];
        $vetoed    = 0;
        foreach ( $matches as $m ) {
            $a = $cands[ $m['id'] ];
            $b = $cands[ $m['same_as'] ] ?? $ex[ $m['same_as'] ];
            $v = $this->openrouter->dedup_verify( self::verify_message( $a, $b ), $this->model() );
            if ( is_array( $v ) && ! empty( $v['same'] ) ) {
                $confirmed[] = $m;
            } else {
                $vetoed++;
            }
        }

        $res   = self::resolve( $cands, $ex, $confirmed );
        $drops = $res['drops'];

        $this->logger->step( 'story_dedup', 'ok',
            count( $cands ) . ' candidates vs ' . count( $ex ) . ' existing: ' . count( $matches ) . ' proposed, '
            . $vetoed . ' vetoed, ' . count( $drops ) . ( $mode === 'filter' ? ' dropped' : ' would be dropped (log mode)' )
        );

        $drop_urls = [];
        foreach ( $drops as $id => $d ) {
            $target = $cands[ $d['same_as'] ] ?? $ex[ $d['same_as'] ];
            $this->record( $cands[ $id ], $target, $d['reason'], $mode === 'filter' ? 'dropped' : 'logged' );
            $this->logger->step( 'story_dedup', 'ok', ( $mode === 'filter' ? 'dropped' : 'would drop' )
                . " «{$cands[ $id ]['title']}» ({$cands[ $id ]['source']}) = «{$target['title']}» — {$d['reason']}" );
            if ( $mode === 'filter' ) $drop_urls[ $cands[ $id ]['url'] ] = true;
        }

        if ( empty( $drop_urls ) ) return $articles;
        return array_values( array_filter( $articles, fn ( $a ) => ! isset( $drop_urls[ $a['url'] ] ) ) );
    }

    private function model(): string {
        return (string) $this->settings->get( 'dedup_model', 'openai/gpt-6-luna-pro' );
    }

    /** Existing rows within ±WINDOW_DAYS of the candidates' date span, newest first, capped. Keyed e1..eN. */
    private function select_existing( array $cands, array $existing ): array {
        $dates = array_column( $cands, 'pub_date' );
        $lo    = strtotime( min( $dates ) . ' -' . self::WINDOW_DAYS . ' days' );
        $hi    = strtotime( max( $dates ) . ' +' . self::WINDOW_DAYS . ' days' );

        $rows = array_filter( $existing, function ( $r ) use ( $lo, $hi ) {
            $t = strtotime( (string) ( $r['pub_date'] ?? '' ) );
            return $t !== false && $t >= $lo && $t <= $hi && ! empty( $r['title'] );
        } );
        usort( $rows, fn ( $a, $b ) => strcmp( (string) $b['pub_date'], (string) $a['pub_date'] ) );

        $out = [];
        foreach ( array_slice( $rows, 0, self::EXISTING_CAP ) as $i => $r ) {
            $out[ 'e' . ( $i + 1 ) ] = [
                'url'      => (string) $r['link'],
                'source'   => (string) $r['author'],
                'pub_date' => (string) $r['pub_date'],
                'title'    => (string) $r['title'],
                'summary'  => (string) $r['description'],
            ];
        }
        return $out;
    }

    private function match_chunk( array $chunk, array $ex ): ?array {
        $msg = self::user_message( $chunk, $ex );
        for ( $try = 1; $try <= self::TRIES; $try++ ) {
            $r = $this->openrouter->dedup_match( $msg, $this->model() );
            if ( is_array( $r ) && isset( $r['matches'] ) && is_array( $r['matches'] ) ) return $r['matches'];
            if ( $try < self::TRIES ) sleep( 2 * $try );
        }
        return null;
    }

    // ── Pure helpers (mirrored by tests/lib-dedup.php; keep in sync) ─────────

    private static function line( string $id, array $r, int $cap ): string {
        $s = trim( (string) $r['summary'] );
        if ( $cap > 0 && mb_strlen( $s ) > $cap ) $s = mb_substr( $s, 0, $cap ) . '…';
        return implode( ' | ', [ $id, $r['source'], $r['pub_date'], $r['title'], $s ] );
    }

    public static function user_message( array $cands, array $existing ): string {
        $c = []; foreach ( $cands as $id => $r )    $c[] = self::line( $id, $r, 200 );
        $e = []; foreach ( $existing as $id => $r ) $e[] = self::line( $id, $r, 160 );
        return "CANDIDATES (id | source | date | title | excerpt):\n" . implode( "\n", $c )
             . "\n\nEXISTING (id | source | date | title | summary):\n" . ( $e ? implode( "\n", $e ) : '(none)' )
             . "\n\nProduce JSON.";
    }

    public static function verify_message( array $a, array $b ): string {
        $f = fn ( $r ) => "{$r['source']} | {$r['pub_date']} | {$r['title']} | " . trim( (string) $r['summary'] );
        return 'ARTICLE A: ' . $f( $a ) . "\nARTICLE B: " . $f( $b ) . "\n\nProduce JSON.";
    }

    /** Valid directed edges (candidate id => other id) from the model's raw matches; unknown/self ids skipped. */
    public static function edges( array $cands, array $existing, array $matches ): array {
        $edges = [];
        foreach ( $matches as $m ) {
            $a = is_array( $m ) ? (string) ( $m['id'] ?? '' ) : '';
            $b = is_array( $m ) ? (string) ( $m['same_as'] ?? '' ) : '';
            if ( isset( $cands[ $a ] ) && $a !== $b && ( isset( $cands[ $b ] ) || isset( $existing[ $b ] ) ) ) {
                $edges[ $a ] = [ 'id' => $a, 'same_as' => $b, 'reason' => (string) ( $m['reason'] ?? '' ) ];
            }
        }
        return array_values( $edges );
    }

    /**
     * Group confirmed matches (union-find) and pick winners in code, ignoring the model's direction:
     * a group with an existing article drops all its candidates to the earliest existing one; otherwise
     * the earliest pub_date candidate (tie: lower position) wins and the rest are dropped.
     *
     * @return array{drops: array<string,array{same_as:string,reason:string}>}
     */
    public static function resolve( array $cands, array $existing, array $matches ): array {
        $parent = [];
        $find = function ( string $x ) use ( &$parent, &$find ) {
            while ( ( $parent[ $x ] ?? $x ) !== $x ) { $parent[ $x ] = $parent[ $parent[ $x ] ] ?? $parent[ $x ]; $x = $parent[ $x ]; }
            return $x;
        };
        $reasons = [];
        foreach ( $matches as $m ) {
            $a = (string) $m['id']; $b = (string) $m['same_as'];
            $parent[ $a ] ??= $a; $parent[ $b ] ??= $b;
            $ra = $find( $a ); $rb = $find( $b );
            if ( $ra !== $rb ) $parent[ $ra ] = $rb;
            $reasons[ $a ] = (string) ( $m['reason'] ?? '' );
        }
        $groups = [];
        foreach ( array_keys( $parent ) as $id ) $groups[ $find( $id ) ][] = $id;

        $order = array_flip( array_keys( $cands ) );
        $drops = [];
        foreach ( $groups as $members ) {
            $ex = array_values( array_filter( $members, fn ( $i ) => isset( $existing[ $i ] ) ) );
            $cs = array_values( array_filter( $members, fn ( $i ) => isset( $cands[ $i ] ) ) );
            if ( $ex ) {
                usort( $ex, fn ( $x, $y ) => [ $existing[ $x ]['pub_date'], $x ] <=> [ $existing[ $y ]['pub_date'], $y ] );
                $winner = $ex[0];
                $lose   = $cs;
            } else {
                usort( $cs, fn ( $x, $y ) => [ $cands[ $x ]['pub_date'], $order[ $x ] ] <=> [ $cands[ $y ]['pub_date'], $order[ $y ] ] );
                $winner = array_shift( $cs );
                $lose   = $cs;
            }
            foreach ( $lose as $id ) $drops[ $id ] = [ 'same_as' => $winner, 'reason' => $reasons[ $id ] ?? '' ];
        }
        return [ 'drops' => $drops ];
    }

    /** Decode a model reply: tolerate ``` fences and text around the object. Null when unusable. */
    public static function parse_json( string $raw ): ?array {
        $raw = trim( $raw );
        $v   = json_decode( trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', $raw ) ), true );
        if ( is_array( $v ) ) return $v;
        $a = strpos( $raw, '{' ); $b = strrpos( $raw, '}' );
        if ( $a === false || $b === false || $b <= $a ) return null;
        $v = json_decode( substr( $raw, $a, $b - $a + 1 ), true );
        return is_array( $v ) ? $v : null;
    }
}
