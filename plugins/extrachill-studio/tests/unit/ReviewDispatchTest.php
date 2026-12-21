<?php
/**
 * Editorial review agent dispatch tests (#2434).
 *
 * @package ExtraChillStudio
 */

/**
 * In-memory `agents/dispatch-message` stand-in that records inputs.
 */
final class Ec_Studio_Fake_Review_Dispatcher {

	/**
	 * Every input passed to execute().
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $requests = array();

	/**
	 * Channels that report a successful send.
	 *
	 * @var string[]
	 */
	public $sent_channels = array();

	/**
	 * Permission decision observed while executing.
	 *
	 * @var bool[]
	 */
	public $permissions = array();

	/**
	 * Record a dispatch.
	 *
	 * @param array $input Dispatch input.
	 * @return array
	 */
	public function execute( $input ) {
		$this->requests[]    = $input;
		$this->permissions[] = (bool) apply_filters( 'agents_dispatch_message_permission', false, $input );
		return array( 'sent' => in_array( $input['channel'], $this->sent_channels, true ) );
	}
}

/**
 * Review dispatch scheduling, delivery, dedupe, and permission scope.
 */
class Test_Review_Dispatch extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	/**
	 * Main blog id.
	 *
	 * @var int
	 */
	private $main = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->main = (int) ec_get_blog_id( 'main' );
		$this->assertGreaterThan( 0, $this->main );
		_set_cron_array( array() );
	}

	protected function tearDown(): void {
		remove_all_filters( 'extrachill_studio_review_dispatch_channel' );
		remove_all_filters( 'extrachill_studio_review_notify_channel' );
		remove_all_filters( 'extrachill_studio_review_recipient' );
		remove_all_filters( 'extrachill_studio_review_mention' );
		_set_cron_array( array() );
		parent::tearDown();
	}

	private function configure( string $channel = 'agent-chan', string $notify = '' ): void {
		add_filter( 'extrachill_studio_review_dispatch_channel', fn() => $channel );
		add_filter( 'extrachill_studio_review_notify_channel', fn() => $notify );
		add_filter( 'extrachill_studio_review_recipient', fn() => 'editorial-room' );
	}

	private function pending_post(): int {
		switch_to_blog( $this->main );
		try {
			$author  = self::factory()->user->create( array( 'display_name' => 'Adam Sweet' ) );
			$post_id = self::factory()->post->create(
				array(
					'post_author' => $author,
					'post_status' => 'pending',
					'post_title'  => 'Live at the Pour House',
				)
			);
			update_post_meta(
				$post_id,
				EC_STUDIO_SUBMISSION_META,
				array(
					'user_id'      => $author,
					'submitted_at' => '2026-12-07T18:00:00+00:00',
					'source'       => 'studio-compose',
				)
			);
		} finally {
			restore_current_blog();
		}
		return $post_id;
	}

	private function marker( int $post_id ) {
		switch_to_blog( $this->main );
		try {
			return get_post_meta( $post_id, EC_STUDIO_REVIEW_DISPATCH_META, true );
		} finally {
			restore_current_blog();
		}
	}

	private function scheduled_events(): array {
		$events = array();
		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( isset( $hooks[ EC_STUDIO_REVIEW_DISPATCH_HOOK ] ) ) {
				foreach ( $hooks[ EC_STUDIO_REVIEW_DISPATCH_HOOK ] as $event ) {
					$events[] = $event['args'];
				}
			}
		}
		return $events;
	}

	public function test_pending_submission_schedules_and_dispatches_expected_input(): void {
		$this->configure();
		add_filter( 'extrachill_studio_review_mention', fn() => '123456' );
		$post_id = $this->pending_post();

		$this->assertSame( 'scheduled', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', 'draft' ) );
		$events = $this->scheduled_events();
		$this->assertCount( 1, $events );
		$this->assertSame( $post_id, $events[0][0] );

		$dispatcher                = new Ec_Studio_Fake_Review_Dispatcher();
		$dispatcher->sent_channels = array( 'agent-chan' );
		$result                    = ec_studio_review_dispatch_run( $events[0][0], $events[0][1], $dispatcher );

		$this->assertSame( 'delivered', $result['outcome'] );
		$this->assertCount( 1, $dispatcher->requests );
		$input = $dispatcher->requests[0];
		$this->assertSame( array( 'channel', 'recipient', 'message', 'metadata' ), array_keys( $input ) );
		$this->assertSame( 'agent-chan', $input['channel'] );
		$this->assertSame( 'editorial-room', $input['recipient'] );
		$this->assertSame( EC_STUDIO_REVIEW_DISPATCH_SOURCE, $input['metadata']['source'] );
		$this->assertSame( $post_id, $input['metadata']['post_id'] );
		$this->assertStringStartsWith( '<@123456> ', $input['message'] );
		$this->assertStringContainsString( 'Post ID: ' . $post_id, $input['message'] );
		$this->assertStringContainsString( 'Live at the Pour House', $input['message'] );
		$this->assertStringContainsString( 'post.php?post=' . $post_id . '&action=edit', $input['message'] );
		$this->assertStringContainsString( 'Adam Sweet', $input['message'] );
		$this->assertStringContainsString( '2026-12-07T18:00:00+00:00', $input['message'] );
		$this->assertStringContainsString( 'contributor-guidelines', $input['message'] );
		$this->assertStringContainsString( 'Do NOT publish', $input['message'] );
		$this->assertSame( array( true ), $dispatcher->permissions, 'Marked dispatch is authorized while delivering.' );
		$this->assertSame( 'dispatched', $this->marker( $post_id )['state'] );
	}

	public function test_draft_status_does_not_schedule(): void {
		$this->configure();
		$post_id = $this->pending_post();
		$this->assertSame( 'not_pending', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'draft', '' ) );
		$this->assertSame( array(), $this->scheduled_events() );
	}

	public function test_noop_when_channel_unconfigured(): void {
		add_filter( 'extrachill_studio_review_recipient', fn() => 'editorial-room' );
		$post_id = $this->pending_post();

		$this->assertSame( 'unconfigured', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', 'draft' ) );
		$this->assertSame( array(), $this->scheduled_events() );
		$this->assertSame( '', $this->marker( $post_id ) );

		$dispatcher = new Ec_Studio_Fake_Review_Dispatcher();
		$result     = ec_studio_review_dispatch_run( $post_id, 'any', $dispatcher );
		$this->assertSame( 'unconfigured', $result['outcome'] );
		$this->assertSame( array(), $dispatcher->requests );
	}

	public function test_resubmission_while_pending_is_deduped_but_after_send_back_redispatches(): void {
		$this->configure();
		$post_id                   = $this->pending_post();
		$dispatcher                = new Ec_Studio_Fake_Review_Dispatcher();
		$dispatcher->sent_channels = array( 'agent-chan' );

		$this->assertSame( 'scheduled', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', 'draft' ) );
		$token = $this->marker( $post_id )['token'];
		ec_studio_review_dispatch_run( $post_id, $token, $dispatcher );

		// Re-submitted while still pending: no second session.
		$prior_status = ec_studio_review_dispatch_post_status( $post_id );
		$this->assertSame( 'pending', $prior_status );
		$this->assertSame( 'duplicate', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', $prior_status ) );
		// Running the original event again does not re-dispatch.
		ec_studio_review_dispatch_run( $post_id, $token, $dispatcher );
		$this->assertCount( 1, $dispatcher->requests );

		// Editor sent it back to draft; the contributor re-submits.
		$this->assertSame( 'scheduled', ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', 'draft' ) );
		$new_token = $this->marker( $post_id )['token'];
		$this->assertNotSame( $token, $new_token );

		// The superseded token is ignored; the new one dispatches.
		ec_studio_review_dispatch_run( $post_id, $token, $dispatcher );
		$this->assertCount( 1, $dispatcher->requests );
		ec_studio_review_dispatch_run( $post_id, $new_token, $dispatcher );
		$this->assertCount( 2, $dispatcher->requests );
	}

	public function test_notify_fallback_and_failure_clears_marker(): void {
		$this->configure( 'agent-chan', 'notify-chan' );
		$post_id = $this->pending_post();

		ec_studio_review_dispatch_maybe_schedule( array( 'id' => $post_id ), 'pending', 'draft' );
		$dispatcher                = new Ec_Studio_Fake_Review_Dispatcher();
		$dispatcher->sent_channels = array( 'notify-chan' );
		$result                    = ec_studio_review_dispatch_run( $post_id, $this->marker( $post_id )['token'], $dispatcher );
		$this->assertTrue( $result['notify'] );
		$this->assertSame( array( 'agent-chan', 'notify-chan' ), array_column( $dispatcher->requests, 'channel' ) );

		$other = $this->pending_post();
		ec_studio_review_dispatch_maybe_schedule( array( 'id' => $other ), 'pending', 'draft' );
		$failing = new Ec_Studio_Fake_Review_Dispatcher();
		$result  = ec_studio_review_dispatch_run( $other, $this->marker( $other )['token'], $failing );
		$this->assertSame( 'delivery_failed', $result['outcome'] );
		$this->assertSame( '', $this->marker( $other ), 'Failed delivery lets a later submission retry.' );
	}

	public function test_permission_grant_only_authorizes_marked_dispatch_while_delivering(): void {
		$marked = array( 'metadata' => array( 'source' => EC_STUDIO_REVIEW_DISPATCH_SOURCE ) );

		$this->assertFalse( ec_studio_review_dispatch_grant_permission( false, $marked ), 'No grant outside delivery.' );

		ec_studio_review_dispatch_delivering( true );
		try {
			$this->assertTrue( ec_studio_review_dispatch_grant_permission( false, $marked ) );
			$this->assertFalse( ec_studio_review_dispatch_grant_permission( false, array() ), 'Unmarked dispatches stay gated.' );
			$this->assertFalse( ec_studio_review_dispatch_grant_permission( false, array( 'metadata' => array( 'source' => 'other' ) ) ) );
		} finally {
			ec_studio_review_dispatch_delivering( false );
		}

		$this->assertTrue( ec_studio_review_dispatch_grant_permission( true, array() ), 'Existing allow is preserved.' );
		$this->assertNotFalse( has_filter( 'agents_dispatch_message_permission', 'ec_studio_review_dispatch_grant_permission' ) );
	}
}
