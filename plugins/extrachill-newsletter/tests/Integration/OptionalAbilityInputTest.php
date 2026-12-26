<?php
/**
 * Abilities whose input is optional run when called with no input at all.
 *
 * WordPress replaces null input with the schema default before validating it, so
 * an object schema without an empty-array default rejects the call.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class OptionalAbilityInputTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const SETTINGS = array(
		'from_name'        => 'Stored Name',
		'homepage_list_id' => 'MainHash',
	);

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->save_newsletter_settings( self::SETTINGS );
		$this->sendy_responses = array(
			'/api/brands/get-brands.php'                   => '[{"id":"1","name":"Extra Chill"}]',
			'/api/lists/get-lists.php'                     => '[{"id":"MainHash","name":"Main"}]',
			'/api/subscribers/active-subscriber-count.php' => '3000',
			'/api/subscribers/subscription-status.php'     => 'Subscribed',
		);
		$this->sign_in_admin();
	}

	/** Every registered Newsletter ability that takes an object with no required property. */
	private function optional_input_abilities(): array {
		$optional = array();
		foreach ( wp_get_abilities() as $name => $ability ) {
			$schema = $ability->get_input_schema();
			if ( 'extrachill-newsletter' === $ability->get_category()
				&& ! in_array( $name, $this->registered_abilities, true )
				&& 'object' === ( $schema['type'] ?? null )
				&& empty( $schema['required'] )
			) {
				$optional[ $name ] = $ability;
			}
		}
		return $optional;
	}

	/** Execute an ability with null input and require a real result. */
	private function run_without_input( string $name ): array {
		$result = $this->run_ability( $name, null );
		$this->assertNotWPError( $result, $name );
		return $result;
	}

	public function test_every_optional_input_ability_accepts_null(): void {
		$this->configure_sendy_database();
		$abilities = $this->optional_input_abilities();

		// Prevent discovery failures from silently turning this check into a no-op.
		foreach (
			array(
				'extrachill/newsletter-funnel-metrics',
				'extrachill/newsletter-subscriber-stats',
				'extrachill/get-newsletter-settings',
				'extrachill/update-newsletter-settings',
				'extrachill/list-campaigns',
				'extrachill/newsletter-get-my-subscriptions',
			) as $name
		) {
			$this->assertArrayHasKey( $name, $abilities );
		}
		foreach ( $abilities as $name => $ability ) {
			$this->assertSame( array(), $ability->get_input_schema()['default'] ?? null, $name );
			$this->run_without_input( $name );
		}
	}

	public function test_funnel_metrics_cover_the_whole_funnel(): void {
		$db = $this->configure_sendy_database();
		$db->insert( 'lists', array( 'name' => 'Main' ) );
		$db->insert(
			'subscribers',
			array(
				'list'      => $db->insert_id,
				'confirmed' => 1,
			)
		);
		$db->insert(
			'campaigns',
			array(
				'title'      => 'Sent issue',
				'sent'       => '1767225600',
				'recipients' => 1,
			)
		);

		$result = $this->run_without_input( 'extrachill/newsletter-funnel-metrics' );

		$this->assertSame( 1, $result['total_active'] );
		$this->assertSame( array( 'Sent issue' ), wp_list_pluck( $result['campaigns'], 'title' ) );
		$this->assertFalse( $result['cached'] );
	}

	public function test_subscriber_stats_come_from_sendy(): void {
		$result = $this->run_without_input( 'extrachill/newsletter-subscriber-stats' );

		$this->assertSame( 3000, $result['total_active'] );
		$this->assertSame( 'api', $result['source'] );
		$this->assertCount( 1, $this->sendy_bodies( '/api/subscribers/active-subscriber-count.php' ) );
	}

	public function test_settings_are_returned(): void {
		$result = $this->run_without_input( 'extrachill/get-newsletter-settings' );

		$this->assertSame( 'Stored Name', $result['settings']['from_name'] );
		$this->assertSame( 'MainHash', $result['integrations']['homepage']['list_id'] );
	}

	public function test_an_empty_settings_update_changes_nothing(): void {
		$result = $this->run_without_input( 'extrachill/update-newsletter-settings' );

		$this->assertSame( 'Stored Name', $result['settings']['from_name'] );
		$this->assertSame( self::SETTINGS, get_site_option( 'extrachill_newsletter_settings' ) );
	}

	public function test_campaigns_are_listed_with_default_paging(): void {
		$this->configure_sendy_database()->insert( 'campaigns', array( 'title' => 'Draft issue' ) );

		$result = $this->run_without_input( 'extrachill/list-campaigns' );

		$this->assertSame( array( 1, 20, 0 ), array( $result['total'], $result['per_page'], $result['offset'] ) );
		$this->assertSame( array( 'Draft issue' ), wp_list_pluck( $result['campaigns'], 'title' ) );
	}

	public function test_members_read_their_own_preference(): void {
		wp_set_current_user( self::factory()->user->create( array( 'user_email' => 'member@extrachill.com' ) ) );

		$result = $this->run_without_input( 'extrachill/newsletter-get-my-subscriptions' );

		$this->assertTrue( $result['lists'][0]['subscribed'] );
		$this->assertSame( 'member@extrachill.com', $this->sendy_requests[0]['body']['email'] );
	}
}
