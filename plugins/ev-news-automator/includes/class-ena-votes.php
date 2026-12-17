<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * First-party vote + click counting for the EV News Feed (replaces reading GA4 back).
 *
 * Why: GA4 events never arrive for visitors with ad blockers, and GA4 data lags by hours,
 * so feed counts were both undercounted and stale. Votes and clicks are now written to our
 * own DB the moment they happen; GA4 events are still fired by the theme JS for reporting,
 * but nothing reads them back. See docs/plans/2026-12-17-001-feat-ev-news-local-votes-plan.md.
 *
 * Storage: ONE plugin-owned table, {prefix}ena_votes — one row per (article, kind, voter):
 *   kind 'v' = vote,  value  1 = up / -1 = down  (switching updates the row in place)
 *   kind 'c' = click, value  1                   (unique clickers, not raw click events)
 * The PRIMARY KEY is the double-vote guard. Totals are GROUP BY over a few thousand rows.
 * Rows are pruned after PRUNE_WEEKS — by then the article's sheet tab holds the final
 * numbers (the sheet stays the editorial record: ENA_Cron::refresh_engagement() copies
 * totals into columns E/F/G, which still drive sort, trim and the podcast ranking).
 * uninstall.php drops the table.
 *
 * Voter identity: random 32-hex id in a server-set HttpOnly cookie (ena_vid). Server-set,
 * so Safari's 7-day cap on script-set cookies does not apply; fixed size, so it can never
 * hit the 4 KB cookie cap the old client-side vote cookie did. No IP is ever stored —
 * the per-IP rate limit keeps only a salted hash in a ≤10-minute transient.
 *
 * REST (namespace ena/v1 — route names deliberately avoid track/analytics/collect/event/
 * beacon/click/pixel, which ad-block filter lists match):
 *   GET  /votes?ids=<md5>,…   → { counts: {id: {up, down}}, mine: {id: 'up'|'down'} }
 *   POST /vote   {id, dir}    → { id, up, down, mine }
 *   POST /open   {id}         → { ok: true }   (article link opened = click)
 */
class ENA_Votes {

    public const DB_VERSION     = '1';
    public const OPT_DB_VERSION = 'ena_votes_db_version';
    public const HOOK_PRUNE     = 'ena_votes_prune';
    public const COOKIE         = 'ena_vid';
    public const REST_NS        = 'ena/v1';

    private const PRUNE_WEEKS   = 8;
    private const MAX_IDS       = 200; // feed is up to max_articles (100 locally); 200 ids ≈ 6.6 KB URL, under Apache/Cloudflare limits
    private const COOKIE_TTL    = YEAR_IN_SECONDS;

    // Per-IP write limits per RATE_WINDOW seconds. Kept generous on purpose: Bulgarian
    // mobile carriers put many real users behind one shared (CGNAT) address.
    private const RATE_WINDOW   = 600;
    private const RATE_LIMITS   = [ 'vote' => 30, 'open' => 60 ];

    // Cloudflare edge ranges (https://www.cloudflare.com/ips/). Behind Cloudflare,
    // REMOTE_ADDR is an edge IP, so the real visitor IP comes from CF-Connecting-IP —
    // trusted ONLY when the request really arrived from one of these ranges.
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Voter id resolved for the current request (cookie value or freshly issued). */
    private ?string $voter = null;

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ena_votes';
    }

    public function register(): void {
        // Deploys replace the plugin files in place (WP Admin ZIP upload), which never fires the activation hook — so the
        // schema is versioned and installed/upgraded from plugins_loaded instead.
        $this->maybe_install();
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
        add_action( self::HOOK_PRUNE, [ $this, 'prune' ] );
    }

    // ── Schema ───────────────────────────────────────────────────────────────

    public function maybe_install(): void {
        if ( get_option( self::OPT_DB_VERSION ) !== self::DB_VERSION ) {
            global $wpdb;
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $table   = self::table();
            $charset = $wpdb->get_charset_collate();
            // dbDelta formatting rules: two spaces after PRIMARY KEY, one field per line.
            dbDelta( "CREATE TABLE {$table} (
  article_id char(32) NOT NULL,
  kind char(1) NOT NULL,
  voter_id char(32) NOT NULL,
  value tinyint NOT NULL,
  url varchar(2048) NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (article_id,kind,voter_id),
  KEY created_at (created_at)
) {$charset};" );
            update_option( self::OPT_DB_VERSION, self::DB_VERSION );
        }

        if ( ! wp_next_scheduled( self::HOOK_PRUNE ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK_PRUNE );
        }
    }

    /** Delete rows older than PRUNE_WEEKS. Returns the number of rows removed. */
    public function prune(): int {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - self::PRUNE_WEEKS * WEEK_IN_SECONDS );
        return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', $cutoff ) );
    }

    // ── Data ─────────────────────────────────────────────────────────────────

    /**
     * Cast or switch a vote. $dir is 'up' or 'down'. Returns true if the stored state
     * changed (new vote or switched direction), false if it was already that way.
     */
    public function cast( string $article_id, string $url, string $voter, string $dir ): bool {
        return $this->upsert( $article_id, 'v', $voter, $dir === 'up' ? 1 : -1, $url );
    }

    /** Record that $voter opened the article. Returns true the first time only. */
    public function record_open( string $article_id, string $url, string $voter ): bool {
        return $this->upsert( $article_id, 'c', $voter, 1, $url );
    }

    private function upsert( string $article_id, string $kind, string $voter, int $value, string $url ): bool {
        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        // updated_at only moves when the value actually changes, so a repeat of the same
        // vote is a no-op. MySQL reports 1 affected row for an insert, 2 for a changed
        // update and 0 for an unchanged one.
        $affected = $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . self::table() . ' (article_id, kind, voter_id, value, url, created_at, updated_at)
             VALUES (%s, %s, %s, %d, %s, %s, %s)
             ON DUPLICATE KEY UPDATE updated_at = IF(value = VALUES(value), updated_at, VALUES(updated_at)),
                                     value      = VALUES(value)',
            $article_id, $kind, $voter, $value, $url, $now, $now
        ) );
        return (int) $affected > 0;
    }

    /**
     * Totals for the given article ids: [id => ['up' => int, 'down' => int, 'clicks' => int]].
     * Every requested id is present, seeded at 0.
     */
    public function totals_for_ids( array $ids ): array {
        $ids    = array_values( array_unique( $ids ) );
        $totals = array_fill_keys( $ids, [ 'up' => 0, 'down' => 0, 'clicks' => 0 ] );
        if ( ! $ids ) return $totals;

        global $wpdb;
        $in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT article_id,
                    SUM(kind = 'v' AND value = 1)  AS up,
                    SUM(kind = 'v' AND value = -1) AS down,
                    SUM(kind = 'c')                AS clicks
             FROM " . self::table() . " WHERE article_id IN ({$in}) GROUP BY article_id",
            ...$ids
        ), ARRAY_A );

        foreach ( $rows ?: [] as $r ) {
            $totals[ $r['article_id'] ] = [
                'up'     => (int) $r['up'],
                'down'   => (int) $r['down'],
                'clicks' => (int) $r['clicks'],
            ];
        }
        return $totals;
    }

    /** This voter's current vote per article: [id => 'up'|'down'] (unvoted ids omitted). */
    public function mine( string $voter, array $ids ): array {
        if ( ! $ids ) return [];
        global $wpdb;
        $in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT article_id, value FROM ' . self::table() . " WHERE kind = 'v' AND voter_id = %s AND article_id IN ({$in})",
            $voter, ...array_values( $ids )
        ), ARRAY_A );

        $mine = [];
        foreach ( $rows ?: [] as $r ) {
            $mine[ $r['article_id'] ] = (int) $r['value'] === 1 ? 'up' : 'down';
        }
        return $mine;
    }

    /**
     * Sheet-facing totals keyed by URL, same contract the GA4 fetchers had:
     * ['up' => [url => int], 'down' => [url => int], 'clicks' => [url => int]],
     * every URL seeded at 0. Articles are keyed md5(link), matching ENA_Sync's feed ids.
     */
    public function counts_for_urls( array $urls ): array {
        $urls   = array_values( array_unique( array_filter( $urls ) ) );
        $totals = $this->totals_for_ids( array_map( 'md5', $urls ) );
        $out    = [ 'up' => [], 'down' => [], 'clicks' => [] ];
        foreach ( $urls as $url ) {
            $t = $totals[ md5( $url ) ];
            $out['up'][ $url ]     = $t['up'];
            $out['down'][ $url ]   = $t['down'];
            $out['clicks'][ $url ] = $t['clicks'];
        }
        return $out;
    }

    /**
     * URL for a feed article id, or null if the id is not votable. Votable = on the live
     * feed snapshot, or already in the table (it was on the feed when first voted — this
     * covers a reader whose page predates the latest snapshot rebuild).
     * The URL always comes from our data, never from the request body.
     */
    private function url_for_id( string $id ): ?string {
        foreach ( json_decode( (string) get_option( ENA_OPT_LIVE_ARTICLES, '[]' ), true ) ?: [] as $a ) {
            if ( ( $a['id'] ?? '' ) === $id && ! empty( $a['link'] ) ) return (string) $a['link'];
        }
        global $wpdb;
        $url = $wpdb->get_var( $wpdb->prepare( 'SELECT url FROM ' . self::table() . ' WHERE article_id = %s LIMIT 1', $id ) );
        return $url ? (string) $url : null;
    }

    // ── REST ─────────────────────────────────────────────────────────────────

    public function register_routes(): void {
        register_rest_route( self::REST_NS, '/votes', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'rest_get_votes' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::REST_NS, '/vote', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'rest_post_vote' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( self::REST_NS, '/open', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'rest_post_open' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function rest_get_votes( WP_REST_Request $request ): WP_REST_Response {
        $ids = array_slice( array_values( array_unique( array_filter(
            array_map( 'strtolower', explode( ',', (string) $request->get_param( 'ids' ) ) ),
            [ __CLASS__, 'is_id' ]
        ) ) ), 0, self::MAX_IDS );

        // Issue (or renew) the voter cookie here, on the page-load call, so the first
        // vote/click already carries it.
        $voter = $this->voter( true );
        $counts = [];
        foreach ( $this->totals_for_ids( $ids ) as $id => $t ) {
            $counts[ $id ] = [ 'up' => $t['up'], 'down' => $t['down'] ];
        }

        return $this->respond( [ 'counts' => (object) $counts, 'mine' => (object) $this->mine( $voter, $ids ) ] );
    }

    public function rest_post_vote( WP_REST_Request $request ): WP_REST_Response {
        $id  = strtolower( (string) $request->get_param( 'id' ) );
        $dir = (string) $request->get_param( 'dir' );
        if ( ! self::is_id( $id ) || ! in_array( $dir, [ 'up', 'down' ], true ) ) {
            return $this->respond( [ 'error' => 'bad_request' ], 400 );
        }
        if ( $error = $this->guard( 'vote' ) ) return $error;

        $url = $this->url_for_id( $id );
        if ( null === $url ) return $this->respond( [ 'error' => 'unknown_article' ], 404 );

        $voter   = $this->voter( true );
        $changed = $this->cast( $id, $url, $voter, $dir );
        $t       = $this->totals_for_ids( [ $id ] )[ $id ];

        return $this->respond( [ 'id' => $id, 'up' => $t['up'], 'down' => $t['down'], 'mine' => $dir, 'changed' => $changed ] );
    }

    public function rest_post_open( WP_REST_Request $request ): WP_REST_Response {
        $id = strtolower( (string) $request->get_param( 'id' ) );
        if ( ! self::is_id( $id ) ) return $this->respond( [ 'error' => 'bad_request' ], 400 );
        if ( $error = $this->guard( 'open' ) ) return $error;

        $url = $this->url_for_id( $id );
        if ( null === $url ) return $this->respond( [ 'error' => 'unknown_article' ], 404 );

        $this->record_open( $id, $url, $this->voter( true ) );
        return $this->respond( [ 'ok' => true ] );
    }

    /** Same-origin + rate-limit checks shared by the write routes. Null = allowed. */
    private function guard( string $bucket ): ?WP_REST_Response {
        if ( ! $this->same_origin() ) return $this->respond( [ 'error' => 'forbidden' ], 403 );
        if ( ! $this->within_rate_limit( $bucket ) ) {
            $response = $this->respond( [ 'error' => 'rate_limited' ], 429 );
            $response->header( 'Retry-After', (string) self::RATE_WINDOW );
            return $response;
        }
        return null;
    }

    private function respond( array $data, int $status = 200 ): WP_REST_Response {
        $response = new WP_REST_Response( $data, $status );
        // Never cacheable — counts and "mine" are live and per-visitor.
        $response->header( 'Cache-Control', 'no-store, private' );
        return $response;
    }

    private static function is_id( $value ): bool {
        return is_string( $value ) && (bool) preg_match( '/^[0-9a-f]{32}$/', $value );
    }

    // ── Request guards ───────────────────────────────────────────────────────

    /**
     * Writes must come from our own pages: Origin (always sent by browsers on POST fetch),
     * falling back to Referer. No WP nonce on purpose — an anonymous visitor on an
     * edge-cached page cannot carry a fresh one.
     */
    private function same_origin(): bool {
        $home   = wp_parse_url( home_url(), PHP_URL_HOST );
        $source = $_SERVER['HTTP_ORIGIN'] ?? ( $_SERVER['HTTP_REFERER'] ?? '' );
        $host   = $source ? wp_parse_url( $source, PHP_URL_HOST ) : null;
        return $host && $home && strcasecmp( $host, $home ) === 0;
    }

    private function within_rate_limit( string $bucket ): bool {
        $ip = self::client_ip();
        if ( $ip === '' ) return true; // can't attribute → don't punish
        // Salted with the site key + day so the transient name is not a reversible IP.
        $key   = 'ena_rl_' . $bucket . '_' . substr( hash( 'sha256', $ip . '|' . wp_salt( 'nonce' ) . '|' . gmdate( 'Ymd' ) ), 0, 24 );
        $now   = time();
        $state = get_transient( $key );
        // Fixed window anchored at the first hit: [count, window_start]. Re-setting with
        // the REMAINING time keeps the window from sliding forward on every request.
        if ( ! is_array( $state ) || $now - (int) $state[1] >= self::RATE_WINDOW ) {
            $state = [ 0, $now ];
        }
        if ( (int) $state[0] >= self::RATE_LIMITS[ $bucket ] ) return false;
        $state[0]++;
        set_transient( $key, $state, max( 1, self::RATE_WINDOW - ( $now - (int) $state[1] ) ) );
        return true;
    }

    public static function client_ip(): string {
        $remote = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $cf     = (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' );
        if ( $cf !== '' && self::ip_in_ranges( $remote, self::CLOUDFLARE_RANGES ) && filter_var( $cf, FILTER_VALIDATE_IP ) ) {
            return $cf;
        }
        return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
    }

    public static function ip_in_ranges( string $ip, array $cidrs ): bool {
        $packed = @inet_pton( $ip );
        if ( $packed === false ) return false;
        foreach ( $cidrs as $cidr ) {
            [ $net, $bits ] = explode( '/', $cidr );
            $net_packed = @inet_pton( $net );
            if ( $net_packed === false || strlen( $net_packed ) !== strlen( $packed ) ) continue;
            $bits  = (int) $bits;
            $bytes = intdiv( $bits, 8 );
            if ( substr( $packed, 0, $bytes ) !== substr( $net_packed, 0, $bytes ) ) continue;
            $rem = $bits % 8;
            if ( $rem === 0 ) return true;
            $mask = chr( ( 0xFF << ( 8 - $rem ) ) & 0xFF );
            if ( ( $packed[ $bytes ] & $mask ) === ( $net_packed[ $bytes ] & $mask ) ) return true;
        }
        return false;
    }

    // ── Voter cookie ─────────────────────────────────────────────────────────

    /**
     * The visitor's voter id. With $issue, a missing/invalid cookie gets a fresh random id
     * and every call (re)sends the cookie, rolling its one-year expiry forward.
     */
    private function voter( bool $issue ): string {
        if ( $this->voter !== null ) return $this->voter;

        $id = strtolower( (string) ( $_COOKIE[ self::COOKIE ] ?? '' ) );
        if ( ! self::is_id( $id ) ) {
            if ( ! $issue ) return '';
            $id = bin2hex( random_bytes( 16 ) );
        }
        if ( $issue && ! headers_sent() ) {
            setcookie( self::COOKIE, $id, [
                'expires'  => time() + self::COOKIE_TTL,
                'path'     => '/',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ] );
        }
        return $this->voter = $id;
    }
}
