<?php
/**
 * Ability contract for `extrachill/booking-intel-query` (#2251).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\WhereToPlayAbilities;
use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;

/** Schema caps, Local Support producer gate and client resolution. */
final class WhereToPlayAbilitiesTest extends WP_UnitTestCase {

	public function test_input_schema_caps_match_the_server_caps(): void {
		$schema = wp_get_ability( 'extrachill/booking-intel-query' )->get_input_schema();

		$this->assertSame( array( 'artist', 'city' ), $schema['required'] );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( WhereToPlayService::MAX_VENUES, $schema['properties']['venue_limit']['maximum'] );
		$this->assertSame( WhereToPlayService::MAX_ACTS, $schema['properties']['act_limit']['maximum'] );
		$this->assertSame( WhereToPlayService::DEFAULT_VENUES, $schema['properties']['venue_limit']['default'] );
	}

	public function test_only_this_lookup_is_authorized_as_a_local_support_producer(): void {
		$hook = 'extrachill_artist_platform_local_support_producer_authorized';
		$this->assertTrue( apply_filters( $hook, false, WhereToPlayService::LOCAL_SUPPORT_PRODUCER ) );
		$this->assertFalse( apply_filters( $hook, false, 'someone_else' ) );
		$this->assertTrue( apply_filters( $hook, true, 'someone_else' ), 'Other producers keep their decision.' );
	}

	public function test_proxied_transports_can_supply_the_client_ip(): void {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$this->assertSame( '127.0.0.1', WhereToPlayAbilities::client() );
		add_filter( 'extrachill_events_where_to_play_client', static fn() => '203.0.113.7' );
		$this->assertSame( '203.0.113.7', WhereToPlayAbilities::client() );
	}
}
