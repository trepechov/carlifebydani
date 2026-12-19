<?php
/**
 * Pure helpers for the same-story filter eval (test-08). No WordPress needed, so they can be unit-checked
 * with plain `php`. Step 1 of the plan moves these into the plugin (ENA_Story_Dedup).
 */

/** Strip HTML comments (human notes) from a prompt file, like ENA_OpenRouter::read_prompt_file(). */
function dedup_load_prompt( string $path ): string {
    return trim( preg_replace( '/<!--.*?-->/s', '', (string) file_get_contents( $path ) ) );
}

function dedup_line( string $id, array $r, int $summary_cap ): string {
    $s = trim( (string) ( $r['summary'] ?? '' ) );
    if ( $summary_cap > 0 && mb_strlen( $s ) > $summary_cap ) $s = mb_substr( $s, 0, $summary_cap ) . '…';
    return implode( ' | ', [ $id, $r['source'], $r['pub_date'], $r['title'], $s ] );
}

/** @param array[] $cands  id => row   @param array[] $existing id => row */
function dedup_user_message( array $cands, array $existing ): string {
    $c = []; foreach ( $cands as $id => $r ) $c[] = dedup_line( $id, $r, 200 );
    $e = []; foreach ( $existing as $id => $r ) $e[] = dedup_line( $id, $r, 160 );
    return "CANDIDATES (id | source | date | title | excerpt):\n" . implode( "\n", $c )
         . "\n\nEXISTING (id | source | date | title | summary):\n" . ( $e ? implode( "\n", $e ) : '(none)' )
         . "\n\nProduce JSON.";
}

/**
 * Turn the model's raw matches into decisions. Direction given by the model is ignored for
 * candidate↔candidate pairs: matches form groups (union-find), then the code picks the winner.
 *   - a group containing an existing article: every candidate in it is dropped, canonical = that existing
 *   - otherwise the earliest pub_date candidate wins (tie → lower position), the rest are dropped
 * Unknown ids, self-matches and non-array entries are ignored.
 *
 * @return array{drops: array<string,array{same_as:string,reason:string}>, ignored:int}
 *         drops: candidate id => canonical id
 */
function dedup_resolve( array $cands, array $existing, $matches ): array {
    $parent = [];
    $find = function ( string $x ) use ( &$parent, &$find ) {
        while ( ( $parent[ $x ] ?? $x ) !== $x ) { $parent[ $x ] = $parent[ $parent[ $x ] ] ?? $parent[ $x ]; $x = $parent[ $x ]; }
        return $x;
    };
    $reasons = []; $ignored = 0;
    foreach ( is_array( $matches ) ? $matches : [] as $m ) {
        $a = is_array( $m ) ? (string) ( $m['id'] ?? '' ) : '';
        $b = is_array( $m ) ? (string) ( $m['same_as'] ?? '' ) : '';
        $known = fn ( $x ) => isset( $cands[ $x ] ) || isset( $existing[ $x ] );
        if ( ! isset( $cands[ $a ] ) || ! $known( $b ) || $a === $b ) { $ignored++; continue; }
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
    return [ 'drops' => $drops, 'ignored' => $ignored ];
}

/**
 * Score a replay. $dropped: row id => [same_as row id, reason]. $labels: decoded story-dedup-labels.json.
 * TP = dropped row and its canonical sit in the same labelled cluster; borderline = same `related` group
 * (not counted either way); everything else is a false positive. Recall is over redundant copies of the
 * key (cluster size − 1) that were dropped OR whose cluster ended up with only one survivor.
 */
function dedup_score( array $dropped, array $labels, array $rows ): array {
    $cluster = []; foreach ( $labels['clusters'] as $i => $c ) foreach ( $c['ids'] as $id ) $cluster[ $id ] = $i;
    $related = []; foreach ( $labels['related'] as $i => $g ) foreach ( $g as $id ) $related[ $id ][] = $i;
    $tp = $border = $fp = 0; $detail = [];
    foreach ( $dropped as $id => $d ) {
        $to = $d['same_as'];
        if ( isset( $cluster[ $id ], $cluster[ $to ] ) && $cluster[ $id ] === $cluster[ $to ] ) { $tp++; $kind = 'TP'; }
        elseif ( array_intersect( $related[ $id ] ?? [], $related[ $to ] ?? [] ) ) { $border++; $kind = 'borderline'; }
        else { $fp++; $kind = 'FP'; }
        $detail[] = [ 'id' => $id, 'to' => $to, 'kind' => $kind, 'reason' => $d['reason'] ];
    }
    $expected = 0; $missed = [];
    foreach ( $labels['clusters'] as $i => $c ) {
        $expected += count( $c['ids'] ) - 1;
        $kept = array_filter( $c['ids'], fn ( $id ) => ! isset( $dropped[ $id ] ) );
        if ( count( $kept ) > 1 ) $missed[] = [ 'story' => $c['story'], 'kept' => array_values( $kept ) ];
    }
    $decided = $tp + $fp;
    return [
        'tp' => $tp, 'fp' => $fp, 'borderline' => $border, 'expected' => $expected,
        'precision' => $decided ? $tp / $decided : 1.0,
        'recall'    => $expected ? min( 1, $tp / $expected ) : 1.0,
        'missed'    => $missed, 'detail' => $detail,
    ];
}

/** Valid directed edges (candidate id => other id) from the model's raw matches; unknown/self ids are skipped. */
function dedup_edges( array $cands, array $existing, $matches ): array {
    $edges = [];
    foreach ( is_array( $matches ) ? $matches : [] as $m ) {
        $a = is_array( $m ) ? (string) ( $m['id'] ?? '' ) : '';
        $b = is_array( $m ) ? (string) ( $m['same_as'] ?? '' ) : '';
        if ( isset( $cands[ $a ] ) && $a !== $b && ( isset( $cands[ $b ] ) || isset( $existing[ $b ] ) ) ) {
            $edges[ $a ] = [ 'id' => $a, 'same_as' => $b, 'reason' => (string) ( $m['reason'] ?? '' ) ];
        }
    }
    return array_values( $edges );
}

/** User message for the pair verifier. */
function dedup_verify_message( array $a, array $b ): string {
    $f = fn ( $r ) => "{$r['source']} | {$r['pub_date']} | {$r['title']} | " . trim( (string) ( $r['summary'] ?? '' ) );
    return "ARTICLE A: " . $f( $a ) . "\nARTICLE B: " . $f( $b ) . "\n\nProduce JSON.";
}

/** Decode the model's JSON reply: tolerate ``` fences and text around the object. Null when unusable. */
function dedup_parse_json( string $raw ): ?array {
    $raw = trim( $raw );
    $v   = json_decode( trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', $raw ) ), true );
    if ( is_array( $v ) ) return $v;
    $a = strpos( $raw, '{' ); $b = strrpos( $raw, '}' );
    if ( $a === false || $b === false || $b <= $a ) return null;
    $v = json_decode( substr( $raw, $a, $b - $a + 1 ), true );
    return is_array( $v ) ? $v : null;
}
