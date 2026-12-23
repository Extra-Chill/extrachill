<?php
/**
 * Member newsletter preferences and account deletion.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class MemberSubscriptionsTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const GET         = 'extrachill/newsletter-get-my-subscriptions';
	private const SET         = 'extrachill/newsletter-set-my-subscription';
	private const STATUS_PATH = '/api/subscribers/subscription-status.php';

	/** Every distinct list configured below, in integration order. */
	private const LISTS = array( 'public', 'second-public', 'registration', 'internal' );

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$integrations = array();
		$settings     = array();
		foreach (
			array(
				'homepage'     => 'public',
				'navigation'   => 'public',
				'contact'      => 'second-public',
				'registration' => 'registration',
				'admin'        => 'internal',
			) as $key => $list_id
		) {
			$integrations[ $key ]          = array(
				'label'       => ucfirst( $key ),
				'list_id_key' => "{$key}_list_id",
			);
			$settings[ "{$key}_list_id" ] = $list_id;
		}
		add_filter( 'newsletter_form_integrations', static fn (): array => $integrations, 100 );
		$this->save_newsletter_settings( $settings );
		$this->sendy_responses = array(
			'/subscribe'      => '1',
			'/unsubscribe'    => '1',
			self::STATUS_PATH => 'Subscribed',
		);
	}

	private function sign_in_member(): void {
		wp_set_current_user( self::factory()->user->create( array( 'user_email' => 'member@extrachill.com' ) ) );
	}

	private function preference( $subscribed, string $key = 'newsletter' ): array {
		return array(
			'list'       => $key,
			'subscribed' => $subscribed,
		);
	}

	/** Every list, and nothing else, was unsubscribed for one address. */
	private function assert_unsubscribed_everywhere( string $email ): void {
		$bodies = $this->sendy_bodies( '/unsubscribe' );
		$this->assertCount( count( $bodies ), $this->sendy_requests );
		$this->assertSame( self::LISTS, array_column( $bodies, 'list' ) );
		foreach ( $bodies as $body ) {
			$this->assertSame( $email, $body['email'] );
			$this->assertSame( 'test-sendy-key', $body['api_key'] );
		}
	}

	public function test_account_deletion_unsubscribes_from_every_list(): void {
		do_action( 'extrachill_user_self_deleted', 19, 'deleted@extrachill.com' );
		$this->assert_unsubscribed_everywhere( 'deleted@extrachill.com' );
	}

	/** @dataProvider provider_failures */
	public function test_account_deletion_continues_past_provider_failures( callable $failure ): void {
		$this->sendy_responses['/unsubscribe'] = $failure;
		do_action( 'extrachill_user_self_deleted', 19, 'deleted@extrachill.com' );
		$this->assert_unsubscribed_everywhere( 'deleted@extrachill.com' );
	}

	public static function provider_failures(): array {
		return array(
			'transport error' => array( static fn () => new WP_Error( 'http_failed', 'Request failed.' ) ),
			'exception'       => array( static fn () => throw new RuntimeException( 'provider crashed' ) ),
		);
	}

	public function test_abilities_are_public_and_strict(): void {
		foreach ( array( self::GET, self::SET ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertTrue( $ability->get_meta()['show_in_rest'] );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
		}
		$schema = wp_get_ability( self::SET )->get_input_schema();
		$this->assertSame( array( 'list', 'subscribed' ), $schema['required'] );
		$this->assertSame( 'boolean', $schema['properties']['subscribed']['type'] );
	}

	public function test_anonymous_visitors_are_refused(): void {
		$this->assertWPError( $this->run_ability( self::GET ) );
		$this->assertWPError( $this->run_ability( self::SET, $this->preference( true ) ) );
		$this->assertWPError( extrachill_newsletter_get_my_subscriptions() );
		$this->assertWPError( extrachill_newsletter_set_my_subscription( $this->preference( true ) ) );
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_members_cannot_name_another_account(): void {
		$this->sign_in_member();
		foreach ( array( array( 'email' => 'victim@extrachill.com' ), array( 'user_id' => 20 ) ) as $identity ) {
			$this->assertWPError( $this->run_ability( self::GET, $identity ) );
			$this->assertWPError( $this->run_ability( self::SET, $identity + $this->preference( true ) ) );
			$this->assertWPError( extrachill_newsletter_get_my_subscriptions( $identity ) );
			$this->assertWPError( extrachill_newsletter_set_my_subscription( $identity + $this->preference( true ) ) );
		}
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_malformed_preferences_are_rejected(): void {
		$this->sign_in_member();
		foreach (
			array(
				array(),
				array( 'list' => 'newsletter' ),
				$this->preference( 'false' ),
				$this->preference( 1 ),
				$this->preference( true, 'homepage' ),
				$this->preference( false, 'registration' ),
				$this->preference( false, 'public' ),
			) as $input
		) {
			// Called directly: the ability schema would accept 'false' and 1 as booleans.
			$this->assertWPError( extrachill_newsletter_set_my_subscription( $input ) );
		}
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_members_see_one_preference_without_provider_ids(): void {
		$this->sign_in_member();
		$this->assertSame(
			array(
				'lists' => array(
					array(
						'key'        => 'newsletter',
						'name'       => 'Extra Chill newsletter',
						'subscribed' => true,
					),
				),
			),
			$this->run_ability( self::GET )
		);
		$this->assertSame( 'member@extrachill.com', $this->sendy_requests[0]['body']['email'] );
	}

	public function test_status_checks_every_list_before_reporting_unsubscribed(): void {
		$this->sign_in_member();

		$this->sendy_responses[ self::STATUS_PATH ] = 'Unsubscribed';
		$this->assertFalse( $this->run_ability( self::GET )['lists'][0]['subscribed'] );
		$this->assertSame( self::LISTS, array_column( $this->sendy_bodies( self::STATUS_PATH ), 'list_id' ) );

		$this->sendy_responses[ self::STATUS_PATH ] = 'Email does not exist in list';
		$this->assertFalse( $this->run_ability( self::GET )['lists'][0]['subscribed'] );

		$this->sendy_responses[ self::STATUS_PATH ] = 'Invalid API key';
		$this->assertWPError( $this->run_ability( self::GET ) );
	}

	public function test_turning_on_uses_the_registration_list(): void {
		$this->sign_in_member();
		$this->assertTrue( $this->run_ability( self::SET, $this->preference( true ) )['subscribed'] );
		$this->assertCount( 1, $this->sendy_requests );
		$body = $this->sendy_bodies( '/subscribe' )[0];
		$this->assertSame( 'registration', $body['list'] );
		$this->assertSame( 'member@extrachill.com', $body['email'] );
	}

	public function test_turning_off_covers_every_list(): void {
		$this->sign_in_member();
		$this->assertFalse( $this->run_ability( self::SET, $this->preference( false ) )['subscribed'] );
		$this->assert_unsubscribed_everywhere( 'member@extrachill.com' );
	}

	public function test_provider_http_failure_is_reported(): void {
		$this->sign_in_member();
		$this->sendy_responses['/unsubscribe'] = $this->http_response( '1', 500 );
		$this->assertWPError( $this->run_ability( self::SET, $this->preference( false ) ) );
	}
}
