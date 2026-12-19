<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

$keys = [
    'ena_settings',
    'ev_news_live_articles',
    'ena_google_token',
    'ena_sheet_meta',
    'ena_run_log',
    'ena_cron_transcript',
    'ena_status_last_collection',
    'ena_status_last_sync',
    'ena_status_last_podcast',
    'ena_votes_db_version',
    'ena_dup_skips_db_version',
];

foreach ( $keys as $key ) {
    delete_option( $key );
}

// Local vote/click table (ENA_Votes, 1.4.0+) and its prune schedule.
global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'ena_votes' );
wp_clear_scheduled_hook( 'ena_votes_prune' );
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'ena_dup_skips' );
