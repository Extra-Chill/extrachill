<?php
/**
 * Privacy and availability of concert history on profiles.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Reads real attendance recorded against the Events site. */
class ConcertHistoryTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}
	use MemberFixtures;

	/** @var int Profile owner. */
	private int $owner;

	/** @var int Another member. */
	private int $visitor;

	/** @var string[] Attendance queries. */
	private array $reads = array();

	/** @var bool Whether attendance queries fail. */
	private bool $reads_fail = false;

	/** Sites this class needs. */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events' );
	}

	/** Create the table attendance is stored in. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_concert_tracking_table();
	}

	/** Create the members and watch attendance queries. */
	public function set_up(): void {
		$this->set_up_community_site();
		$this->owner   = $this->member( 'Owner' );
		$this->visitor = $this->member( 'Visitor' );
		register_post_type( 'data_machine_events', array( 'public' => true ) );
		register_taxonomy( 'venue', 'data_machine_events', array( 'public' => true ) );
		add_filter(
			'query',
			function ( $query ) {
				if ( ! str_contains( $query, extrachill_users_concert_tracking_table_name() ) || ! str_starts_with( ltrim( $query ), 'SELECT COUNT(*)' ) ) {
					return $query;
				}
				$this->reads[] = $query;
				return $this->reads_fail ? 'SELECT unavailable FROM ' . extrachill_users_concert_tracking_table_name() : $query;
			}
		);
		$this->visit_profile( $this->owner );
	}

	/** Forget the displayed member and the Events types. */
	public function tear_down(): void {
		unregister_taxonomy( 'venue' );
		unregister_post_type( 'data_machine_events' );
		$this->leave_profile();
		$this->tear_down_community_site();
	}

	/** Events date table name. */
	private static function dates_table(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix( ec_get_blog_id( 'events' ) ) . 'datamachine_event_dates';
	}

	/**
	 * Record the owner's attendance at a show.
	 *
	 * @param string $start Start time.
	 */
	private function attend( string $start ): void {
		global $wpdb;
		switch_to_blog( ec_get_blog_id( 'events' ) );
		$event = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		wp_set_object_terms( $event, 'The Room', 'venue' );
		restore_current_blog();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture row.
			self::dates_table(),
			array(
				'post_id'        => $event,
				'start_datetime' => $start,
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture row.
			extrachill_users_concert_tracking_table_name(),
			array(
				'user_id'  => $this->owner,
				'event_id' => $event,
				'blog_id'  => ec_get_blog_id( 'events' ),
			)
		);
	}

	/** Make the owner's history public. */
	private function publish_history(): void {
		update_user_meta( $this->owner, EXTRACHILL_USERS_CONCERT_HISTORY_VISIBILITY_META_KEY, 'public' );
	}

	/** Render the profile card. */
	private function card(): string {
		return self::render( 'ec_community_display_concert_history' );
	}

	/** Other members see the past shows of a public history, read fresh from Events. */
	public function test_public_history_shows_past_concerts(): void {
		$this->publish_history();
		$this->attend( '2024-01-10 20:00:00' );
		$this->attend( '2024-02-10 20:00:00' );
		$this->attend( '2099-01-10 20:00:00' );
		wp_set_current_user( $this->visitor );
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'Concert history must not use HTTP.' );
			}
		);

		$stats = ec_community_get_concert_stats( $this->owner );
		$this->assertSame( 2, $stats['total_shows'] );
		$this->assertSame( 'The Room', $stats['top_venues'][0]['name'] );
		$this->assertSame( 2, $stats['top_venues'][0]['count'] );

		$html = $this->card();
		$this->assertStringContainsString( 'Concert History', $html );
		$this->assertStringContainsString( 'The Room', $html );
		$this->assertCount( 2, $this->reads );

		$this->attend( '2024-03-10 20:00:00' );
		$this->assertSame( 3, ec_community_get_concert_stats( $this->owner )['total_shows'] );
	}

	/** Private histories are refused before any attendance is read. */
	public function test_private_history_is_refused_before_reading(): void {
		$this->attend( '2024-01-10 20:00:00' );
		$switches = $GLOBALS['_wp_switched_stack'];
		foreach ( array( $this->visitor, 0 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$this->assertNull( ec_community_get_concert_stats( $this->owner ) );
			$this->assertSame( '', $this->card() );
		}
		$this->assertSame( array(), $this->reads );
		$this->assertSame( (int) ec_get_blog_id( 'community' ), get_current_blog_id() );
		$this->assertSame( $switches, $GLOBALS['_wp_switched_stack'] );
	}

	/** Making a history private takes effect on the next read. */
	public function test_visibility_change_applies_immediately(): void {
		$this->publish_history();
		$this->attend( '2024-01-10 20:00:00' );
		wp_set_current_user( $this->visitor );
		$this->assertNotNull( ec_community_get_concert_stats( $this->owner ) );
		update_user_meta( $this->owner, EXTRACHILL_USERS_CONCERT_HISTORY_VISIBILITY_META_KEY, 'private' );
		$this->assertNull( ec_community_get_concert_stats( $this->owner ) );
	}

	/** Owners see everything they tracked, upcoming shows included. */
	public function test_owner_sees_private_history(): void {
		$this->attend( '2024-01-10 20:00:00' );
		$this->attend( '2099-01-10 20:00:00' );
		wp_set_current_user( $this->owner );
		$this->assertSame( 2, ec_community_get_concert_stats( $this->owner )['total_shows'] );

		$html = $this->card();
		$this->assertStringContainsString( 'My Concert History', $html );
		$this->assertStringContainsString( 'View your full concert history', $html );
	}

	/** Owners without tracked shows are invited to start. */
	public function test_owner_without_shows_is_invited_to_start(): void {
		wp_set_current_user( $this->owner );
		$html = $this->card();
		$this->assertStringContainsString( 'tracked any shows', $html );
		$this->assertStringNotContainsString( 'temporarily unavailable', $html );
	}

	/** A failed read is reported to the owner as unavailable, not as zero shows, and hidden from others. */
	public function test_failed_read_is_not_shown_as_an_empty_history(): void {
		global $wpdb;
		$this->publish_history();
		$this->attend( '2024-01-10 20:00:00' );
		$this->reads_fail = true;
		$suppressed       = $wpdb->suppress_errors();

		wp_set_current_user( $this->owner );
		$owner = $this->card();
		wp_set_current_user( $this->visitor );
		$visitor = $this->card();
		wp_set_current_user( 0 );
		$anonymous = $this->card();
		$wpdb->suppress_errors( $suppressed );

		$this->assertStringContainsString( 'temporarily unavailable', $owner );
		$this->assertStringNotContainsString( 'tracked any shows', $owner );
		$this->assertSame( '', $visitor );
		$this->assertSame( '', $anonymous );
		$this->assertCount( 3, $this->reads );
	}
}
