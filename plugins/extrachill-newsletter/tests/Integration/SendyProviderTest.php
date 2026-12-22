<?php
/**
 * Newsletter's boundary with the Data Machine Business Sendy provider.
 *
 * Credentials live only in the provider's network option. Newsletter passes
 * operation input, reports connection status, and returns the provider's errors.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class SendyProviderTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const CREATE_PATH = '/api/campaigns/create.php';

	/** @var array<string,array[]> Inputs that crossed into the provider, by ability. */
	private array $provider_inputs = array();

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->provider_inputs = array();
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ): void {
				if ( str_starts_with( $name, 'datamachine/sendy-' ) ) {
					$this->provider_inputs[ $name ][] = $input;
				}
			},
			10,
			2
		);
		$this->sign_in_admin();
	}

	/** No call to an ability carried credentials. */
	private function assert_no_credentials_crossed( string $name ): void {
		$this->assertNotEmpty( $this->provider_inputs[ $name ] ?? array() );
		foreach ( $this->provider_inputs[ $name ] as $input ) {
			$this->assertArrayNotHasKey( 'config', $input );
			$this->assertArrayNotHasKey( 'api_key', $input );
			$this->assertStringNotContainsString( 'test-sendy-key', (string) wp_json_encode( $input ) );
		}
	}

	private function assert_error( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertStringNotContainsString( 'test-sendy-key', $result->get_error_message() );
	}

	/** Create a newsletter on its own site and push it to Sendy. */
	private function push( ?int $post_id = null ) {
		return $this->run_ability( 'extrachill/push-campaign', array( 'post_id' => $post_id ?? $this->newsletter() ) );
	}

	private function newsletter(): int {
		if ( ! is_newsletter_site() ) {
			$this->enter_newsletter_site();
		}
		return $this->create_newsletter(
			array(
				'post_title'   => 'Subject',
				'post_content' => '<p>Hi</p>',
			)
		);
	}

	/** Add a campaign to Sendy's own database. */
	private function sendy_campaign( string $title, array $fields = array() ): int {
		$db = $this->configure_sendy_database();
		$db->insert( 'campaigns', array( 'title' => $title ) + $fields );
		return (int) $db->insert_id;
	}

	private function sync( array $input ) {
		$this->save_newsletter_settings( array( 'homepage_list_id' => 'list-123' ) );
		return $this->run_ability( 'extrachill/sync-subscribers', $input + array( 'context' => 'homepage' ) );
	}

	public function test_only_supported_campaign_abilities_are_registered(): void {
		foreach ( array( 'list-campaigns', 'get-campaign', 'delete-campaign' ) as $name ) {
			$this->assertTrue( wp_has_ability( "extrachill/{$name}" ), $name );
		}
		$this->assertFalse( wp_has_ability( 'extrachill/subscriber-status' ) );
	}

	public function test_missing_provider_is_a_stable_error(): void {
		$this->remove_ability( 'datamachine/sendy-list-campaigns' );
		$this->remove_ability( 'datamachine/sendy-push-campaign' );
		$this->assert_error( 'sendy_campaign_provider_unavailable', $this->run_ability( 'extrachill/list-campaigns' ) );
		$this->assert_error( 'sendy_campaign_provider_unavailable', $this->push() );
	}

	public function test_campaigns_are_listed_from_sendy(): void {
		$this->sendy_campaign( 'Already sent', array( 'sent' => '1767225600' ) );
		$first  = $this->sendy_campaign( 'First draft' );
		$second = $this->sendy_campaign( 'Second draft' );
		$this->sendy_campaign( 'Newest draft' );
		$input = array(
			'per_page' => 2,
			'offset'   => 1,
			'status'   => 'draft',
		);

		$list = $this->run_ability( 'extrachill/list-campaigns', $input );

		$this->assertNotWPError( $list );
		$this->assertSame( array( 3, 2, 1 ), array( $list['total'], $list['per_page'], $list['offset'] ) );
		$this->assertSame( array( $second, $first ), array_map( 'intval', wp_list_pluck( $list['campaigns'], 'id' ) ) );
		$this->assertSame( array( $input ), $this->provider_inputs['datamachine/sendy-list-campaigns'] );
	}

	public function test_one_campaign_is_read_and_deleted(): void {
		$input = array( 'campaign_id' => $this->sendy_campaign( 'Campaign' ) );
		$kept  = $this->sendy_campaign( 'Kept' );

		$this->assertSame( 'Campaign', $this->run_ability( 'extrachill/get-campaign', $input )['title'] );
		$this->assertTrue( $this->run_ability( 'extrachill/delete-campaign', $input )['success'] );

		$this->assertSame( array( (string) $kept ), self::$sendy_db->get_col( 'SELECT id FROM campaigns' ) );
		$this->assertSame( array( $input ), $this->provider_inputs['datamachine/sendy-get-campaign'] );
		$this->assertSame( array( $input ), $this->provider_inputs['datamachine/sendy-delete-campaign'] );
	}

	public function test_provider_errors_pass_through_unchanged(): void {
		$this->assert_error( 'sendy_db_not_configured', $this->run_ability( 'extrachill/list-campaigns' ) );
	}

	public function test_push_reports_the_providers_real_error(): void {
		$post_id = $this->newsletter();
		$this->configure_sendy( array( 'api_key' => '' ) );

		$failed = $this->push( $post_id );

		$this->assert_error( 'sendy_config_incomplete', $failed );
		$this->assertStringStartsWith( 'Push to Sendy failed: ', $failed->get_error_message() );
		$this->assertStringContainsString( 'datamachine_sendy_config', $failed->get_error_message() );
		$this->assertSame( 502, $failed->get_error_data()['status'] );

		$this->configure_sendy();
		$this->sendy_responses[ self::CREATE_PATH ] = 'Unable to create campaign';
		$rejected                                   = $this->push( $post_id );
		$this->assert_error( 'sendy_remote_error', $rejected );
		$this->assertStringContainsString( 'Unable to create campaign', $rejected->get_error_message() );
		$this->assertSame( '', get_post_meta( $post_id, '_sendy_campaign_id', true ) );
	}

	public function test_unsuccessful_provider_result_becomes_an_error(): void {
		$this->remove_ability( 'datamachine/sendy-push-campaign' );
		$this->register_test_ability(
			'datamachine/sendy-push-campaign',
			static fn (): array => array(
				'success' => false,
				'message' => 'Unable to create campaign',
			)
		);
		$post_id = $this->newsletter();

		$rejected = $this->push( $post_id );

		$this->assert_error( 'sendy_push_failed', $rejected );
		$this->assertStringContainsString( 'Unable to create campaign', $rejected->get_error_message() );
		$this->assertSame( '', get_post_meta( $post_id, '_sendy_campaign_id', true ) );
	}

	public function test_push_sends_the_campaign_and_records_its_id(): void {
		$post_id                                    = $this->newsletter();
		$this->sendy_responses[ self::CREATE_PATH ] = '321';

		$result = $this->push( $post_id );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( '321', $result['campaign_id'] );
		$this->assertSame( '321', get_post_meta( $post_id, '_sendy_campaign_id', true ) );
		$request = $this->sendy_bodies( self::CREATE_PATH )[0];
		$this->assertSame( array( 'Subject', 'Hi', '1' ), array( $request['subject'], $request['plain_text'], $request['brand_id'] ) );
		$this->assert_no_credentials_crossed( 'datamachine/sendy-push-campaign' );
	}

	public function test_sender_identity_has_no_credentials(): void {
		$this->save_newsletter_settings(
			array(
				'sendy_api_key' => 'legacy-secret',
				'sendy_url'     => 'https://mail.example.test',
				'from_name'     => 'Stored Name',
			)
		);
		$identity = get_sendy_config();
		$this->assertArrayNotHasKey( 'api_key', $identity );
		$this->assertArrayNotHasKey( 'sendy_url', $identity );
		$this->assertSame( 'Stored Name', $identity['from_name'] );
		$this->assertSame( '1', $identity['brand_id'] );
	}

	public function test_legacy_credentials_are_deleted_once_the_provider_is_configured(): void {
		$legacy   = array(
			'sendy_api_key' => 'legacy-secret',
			'sendy_url'     => 'https://mail.example.test',
			'from_name'     => 'Extra Chill',
		);
		$database = array( 'db' => array( 'host' => 'localhost' ) );
		$this->save_newsletter_settings( $legacy );
		update_site_option( 'datamachine_sendy_config', $database );

		extrachill_newsletter_remove_legacy_sendy_credentials();
		$this->assertSame( $legacy, get_site_option( 'extrachill_newsletter_settings' ) );
		$this->assertSame( $database, get_site_option( 'datamachine_sendy_config' ) );

		$this->configure_sendy();
		$configured = get_site_option( 'datamachine_sendy_config' );
		extrachill_newsletter_remove_legacy_sendy_credentials();
		$this->assertSame( array( 'from_name' => 'Extra Chill' ), get_site_option( 'extrachill_newsletter_settings' ) );
		$this->assertSame( $configured, get_site_option( 'datamachine_sendy_config' ) );
	}

	public function test_settings_report_connection_status_only(): void {
		$settings = $this->run_ability( 'extrachill/get-newsletter-settings' );
		$this->assertArrayNotHasKey( 'sendy_api_key', $settings['settings'] );
		$this->assertArrayNotHasKey( 'sendy_url', $settings['settings'] );
		$this->assertSame(
			array(
				'configured' => true,
				'sendy_url'  => 'https://sendy.example.test',
			),
			$settings['sendy']
		);
		$this->assertStringNotContainsString( 'test-sendy-key', (string) wp_json_encode( $settings ) );

		delete_site_option( 'datamachine_sendy_config' );
		$settings = $this->run_ability( 'extrachill/get-newsletter-settings' );
		$this->assertFalse( $settings['sendy']['configured'] );
		$this->assertStringContainsString( 'datamachine_sendy_config', implode( ' ', $settings['warnings'] ) );
	}

	public function test_settings_refuse_credential_writes(): void {
		$configured = get_site_option( 'datamachine_sendy_config' );

		$this->assert_error(
			'sendy_connection_not_owned',
			extrachill_newsletter_ability_update_settings(
				array(
					'sendy_api_key' => 'x',
					'from_name'     => 'EC',
				)
			)
		);
		$this->assertSame( $configured, get_site_option( 'datamachine_sendy_config' ) );

		$this->assertNotWPError( $this->run_ability( 'extrachill/update-newsletter-settings', array( 'from_name' => 'EC' ) ) );
		$stored = get_site_option( 'extrachill_newsletter_settings' );
		$this->assertSame( 'EC', $stored['from_name'] );
		$this->assertArrayNotHasKey( 'sendy_api_key', $stored );
	}

	public function test_metrics_and_subscribe_pass_no_credentials(): void {
		$this->sendy_responses = array(
			'/api/brands/get-brands.php' => '[]',
			'/subscribe'                 => '1',
		);
		$this->assertNotWPError(
			$this->run_ability(
				'extrachill/newsletter-subscriber-stats',
				array(
					'force_refresh' => true,
					'source'        => 'api',
				)
			)
		);
		$this->run_ability( 'extrachill/newsletter-funnel-metrics', array() );
		$this->assertSame( 1, $this->sync( array( 'emails' => array( 'new@extrachill.com' ) ) )['synced'] );

		$this->assertGreaterThanOrEqual( 2, count( $this->provider_inputs['datamachine/sendy-metrics'] ) );
		$this->assert_no_credentials_crossed( 'datamachine/sendy-metrics' );
		$this->assert_no_credentials_crossed( 'datamachine/sendy-subscribe' );
	}

	public function test_sync_dry_run_counts_without_the_provider(): void {
		$this->remove_ability( 'datamachine/sendy-subscribe' );
		$result = $this->sync(
			array(
				'emails'  => array( 'dry-run@extrachill.com' ),
				'dry_run' => true,
			)
		);
		$this->assertNotWPError( $result );
		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( array( 1, 0 ), array( $result['total'], $result['synced'] ) );
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_sync_without_the_provider_stops_before_any_address(): void {
		$this->remove_ability( 'datamachine/sendy-subscribe' );
		$this->assert_error( 'sendy_sync_provider_unavailable', $this->sync( array( 'emails' => array( 'unavailable@extrachill.com' ) ) ) );
		$this->assertSame( array(), $this->sendy_requests );
	}

	public function test_sync_counts_every_provider_outcome(): void {
		$answers                             = array(
			'new@extrachill.com'        => '1',
			'existing@extrachill.com'   => 'Already subscribed.',
			'suppressed@extrachill.com' => 'Email is suppressed.',
			'timeout@extrachill.com'    => new WP_Error( 'http_request_failed', 'Timed out.' ),
		);
		$this->sendy_responses['/subscribe'] = static fn ( array $body ) => $answers[ $body['email'] ];

		$result = $this->sync( array( 'emails' => array_keys( $answers ) ) );

		$this->assertNotWPError( $result );
		$this->assertSame(
			array( 1, 1, 2, 0, 4 ),
			array( $result['synced'], $result['already_subscribed'], $result['failed'], $result['skipped'], $result['total'] )
		);
		$this->assertCount( 2, $result['errors'] );
		$this->assertSame( array_keys( $answers ), array_column( $this->sendy_bodies( '/subscribe' ), 'email' ) );
		$this->assertSame( array( 'list-123' ), array_values( array_unique( array_column( $this->sendy_bodies( '/subscribe' ), 'list' ) ) ) );
	}
}
