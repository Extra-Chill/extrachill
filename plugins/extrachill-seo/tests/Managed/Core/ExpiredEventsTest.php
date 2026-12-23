<?php
/**
 * Event retention robots and sitemap policy tests.
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Managed\Core;

use DataMachineEvents\Core\EventDatesTable;
use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_event_indexing_cutoff;
use function ExtraChill\SEO\Core\ec_seo_event_sitemap_cutoff;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class ExpiredEventsTest extends SeoTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'events' );
		// Cutoffs are wall-clock times of a site outside UTC.
		update_option( 'timezone_string', 'America/New_York' );
		// The ongoing case is a months-long run, which Data Machine Events otherwise treats as a bad end date.
		add_filter( 'data_machine_events_max_event_span_hours', static fn() => 24 * 400 );
	}

	/** Request the event's own page. */
	private function visit( int $post_id ): void {
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular() );
		$this->assertSame( $post_id, get_queried_object_id() );
	}

	/** @dataProvider eventDates */
	public function test_robots_retention( ?string $start, ?string $end, bool $expired ): void {
		$post_id = $this->create_event( $start ? self::relative( $start ) : null, $end ? self::relative( $end ) : null );
		$this->visit( $post_id );
		// Rewrite the dates at the start of a second, so an exact boundary is judged at that second.
		$now = self::start_of_second();
		if ( $start ) {
			$this->assertTrue( EventDatesTable::upsert( $post_id, self::relative( $start, $now ), $end ? self::relative( $end, $now ) : null ) );
			$this->assertSame( $end ? self::relative( $end, $now ) : null, EventDatesTable::get( $post_id )->end_datetime );
		} else {
			$this->assertNull( EventDatesTable::get( $post_id ) );
		}

		$robots = apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) );
		$this->assertSame( $expired, $robots['noindex'] ?? false );
		if ( $expired ) {
			$this->assertTrue( $robots['follow'] );
			$this->assertArrayNotHasKey( 'max-image-preview', $robots );
		}
	}

	public static function eventDates(): array {
		return array(
			'upcoming'      => array( '+13 days', null, false ),
			'7 days past'   => array( '-8 days', '-7 days', false ),
			'30 days past'  => array( '-31 days', '-30 days', false ),
			'200 days past' => array( '-201 days', '-200 days', true ),
			'no end'        => array( '-320 days', null, true ),
			'ongoing'       => array( '-320 days', '+13 days', false ),
			'boundary'      => array( '-180 days', null, false ),
			'end boundary'  => array( '-181 days', '-180 days', false ),
			'past boundary' => array( '-180 days -1 second', null, true ),
			'missing'       => array( null, null, false ),
		);
	}

	public function test_retention_cutoffs_default_and_filter_independently(): void {
		$now = self::start_of_second();
		$this->assertSame( self::relative( '-180 days', $now ), ec_seo_event_indexing_cutoff() );
		$this->assertSame( self::relative( '-14 days', $now ), ec_seo_event_sitemap_cutoff() );

		add_filter( 'extrachill_seo_event_sitemap_retention_days', static fn() => 21 );
		$this->assertSame( self::relative( '-21 days', $now ), ec_seo_event_sitemap_cutoff() );
		$this->assertSame( self::relative( '-180 days', $now ), ec_seo_event_indexing_cutoff() );

		add_filter( 'extrachill_seo_event_retention_days', static fn() => 30 );
		$this->assertSame( self::relative( '-30 days', $now ), ec_seo_event_indexing_cutoff() );
		$this->assertSame( self::relative( '-21 days', $now ), ec_seo_event_sitemap_cutoff() );
	}

	public function test_sitemap_retention_is_capped_at_index_retention(): void {
		$now = self::start_of_second();
		add_filter( 'extrachill_seo_event_sitemap_retention_days', static fn() => 365 );
		$this->assertSame( self::relative( '-180 days', $now ), ec_seo_event_sitemap_cutoff() );

		add_filter( 'extrachill_seo_event_retention_days', static fn() => 5 );
		$args = apply_filters( 'wp_sitemaps_posts_query_args', array(), 'data_machine_events' );
		$this->assertSame( self::relative( '-5 days', $now ), $args['ec_seo_event_sitemap_cutoff'] );
		$this->assertSame( ec_seo_event_indexing_cutoff(), $args['ec_seo_event_sitemap_cutoff'] );
	}

	public function test_index_retention_filter_changes_robots(): void {
		add_filter( 'extrachill_seo_event_retention_days', static fn() => 30 );
		$this->visit( $this->create_event( self::relative( '-78 days' ) ) );
		$robots = apply_filters( 'wp_robots', array( 'index' => true, 'nofollow' => true ) );
		$this->assertTrue( $robots['noindex'] );
		$this->assertArrayNotHasKey( 'index', $robots );
		$this->assertArrayNotHasKey( 'nofollow', $robots );
	}

	/** A date row left on another post type must not expire it. */
	public function test_other_single_posts_are_unchanged(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$this->assertSame(
			1,
			$wpdb->insert(
				EventDatesTable::table_name(),
				array(
					'post_id'        => $post_id,
					'start_datetime' => '2020-01-01 00:00:00',
				)
			)
		);
		$this->assertSame( '2020-01-01 00:00:00', EventDatesTable::get( $post_id )->start_datetime );
		$this->visit( $post_id );
		// Core's own directive is all that remains.
		$this->assertSame( array( 'max-image-preview' => 'large' ), apply_filters( 'wp_robots', array() ) );
	}

	public function test_sitemap_clause_is_scoped_and_preserves_query_arguments(): void {
		global $wpdb;
		$cutoff   = self::relative( '-14 days', self::start_of_second() );
		$args     = array( 'post_type' => 'data_machine_events', 'posts_per_page' => 2000, 'paged' => 2, 'fields' => 'ids' );
		$filtered = apply_filters( 'wp_sitemaps_posts_query_args', $args, 'data_machine_events' );
		$this->assertSame( 2, $filtered['paged'] );
		$this->assertSame( 2000, $filtered['posts_per_page'] );
		$this->assertFalse( $filtered['suppress_filters'] );
		$this->assertSame( $cutoff, $filtered['ec_seo_event_sitemap_cutoff'] );

		$dates = EventDatesTable::table_name();
		$this->assertSame( $wpdb->prefix . 'datamachine_event_dates', $dates );
		$this->assertStringContainsString(
			" AND NOT EXISTS (SELECT 1 FROM {$dates} ed WHERE ed.post_id = {$wpdb->posts}.ID AND (ed.start_datetime < '{$cutoff}' AND (ed.end_datetime < '{$cutoff}' OR ed.end_datetime IS NULL)))",
			( new \WP_Query( $filtered ) )->request
		);

		$this->assertSame( array(), apply_filters( 'wp_sitemaps_posts_query_args', array(), 'post' ) );
		$this->assertStringNotContainsString( $dates, ( new \WP_Query( $args ) )->request );
	}
}
