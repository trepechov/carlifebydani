<?php
/**
 * Test 8 — same-story filter eval (plan: docs/STORY_DEDUP_PLAN.md, step 0)
 *
 * Replays the hand-labelled prod tabs (tests/fixtures/*) in publication order, one day per batch, the way the
 * collector would see them: candidates = that day's articles, existing = articles that SURVIVED earlier days
 * (dropped ones are not in the sheet), limited to the last `window` days, newest first, max 150.
 * Scores the drops against tests/fixtures/story-dedup-labels.json. Nothing is written to Sheets.
 *
 *   wp eval-file wp-content/plugins/ev-news-automator/tests/test-08-story-dedup.php [input=bg|orig] [window=3] [days=0] [model=] [verify=0|1]
 *
 *   input   bg   = candidates carry the Bulgarian title + first summary sentence (= filter AFTER analyze())
 *           orig = candidates carry the page's original title + og:description (= filter BEFORE analyze()); fetched
 *                  once per URL and cached in tests/output/story-dedup-og-cache.json
 *   window  days of survivors shown as EXISTING (default 3)
 *   model   OpenRouter model id for this run only (default: the site's setting). Only OpenAI Luna / nano models are
 *           allowed (ENA_OpenRouter::allowed_model); gpt-5-nano returns no matches on large batches.
 *   verify  1 = every pair the model proposes gets a second strict yes/no check (prompts/story-dedup-verify.md);
 *           only confirmed pairs are dropped
 *   days    replay only the last N publication days (0 = all) — for a cheap smoke run
 *
 * Gate (plan): precision >= 95%, recall >= 70%. Borderline (labelled "related") drops are reported, not scored.
 */

require_once __DIR__ . '/lib-dedup.php';

$plugin = ENA_Plugin::instance();
$input  = ( $args[0] ?? 'bg' ) === 'orig' ? 'orig' : 'bg';
$window = isset( $args[1] ) ? max( 1, (int) $args[1] ) : 3;
$days   = isset( $args[2] ) ? (int) $args[2] : 0;
$verify = ! empty( $args[4] ) && (string) $args[4] === '1';
if ( ! empty( $args[3] ) ) {
    $model = (string) $args[3];
    add_filter( 'option_ena_settings', function ( $o ) use ( $model ) { $o = is_array( $o ) ? $o : []; $o['openrouter_model'] = $model; return $o; } );
}

$rows   = json_decode( file_get_contents( __DIR__ . '/fixtures/story-dedup-rows.json' ), true );
$labels = json_decode( file_get_contents( __DIR__ . '/fixtures/story-dedup-labels.json' ), true );
$system = dedup_load_prompt( ENA_PLUGIN_DIR . 'prompts/story-dedup.md' );
$vsys   = dedup_load_prompt( ENA_PLUGIN_DIR . 'prompts/story-dedup-verify.md' );
$dir    = ENA_PLUGIN_DIR . 'tests/output/';
@mkdir( $dir, 0755, true );

$by_id = []; foreach ( $rows as $r ) $by_id[ $r['id'] ] = $r;

/** Original title + og:description for a URL; falls back to the Bulgarian text. Cached on disk. */
$cache_file = $dir . 'story-dedup-og-cache.json';
$cache      = is_file( $cache_file ) ? ( json_decode( file_get_contents( $cache_file ), true ) ?: [] ) : [];
$orig = function ( array $r ) use ( &$cache, $cache_file ): array {
    $url = $r['link'];
    if ( ! isset( $cache[ $url ] ) ) {
        $res  = wp_remote_get( $url, [ 'timeout' => 12, 'user-agent' => 'Mozilla/5.0 (compatible; ENA-eval)' ] );
        $html = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
        $meta = function ( string $prop ) use ( $html ) {
            return preg_match( '/<meta[^>]+(?:property|name)=["\']' . preg_quote( $prop, '/' ) . '["\'][^>]+content=["\']([^"\']*)["\']/i', $html, $m )
                || preg_match( '/<meta[^>]+content=["\']([^"\']*)["\'][^>]+(?:property|name)=["\']' . preg_quote( $prop, '/' ) . '["\']/i', $html, $m )
                ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
        };
        $cache[ $url ] = [ 'title' => $meta( 'og:title' ), 'desc' => $meta( 'og:description' ) ];
        file_put_contents( $cache_file, json_encode( $cache, JSON_UNESCAPED_UNICODE ) );
    }
    $o = $cache[ $url ];
    if ( $o['title'] === '' ) return [ 'title' => $r['title'], 'summary' => $r['summary'], 'fallback' => true ];
    return [ 'title' => $o['title'], 'summary' => $o['desc'], 'fallback' => false ];
};

// Group by publication day.
$byday = [];
foreach ( $rows as $r ) $byday[ $r['pub_date'] ][] = $r['id'];
ksort( $byday );
if ( $days > 0 ) $byday = array_slice( $byday, -$days, null, true );

$chat = new ReflectionMethod( $plugin->openrouter, 'chat' );
$chat->setAccessible( true );

$survivors = []; // id => row (BG text), in replay order
$dropped   = [];
$errors    = 0; $vcalls = 0; $vetoed = 0; $fallbacks = 0; $calls = 0;
$log = [];

foreach ( $byday as $day => $ids ) {
    $existing = [];
    $from = gmdate( 'Y-m-d', strtotime( $day ) - $window * 86400 );
    foreach ( array_reverse( $survivors, true ) as $id => $r ) {
        if ( $r['pub_date'] >= $from && $r['pub_date'] <= $day ) $existing[ $id ] = $r;
        if ( count( $existing ) >= 150 ) break;
    }
    $cands = [];
    foreach ( $ids as $id ) {
        $r = $by_id[ $id ];
        if ( $input === 'orig' ) {
            $o = $orig( $r );
            if ( $o['fallback'] ) $fallbacks++;
            $r['title'] = $o['title']; $r['summary'] = $o['summary'];
        }
        $cands[ $id ] = $r;
    }

    $drops = [];
    if ( count( $cands ) > 1 || $existing ) {
        $calls++;
        $decoded = null; $raw = null;
        for ( $try = 1; $try <= 3 && $decoded === null; $try++ ) {
            if ( $try > 1 ) sleep( 4 * $try );
            $raw = $chat->invoke( $plugin->openrouter, $system, dedup_user_message( $cands, $existing ), [ 'temperature' => 0, 'max_tokens' => 12000 ], 'summarize' );
            if ( is_wp_error( $raw ) ) break;
            $decoded = dedup_parse_json( $raw );
        }
        if ( is_wp_error( $raw ) ) {
            $errors++;
            WP_CLI::warning( "{$day}: " . $raw->get_error_message() );
            if ( ENA_OpenRouter::is_fatal_batch_error( $raw ) ) break;
        } else {
            if ( $decoded === null ) { $errors++; WP_CLI::warning( "{$day}: invalid JSON after 3 tries, reply starts: " . mb_substr( (string) $raw, 0, 160 ) ); }
            else {
                $matches = $decoded['matches'] ?? [];
                if ( $verify ) {
                    $kept = [];
                    foreach ( dedup_edges( $cands, $existing, $matches ) as $e ) {
                        $vraw = $chat->invoke( $plugin->openrouter, $vsys, dedup_verify_message( $cands[ $e['id'] ], $cands[ $e['same_as'] ] ?? $existing[ $e['same_as'] ] ), [ 'temperature' => 0, 'max_tokens' => 500 ], 'summarize' );
                        $vcalls++;
                        $v = is_wp_error( $vraw ) ? null : dedup_parse_json( $vraw );
                        if ( ! is_array( $v ) ) { $errors++; continue; } // can't confirm → don't drop
                        if ( ! empty( $v['same'] ) ) $kept[] = [ 'id' => $e['id'], 'same_as' => $e['same_as'], 'reason' => $e['reason'] . ' | ' . ( $v['reason'] ?? '' ) ];
                        else $vetoed++;
                    }
                    $matches = $kept;
                }
                $drops = dedup_resolve( $cands, $existing, $matches )['drops'];
            }
        }
    }
    foreach ( $drops as $id => $d ) $dropped[ $id ] = $d;
    foreach ( $ids as $id ) if ( ! isset( $drops[ $id ] ) ) $survivors[ $id ] = $by_id[ $id ];
    WP_CLI::log( sprintf( '%s: %d candidates, %d existing, %d dropped', $day, count( $cands ), count( $existing ), count( $drops ) ) );
}

$score = dedup_score( $dropped, $labels, $rows );
$pct   = fn ( $x ) => sprintf( '%.0f%%', $x * 100 );

$md  = "# Story-dedup eval — input={$input}, window={$window}d — " . gmdate( 'Y-m-d H:i' ) . " UTC\n\n";
$md .= 'Model: ' . ENA_OpenRouter::allowed_model( (string) $plugin->settings->get( 'openrouter_model' ) ) . " · calls: {$calls}" . ( $verify ? " + {$vcalls} verify (vetoed {$vetoed})" : '' ) . " · errors: {$errors}" . ( $input === 'orig' ? " · og fallbacks to BG text: {$fallbacks}" : '' ) . "\n\n";
$md .= "| | |\n|---|---|\n| Dropped | " . count( $dropped ) . " |\n| True positives | {$score['tp']} |\n| False positives | {$score['fp']} |\n| Borderline (related, not scored) | {$score['borderline']} |\n"
     . "| Expected redundant copies | {$score['expected']} |\n| **Precision** | **" . $pct( $score['precision'] ) . "** (gate ≥95%) |\n| **Recall** | **" . $pct( $score['recall'] ) . "** (gate ≥70%) |\n\n";
$md .= "## Drops\n\n| Kind | Dropped | Kept (canonical) | Reason |\n|---|---|---|---|\n";
foreach ( $score['detail'] as $d ) {
    $a = $by_id[ $d['id'] ]; $b = $by_id[ $d['to'] ];
    $md .= "| {$d['kind']} | {$d['id']} {$a['title']} | {$d['to']} {$b['title']} | {$d['reason']} |\n";
}
$md .= "\n## Missed (cluster kept more than one copy)\n\n";
foreach ( $score['missed'] as $m ) $md .= '- ' . $m['story'] . ': ' . implode( ', ', $m['kept'] ) . "\n";

$file = $dir . 'test-08-' . $input . ( $verify ? '-verify' : '' ) . '-' . gmdate( 'Ymd-His' ) . '.md';
file_put_contents( $file, $md );
WP_CLI::log( "precision {$pct($score['precision'])}, recall {$pct($score['recall'])}, FP {$score['fp']} → {$file}" );
if ( $errors ) WP_CLI::warning( "{$errors} batch(es) failed — scores are incomplete" );
if ( $score['precision'] < 0.95 ) WP_CLI::error( 'precision below the 95% gate' );
WP_CLI::success( 'done' );
