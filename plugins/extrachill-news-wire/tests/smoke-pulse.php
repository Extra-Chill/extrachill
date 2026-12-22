<?php
/**
 * Standalone Pulse smoke test with fixture HTTP responses and a wpdb contract double.
 *
 * @package ExtraChillNewsWire
 */

use ExtraChill\NewsWire\Pulse;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

define( 'ABSPATH', __DIR__ . '/fixtures/' );
define( 'MB_IN_BYTES', 1048576 );

$blog_id   = 11;
$options   = array();
$terms     = array();
$events    = array();
$abilities = array();
$requests  = array();
$today     = new DateTimeImmutable( '2026-12-20 23:30:00', new DateTimeZone( 'America/New_York' ) );

function add_action() {}
function add_filter() {}
function __( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ); }
function get_current_blog_id() { return $GLOBALS['blog_id']; }
function ec_get_blog_id( $key ) { return 'wire' === $key ? 11 : 0; }
function current_datetime() { return $GLOBALS['today']; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value ) { $GLOBALS['options'][ $key ] = $value; }
function taxonomy_exists() { return true; }
function get_term_by( $field, $slug ) { return $GLOBALS['terms'][ $slug ] ?? false; }
function wp_insert_term( $name, $taxonomy, $args ) {
	$term                            = new WP_Term( count( $GLOBALS['terms'] ) + 1 );
	$GLOBALS['terms'][ $args['slug'] ] = $term;
	return array( 'term_id' => $term->term_id );
}
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['events'][ $hook ] ) ? time() : false; }
function wp_schedule_event( $time, $recurrence, $hook ) { $GLOBALS['events'][ $hook ][] = $recurrence; }
function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; }
function wp_remote_get( $url, $args ) {
	$GLOBALS['requests'][] = compact( 'url', 'args' );
	if ( str_contains( $url, '/gb/' ) ) {
		return array( 'code' => 503, 'body' => '' );
	}
	return array( 'code' => 200, 'body' => file_get_contents( __DIR__ . '/fixtures/apple-music-chart.json' ) );
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code( $value ) { return $value['code']; }
function wp_remote_retrieve_body( $value ) { return $value['body']; }

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class WP_Term {
	public function __construct( public int $term_id ) {}
}

/** Emulate the table's unique key and the two mutation statements. */
class Pulse_Smoke_Wpdb {
	public $prefix     = 'wp_11_';
	public $last_error = '';
	public $installed  = 0;
	public $queries    = 0;
	public $rows       = array();

	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
	public function get_var( $statement ) { return $this->installed ? 'wp_11_ec_pulse_chart_entries' : null; }

	public function install( $sql ) {
		pulse_expect( str_contains( $sql, 'CREATE TABLE wp_11_ec_pulse_chart_entries' ), 'Schema must use the Wire prefix.' );
		pulse_expect( str_contains( $sql, 'UNIQUE KEY chart_day_position (source,chart,snapshot_date,position)' ), 'Schema must enforce the snapshot key.' );
		++$this->installed;
	}

	public function prepare( $sql, ...$args ) {
		return array( $sql, is_array( $args[0] ?? null ) ? $args[0] : $args );
	}

	public function query( $statement ) {
		++$this->queries;
		list( $sql, $args ) = $statement;
		pulse_expect( 'wp_11_ec_pulse_chart_entries' === array_shift( $args ), 'Queries must use the Wire table.' );
		if ( str_starts_with( $sql, 'INSERT INTO %i' ) ) {
			pulse_expect( str_contains( $sql, 'ON DUPLICATE KEY UPDATE artist_name = VALUES(artist_name), track_name = VALUES(track_name), external_id = VALUES(external_id)' ), 'Same-day writes must update existing entries.' );
			pulse_expect( substr_count( $sql, '(%s, %s, %s, %d, %s,' ) * 7 === count( $args ), 'Each entry must have a full set of placeholders.' );
			$entries = array_chunk( $args, 7 );
			foreach ( $entries as $row ) {
				$key                = implode( '/', array_slice( $row, 0, 4 ) );
				$this->rows[ $key ] = $row;
			}
			return count( $entries );
		}

		pulse_expect( 'DELETE FROM %i WHERE snapshot_date < %s' === $sql, 'Retention must use a strictly older cutoff.' );
		$before     = count( $this->rows );
		$this->rows = array_filter( $this->rows, static fn( $row ) => $row[2] >= $args[0] );
		return $before - count( $this->rows );
	}
}

function pulse_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$wpdb = new Pulse_Smoke_Wpdb();
require dirname( __DIR__ ) . '/includes/pulse/snapshots.php';
require dirname( __DIR__ ) . '/includes/news-wire-post-type.php';

$blog_id = 1;
Pulse\schedule_snapshot();
Pulse\register_abilities();
pulse_expect( ! $events && ! $abilities && is_wp_error( Pulse\snapshot_charts() ), 'Pulse must not schedule, register abilities, or write on another blog.' );
$blog_id = 11;
Pulse\schedule_snapshot();
Pulse\schedule_snapshot();
Pulse\register_abilities();
pulse_expect( array( Pulse\CRON_HOOK => array( 'daily' ) ) === $events, 'Exactly one daily event should be scheduled on Wire.' );
foreach ( array( 'extrachill/pulse-snapshot-charts', 'extrachill/pulse-list-sources' ) as $name ) {
	pulse_expect( false === ( $abilities[ $name ]['meta']['show_in_rest'] ?? null ), 'Pulse abilities must be registered without REST exposure.' );
}

$defaults = Pulse\list_sources()['charts'];
pulse_expect( 10 === count( $defaults ) && ! $requests && ! $wpdb->installed, 'Listing the ten defaults must not fetch or install anything.' );
pulse_expect( array( 'us', 'gb', 'ca', 'au', 'de' ) === array_values( array_unique( array_column( $defaults, 'country' ) ) ), 'Defaults must cover all five storefronts.' );
$source = new Pulse\AppleMusicSource();
$rows   = $source->fetch( $defaults[0] );
pulse_expect(
	array(
		array( 'position' => 1, 'artist_name' => 'Beyoncé', 'track_name' => 'Track One', 'external_id' => '100001' ),
		array( 'position' => 2, 'artist_name' => 'Guns N’ Roses', 'track_name' => 'Track Two', 'external_id' => '100002' ),
	) === $rows,
	'Apple Music fixture results must preserve rank, names, and string IDs.'
);
pulse_expect( 'https://rss.marketingtools.apple.com/api/v2/us/music/most-played/100/songs.json' === $requests[0]['url'], 'Apple Music URL must use the configured chart.' );
pulse_expect( ! empty( $requests[0]['args']['timeout'] ) && str_contains( $requests[0]['args']['user-agent'], 'ExtraChill' ), 'HTTP requests must set a timeout and identifying user agent.' );

$options['ec_pulse_charts'] = array( $defaults[2], $defaults[0] ); // GB fails before US succeeds.
$dry_run                    = Pulse\snapshot_charts( array( 'dry_run' => true ) );
pulse_expect( 2 === $dry_run['charts'][1]['fetched'] && 0 === $dry_run['charts'][1]['upserts'] && ! $wpdb->queries && ! $wpdb->installed, 'Dry run fetches but neither installs nor mutates storage.' );

$report = Pulse\snapshot_charts();
pulse_expect( '2026-12-20' === $report['snapshot_date'], 'Snapshot date must use the site timezone.' );
pulse_expect( 'Apple Music returned HTTP 503.' === $report['charts'][0]['error'], 'The failed chart must report its own error.' );
pulse_expect( 2 === $report['charts'][1]['upserts'] && null === $report['charts'][1]['error'] && 2 === count( $wpdb->rows ), 'A failed chart must not prevent the following chart from being stored.' );
pulse_expect( $report === Pulse\snapshot_charts() && 2 === count( $wpdb->rows ) && 1 === $wpdb->installed, 'A same-day rerun must not duplicate rows or reinstall the schema.' );

$storage = new Pulse\ChartStorage();
$cutoff  = $today->modify( '-400 days' )->format( 'Y-m-d' );
$older   = $today->modify( '-401 days' )->format( 'Y-m-d' );
$storage->upsert( 'apple-music', $defaults[0]['chart'], $cutoff, $rows );
$storage->upsert( 'apple-music', $defaults[0]['chart'], $older, $rows );
$options['ec_pulse_charts'] = array( $defaults[2] ); // Retention still runs if all charts fail.
$report                     = Pulse\snapshot_charts();
pulse_expect( 2 === $report['pruned'] && null === $report['retention_error'], 'Only entries strictly older than 400 days should be pruned.' );
pulse_expect( array( '2026-12-20', $cutoff ) === array_values( array_unique( array_column( $wpdb->rows, 2 ) ) ), 'Today and the cutoff day must both survive pruning.' );

$options[ EC_NEWS_WIRE_TOPIC_SEED_OPTION ] = '1';
$terms['scene']                            = new WP_Term( 1 );
ec_news_wire_maybe_seed_topic_terms();
$seeded = $terms;
ec_news_wire_maybe_seed_topic_terms();
pulse_expect( 'Pulse' === ec_news_wire_seed_topics()['pulse'] && isset( $terms['pulse'] ), 'Upgrading an existing seed must create Pulse.' );
pulse_expect( 1 === $terms['scene']->term_id && $seeded === $terms, 'Topic reseeding must preserve existing terms and be idempotent.' );

fwrite( STDOUT, "Pulse smoke test passed.\n" );
