<?php
/**
 * Tests for the attendance_login_prompted browser write path (extrachill#2299).
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/**
 * The login gate step admits only its closed, identity-free payload.
 */
final class AttendanceLoginPromptedWriteTest extends Extrachill_Analytics_TestCase {

	/**
	 * Establish a normal first-party browser request.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->set_ext_object_cache( true );
		$this->set_request( 'example.org', 'POST' );
		$_SERVER['HTTP_ORIGIN']     = 'http://localhost';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.31';
	}

	/**
	 * Closed payload for the current blog.
	 *
	 * @param array $overrides Fields to override.
	 * @return array
	 */
	private function payload( array $overrides = array() ): array {
		return array_merge(
			array(
				'event_id' => 42,
				'blog_id'  => (int) get_current_blog_id(),
				'timing'   => 'upcoming',
				'action'   => 'going',
			),
			$overrides
		);
	}

	/**
	 * The event is a canonical, browser-admitted attendance funnel step.
	 */
	public function test_event_type_is_registered_in_funnel_and_browser_boundary(): void {
		$this->assertSame( 'attendance_login_prompted', EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED );
		$this->assertSame( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS[0] );
		$this->assertLessThan(
			array_search( EC_ANALYTICS_EVENT_ATTENDANCE_INTENT_RESUMED, EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS, true ),
			array_search( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS, true )
		);
		$this->assertContains( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, extrachill_analytics_public_browser_event_types() );
		$this->assertContains( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, extrachill_analytics_experiment_outcome_types() );
	}

	/**
	 * The ability is REST-visible with a closed input schema.
	 */
	public function test_ability_is_registered_with_closed_schema(): void {
		$ability = wp_get_ability( 'extrachill/track-attendance-login-prompted' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );

		$schema = $ability->get_input_schema();
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'event_id', 'blog_id', 'timing', 'action', 'context', 'source_url' ), array_keys( $schema['properties'] ) );
		$this->assertArrayNotHasKey( 'user_id', $schema['properties'] );
	}

	/**
	 * The closed payload, with and without context, is accepted and stored as-is.
	 */
	public function test_closed_payload_is_recorded(): void {
		$ability = wp_get_ability( 'extrachill/track-attendance-login-prompted' );
		$input   = $this->payload() + array( 'source_url' => 'https://localhost/events/show/' );

		$this->assertGreaterThan( 0, $ability->execute( $input ) );
		$hero = array(
			'context' => 'past_hero',
			'timing'  => 'past',
			'action'  => 'i_was_there',
		);
		$this->assertGreaterThan( 0, $ability->execute( array_merge( $input, $hero ) ) );

		$rows = $this->event_rows( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED );
		$this->assertCount( 2, $rows );
		$first = $this->event_data( $rows[0] );
		unset( $first['is_bot'] );
		$this->assertSame( $this->payload(), $first );
		$second = $this->event_data( $rows[1] );
		$this->assertSame( 'past_hero', $second['context'] );
		$this->assertArrayNotHasKey( 'user_id', $second );
	}

	/**
	 * Extra keys, user ids, open values, and foreign blogs are rejected.
	 *
	 * @dataProvider invalid_payload_provider
	 *
	 * @param array $overrides Payload changes.
	 * @param array $remove    Keys to drop.
	 */
	public function test_validation_rejects_non_closed_payloads( array $overrides, array $remove = array() ): void {
		$data = $this->payload( $overrides );
		foreach ( $remove as $key ) {
			unset( $data[ $key ] );
		}

		$result = extrachill_analytics_validate_public_event_data( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, $data );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_event_field', $result->get_error_code() );
	}

	/**
	 * Invalid payload variants.
	 *
	 * @return array<string, array>
	 */
	public function invalid_payload_provider(): array {
		return array(
			'user id'         => array( array( 'user_id' => 5 ) ),
			'extra key'       => array( array( 'email' => 'reader@example.test' ) ),
			'unknown timing'  => array( array( 'timing' => 'someday' ) ),
			'unknown action'  => array( array( 'action' => 'maybe' ) ),
			'unknown context' => array( array( 'context' => 'homepage' ) ),
			'string event id' => array( array( 'event_id' => '42' ) ),
			'zero event id'   => array( array( 'event_id' => 0 ) ),
			'foreign blog'    => array( array( 'blog_id' => 999 ) ),
			'missing action'  => array( array(), array( 'action' ) ),
			'missing event'   => array( array(), array( 'event_id' ) ),
		);
	}

	/**
	 * A user id smuggled through the generic event ability never persists.
	 */
	public function test_generic_write_with_user_id_is_rejected(): void {
		$result = extrachill_analytics_ability_track_event(
			array(
				'event_type' => EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED,
				'event_data' => $this->payload( array( 'user_id' => 5 ) ),
				'source_url' => 'https://localhost/events/show/',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 0, $this->event_count( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED ) );
	}
}
