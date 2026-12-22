<?php
/**
 * Single-event WordPress comments (#1632).
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventRatings;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies legacy closed events open through comments_open. */
final class EventCommentsTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var int Event stored with comments closed. */
	private int $event_id;

	/**
	 * Create an event stored before the post type supported comments.
	 *
	 * Data Machine Events replaces the decision at priority 10 with "the show is over" for its ratings, so that filter is
	 * removed to observe this plugin's own decision.
	 */
	public function set_up(): void {
		$this->enter_events_site();
		remove_filter( 'comments_open', array( EventRatings::class, 'filter_comments_open' ), 10 );
		update_option( 'default_comment_status', 'open' );
		$this->event_id = $this->create_event( array( 'comment_status' => 'closed' ) );
	}

	/** Restore the comments support the plugin adds on init. */
	public function tear_down(): void {
		add_post_type_support( 'data_machine_events', 'comments' );
		$this->leave_events_site();
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 5, has_action( 'init', 'extrachill_events_add_comments_support' ) );
		$this->assertSame( 9, has_filter( 'comments_open', 'extrachill_events_comments_open' ) );
	}

	public function test_event_post_type_supports_comments(): void {
		remove_post_type_support( 'data_machine_events', 'comments' );
		$this->assertFalse( post_type_supports( 'data_machine_events', 'comments' ) );

		extrachill_events_add_comments_support();

		$this->assertTrue( post_type_supports( 'data_machine_events', 'comments' ) );
	}

	public function test_legacy_closed_event_opens_when_site_default_is_open(): void {
		$this->assertSame( 'closed', get_post( $this->event_id )->comment_status );
		$this->assertTrue( comments_open( $this->event_id ) );
	}

	public function test_closed_event_stays_closed_when_site_default_is_closed(): void {
		update_option( 'default_comment_status', 'closed' );

		$this->assertFalse( comments_open( $this->event_id ) );
	}

	public function test_event_stays_closed_without_comments_support(): void {
		remove_post_type_support( 'data_machine_events', 'comments' );

		$this->assertFalse( comments_open( $this->event_id ) );
	}

	public function test_other_post_types_are_untouched(): void {
		$post_id = self::factory()->post->create( array( 'comment_status' => 'closed' ) );

		$this->assertFalse( comments_open( $post_id ) );
		$this->assertFalse( extrachill_events_comments_open( false, PHP_INT_MAX ) );
	}

	public function test_already_open_value_passes_through(): void {
		update_option( 'default_comment_status', 'closed' );
		$open_id = $this->create_event( array( 'comment_status' => 'open' ) );

		$this->assertTrue( comments_open( $open_id ) );
	}

	public function test_filter_can_keep_a_specific_event_closed(): void {
		$other_id = $this->create_event( array( 'comment_status' => 'closed' ) );
		add_filter(
			'extrachill_events_comments_open',
			fn( $open, $post ) => $this->event_id === $post->ID ? false : $open,
			10,
			2
		);

		$this->assertFalse( comments_open( $this->event_id ) );
		$this->assertTrue( comments_open( $other_id ) );
	}
}
