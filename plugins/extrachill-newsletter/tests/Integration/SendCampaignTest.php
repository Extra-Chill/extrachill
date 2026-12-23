<?php
/**
 * Sending newsletters to Sendy lists: previews, targets and the double-send guard.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class SendCampaignTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const SEND_PATH = '/api/campaigns/create.php';

	/** One real send to the main list. */
	private const SEND = array(
		'list_ids' => array( 'MainHash' ),
		'dry_run'  => false,
	);

	/** One real send to every list. */
	private const SEND_ALL = array(
		'all_lists' => true,
		'dry_run'   => false,
	);

	/** Sendy's list catalog, by encrypted ID. */
	private const LISTS = array(
		'MainHash' => array( 'Main', 3000 ),
		'BoogieA'  => array( 'Boogieman A', 336 ),
		'BoogieB'  => array( 'Boogieman B', 312 ),
	);

	private int $newsletter;

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$catalog = array();
		foreach ( self::LISTS as $id => $list ) {
			$catalog[] = array(
				'id'   => $id,
				'name' => $list[0],
			);
		}
		$this->sendy_responses = array(
			'/api/brands/get-brands.php' => '[{"id":"1","name":"Extra Chill"}]',
			'/api/lists/get-lists.php'   => (string) wp_json_encode( $catalog ),
			'/api/subscribers/active-subscriber-count.php' => static fn ( array $body ): string => (string) ( self::LISTS[ $body['list_id'] ][1] ?? 10 ),
			self::SEND_PATH              => 'Campaign created and now sending',
		);
		$this->sign_in_admin();
		$this->enter_newsletter_site();
		$this->newsletter = $this->sendable_newsletter();
	}

	private function sendable_newsletter( string $content = '<p>Hello scene</p>' ): int {
		return $this->create_newsletter(
			array(
				'post_title'   => 'Under the Hood',
				'post_content' => $content,
			)
		);
	}

	private function send( array $input ) {
		return $this->run_ability( 'extrachill/send-campaign', $input + array( 'post_id' => $this->newsletter ) );
	}

	private function assert_refused( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/** Campaigns Sendy was asked to send. */
	private function sends(): array {
		return $this->sendy_bodies( self::SEND_PATH );
	}

	public function test_ability_is_destructive_private_and_previews_by_default(): void {
		$ability = wp_get_ability( 'extrachill/send-campaign' );
		$this->assertTrue( $ability->get_meta()['annotations']['destructive'] );
		$this->assertFalse( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_input_schema()['properties']['dry_run']['default'] );
	}

	public function test_sending_requires_an_administrator(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertWPError( $this->send( self::SEND ) );
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_unsendable_posts_are_refused(): void {
		$trashed = $this->sendable_newsletter();
		wp_trash_post( $trashed );

		$this->assert_refused( 'missing_post_id', extrachill_newsletter_ability_send_campaign( self::SEND ) );
		$this->assert_refused( 'invalid_post_type', $this->send( array( 'post_id' => self::factory()->post->create() ) + self::SEND ) );
		$this->assert_refused( 'empty_newsletter', $this->send( array( 'post_id' => $this->sendable_newsletter( '  ' ) ) + self::SEND ) );
		$this->assert_refused( 'invalid_post_status', $this->send( array( 'post_id' => $trashed ) + self::SEND ) );
		$this->assertSame( array(), $this->sends() );
	}

	public function test_invalid_targets_and_schedules_are_refused(): void {
		$this->assert_refused( 'invalid_targets', $this->send( array( 'dry_run' => false ) ) );
		$this->assert_refused( 'invalid_targets', $this->send( self::SEND + self::SEND_ALL ) );
		$this->assert_refused( 'unknown_list_ids', $this->send( array( 'list_ids' => array( 'Nope' ) ) + self::SEND ) );
		$this->assert_refused( 'no_target_lists', $this->send( array( 'exclude_list_ids' => array( 'MainHash' ) ) + self::SEND ) );
		$this->assert_refused( 'invalid_schedule', $this->send( array( 'schedule_timezone' => 'UTC' ) + self::SEND ) );
		$this->assertSame( array(), $this->sends() );
	}

	public function test_omitting_dry_run_only_previews(): void {
		$meta    = get_post_meta( $this->newsletter );
		$preview = $this->send(
			array(
				'all_lists'        => true,
				'exclude_list_ids' => array( 'BoogieA', 'BoogieB' ),
			)
		);

		$this->assertNotWPError( $preview );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertFalse( $preview['sent'] );
		$this->assertSame( array( 'MainHash' ), wp_list_pluck( $preview['lists'], 'id' ) );
		$this->assertSame( 3000, $preview['total_active'] );
		$this->assertSame( array( 'Boogieman A', 'Boogieman B' ), wp_list_pluck( $preview['excluded'], 'name' ) );
		$this->assertSame( 'Under the Hood', $preview['subject'] );
		$this->assertSame( 'newsletter@extrachill.com', $preview['from_email'] );
		$this->assertStringNotContainsString( 'test-sendy-key', (string) wp_json_encode( $preview ) );
		$this->assertSame( array(), $this->sends() );
		$this->assertSame( $meta, get_post_meta( $this->newsletter ) );
	}

	public function test_integer_list_keys_are_never_send_targets(): void {
		$this->sendy_responses['/api/lists/get-lists.php'] = '[{"id":4,"name":"Main"}]';
		$this->assert_refused( 'no_sendy_lists', $this->send( self::SEND_ALL ) );
		$this->assertSame( array(), $this->sends() );
	}

	public function test_send_uses_the_post_and_records_the_send(): void {
		$result = $this->send( self::SEND );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['sent'] );
		$this->assertFalse( $result['scheduled'] );
		$this->assertStringNotContainsString( 'test-sendy-key', (string) wp_json_encode( $result ) );
		$this->assertCount( 1, $this->sends() );
		$request = $this->sends()[0];
		$this->assertSame( 1, $request['send_campaign'] );
		$this->assertSame( 'MainHash', $request['list_ids'] );
		$this->assertStringContainsString( 'Hello scene</p>', $request['html_text'] );
		$this->assertSame( 'Hello scene', $request['plain_text'] );
		$this->assertSame( 'chubes@extrachill.com', $request['reply_to'] );
		$this->assertSame( '1', $request['brand_id'] );
		$this->assertArrayNotHasKey( 'schedule_date_time', $request );
		$this->assertNotSame( '', get_post_meta( $this->newsletter, '_sendy_sent_at', true ) );
		$this->assertSame( array( 'MainHash' ), get_post_meta( $this->newsletter, '_sendy_sent_list_ids', true ) );
	}

	public function test_second_send_is_refused_unless_forced(): void {
		$this->assertNotWPError( $this->send( self::SEND ) );
		$this->assert_refused( 'newsletter_already_sent', $this->send( self::SEND ) );
		$this->assertCount( 1, $this->sends() );

		$preview = $this->send( array( 'all_lists' => true ) );
		$this->assertSame( array( 'MainHash' ), $preview['previous']['list_ids'] );
		$this->assertCount( 1, $this->sends() );

		$this->assertNotWPError( $this->send( self::SEND + array( 'force' => true ) ) );
		$this->assertCount( 2, $this->sends() );
	}

	public function test_schedule_defaults_to_new_york_and_is_guarded(): void {
		$when = ( (int) gmdate( 'Y' ) + 1 ) . '-10-19 09:00';

		$this->sendy_responses[ self::SEND_PATH ] = 'Campaign scheduled';

		$result = $this->send( self::SEND_ALL + array( 'schedule_date_time' => $when ) );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['scheduled'] );
		$this->assertFalse( $result['sent'] );
		$this->assertSame( $when, $this->sends()[0]['schedule_date_time'] );
		$this->assertSame( 'America/New_York', $this->sends()[0]['schedule_timezone'] );
		$this->assertSame( "{$when} America/New_York", get_post_meta( $this->newsletter, '_sendy_scheduled_for', true ) );
		$this->assertSame( '', get_post_meta( $this->newsletter, '_sendy_sent_at', true ) );

		$this->assert_refused( 'newsletter_already_sent', $this->send( self::SEND_ALL ) );
		$this->assertCount( 1, $this->sends() );
	}

	public function test_failed_sends_record_nothing(): void {
		$this->sendy_responses[ self::SEND_PATH ] = 'One or more list IDs are invalid';

		$rejected = $this->send( self::SEND_ALL );
		$this->assert_refused( 'newsletter_send_failed', $rejected );
		$this->assertSame( 'One or more list IDs are invalid', $rejected->get_error_message() );

		$this->remove_ability( 'datamachine/sendy-send-campaign' );
		$this->assert_refused( 'sendy_campaign_provider_unavailable', $this->send( self::SEND_ALL ) );

		$this->assertSame( '', get_post_meta( $this->newsletter, '_sendy_sent_at', true ) );
		$this->assertSame( '', get_post_meta( $this->newsletter, '_sendy_sent_list_ids', true ) );
	}
}
