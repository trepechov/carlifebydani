<?php
/** Offline self-check of lib-dedup.php + the fixtures — plain php, no WordPress, no model:  php tests/check-dedup-lib.php */
require __DIR__ . '/lib-dedup.php';
$rows   = json_decode( file_get_contents( __DIR__ . '/fixtures/story-dedup-rows.json' ), true );
$labels = json_decode( file_get_contents( __DIR__ . '/fixtures/story-dedup-labels.json' ), true );
$by = []; foreach ( $rows as $r ) $by[ $r['id'] ] = $r;
$ok = true; $t = function ( string $name, bool $c ) use ( &$ok ) { echo ( $c ? 'ok   ' : 'FAIL ' ) . $name . "\n"; $ok = $ok && $c; };

$t( 'fixture: 300 rows', count( $rows ) === 300 );
$bad = 0; foreach ( $labels['clusters'] as $c ) foreach ( $c['ids'] as $id ) if ( ! isset( $by[ $id ] ) ) $bad++;
foreach ( $labels['related'] as $g ) foreach ( $g as $id ) if ( ! isset( $by[ $id ] ) ) $bad++;
$t( 'labels: every id exists in rows', $bad === 0 );
$seen = []; $dupe = 0; foreach ( $labels['clusters'] as $c ) foreach ( $c['ids'] as $id ) { if ( isset( $seen[ $id ] ) ) $dupe++; $seen[ $id ] = 1; }
$t( 'labels: no row in two clusters', $dupe === 0 );

// Oracle = perfect model: every non-first cluster member points at the first (by pub_date, then id order).
// Replays the day-batching of test-08 with the lib only.
$byday = []; foreach ( $rows as $r ) $byday[ $r['pub_date'] ][] = $r['id']; ksort( $byday );
$cluster = []; foreach ( $labels['clusters'] as $i => $c ) foreach ( $c['ids'] as $id ) $cluster[ $id ] = $i;
$surv = []; $dropped = [];
foreach ( $byday as $day => $ids ) {
    $cands = []; foreach ( $ids as $id ) $cands[ $id ] = $by[ $id ];
    $m = [];
    foreach ( $ids as $id ) {
        if ( ! isset( $cluster[ $id ] ) ) continue;
        foreach ( $surv as $sid => $sr ) if ( isset( $cluster[ $sid ] ) && $cluster[ $sid ] === $cluster[ $id ] ) { $m[] = [ 'id' => $id, 'same_as' => $sid, 'reason' => 'oracle' ]; break; }
    }
    $same = []; foreach ( $ids as $id ) if ( isset( $cluster[ $id ] ) ) $same[ $cluster[ $id ] ][] = $id;
    foreach ( $same as $g ) for ( $i = 1; $i < count( $g ); $i++ ) $m[] = [ 'id' => $g[ $i ], 'same_as' => $g[0], 'reason' => 'oracle' ];
    $d = dedup_resolve( $cands, $surv, $m )['drops'];
    foreach ( $d as $id => $x ) $dropped[ $id ] = $x;
    foreach ( $ids as $id ) if ( ! isset( $d[ $id ] ) ) $surv[ $id ] = $by[ $id ];
}
$s = dedup_score( $dropped, $labels, $rows );
$t( "oracle: precision 100% (tp {$s['tp']}, fp {$s['fp']})", $s['fp'] === 0 );
$t( "oracle: recall 100% (tp {$s['tp']}/{$s['expected']})", $s['tp'] === $s['expected'] && ! $s['missed'] );
$t( 'oracle: 33 expected redundant copies', $s['expected'] === 33 );

// resolve(): ignores bad ids, handles cycles and candidate-candidate direction.
$c = [ 'n1' => [ 'pub_date' => '2026-12-02', 'title' => 'a', 'source' => 's', 'summary' => '' ], 'n2' => [ 'pub_date' => '2026-12-01', 'title' => 'b', 'source' => 's', 'summary' => '' ] ];
$r = dedup_resolve( $c, [], [ [ 'id' => 'n2', 'same_as' => 'n1' ], [ 'id' => 'n1', 'same_as' => 'n2' ], [ 'id' => 'zz', 'same_as' => 'n1' ], [ 'id' => 'n1', 'same_as' => 'n1' ], 'junk' ] );
$t( 'resolve: cycle → earliest pub_date (n2) wins, n1 dropped', array_keys( $r['drops'] ) === [ 'n1' ] && $r['drops']['n1']['same_as'] === 'n2' );
$t( 'resolve: 3 invalid entries ignored', $r['ignored'] === 3 );
$r = dedup_resolve( $c, [ 'e1' => [ 'pub_date' => '2026-12-01', 'title' => 'x', 'source' => 's', 'summary' => '' ] ], [ [ 'id' => 'n1', 'same_as' => 'e1' ], [ 'id' => 'n2', 'same_as' => 'n1' ] ] );
$t( 'resolve: existing in group → both candidates dropped, canonical e1', array_keys( $r['drops'] ) === [ 'n1', 'n2' ] && $r['drops']['n2']['same_as'] === 'e1' );
$t( 'resolve: non-array matches → no drops', dedup_resolve( $c, [], 'oops' )['drops'] === [] );
echo $ok ? "\nALL OK\n" : "\nFAILED\n"; exit( $ok ? 0 : 1 );
