<?php
/**
 * Test 7 — local vote/click counting (ENA_Votes, 1.4.0)
 *
 * Exercises the table, the sheet-facing contract and the REST routes against the local DB.
 * Writes only rows for synthetic voter ids (prefixed "7e57") and removes them at the end;
 * the live feed snapshot is read, never modified. Nothing is written to Sheets/GA4.
 *
 *   wp eval-file wp-content/plugins/ev-news-automator/tests/test-07-local-votes.php
 */

global $wpdb;
$plugin = ENA_Plugin::instance();
$votes  = $plugin->votes;
$table  = ENA_Votes::table();
$fail   = 0;

function t7_check( bool $ok, string $label, &$fail ): void {
    if ( $ok ) { WP_CLI::log( "  ✓ {$label}" ); return; }
    WP_CLI::warning( "✗ {$label}" );
    $fail++;
}
function t7_voter( int $n ): string { return '7e57' . str_pad( dechex( $n ), 28, '0', STR_PAD_LEFT ); }

$cleanup = function () use ( $wpdb, $table ) {
    $wpdb->query( "DELETE FROM {$table} WHERE voter_id LIKE '7e57%'" );
};
$cleanup();

// ── Schema ──────────────────────────────────────────────────────────────────
WP_CLI::log( 'Schema' );
$votes->maybe_install();
$votes->maybe_install(); // idempotent
t7_check( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table, "table {$table} exists", $fail );
t7_check( get_option( ENA_Votes::OPT_DB_VERSION ) === ENA_Votes::DB_VERSION, 'db version option set', $fail );
t7_check( (bool) wp_next_scheduled( ENA_Votes::HOOK_PRUNE ), 'prune cron scheduled', $fail );

// ── Data layer ──────────────────────────────────────────────────────────────
WP_CLI::log( 'Data layer' );
$url = 'https://example.com/ena-test-' . wp_generate_password( 8, false );
$id  = md5( $url );

t7_check( $votes->cast( $id, $url, t7_voter( 1 ), 'up' ) === true, 'first vote changes state', $fail );
t7_check( $votes->cast( $id, $url, t7_voter( 1 ), 'up' ) === false, 'repeat vote is a no-op', $fail );
$votes->cast( $id, $url, t7_voter( 2 ), 'up' );
$votes->cast( $id, $url, t7_voter( 3 ), 'down' );
$t = $votes->totals_for_ids( [ $id ] )[ $id ];
t7_check( $t['up'] === 2 && $t['down'] === 1, "totals up=2 down=1 (got {$t['up']}/{$t['down']})", $fail );

t7_check( $votes->cast( $id, $url, t7_voter( 1 ), 'down' ) === true, 'switching up→down changes state', $fail );
$t = $votes->totals_for_ids( [ $id ] )[ $id ];
t7_check( $t['up'] === 1 && $t['down'] === 2, "after switch up=1 down=2 (got {$t['up']}/{$t['down']})", $fail );
$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE article_id = %s AND kind = 'v'", $id ) );
t7_check( $rows === 3, "one vote row per voter (got {$rows})", $fail );

t7_check( $votes->record_open( $id, $url, t7_voter( 1 ) ) === true, 'first open counted', $fail );
t7_check( $votes->record_open( $id, $url, t7_voter( 1 ) ) === false, 'repeat open by same voter not counted', $fail );
$votes->record_open( $id, $url, t7_voter( 4 ) );
$t = $votes->totals_for_ids( [ $id ] )[ $id ];
t7_check( $t['clicks'] === 2 && $t['up'] === 1, "clicks=2 and clicks don't leak into votes (got {$t['clicks']}, up {$t['up']})", $fail );

$mine = $votes->mine( t7_voter( 1 ), [ $id, md5( 'nope' ) ] );
t7_check( $mine === [ $id => 'down' ], "mine() returns only the voter's vote", $fail );

$other  = 'https://example.com/ena-test-unvoted';
$counts = $votes->counts_for_urls( [ $url, $other ] );
t7_check( $counts['up'] === [ $url => 1, $other => 0 ] && $counts['down'][ $url ] === 2 && $counts['clicks'][ $url ] === 2,
    'counts_for_urls(): [url => int] per kind, unknown URLs seeded at 0', $fail );

// ── IP helpers ──────────────────────────────────────────────────────────────
WP_CLI::log( 'Client IP' );
t7_check( ENA_Votes::ip_in_ranges( '162.158.1.1', [ '162.158.0.0/15' ] ), 'IPv4 in Cloudflare range', $fail );
t7_check( ! ENA_Votes::ip_in_ranges( '8.8.8.8', [ '162.158.0.0/15' ] ), 'IPv4 outside range', $fail );
t7_check( ENA_Votes::ip_in_ranges( '2a06:98c7::1', [ '2a06:98c0::/29' ] ), 'IPv6 /29 match', $fail );
$saved = $_SERVER;
$_SERVER['REMOTE_ADDR'] = '162.158.1.1'; $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.9';
t7_check( ENA_Votes::client_ip() === '198.51.100.9', 'CF-Connecting-IP trusted from a Cloudflare edge', $fail );
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
t7_check( ENA_Votes::client_ip() === '203.0.113.50', 'CF-Connecting-IP ignored from a non-Cloudflare peer', $fail );
$_SERVER = $saved;

// ── REST ────────────────────────────────────────────────────────────────────
WP_CLI::log( 'REST' );
$feed = json_decode( (string) get_option( ENA_OPT_LIVE_ARTICLES, '[]' ), true ) ?: [];
if ( ! $feed ) {
    WP_CLI::warning( 'live feed snapshot is empty — REST checks skipped (run a sync first)' );
} else {
    $feed_id = $feed[0]['id'];
    $_COOKIE[ ENA_Votes::COOKIE ] = t7_voter( 9 );
    $_SERVER['REMOTE_ADDR']       = '203.0.113.77'; // TEST-NET-3, own rate-limit bucket
    unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );

    $post = function ( string $route, array $body, ?string $origin ) {
        if ( $origin === null ) unset( $_SERVER['HTTP_ORIGIN'] ); else $_SERVER['HTTP_ORIGIN'] = $origin;
        unset( $_SERVER['HTTP_REFERER'] );
        $req = new WP_REST_Request( 'POST', '/ena/v1/' . $route );
        $req->set_header( 'content-type', 'application/json' );
        $req->set_body( wp_json_encode( $body ) );
        return rest_do_request( $req );
    };
    $home = home_url();

    t7_check( $post( 'vote', [ 'id' => $feed_id, 'dir' => 'up' ], 'https://evil.example' )->get_status() === 403, 'foreign Origin → 403', $fail );
    t7_check( $post( 'vote', [ 'id' => $feed_id, 'dir' => 'sideways' ], $home )->get_status() === 400, 'bad dir → 400', $fail );
    t7_check( $post( 'vote', [ 'id' => md5( 'not-on-feed' ), 'dir' => 'up' ], $home )->get_status() === 404, 'id not on feed → 404', $fail );

    $before = $votes->totals_for_ids( [ $feed_id ] )[ $feed_id ];
    $res    = $post( 'vote', [ 'id' => $feed_id, 'dir' => 'up' ], $home );
    $data   = $res->get_data();
    t7_check( $res->get_status() === 200 && $data['up'] === $before['up'] + 1 && $data['mine'] === 'up' && $data['changed'] === true,
        'POST /vote counts and returns live totals', $fail );
    t7_check( str_contains( (string) ( $res->get_headers()['Cache-Control'] ?? '' ), 'no-store' ), 'responses are no-store', $fail );

    $get = new WP_REST_Request( 'GET', '/ena/v1/votes' );
    $get->set_query_params( [ 'ids' => $feed_id . ',zzz,' . md5( 'x' ) ] );
    $gd = rest_do_request( $get )->get_data();
    t7_check( ( (array) $gd['mine'] )[ $feed_id ] === 'up' && ( (array) $gd['counts'] )[ $feed_id ]['up'] === $data['up'],
        'GET /votes returns counts + mine, ignores invalid ids', $fail );

    t7_check( $post( 'open', [ 'id' => $feed_id ], $home )->get_status() === 200, 'POST /open accepted', $fail );

    // Rate limit: the vote bucket allows 30 writes per window. Requests rejected before the
    // guard (403 origin, 400 bad input) don't count; the 404 and the successful vote did → 2 used.
    $statuses = [];
    for ( $i = 0; $i < 30; $i++ ) $statuses[] = $post( 'vote', [ 'id' => $feed_id, 'dir' => $i % 2 ? 'up' : 'down' ], $home )->get_status();
    $first429 = array_search( 429, $statuses, true );
    t7_check( $first429 === 28, 'write #31 from one IP is rate limited (first 429 at write #' . ( $first429 === false ? 'none' : $first429 + 3 ) . ')', $fail );

    // Drop the rate-limit transients this run created (same derivation as ENA_Votes).
    foreach ( [ 'vote', 'open' ] as $bucket ) {
        delete_transient( 'ena_rl_' . $bucket . '_' . substr( hash( 'sha256', '203.0.113.77|' . wp_salt( 'nonce' ) . '|' . gmdate( 'Ymd' ) ), 0, 24 ) );
    }
    $_SERVER = $saved;
    unset( $_COOKIE[ ENA_Votes::COOKIE ] );
}

// ── Prune ───────────────────────────────────────────────────────────────────
WP_CLI::log( 'Prune' );
$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE voter_id = %s", gmdate( 'Y-m-d H:i:s', time() - 9 * WEEK_IN_SECONDS ), t7_voter( 4 ) ) );
$removed = $votes->prune();
t7_check( $removed >= 1 && ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE voter_id = %s", t7_voter( 4 ) ) ),
    "rows older than 8 weeks pruned ({$removed})", $fail );

$cleanup();

if ( $fail ) WP_CLI::error( "{$fail} check(s) failed" );
WP_CLI::success( 'local votes: all checks passed' );
