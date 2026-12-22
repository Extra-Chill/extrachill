<?php
/**
 * RSVP pass QR scoped permission grant (#921).
 *
 * `extrachill/generate-qr-code` used to deny everyone except network admins,
 * CLI, and Action Scheduler, so the pass QR endpoint answered 503 for
 * attendees and mail-client image proxies. It is public today, so these tests
 * deny it through core's own permission filter, then run the real ability as
 * a signed-out visitor. They prove the grant renders the QR and never leaks:
 * other abilities and other URLs keep their original result, and the filter
 * is always removed afterwards, even when execution throws.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

final class RsvpPassQrGrantTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as set_up_events_site;
	}

	private const ABILITY = 'extrachill/generate-qr-code';

	public function set_up(): void {
		$this->set_up_events_site();
		add_filter( 'wp_ability_permission_result', static fn( $allowed, $name ) => self::ABILITY === $name ? false : $allowed, 1, 2 );
	}

	/** Count the callbacks that can change an ability permission. */
	private function registered_permission_filters(): int {
		return array_sum( array_map( 'count', $GLOBALS['wp_filter']['wp_ability_permission_result']->callbacks ?? array() ) );
	}

	public function test_denying_ability_still_renders_the_validated_pass_qr(): void {
		$inputs = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$inputs ) {
				$inputs[ $name ] = $input;
			},
			10,
			2
		);

		$result = extrachill_events_generate_rsvp_pass_qr( 'ABCDE-FGH2J-K3LMN' );

		$this->assertIsArray( $result );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertStringStartsWith( "\x89PNG", base64_decode( $result['image'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The ability returns base64 image bytes.
		$this->assertSame( home_url( '/rsvp-verify?code=ABCDE-FGH2J-K3LMN' ), $inputs[ self::ABILITY ]['url'] );
		$this->assertSame( 500, $inputs[ self::ABILITY ]['size'] );
	}

	public function test_grant_is_removed_after_the_call(): void {
		$before = $this->registered_permission_filters();
		extrachill_events_generate_rsvp_pass_qr( 'ABCDE-FGH2J-K3LMN' );

		$this->assertSame( $before, $this->registered_permission_filters() );
	}

	public function test_grant_is_removed_even_when_the_ability_throws(): void {
		$before = $this->registered_permission_filters();
		add_action(
			'wp_before_execute_ability',
			static function () {
				throw new RuntimeException( 'boom' );
			}
		);

		try {
			extrachill_events_generate_rsvp_pass_qr( 'ABCDE-FGH2J-K3LMN' );
			$this->fail( 'Expected the ability exception to propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertSame( $before, $this->registered_permission_filters() );
	}

	public function test_without_the_grant_the_ability_denies(): void {
		$result = wp_get_ability( self::ABILITY )->execute(
			array(
				'url'  => home_url( '/rsvp-verify?code=ABCDE-FGH2J-K3LMN' ),
				'size' => 500,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_grant_only_applies_to_the_qr_ability(): void {
		$grant = extrachill_events_rsvp_pass_qr_permission_grant( 'https://events.extrachill.com/rsvp-verify?code=X' );

		$this->assertFalse( $grant( false, 'extrachill/some-other-ability', array( 'url' => 'https://events.extrachill.com/rsvp-verify?code=X' ) ) );
	}

	public function test_grant_only_applies_to_the_validated_verify_url(): void {
		$grant = extrachill_events_rsvp_pass_qr_permission_grant( 'https://events.extrachill.com/rsvp-verify?code=X' );

		$this->assertFalse( $grant( false, self::ABILITY, array( 'url' => 'https://evil.example/' ) ) );
		$this->assertFalse( $grant( false, self::ABILITY, array() ) );
		$this->assertFalse( $grant( false, self::ABILITY, null ) );
		$this->assertTrue( $grant( false, self::ABILITY, array( 'url' => 'https://events.extrachill.com/rsvp-verify?code=X' ) ) );
	}

	public function test_missing_ability_returns_null(): void {
		$registry  = WP_Abilities_Registry::get_instance();
		$abilities = new ReflectionProperty( $registry, 'registered_abilities' );
		$all       = $abilities->getValue( $registry );
		wp_unregister_ability( self::ABILITY );
		try {
			$this->assertNull( extrachill_events_generate_rsvp_pass_qr( 'ABCDE-FGH2J-K3LMN' ) );
		} finally {
			$abilities->setValue( $registry, $all );
		}
	}
}
