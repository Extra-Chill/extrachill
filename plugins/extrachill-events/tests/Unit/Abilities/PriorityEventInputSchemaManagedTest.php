<?php
/**
 * Real-registry input validation for priority event abilities (extrachill#2187).
 *
 * `extrachill/set-priority-event` rejected a numeric event with
 * "input[event] is not of type string". Both priority abilities accept an
 * integer ID, a numeric string, or a slug.
 *
 * @package ExtraChillEvents\Tests
 */

/** Covers schema acceptance of integer and string event references. */
final class PriorityEventInputSchemaManagedTest extends WP_UnitTestCase {

	/** Integer, numeric-string, and slug references validate for set-priority-event. */
	public function test_set_priority_event_accepts_integer_and_string(): void {
		foreach ( array( 42, '42', 'some-event-slug' ) as $event ) {
			$this->assertTrue( $this->validate( 'extrachill/set-priority-event', array( 'event' => $event ) ) );
		}
		$this->assertWPError( $this->validate( 'extrachill/set-priority-event', array( 'event' => array( 42 ) ) ) );
	}

	/** Integer and string references validate for grant-event-priority-boost. */
	public function test_grant_priority_boost_accepts_integer_and_string(): void {
		foreach ( array( 42, '42', 'some-event-slug' ) as $event ) {
			$input = array(
				'event'              => $event,
				'external_reference' => 'order:2187',
				'idempotency_key'    => 'key-2187',
			);
			$this->assertTrue( $this->validate( 'extrachill/grant-event-priority-boost', $input ) );
		}
	}

	/**
	 * Validate input the way WP_Ability::validate_input() does.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Ability input.
	 * @return true|WP_Error
	 */
	private function validate( string $name, array $input ) {
		$ability = wp_get_ability( $name );
		$this->assertInstanceOf( WP_Ability::class, $ability, $name . ' must be registered.' );

		return rest_validate_value_from_schema( $input, $ability->get_input_schema(), 'input' );
	}
}
