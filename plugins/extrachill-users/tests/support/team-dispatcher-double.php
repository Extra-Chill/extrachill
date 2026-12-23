<?php
/**
 * Test double for the agents/dispatch-message ability.
 *
 * @package ExtraChill\Users
 */

/**
 * Records dispatch inputs and answers per channel.
 */
final class EC_Users_Fake_Team_Dispatcher {
	/**
	 * Inputs received.
	 *
	 * @var array[]
	 */
	public $requests = array();

	/**
	 * Channels that report a successful send.
	 *
	 * @var string[]
	 */
	public $delivers = array();

	/**
	 * Input field that names the channel.
	 *
	 * @var string
	 */
	public $field = 'connector';

	/**
	 * Called with each input while it is being dispatched.
	 *
	 * @var callable|null
	 */
	public $during;

	/**
	 * Mirror WP_Ability::get_input_schema().
	 *
	 * @return array
	 */
	public function get_input_schema() {
		$text = array( 'type' => 'string' );
		return array(
			'required'   => array( $this->field, 'recipient', 'message' ),
			'properties' => array(
				$this->field => $text,
				'recipient'  => $text,
				'message'    => $text,
			),
		);
	}

	/**
	 * Record a dispatch. Like the ability, reject input without a required field.
	 *
	 * @param array $input Dispatch input.
	 * @return array|WP_Error
	 */
	public function execute( $input ) {
		foreach ( $this->get_input_schema()['required'] as $name ) {
			if ( ! is_string( $input[ $name ] ?? null ) || '' === $input[ $name ] ) {
				return new WP_Error( 'ability_invalid_input', $name . ' is a required property of input.' );
			}
		}

		$this->requests[] = $input;
		if ( $this->during ) {
			( $this->during )( $input );
		}
		return in_array( $input[ $this->field ], $this->delivers, true )
			? array( 'sent' => true )
			: new WP_Error( 'dispatch_failed', 'Unavailable.' );
	}
}
