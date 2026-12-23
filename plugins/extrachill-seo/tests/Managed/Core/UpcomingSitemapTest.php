<?php
/**
 * Event sitemap membership, order, paging and the cached index snapshot.
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Core\EC_Sitemaps_Upcoming_Provider;
use ExtraChill\SEO\Tests\Support\SeoTestCase;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class UpcomingSitemapTest extends SeoTestCase {

	/** Post IDs by fixture number. */
	private array $events = array();

	/** Upcoming membership queries that list or count every member. */
	private int $membership_queries = 0;

	/** Per-page lastmod aggregates. */
	private int $aggregates = 0;

	/** Recurring-window rankings. */
	private int $rankings = 0;

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'events' );
		register_taxonomy_for_object_type( 'artist', 'data_machine_events' );
		add_filter( 'wp_sitemaps_max_urls', static fn() => 2 );
		// Fixture 7 has been running for over a year.
		add_filter( 'data_machine_events_max_event_span_hours', static fn() => 24 * 800 );

		$group = $this->group( 'recurring' );
		foreach ( range( 1, 6 ) as $number ) {
			$this->event( $number, '+' . ( 30 + $number ) . ' days', null, "2025-11-0{$number} 12:00:00", $group );
		}
		$this->event( 7, '-400 days', '+30 days', '2025-11-10 12:00:00' ); // Ongoing.
		$this->event( 8, '-17 days', null, '2025-11-11 12:00:00' ); // Past the sitemap cutoff but still indexable.
		$this->event( 9, '+30 days', null, '2025-11-12 12:00:00', array(), 'draft' );
		$this->event( 10, null, null, '2025-11-13 12:00:00' ); // Undated.
		$this->event( 11, '-400 days', null, '2025-11-14 12:00:00' ); // Expired.

		// Saving the fixtures queued a refresh; start each test cold.
		delete_transient( EC_Sitemaps_Upcoming_Provider::SNAPSHOT_KEY );
		delete_transient( \ExtraChill\SEO\Core\EC_SEO_RECURRING_EXCLUDED_KEY );
		wp_clear_scheduled_hook( EC_Sitemaps_Upcoming_Provider::REFRESH_HOOK, EC_Sitemaps_Upcoming_Provider::REFRESH_SOON_ARGS );

		add_filter(
			'posts_request',
			function ( $request, $query ) {
				$this->membership_queries += (int) ( $query->get( 'ec_seo_upcoming_sitemap' ) && ( $query->get( 'nopaging' ) || ! $query->get( 'no_found_rows' ) ) );
				return $request;
			},
			10,
			2
		);
		add_filter(
			'query',
			function ( $sql ) {
				$this->aggregates += (int) str_contains( $sql, 'MAX(ec_sitemap_page.post_modified_gmt)' );
				$this->rankings   += (int) str_contains( $sql, 'ROW_NUMBER()' );
				return $sql;
			}
		);
	}

	/** An artist and venue pair, as wp_insert_post() tax input. */
	private function group( string $name ): array {
		$terms = array();
		foreach ( array( 'artist', 'venue' ) as $taxonomy ) {
			$terms[ $taxonomy ] = self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => "{$name} {$taxonomy}",
				)
			);
		}
		return $terms;
	}

	private function event( int $number, ?string $start, ?string $end, string $modified, array $terms = array(), string $status = 'publish' ): void {
		$post_id = $this->create_event(
			$start ? self::relative( $start ) : null,
			$end ? self::relative( $end ) : null,
			// Core copies the post date to the modified date of a new post.
			array(
				'post_status'   => $status,
				'post_date'     => $modified,
				'post_date_gmt' => $modified,
			)
		);
		foreach ( $terms as $taxonomy => $term_id ) {
			wp_set_object_terms( $post_id, $term_id, $taxonomy );
		}
		$this->assertSame( $modified, get_post( $post_id )->post_modified_gmt );
		$this->events[ $number ] = $post_id;
	}

	private function permalinks( int ...$numbers ): array {
		return array_map( fn( $number ) => get_permalink( $this->events[ $number ] ), $numbers );
	}

	private function refresh_is_queued(): bool {
		return false !== wp_next_scheduled( EC_Sitemaps_Upcoming_Provider::REFRESH_HOOK, EC_Sitemaps_Upcoming_Provider::REFRESH_SOON_ARGS );
	}

	private function index_entry( string $type, string $subtype, int $page, array $entry = array() ): array {
		return apply_filters( 'wp_sitemaps_index_entry', $entry, $type, $subtype, $page );
	}

	public function test_upcoming_provider_is_registered_before_core_posts(): void {
		$server = $GLOBALS['wp_sitemaps'] ?? null;
		try {
			$GLOBALS['wp_sitemaps'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core builds a new server.
			$providers              = array_keys( wp_sitemaps_get_server()->registry->get_providers() );
			$this->assertSame( array( 'upcoming', 'posts' ), array_slice( $providers, 0, 2 ) );
		} finally {
			$GLOBALS['wp_sitemaps'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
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
		// Core's own rewrite must route page N back to this provider, without a subtype.
		$this->set_permalink_structure( '/%postname%/' );
		wp_sitemaps_get_server()->register_rewrites();
		flush_rewrite_rules( false );
		$this->go_to( home_url( "/wp-sitemap-{$name}-18.xml" ) );
		$this->assertSame( $name, get_query_var( 'sitemap' ) );
		$this->assertSame( '', get_query_var( 'sitemap-subtype' ) );
		$this->assertSame( 18, (int) get_query_var( 'paged' ) );
	}

	public function test_upcoming_membership_order_pagination_and_recurring_window(): void {
		$provider = new EC_Sitemaps_Upcoming_Provider();
		$this->assertSame( 3, $provider->get_max_num_pages() );
		$urls = array_merge( $provider->get_url_list( 1 ), $provider->get_url_list( 2 ), $provider->get_url_list( 3 ) );
		$this->assertSame( $this->permalinks( 7, 4, 3, 2, 1 ), array_column( $urls, 'loc' ) );
		$this->assertSame( '2025-11-10T12:00:00+00:00', $urls[0]['lastmod'] );
		$this->assertSame( array(), $provider->get_url_list( 4 ) );
		// The count and every page share one cached ranking.
		$this->assertSame( 1, $this->rankings );
	}

	public function test_core_sitemap_retention_applies_to_urls_and_page_count(): void {
		// Isolate the retention cases from the upcoming and recurring fixtures.
		foreach ( $this->events as $number => $post_id ) {
			if ( 10 !== $number ) { // Keep the undated event.
				wp_delete_post( $post_id, true );
			}
		}
		$modified = '2025-11-17 12:00:00';
		$this->event( 21, '-8 days', '-7 days', $modified );
		$this->event( 22, '-31 days', '-30 days', $modified );
		$this->event( 23, '-201 days', '-200 days', $modified );

		$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		$this->assertArrayHasKey( 'data_machine_events', $provider->get_object_subtypes() );
		$this->assertSame( 1, $provider->get_max_num_pages( 'data_machine_events' ) );
		$urls = $provider->get_url_list( 1, 'data_machine_events' );
		$this->assertSame( $this->permalinks( 10, 21 ), array_column( $urls, 'loc' ) );
		$this->assertSame( array(), $provider->get_url_list( 2, 'data_machine_events' ) );
	}

	public function test_index_lastmod_is_page_specific_and_one_aggregate_per_page(): void {
		$entry = array( 'loc' => 'example' );
		$this->assertSame( '2025-11-10T12:00:00+00:00', $this->index_entry( 'upcoming', '', 1, $entry )['lastmod'] );
		$this->assertSame( '2025-11-03T12:00:00+00:00', $this->index_entry( 'upcoming', '', 2, $entry )['lastmod'] );
		$this->assertSame( '2025-11-02T12:00:00+00:00', $this->index_entry( 'posts', 'data_machine_events', 1, $entry )['lastmod'] );
		$this->assertSame( '2025-11-13T12:00:00+00:00', $this->index_entry( 'posts', 'data_machine_events', 3, $entry )['lastmod'] );
		$this->assertSame( 4, $this->aggregates );
		$this->assertSame( $entry, $this->index_entry( 'posts', 'post', 1, $entry ) );
		$this->assertSame( 4, $this->aggregates );
		$this->assertSame( $entry, $this->index_entry( 'upcoming', '', 9, $entry ) );
	}

	public function test_index_page_count_and_lastmods_serve_from_cached_snapshot(): void {
		$provider = new EC_Sitemaps_Upcoming_Provider();
		// Cold: one ordered membership query builds the count and page lastmods.
		$this->assertSame( 3, $provider->get_max_num_pages() );
		$this->assertSame( 1, $this->membership_queries );
		$this->assertSame( 0, $this->aggregates );
		// Warm index hit: no membership query, no per-page aggregates.
		$this->assertSame( 3, $provider->get_max_num_pages() );
		$this->assertSame( '2025-11-10T12:00:00+00:00', $this->index_entry( 'upcoming', '', 1 )['lastmod'] );
		$this->assertSame( '2025-11-03T12:00:00+00:00', $this->index_entry( 'upcoming', '', 2 )['lastmod'] );
		$this->assertSame( 1, $this->membership_queries );
		$this->assertSame( 0, $this->aggregates );
		$this->assertFalse( $this->refresh_is_queued() );
	}

	public function test_event_change_invalidates_snapshot_without_synchronous_recount(): void {
		$provider = new EC_Sitemaps_Upcoming_Provider();
		$this->assertSame( 3, $provider->get_max_num_pages() );
		// Non-event and non-publish transitions do not invalidate.
		self::factory()->post->create();
		foreach ( array( 12, 13 ) as $number ) {
			$this->event( $number, '+60 days', null, '2025-11-15 12:00:00', $this->group( "group {$number}" ), 'draft' );
		}
		$this->assertFalse( $this->refresh_is_queued() );
		// Two more upcoming events with their own artist/venue: membership 5 -> 7.
		wp_publish_post( $this->events[12] );
		wp_publish_post( $this->events[13] );
		$this->assertTrue( $this->refresh_is_queued() );
		// Stale snapshot is still served; the recount stays off the request path.
		$this->assertSame( 3, $provider->get_max_num_pages() );
		$this->assertSame( 1, $this->membership_queries );
		// The cron refresh recomputes with the same membership as get_url_list().
		do_action_ref_array( EC_Sitemaps_Upcoming_Provider::REFRESH_HOOK, EC_Sitemaps_Upcoming_Provider::REFRESH_SOON_ARGS );
		$this->assertSame( 4, $provider->get_max_num_pages() );
		$this->assertSame( 2, $this->membership_queries );
		$this->assertSame( 2, $this->rankings );
		$this->assertCount( 1, $provider->get_url_list( 4 ) );
		$this->assertSame( array(), $provider->get_url_list( 5 ) );
		$this->assertSame( '2025-11-15T12:00:00+00:00', $this->index_entry( 'upcoming', '', 1 )['lastmod'] );
	}

	public function test_expired_snapshot_freshness_queues_refresh_but_serves_cached_count(): void {
		$provider = new EC_Sitemaps_Upcoming_Provider();
		$provider->get_max_num_pages();
		$snapshot                = EC_Sitemaps_Upcoming_Provider::get_snapshot();
		$snapshot['fresh_until'] = time() - 1;
		set_transient( EC_Sitemaps_Upcoming_Provider::SNAPSHOT_KEY, $snapshot );
		$this->assertSame( 3, $provider->get_max_num_pages() );
		$this->assertSame( 1, $this->membership_queries );
		$this->assertTrue( $this->refresh_is_queued() );
	}
}
