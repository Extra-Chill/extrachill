<?php
/**
 * Ability contract for `extrachill/booking-intel-query` (#2251).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed

if ( ! function_exists( __NAMESPACE__ . '\\wp_unslash' ) ) {
	/** Namespaced double. */
	function wp_unslash( $value ) {
		return $value;
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/WhereToPlayAbilities.php';

/** Schema caps, Local Support producer gate and client resolution. */
final class WhereToPlayAbilitiesTest extends \BookingTestCase {

	public function test_input_schema_caps_match_the_server_caps(): void {
		$schema = WhereToPlayAbilities::input_schema();

		$this->assertSame( array( 'artist', 'city' ), $schema['required'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( WhereToPlayService::MAX_VENUES, $schema['properties']['venue_limit']['maximum'] );
		$this->assertSame( WhereToPlayService::MAX_ACTS, $schema['properties']['act_limit']['maximum'] );
		$this->assertSame( WhereToPlayService::DEFAULT_VENUES, $schema['properties']['venue_limit']['default'] );
	}

	public function test_only_this_lookup_is_authorized_as_a_local_support_producer(): void {
		$this->assertTrue( WhereToPlayAbilities::authorize_local_support_producer( false, WhereToPlayService::LOCAL_SUPPORT_PRODUCER ) );
		$this->assertFalse( WhereToPlayAbilities::authorize_local_support_producer( false, 'someone_else' ) );
		$this->assertTrue( WhereToPlayAbilities::authorize_local_support_producer( true, 'someone_else' ), 'Other producers keep their decision.' );
	}

	public function test_proxied_transports_can_supply_the_client_ip(): void {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$filter                 = static fn() => '203.0.113.7';
		$this->assertSame( '127.0.0.1', WhereToPlayAbilities::client() );
		add_filter( 'extrachill_events_where_to_play_client', $filter );
		$this->assertSame( '203.0.113.7', WhereToPlayAbilities::client() );
		remove_filter( 'extrachill_events_where_to_play_client', $filter );
		unset( $_SERVER['REMOTE_ADDR'] );
	}
}
