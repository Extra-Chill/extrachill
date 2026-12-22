<?php
/**
 * In-memory `agents/dispatch-message` stand-in for the fatal alarm tests.
 *
 * Records every dispatch input and, like the real ability, rejects input that
 * lacks a field its schema requires. Valid input is answered per channel: a channel listed in
 * `$sent_channels` reports `sent: true`, one listed in `$error_channels`
 * returns a WP_Error, anything else reports `sent: false`. Used by
 * FatalRateAlarmDeliveryTest through the evaluator's dispatcher parameter.
 *
 * @package ExtraChill\Analytics
 */

/**
 * Fake dispatch-message ability with per-channel outcomes.
 */
final class Extrachill_Analytics_Fake_Dispatch_Message_Ability {

	/**
	 * Input schema, mirroring the installed Agents API contract.
	 *
	 * @var array<string, mixed>
	 */
	public $input_schema = array(
		'type'       => 'object',
		'required'   => array( 'connector', 'recipient', 'message' ),
		'properties' => array(
			'connector' => array( 'type' => 'string' ),
			'recipient' => array( 'type' => 'string' ),
			'message'   => array( 'type' => 'string' ),
			'metadata'  => array( 'type' => 'object' ),
		),
	);

	/**
	 * Every input passed to execute(), in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public $requests = array();

	/**
	 * Channels that report a successful send.
	 *
	 * @var string[]
	 */
	public $sent_channels = array();

	/**
	 * Channels that fail with a WP_Error.
	 *
	 * @var string[]
	 */
	public $error_channels = array();

	/**
	 * Optional per-signature override: signatures listed here never send.
	 *
	 * @var string[]
	 */
	public $undeliverable_signatures = array();

	/**
	 * Channels that throw.
	 *
	 * @var string[]
	 */
	public $throwing_channels = array();

	/**
	 * Switch to the contract before Agents API 0.26, which named the field `channel`.
	 */
	public function use_legacy_schema(): void {
		$this->input_schema['required']              = array( 'channel', 'recipient', 'message' );
		$this->input_schema['properties']['channel'] = array( 'type' => 'string' );
		unset( $this->input_schema['properties']['connector'] );
	}

	/**
	 * Input schema, as WP_Ability exposes it.
	 *
	 * @return array<string, mixed>
	 */
	public function get_input_schema() {
		return $this->input_schema;
	}

	/**
	 * Record a dispatch and answer according to the configured channel outcome.
	 *
	 * @param array $input Canonical dispatch-message input.
	 * @return array|WP_Error Dispatch response.
	 * @throws RuntimeException For a channel listed in `$throwing_channels`.
	 */
	public function execute( $input ) {
		$this->requests[] = $input;

		foreach ( $this->input_schema['required'] as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				return new WP_Error( 'ability_invalid_input', $field . ' is a required property of input.' );
			}
		}

		$channel = $this->channel_of( $input );
		if ( in_array( $channel, $this->throwing_channels, true ) ) {
			throw new RuntimeException( 'Transport crashed.' );
		}

		if ( in_array( $channel, $this->error_channels, true ) ) {
			return new WP_Error( 'dispatch_failed', 'Channel unavailable.' );
		}

		$signature = $input['metadata']['signature'] ?? '';
		if ( in_array( $signature, $this->undeliverable_signatures, true ) ) {
			return array( 'sent' => false );
		}

		return array( 'sent' => in_array( $channel, $this->sent_channels, true ) );
	}

	/**
	 * Channels used, in order.
	 *
	 * @return string[]
	 */
	public function channels() {
		return array_map( array( $this, 'channel_of' ), $this->requests );
	}

	/**
	 * Channel named by an input, under whichever field the schema declares.
	 *
	 * @param array $input Dispatch input.
	 * @return string
	 */
	private function channel_of( $input ) {
		$field = isset( $this->input_schema['properties']['channel'] ) ? 'channel' : 'connector';
		return (string) ( $input[ $field ] ?? '' );
	}
}
