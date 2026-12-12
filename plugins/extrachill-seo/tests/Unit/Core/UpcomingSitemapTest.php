<?php
/** SQL membership tests against SQLite, with core's real sitemap provider defaults. */
namespace {
	require_once dirname( __DIR__, 2 ) . '/Fixtures/class-wp-sitemaps-registry.php';
	function wp_register_sitemap_provider( $name, $provider ) {
		return $GLOBALS['ec_test_registry']->add_provider( $name, $provider );
	}
	if ( ! function_exists( 'wp_sitemaps_get_max_urls' ) ) {
		function wp_sitemaps_get_max_urls( $type ) { return 2; }
	}
	if ( ! function_exists( 'remove_filter' ) ) {
		function remove_filter( $hook, $callback, $priority = 10 ) {
			foreach ( $GLOBALS['ec_seo_test_filters'][ $hook ][ $priority ] ?? array() as $key => $entry ) {
				if ( $entry['callback'] === $callback ) {
					unset( $GLOBALS['ec_seo_test_filters'][ $hook ][ $priority ][ $key ] );
				}
			}
		}
	}
	// Cron doubles for the cached index snapshot.
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['ec_seo_test_cron'][ $hook ][ serialize( $args ) ] ?? false; }
	}
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		function wp_schedule_single_event( $timestamp, $hook, $args = array() ) { $GLOBALS['ec_seo_test_cron'][ $hook ][ serialize( $args ) ] = $timestamp; return true; }
	}
	// Only the WP_Query SQL-building boundary is stubbed. All event predicates
	// and the index aggregate execute as SQL, rather than matching canned strings.
	if ( ! class_exists( 'WP_Query' ) ) {
		class WP_Query {
			public $posts = array();
			public $request;
			public $max_num_pages = 0;
			private $args;
			public function __construct( $args = null ) { if ( null !== $args ) { $this->query( $args ); } }
			public function get( $key ) { return $this->args[ $key ] ?? ''; }
			public function query( $args ) {
				$this->args = $args;
				$where = apply_filters( 'posts_where', " WHERE wp_posts.post_type = 'data_machine_events' AND wp_posts.post_status = 'publish'", $this );
				$order = is_array( $args['orderby'] ) ? 'post_modified DESC, ID DESC' : 'ID ASC';
				$limit = (int) $args['posts_per_page'];
				$offset = ( ( $args['paged'] ?? 1 ) - 1 ) * $limit;
				$fields = 'ids' === ( $args['fields'] ?? '' ) ? 'wp_posts.ID' : 'wp_posts.*';
				$paging = empty( $args['nopaging'] ) ? " LIMIT {$limit} OFFSET {$offset}" : '';
				$this->request = "SELECT {$fields} FROM wp_posts {$where} ORDER BY {$order}{$paging}";
				$pre = apply_filters( 'posts_pre_query', null, $this );
				if ( null !== $pre ) { $this->posts = $pre; return $pre; }
				if ( '' === $paging ) {
					$GLOBALS['ec_seo_test_membership_queries'] = ( $GLOBALS['ec_seo_test_membership_queries'] ?? 0 ) + 1;
				}
				if ( ! $args['no_found_rows'] ) {
					$GLOBALS['ec_seo_test_membership_queries'] = ( $GLOBALS['ec_seo_test_membership_queries'] ?? 0 ) + 1;
					$this->max_num_pages = (int) ceil( $GLOBALS['wpdb']->db->query( 'SELECT COUNT(*) FROM wp_posts ' . $where )->fetchColumn() / $limit );
				}
				if ( 'wp_posts.ID' === $fields ) {
					$this->posts = $GLOBALS['wpdb']->db->query( $this->request )->fetchAll( \PDO::FETCH_COLUMN );
				} else {
					$this->posts = array_map( static fn( $row ) => new WP_Post( $row + array( 'permalink' => 'https://example.com/?p=' . $row['ID'] ) ), $GLOBALS['wpdb']->db->query( $this->request )->fetchAll( \PDO::FETCH_ASSOC ) );
				}
				return $this->posts;
			}
		}
	}
}

namespace ExtraChill\SEO\Tests\Unit\Core {
	use ExtraChill\SEO\Core\EC_Sitemaps_Upcoming_Provider;
	use PHPUnit\Framework\TestCase;

	require_once __DIR__ . '/ExpiredEventsTest.php';

	final class UpcomingSitemapTest extends TestCase {
		private $previous;
		protected function setUp(): void {
			$this->previous = $GLOBALS['wpdb'] ?? null;
			$GLOBALS['ec_seo_test_transients']        = array();
			$GLOBALS['ec_seo_test_cron']              = array();
			$GLOBALS['ec_seo_test_membership_queries'] = 0;
			add_filter( 'posts_where', 'ExtraChill\\SEO\\Core\\ec_seo_recurring_event_sitemap_where', 10, 2 );
			$GLOBALS['wpdb'] = new class {
				public $posts = 'wp_posts';
				public $term_relationships = 'wp_term_relationships';
				public $term_taxonomy = 'wp_term_taxonomy';
				public $db;
				public $aggregates = array();
				public function __construct() { $this->db = new \PDO( 'sqlite::memory:' ); $this->db->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION ); }
				public $rankings = 0;
				public function get_var( $sql ) { $this->aggregates[] = $sql; return $this->db->query( $sql )->fetchColumn(); }
				public function get_col( $sql ) { $this->rankings += (int) str_contains( $sql, 'ROW_NUMBER()' ); return $this->db->query( $sql )->fetchAll( \PDO::FETCH_COLUMN ); }
				public function get_results( $sql, $output ) { return $this->db->query( $sql )->fetchAll( \PDO::FETCH_ASSOC ); }
			};
			$db = $GLOBALS['wpdb']->db;
			$db->exec( 'CREATE TABLE wp_posts (ID INTEGER, post_type TEXT, post_status TEXT, post_modified TEXT, post_modified_gmt TEXT)' );
			$db->exec( 'CREATE TABLE wp_7_datamachine_event_dates (post_id INTEGER, start_datetime TEXT, end_datetime TEXT)' );
			$db->exec( 'CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)' );
			$db->exec( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER, term_id INTEGER, taxonomy TEXT)' );
			$db->exec( "INSERT INTO wp_term_taxonomy VALUES (1, 1, 'artist'), (2, 2, 'venue')" );
			foreach ( range( 1, 6 ) as $id ) {
				$this->event( $id, "2027-01-0{$id} 20:00:00", null, "2026-11-0{$id} 12:00:00" );
				$db->exec( "INSERT INTO wp_term_relationships VALUES ({$id}, 1), ({$id}, 2)" );
			}
			$this->event( 7, '2025-01-01 00:00:00', '2027-01-01 00:00:00', '2026-11-10 12:00:00' ); // Ongoing.
			$this->event( 8, '2026-11-01 00:00:00', null, '2026-11-11 12:00:00' ); // Past the sitemap cutoff but still indexable.
			$this->event( 9, '2027-01-01 00:00:00', null, '2026-11-12 12:00:00', 'draft' );
			$this->event( 10, null, null, '2026-11-13 12:00:00' ); // Undated.
			$this->event( 11, '2025-01-01 00:00:00', null, '2026-11-14 12:00:00' ); // Expired.
			$GLOBALS['ec_seo_test_current_time'] = '2026-11-18 12:00:00';
		}
		protected function tearDown(): void {
			remove_filter( 'posts_where', 'ExtraChill\\SEO\\Core\\ec_seo_recurring_event_sitemap_where', 10 );
			$GLOBALS['wpdb'] = $this->previous;
			unset( $GLOBALS['ec_seo_test_current_time'], $GLOBALS['ec_seo_test_transients'], $GLOBALS['ec_seo_test_cron'], $GLOBALS['ec_seo_test_membership_queries'] );
		}
		private function event( $id, $start, $end, $modified, $status = 'publish' ): void {
			$db = $GLOBALS['wpdb']->db;
			$db->prepare( 'INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)' )->execute( array( $id, 'data_machine_events', $status, $modified, $modified ) );
			if ( $start ) { $db->prepare( 'INSERT INTO wp_7_datamachine_event_dates VALUES (?, ?, ?)' )->execute( array( $id, $start, $end ) ); }
		}
		public function test_upcoming_provider_is_registered_before_core_posts(): void {
			$GLOBALS['ec_test_registry'] = new \WP_Sitemaps_Registry();
			try {
				$GLOBALS['ec_test_registry']->add_provider( 'posts', new \WP_Sitemaps_Posts() );
				$this->assertSame( array( 'upcoming', 'posts' ), array_keys( $GLOBALS['ec_test_registry']->get_providers() ) );
			} finally {
				unset( $GLOBALS['ec_test_registry'] );
			}
		}
		public function test_provider_name_matches_core_rewrite_provider_segment(): void {
			$provider = new EC_Sitemaps_Upcoming_Provider();
			$name     = EC_Sitemaps_Upcoming_Provider::PROVIDER_NAME;
			foreach ( array( 'name', 'object_type' ) as $property ) {
				$reflection = new \ReflectionProperty( $provider, $property );
				$this->assertSame( $name, $reflection->getValue( $provider ) );
			}
			// Core's provider segment in ^wp-sitemap-([a-z]+?)-([a-z\d_-]+?)-(\d+?)\.xml$.
			$this->assertMatchesRegularExpression( '/^[a-z]+$/', $name );
			// Core's subtype-less rewrite must route page N back to this provider.
			$this->assertSame( 1, preg_match( '/^wp-sitemap-([a-z]+?)-(\d+?)\.xml$/', "wp-sitemap-{$name}-18.xml", $m ) );
			$this->assertSame( array( $name, '18' ), array( $m[1], $m[2] ) );
			$this->assertSame( 0, preg_match( '/^wp-sitemap-([a-z]+?)-([a-z\d_-]+?)-(\d+?)\.xml$/', "wp-sitemap-{$name}-18.xml" ) );
		}
		public function test_upcoming_membership_order_pagination_and_recurring_window(): void {
			$provider = new EC_Sitemaps_Upcoming_Provider();
			$this->assertSame( 3, $provider->get_max_num_pages() );
			$urls = array_merge( $provider->get_url_list( 1 ), $provider->get_url_list( 2 ), $provider->get_url_list( 3 ) );
			$this->assertSame( array( 7, 4, 3, 2, 1 ), array_map( static fn( $url ) => (int) substr( $url['loc'], strrpos( $url['loc'], '=' ) + 1 ), $urls ) );
			$this->assertSame( '2026-11-10T12:00:00+00:00', $urls[0]['lastmod'] );
			$this->assertSame( array(), $provider->get_url_list( 4 ) );
			// The count and every page share one cached ranking.
			$this->assertSame( 1, $GLOBALS['wpdb']->rankings );
		}
		public function test_core_sitemap_retention_applies_to_urls_and_page_count(): void {
			// Isolate the retention cases from the upcoming and recurring fixtures.
			$GLOBALS['wpdb']->db->exec( 'DELETE FROM wp_posts WHERE ID <> 10' ); // Keep the undated event.
			$modified = '2026-11-17 12:00:00';
			$this->event( 21, '2026-11-10 12:00:00', '2026-11-11 12:00:00', $modified ); // Ended 7 days ago.
			$this->event( 22, '2026-10-18 12:00:00', '2026-10-19 12:00:00', $modified ); // Ended 30 days ago.
			$this->event( 23, '2026-05-01 12:00:00', '2026-05-02 12:00:00', $modified ); // Ended 200 days ago.

			$provider = new class extends \WP_Sitemaps_Posts {
				public function get_object_subtypes() {
					return array( 'data_machine_events' => true );
				}
			};
			$this->assertSame( 1, $provider->get_max_num_pages( 'data_machine_events' ) );
			$urls = $provider->get_url_list( 1, 'data_machine_events' );
			$this->assertSame( array( 'https://example.com/?p=10', 'https://example.com/?p=21' ), array_column( $urls, 'loc' ) );
			$this->assertSame( array(), $provider->get_url_list( 2, 'data_machine_events' ) );
		}
		public function test_index_lastmod_is_page_specific_and_one_aggregate_per_page(): void {
			$entry = array( 'loc' => 'example' );
			$this->assertSame( '2026-11-10T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', $entry, 'upcoming', '', 1 )['lastmod'] );
			$this->assertSame( '2026-11-03T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', $entry, 'upcoming', '', 2 )['lastmod'] );
			$this->assertSame( '2026-11-02T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', $entry, 'posts', 'data_machine_events', 1 )['lastmod'] );
			$this->assertSame( '2026-11-13T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', $entry, 'posts', 'data_machine_events', 3 )['lastmod'] );
			$this->assertCount( 4, $GLOBALS['wpdb']->aggregates );
			$this->assertSame( $entry, apply_filters( 'wp_sitemaps_index_entry', $entry, 'posts', 'post', 1 ) );
			$this->assertCount( 4, $GLOBALS['wpdb']->aggregates );
			$this->assertSame( $entry, apply_filters( 'wp_sitemaps_index_entry', $entry, 'upcoming', '', 9 ) );
		}
		public function test_index_page_count_and_lastmods_serve_from_cached_snapshot(): void {
			$provider = new EC_Sitemaps_Upcoming_Provider();
			// Cold: one ordered membership query builds the count and page lastmods.
			$this->assertSame( 3, $provider->get_max_num_pages() );
			$this->assertSame( 1, $GLOBALS['ec_seo_test_membership_queries'] );
			$this->assertSame( array(), $GLOBALS['wpdb']->aggregates );
			$aggregates = count( $GLOBALS['wpdb']->aggregates );
			// Warm index hit: no membership query, no per-page aggregates.
			$this->assertSame( 3, $provider->get_max_num_pages() );
			$this->assertSame( '2026-11-10T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', array(), 'upcoming', '', 1 )['lastmod'] );
			$this->assertSame( '2026-11-03T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', array(), 'upcoming', '', 2 )['lastmod'] );
			$this->assertSame( 1, $GLOBALS['ec_seo_test_membership_queries'] );
			$this->assertCount( $aggregates, $GLOBALS['wpdb']->aggregates );
			$this->assertSame( array(), $GLOBALS['ec_seo_test_cron'] );
		}
		public function test_event_change_invalidates_snapshot_without_synchronous_recount(): void {
			$provider = new EC_Sitemaps_Upcoming_Provider();
			$this->assertSame( 3, $provider->get_max_num_pages() );
			// Two more upcoming events with their own artist/venue: membership 5 -> 7.
			foreach ( array( 12 => 3, 13 => 5 ) as $id => $term ) {
				$this->event( $id, '2027-02-01 20:00:00', null, '2026-11-15 12:00:00' );
				$GLOBALS['wpdb']->db->exec( "INSERT INTO wp_term_taxonomy VALUES ({$term}, {$term}, 'artist'), (" . ( $term + 1 ) . ', ' . ( $term + 1 ) . ", 'venue')" );
				$GLOBALS['wpdb']->db->exec( "INSERT INTO wp_term_relationships VALUES ({$id}, {$term}), ({$id}, " . ( $term + 1 ) . ')' );
			}
			// Non-event and non-publish transitions do not invalidate.
			\ExtraChill\SEO\Core\ec_seo_upcoming_sitemap_on_status_transition( 'publish', 'draft', new \WP_Post( array( 'ID' => 99, 'post_type' => 'post' ) ) );
			\ExtraChill\SEO\Core\ec_seo_upcoming_sitemap_on_status_transition( 'draft', 'auto-draft', new \WP_Post( array( 'ID' => 12, 'post_type' => 'data_machine_events' ) ) );
			$this->assertSame( array(), $GLOBALS['ec_seo_test_cron'] );
			\ExtraChill\SEO\Core\ec_seo_upcoming_sitemap_on_status_transition( 'publish', 'draft', new \WP_Post( array( 'ID' => 12, 'post_type' => 'data_machine_events' ) ) );
			$this->assertNotFalse( wp_next_scheduled( EC_Sitemaps_Upcoming_Provider::REFRESH_HOOK, EC_Sitemaps_Upcoming_Provider::REFRESH_SOON_ARGS ) );
			// Stale snapshot is still served; the recount stays off the request path.
			$this->assertSame( 3, $provider->get_max_num_pages() );
			$this->assertSame( 1, $GLOBALS['ec_seo_test_membership_queries'] );
			// The cron refresh recomputes with the same membership as get_url_list().
			\ExtraChill\SEO\Core\ec_seo_refresh_upcoming_sitemap_index();
			$this->assertSame( 4, $provider->get_max_num_pages() );
			$this->assertSame( 2, $GLOBALS['ec_seo_test_membership_queries'] );
			$this->assertSame( 2, $GLOBALS['wpdb']->rankings );
			$this->assertCount( 1, $provider->get_url_list( 4 ) );
			$this->assertSame( array(), $provider->get_url_list( 5 ) );
			$this->assertSame( '2026-11-15T12:00:00+00:00', apply_filters( 'wp_sitemaps_index_entry', array(), 'upcoming', '', 1 )['lastmod'] );
		}
		public function test_expired_snapshot_freshness_queues_refresh_but_serves_cached_count(): void {
			$provider = new EC_Sitemaps_Upcoming_Provider();
			$provider->get_max_num_pages();
			$GLOBALS['ec_seo_test_transients'][ EC_Sitemaps_Upcoming_Provider::SNAPSHOT_KEY ]['fresh_until'] = time() - 1;
			$this->assertSame( 3, $provider->get_max_num_pages() );
			$this->assertSame( 1, $GLOBALS['ec_seo_test_membership_queries'] );
			$this->assertNotFalse( wp_next_scheduled( EC_Sitemaps_Upcoming_Provider::REFRESH_HOOK, EC_Sitemaps_Upcoming_Provider::REFRESH_SOON_ARGS ) );
		}
	}
}
