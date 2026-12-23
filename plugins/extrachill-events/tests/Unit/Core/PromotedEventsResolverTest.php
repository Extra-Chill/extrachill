<?php
/**
 * Promoted-event render surfaces: resolver, caching, and render-nothing
 * contract (#866).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Covers extrachill_get_promoted_events_for_location_term(), its
 * self-invalidating cache, and the render-nothing guards on both surfaces.
 */
final class PromotedEventsResolverTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const ARCHIVE_TEMPLATE = 'inc/templates/location-promoted-events.php';
	private const HOME_TEMPLATE    = 'inc/home/promoted-event-card.php';

	private int $charleston;
	private int $chicago;

	public function set_up(): void {
		$this->enter_events_site();
		// Only cities, nested below a region and a state, can be a Local Scene.
		$region           = $this->create_term( 'location', 'United States' );
		$this->charleston = $this->create_term( 'location', 'Charleston', $this->create_term( 'location', 'South Carolina', $region ) );
		$this->chicago    = $this->create_term( 'location', 'Chicago', $this->create_term( 'location', 'Illinois', $region ) );
	}

	/** Create a priority event through the meta and cache path production uses. */
	private function promote( int $location_id, string $start = '+3 days', array $args = array() ): int {
		$event_id = $this->create_event( $args, $start, array( 'location' => $location_id ) );
		$this->assertTrue( ec_flag_priority_event( $event_id ) );
		return $event_id;
	}

	/** Count the queries a resolver call runs. */
	private function count_queries( callable $callback ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$callback();
		return $wpdb->num_queries - $before;
	}

	/** Sign in a user whose Local Scene is the given location. */
	private function sign_in_with_scene( int $location_id ): void {
		$user_id = $this->create_user();
		update_user_meta( $user_id, EXTRACHILL_USERS_LOCAL_SCENE_META_KEY, get_term( $location_id, 'location' )->slug );
		wp_set_current_user( $user_id );
		$this->assertSame( $location_id, extrachill_users_get_local_scene( $user_id )['term_id'] ?? 0 );
	}

	/** No location term ID: return empty without touching the database. */
	public function test_returns_empty_for_invalid_location_term_id(): void {
		$this->promote( $this->charleston );

		$queries = $this->count_queries(
			function (): void {
				$this->assertSame( array(), extrachill_get_promoted_events_for_location_term( 0 ) );
				$this->assertSame( array(), extrachill_get_promoted_events_for_location_term( -5 ) );
			}
		);
		$this->assertSame( 0, $queries, 'No SQL should run for an invalid term ID.' );
	}

	/** No priority events at all: return empty without querying event dates. */
	public function test_returns_empty_when_no_priority_events(): void {
		$this->create_event( array(), '+3 days', array( 'location' => $this->charleston ) );
		$this->assertSame( array(), extrachill_get_priority_event_ids() );

		$queries = $this->count_queries(
			fn() => $this->assertSame( array(), extrachill_get_promoted_events_for_location_term( $this->charleston ) )
		);
		$this->assertSame( 0, $queries, 'An empty priority-ID set must short-circuit before any query.' );
	}

	/** Only published, upcoming priority events in the location qualify, soonest first, from one query. */
	public function test_results_are_bounded_to_priority_ids_and_location(): void {
		$later  = $this->promote( $this->charleston, '+9 days' );
		$sooner = $this->promote( $this->charleston, '+2 days' );
		$this->promote( $this->chicago );
		$this->promote( $this->charleston, '-3 days' );
		$this->promote( $this->charleston, '+3 days', array( 'post_status' => 'draft' ) );
		$this->create_event( array(), '+1 day', array( 'location' => $this->charleston ) );
		extrachill_get_priority_event_ids();

		$table = \DataMachineEvents\Core\EventDatesTable::table_name();
		$reads = array();
		add_filter(
			'query',
			static function ( string $sql ) use ( $table, &$reads ): string {
				if ( str_starts_with( ltrim( $sql ), 'SELECT' ) && str_contains( $sql, $table ) ) {
					$reads[] = $sql;
				}
				return $sql;
			}
		);

		$this->assertSame( array( $sooner, $later ), extrachill_get_promoted_events_for_location_term( $this->charleston, 3 ) );
		$this->assertCount( 1, $reads, 'Event dates must be read by one query.' );
	}

	/** limit is clamped to the 1-3 promotion bound, never a second calendar. */
	public function test_limit_is_clamped_to_one_through_three(): void {
		foreach ( array( '+2 days', '+3 days', '+4 days', '+5 days' ) as $start ) {
			$this->promote( $this->charleston, $start );
		}
		$this->assertCount( 3, extrachill_get_promoted_events_for_location_term( $this->charleston, 10 ) );

		wp_cache_flush();
		$this->assertCount( 1, extrachill_get_promoted_events_for_location_term( $this->charleston, 0 ) );
	}

	/** A second call for the same location and the same priority set is served from cache. */
	public function test_repeat_call_is_served_from_cache(): void {
		$event_id = $this->promote( $this->charleston );
		$this->assertSame( array( $event_id ), extrachill_get_promoted_events_for_location_term( $this->charleston ) );

		$queries = $this->count_queries(
			fn() => $this->assertSame( array( $event_id ), extrachill_get_promoted_events_for_location_term( $this->charleston ) )
		);
		$this->assertSame( 0, $queries, 'Second call must be served from cache, not re-query.' );
	}

	/**
	 * Self-invalidating cache: every un-promotion path clears
	 * 'extrachill_priority_event_ids', which changes the derived cache key, so
	 * the resolver never serves a stale promotion.
	 */
	public function test_cache_self_invalidates_when_priority_set_changes(): void {
		$event_id = $this->promote( $this->charleston );
		$this->assertSame( array( $event_id ), extrachill_get_promoted_events_for_location_term( $this->charleston ) );

		delete_post_meta( $event_id, '_extrachill_priority_event' );
		wp_cache_delete( 'extrachill_priority_event_ids', 'extrachill-events' );

		$this->assertSame( array(), extrachill_get_promoted_events_for_location_term( $this->charleston ), 'An un-promoted event must never keep rendering from a prior cache entry.' );
	}

	/** class_exists() guards the data-machine-events soft dependency — asserted at the source level. */
	public function test_resolver_guards_the_data_machine_events_soft_dependency(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/admin/priority-events.php' );

		$this->assertStringContainsString( "class_exists( '\\DataMachineEvents\\Core\\EventDatesTable' )", $source );
		$this->assertStringContainsString( "class_exists( '\\DataMachineEvents\\Blocks\\Calendar\\Query\\UpcomingFilter' )", $source );
	}

	/** Archive callout: the template re-verifies the queried term itself (taxonomy === 'location'). */
	public function test_archive_template_guards_on_location_taxonomy_and_own_term(): void {
		$this->promote( $this->charleston, '+3 days', array( 'post_title' => 'Extra Chill Meetup' ) );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( '', $this->render_template( self::ARCHIVE_TEMPLATE ), 'Off a location archive, the template must render nothing.' );

		$this->visit_term( 'location', $this->charleston );
		$output = $this->render_template( self::ARCHIVE_TEMPLATE );

		$this->assertStringContainsString( 'promoted-events--archive', $output );
		$this->assertStringContainsString( 'promoted-event-card', $output );
		$this->assertStringContainsString( 'Extra Chill Meetup', $output );
	}

	/** Archive callout renders nothing when its own term has no promoted upcoming events. */
	public function test_archive_template_renders_nothing_without_promoted_events(): void {
		$this->promote( $this->chicago );
		$this->visit_term( 'location', $this->charleston );
		$this->assertSame( '', $this->render_template( self::ARCHIVE_TEMPLATE ) );
	}

	/** Homepage card: logged-out visitors get nothing — no geolocation fallback. */
	public function test_homepage_card_renders_nothing_when_logged_out(): void {
		$this->promote( $this->charleston );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->render_template( self::HOME_TEMPLATE ) );
	}

	/** Homepage card: a logged-in user with no Local Scene set gets nothing. */
	public function test_homepage_card_renders_nothing_without_local_scene(): void {
		$this->promote( $this->charleston );
		wp_set_current_user( $this->create_user() );
		$this->assertSame( '', $this->render_template( self::HOME_TEMPLATE ) );
	}

	/** Homepage card: Local Scene resolved, but that scene has no promoted events — nothing renders. */
	public function test_homepage_card_renders_nothing_on_local_scene_mismatch(): void {
		$this->promote( $this->charleston );
		$this->sign_in_with_scene( $this->chicago );
		$this->assertSame( '', $this->render_template( self::HOME_TEMPLATE ) );
	}

	/** Homepage card renders for a logged-in user whose Local Scene has a promoted event. */
	public function test_homepage_card_renders_for_matching_local_scene(): void {
		$this->promote( $this->charleston, '+3 days', array( 'post_title' => 'Extra Chill Meetup' ) );
		$this->sign_in_with_scene( $this->charleston );
		$output = $this->render_template( self::HOME_TEMPLATE );

		$this->assertStringContainsString( 'promoted-events--home', $output );
		$this->assertStringContainsString( 'Extra Chill Meetup', $output );
		$this->assertStringContainsString( 'Charleston', $output );
	}

	/** The archive callout runs before venue badges; the home card sits between stats and feature cards. */
	public function test_hook_priorities_match_the_issue_spec(): void {
		$archive = 'extrachill_archive_below_description';
		$home    = 'extrachill_events_home_before_calendar';

		$this->assertSame( 4, has_action( $archive, 'extrachill_events_location_archive_promoted_events' ) );
		$this->assertSame( 18, has_action( $home, 'extrachill_events_home_promoted_event_card' ) );
		$this->assertGreaterThan( 4, has_action( $archive, 'extrachill_events_location_archive_venue_badges' ) );
		$this->assertLessThan( 18, has_action( $home, 'extrachill_events_home_calendar_stats' ) );
		$this->assertGreaterThan( 18, has_action( $home, 'extrachill_events_home_feature_cards' ) );
	}

	/** Every CSS class this feature introduces exists in the plugin's own stylesheet. */
	public function test_every_introduced_css_class_exists_in_plugin_stylesheet(): void {
		$css = file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/calendar.css' );

		foreach (
			array(
				'.promoted-events',
				'.promoted-events--archive',
				'.promoted-events--home',
				'.promoted-events__heading',
				'.promoted-event-card',
				'.promoted-event-card__label',
				'.promoted-event-card__title',
				'.promoted-event-card__date',
				'.promoted-event-card__venue',
			) as $class
		) {
			$this->assertStringContainsString( $class, $css, "Missing plugin-shipped style for {$class}" );
		}
	}
}
