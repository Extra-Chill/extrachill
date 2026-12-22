<?php
/**
 * Standalone coverage for News Wire registration and the enabled migration.
 *
 * Covers post type, taxonomy, and meta registration, plus the
 * festival_wire → news_wire migration against an in-memory posts table:
 * batching in ID order, resuming, topic assignment, and idempotence.
 *
 * Run with: php tests/smoke-news-wire-migration.php
 *
 * @package ExtraChillNewsWire
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

define( 'ABSPATH', __DIR__ . '/' );

class WP_Term {
	public $term_id;
	public $term_taxonomy_id;
	public $slug;

	public function __construct( $term_id, $slug ) {
		$this->term_id          = $term_id;
		$this->term_taxonomy_id = $term_id + 100;
		$this->slug             = $slug;
	}
}

class WP_Error {}

$GLOBALS['nwm_options']     = array();
$GLOBALS['nwm_actions']     = array();
$GLOBALS['nwm_post_types']  = array();
$GLOBALS['nwm_taxonomies']  = array();
$GLOBALS['nwm_meta_keys']   = array();
$GLOBALS['nwm_terms']       = array();
$GLOBALS['nwm_object_terms'] = array();
$GLOBALS['nwm_cleaned']     = array();
$GLOBALS['nwm_recounts']    = array();
$GLOBALS['nwm_logs']        = array();

function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['nwm_actions'][ $hook ][ $priority ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10 ) { add_action( $hook, $callback, $priority ); }
function do_action( $hook, ...$args ) {
	if ( 'datamachine_log' === $hook ) {
		$GLOBALS['nwm_logs'][] = $args;
	}
}
function __( $text ) { return $text; }
function _x( $text ) { return $text; }
function get_option( $name, $default = false ) { return $GLOBALS['nwm_options'][ $name ] ?? $default; }
function update_option( $name, $value ) { $GLOBALS['nwm_options'][ $name ] = $value; return true; }
function register_post_type( $post_type, $args ) { $GLOBALS['nwm_post_types'][ $post_type ] = $args; }
function register_taxonomy( $taxonomy, $object_type, $args ) { $GLOBALS['nwm_taxonomies'][ $taxonomy ] = array( 'object_type' => $object_type, 'args' => $args ); }
function register_post_meta( $post_type, $key, $args ) { $GLOBALS['nwm_meta_keys'][ $post_type ][ $key ] = $args; }
function taxonomy_exists( $taxonomy ) { return isset( $GLOBALS['nwm_taxonomies'][ $taxonomy ] ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function term_exists( $slug, $taxonomy ) { return isset( $GLOBALS['nwm_terms'][ $taxonomy ][ $slug ] ) ? array( 'term_id' => $GLOBALS['nwm_terms'][ $taxonomy ][ $slug ]->term_id ) : null; }
function get_term_by( $field, $value, $taxonomy ) { return $GLOBALS['nwm_terms'][ $taxonomy ][ $value ] ?? false; }
function get_term( $term_id, $taxonomy ) {
	foreach ( $GLOBALS['nwm_terms'][ $taxonomy ] ?? array() as $term ) {
		if ( $term->term_id === $term_id ) {
			return $term;
		}
	}
	return null;
}
function wp_insert_term( $name, $taxonomy, $args = array() ) {
	$slug = $args['slug'] ?? strtolower( $name );
	$id   = count( $GLOBALS['nwm_terms'][ $taxonomy ] ?? array() ) + 1;
	$GLOBALS['nwm_terms'][ $taxonomy ][ $slug ] = new WP_Term( $id, $slug );
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id + 100 );
}
function wp_get_object_terms( $post_id, $taxonomy ) { return $GLOBALS['nwm_object_terms'][ $post_id ][ $taxonomy ] ?? array(); }
function wp_set_object_terms( $post_id, $terms, $taxonomy ) {
	$GLOBALS['nwm_object_terms'][ $post_id ][ $taxonomy ] = $terms;
	return $terms;
}
function wp_update_term_count_now( $tt_ids, $taxonomy ) { $GLOBALS['nwm_recounts'][] = array( $tt_ids, $taxonomy ); return true; }
function clean_post_cache( $post_id ) { $GLOBALS['nwm_cleaned'][] = $post_id; }

/**
 * In-memory posts table that understands the migrator's three queries.
 */
class NWM_Fake_Wpdb {
	public $posts = 'wp_posts';
	public $rows  = array();

	public function prepare( $query, ...$args ) {
		return array( $query, $args );
	}

	private function legacy_ids( $type ) {
		$ids = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $type === $row['post_type'] && 'auto-draft' !== $row['post_status'] ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		return $ids;
	}

	public function get_var( $prepared ) {
		list( $query, $args ) = $prepared;
		if ( ! str_contains( $query, 'COUNT(*)' ) ) {
			throw new RuntimeException( 'Unexpected get_var query.' );
		}
		return (string) count( $this->legacy_ids( $args[0] ) );
	}

	public function get_col( $prepared ) {
		list( $query, $args ) = $prepared;
		if ( ! str_contains( $query, 'ORDER BY ID ASC LIMIT' ) ) {
			throw new RuntimeException( 'Batches must run in ascending ID order.' );
		}
		return array_map( 'strval', array_slice( $this->legacy_ids( $args[0] ), 0, $args[1] ) );
	}

	public function update( $table, $data, $where ) {
		$id = $where['ID'];
		if ( ! isset( $this->rows[ $id ] ) || $where['post_type'] !== $this->rows[ $id ]['post_type'] ) {
			return 0;
		}
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], $data );
		return 1;
	}
}

$GLOBALS['wpdb'] = new NWM_Fake_Wpdb();

require dirname( __DIR__ ) . '/includes/news-wire-post-type.php';
require dirname( __DIR__ ) . '/includes/news-wire-meta.php';
require dirname( __DIR__ ) . '/includes/migration/class-news-wire-post-type-migrator.php';
require dirname( __DIR__ ) . '/includes/migration/register.php';

function nwm_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Registration.
foreach ( $GLOBALS['nwm_actions']['init'] as $priority => $callbacks ) {
	nwm_expect( is_int( $priority ), 'init priorities are integers.' );
}
ksort( $GLOBALS['nwm_actions']['init'] );
foreach ( $GLOBALS['nwm_actions']['init'] as $callbacks ) {
	foreach ( $callbacks as $callback ) {
		$callback();
	}
}

$post_type = $GLOBALS['nwm_post_types']['news_wire'] ?? null;
nwm_expect( is_array( $post_type ), 'news_wire is registered.' );
nwm_expect( 'News Wire' === $post_type['labels']['name'], 'news_wire is labeled News Wire.' );
nwm_expect( 'news' === $post_type['rewrite']['slug'] && true === $post_type['has_archive'], 'news_wire lives at /news/ with an archive.' );
nwm_expect( true === $post_type['public'] && true === $post_type['show_in_rest'], 'news_wire is public and in REST.' );
nwm_expect( in_array( 'wire_topic', $post_type['taxonomies'], true ), 'news_wire declares wire_topic.' );
nwm_expect( ! isset( $GLOBALS['nwm_post_types']['festival_wire'] ), 'festival_wire registration is left to its own file.' );

$taxonomy = $GLOBALS['nwm_taxonomies']['wire_topic'] ?? null;
nwm_expect( is_array( $taxonomy ), 'wire_topic is registered.' );
nwm_expect( array( 'news_wire' ) === $taxonomy['object_type'], 'wire_topic attaches to news_wire.' );
nwm_expect( true === $taxonomy['args']['hierarchical'] && true === $taxonomy['args']['show_in_rest'], 'wire_topic is hierarchical and in REST.' );
nwm_expect( 'news/topic' === $taxonomy['args']['rewrite']['slug'], 'wire_topic archives live at /news/topic/.' );

$seeded = array_keys( $GLOBALS['nwm_terms']['wire_topic'] ?? array() );
nwm_expect( array( 'festivals', 'releases', 'tours', 'industry', 'scene', 'pulse' ) === $seeded, 'Seed topics are created.' );
nwm_expect( '2' === get_option( 'ec_news_wire_topic_terms_seeded' ), 'Seeding records its version.' );
$GLOBALS['nwm_terms']['wire_topic'] = array();
ec_news_wire_maybe_seed_topic_terms();
nwm_expect( array() === $GLOBALS['nwm_terms']['wire_topic'], 'Seeding runs once per version.' );
ec_news_wire_ensure_topic_terms();

$meta = $GLOBALS['nwm_meta_keys']['news_wire'] ?? array();
nwm_expect( array( 'ec_wire_release_title', 'ec_wire_release_type', 'ec_wire_release_date', 'ec_wire_label', 'ec_wire_credit_name', 'ec_wire_credit_org', 'ec_wire_event_ids' ) === array_keys( $meta ), 'All News Wire meta is registered on news_wire.' );
nwm_expect( ! isset( $GLOBALS['nwm_meta_keys']['festival_wire'] ), 'festival_wire meta is unchanged.' );

// Migration registration only extends the Data Machine base class when present.
nwm_expect( array() === ec_news_wire_register_migrations( array() ), 'Without Data Machine nothing is registered.' );

// Enabled migration against an in-memory table.
$wpdb = $GLOBALS['wpdb'];
$wpdb->rows = array(
	30 => array( 'post_type' => 'festival_wire', 'post_status' => 'publish' ),
	10 => array( 'post_type' => 'festival_wire', 'post_status' => 'publish' ),
	20 => array( 'post_type' => 'festival_wire', 'post_status' => 'draft' ),
	40 => array( 'post_type' => 'festival_wire', 'post_status' => 'auto-draft' ),
	50 => array( 'post_type' => 'post', 'post_status' => 'publish' ),
	60 => array( 'post_type' => 'festival_wire', 'post_status' => 'trash' ),
);
$releases_id = $GLOBALS['nwm_terms']['wire_topic']['releases']->term_id;
$festival_id = $GLOBALS['nwm_terms']['wire_topic']['festivals']->term_id;
$GLOBALS['nwm_object_terms'][30]['wire_topic'] = array( $releases_id );

$migrator = new EC_News_Wire_Post_Type_Migrator();
$GLOBALS['nwm_options']['ec_news_wire_migration_enabled'] = '1';

nwm_expect( 4 === $migrator->inspect()['remaining'], 'Remaining counts every status but auto-draft.' );
nwm_expect( 'migration_required' === $migrator->inspect()['status'], 'Inspect reports pending work.' );
nwm_expect( 'festival_wire' === $wpdb->rows[10]['post_type'], 'Inspect does not mutate.' );
nwm_expect( ! $migrator->is_complete(), 'Enabled migration with work left is incomplete.' );

$first = $migrator->apply( 2 );
nwm_expect( true === $first['success'] && false === $first['complete'] && 2 === $first['progress'], 'First batch migrates two posts.' );
nwm_expect( 'news_wire' === $wpdb->rows[10]['post_type'] && 'news_wire' === $wpdb->rows[20]['post_type'], 'Lowest IDs go first.' );
nwm_expect( 'festival_wire' === $wpdb->rows[30]['post_type'], 'Later IDs wait for the next batch.' );
nwm_expect( 'draft' === $wpdb->rows[20]['post_status'], 'Post status is untouched.' );
nwm_expect( array( 10, 20 ) === $GLOBALS['nwm_cleaned'], 'Each migrated post has its cache cleaned.' );
nwm_expect( array( $festival_id ) === $GLOBALS['nwm_object_terms'][10]['wire_topic'], 'Posts without a topic get festivals.' );
nwm_expect( 2 === $first['remaining'] && 'in_progress' === $first['status'], 'Progress reports what is left.' );
nwm_expect( array( array( array( $festival_id + 100 ), 'wire_topic' ) ) === $GLOBALS['nwm_recounts'], 'The festivals topic is recounted after the flip.' );

$second = $migrator->apply( 2 );
nwm_expect( true === $second['complete'] && 2 === $second['progress'] && 'complete' === $second['status'], 'The second batch resumes and finishes.' );
nwm_expect( array( $releases_id ) === $GLOBALS['nwm_object_terms'][30]['wire_topic'], 'Existing topics are kept.' );
nwm_expect( 'news_wire' === $wpdb->rows[60]['post_type'], 'Trashed posts migrate too.' );
nwm_expect( 'festival_wire' === $wpdb->rows[40]['post_type'] && 'auto-draft' === $wpdb->rows[40]['post_status'], 'Auto-drafts are skipped.' );
nwm_expect( 'post' === $wpdb->rows[50]['post_type'], 'Other post types are never touched.' );
nwm_expect( $migrator->is_complete() && 'complete' === $migrator->inspect()['status'], 'Migration reports complete.' );

$cleaned_before = count( $GLOBALS['nwm_cleaned'] );
$logs_before    = count( $GLOBALS['nwm_logs'] );
$again          = $migrator->apply( 10 );
nwm_expect( true === $again['success'] && true === $again['complete'] && 0 === $again['progress'], 'Re-running is a complete no-op.' );
nwm_expect( count( $GLOBALS['nwm_cleaned'] ) === $cleaned_before && count( $GLOBALS['nwm_logs'] ) === $logs_before, 'Idempotent re-runs touch nothing.' );

// A missing taxonomy fails loudly instead of migrating without topics.
$wpdb->rows[70] = array( 'post_type' => 'festival_wire', 'post_status' => 'publish' );
unset( $GLOBALS['nwm_taxonomies']['wire_topic'] );
$error = $migrator->apply( 5 );
nwm_expect( false === $error['success'] && 'festival_wire' === $wpdb->rows[70]['post_type'], 'Missing wire_topic aborts the batch.' );

print "News Wire migration smoke test passed.\n";
