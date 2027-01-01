<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class ENA_Settings {

    public function get( string $key, $default = null ) {
        $all = $this->all();
        return $all[ $key ] ?? ( $default ?? ( $this->defaults()[ $key ] ?? null ) );
    }

    public function all(): array {
        $saved = get_option( ENA_OPT_SETTINGS, [] );
        return array_merge( $this->defaults(), is_array( $saved ) ? $saved : [] );
    }

    public function update( array $values ): void {
        $current = $this->all();
        update_option( ENA_OPT_SETTINGS, array_merge( $current, $values ) );
    }

    public function defaults(): array {
        return [
            'openrouter_api_key'    => '',
            'openrouter_model'      => ENA_OpenRouter::DEFAULT_MODEL,
            'spreadsheet_id'        => '',
            'service_account_path'  => '',
            'ga4_property_id'       => '',
            'podcast_doc_id'        => '',
            'max_articles'          => 50,
            'max_script_articles'   => 10,
            'collection_interval'   => 'daily',
            'collection_time'       => '09:00',
            'article_age_limit'     => '1d',
            'sources'               => '',
            // Same-story filter (ENA_Story_Dedup): off | log (decide + record, drop nothing) | filter.
            'dedup_mode'            => 'filter',
            'dedup_model'           => 'openai/gpt-6-luna-pro',
            // Emails the site admin (get_option('admin_email')) whenever
            // ENA_Logger::log_error() fires, with the run's full transcript
            // attached for debugging — see ENA_Logger::maybe_email_alert().
            'error_alert_enabled'   => true,
            // Off-topic filter dictionaries (guidance injected into the analyze() prompt, not a
            // literal keyword match) + the Bulgarian event-descriptor vocabulary for tags.
            // One item per line (commas within a line are also allowed).
            'offtopic_whitelist'    => "battery technology, new battery chemistry, solid-state batteries\nenergy generation and storage\nnew electric motors for EVs\ncharging infrastructure",
            'offtopic_blacklist'    => "ICE-only vehicles (petrol/diesel, e.g. V8/V6/V12 engines)\nscooters and micro-mobility",
            'tag_descriptors'       => 'премиера, слух, тест, ревю, продажби, намаление, субсидия, промо, партньорство, производство, доставки, забавяне, спиране, зареждане, технология, автономност, регулация, данък, финанси, инцидент, рекол',
        ];
    }

    public function sources(): array {
        $raw = $this->get( 'sources', '' );
        $lines = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
        $result = [];
        foreach ( $lines as $line ) {
            $parts = preg_split( '/\s+/', $line, 2 );
            $url = $parts[0] ?? '';
            $method = strtolower( trim( $parts[1] ?? 'rss' ) );
            if ( ! in_array( $method, [ 'rss', 'html' ], true ) ) {
                $method = 'rss';
            }
            if ( ENA_HTTP::is_safe_url( $url ) ) {
                $result[] = [ 'url' => $url, 'method' => $method ];
            }
        }
        return $result;
    }

    public function article_age_cutoff(): int {
        $map = [
            '1d' => DAY_IN_SECONDS,
            '2d' => 2 * DAY_IN_SECONDS,
            '3d' => 3 * DAY_IN_SECONDS,
            '4d' => 4 * DAY_IN_SECONDS,
            '5d' => 5 * DAY_IN_SECONDS,
            '6d' => 6 * DAY_IN_SECONDS,
            '1w' => WEEK_IN_SECONDS,
        ];
        $val   = $this->get( 'article_age_limit', '1d' );
        $floor = time() - ( $map[ $val ] ?? DAY_IN_SECONDS );

        $last_run = (int) get_option( 'ena_last_collection_at', 0 );

        if ( $last_run > 0 ) {
            // Subtract a 1-hour buffer so articles published right at the boundary
            // are never missed. Any overlap is harmless — the dedup filter in
            // ENA_Collector drops URLs already present in the active sheet.
            //
            // Never go more recent than the configured Article Age Limit floor:
            // ena_last_collection_at is stamped by every trigger that shares
            // run_pipeline() (cron, the "Run Collection Now" admin button, and
            // the background worker), so an extra manual/debug run must not be
            // able to shrink the window below the configured limit.
            return min( $last_run - HOUR_IN_SECONDS, $floor );
        }

        // First-ever run: fall back to the configured age limit.
        return $floor;
    }

    public function service_account_path(): string {
        return $this->get( 'service_account_path', '' );
    }

    public function podcast_doc_id(): string {
        return (string) $this->get( 'podcast_doc_id', '' );
    }

    public function ga4_property_id(): string {
        return (string) $this->get( 'ga4_property_id', '' );
    }
}
