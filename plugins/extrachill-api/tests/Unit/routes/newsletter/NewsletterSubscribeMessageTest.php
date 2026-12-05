<?php
/**
 * Single public newsletter signups get reader-facing messages (#2282).
 *
 * The subscribe route serves both one-email public forms and admin bulk
 * imports. Public single signups get a plain sentence keyed by the subscribe
 * ability's status; bulk submissions keep the count message.
 *
 * @package ExtraChill\API\Tests
 */

/** Exercises the subscribe handler against a stand-in subscribe ability. */
class Newsletter_Subscribe_Message_Test extends WP_UnitTestCase {

	/** @var array|WP_Error Result the stand-in ability returns. */
	private $ability_result = array();

	public function set_up() {
		parent::set_up();
		$this->unregister_ability();
		$this->register_subscribe_ability();
	}

	public function tear_down() {
		$this->unregister_ability();
		if ( isset( wp_get_ability_categories()['test'] ) ) {
			wp_unregister_ability_category( 'test' );
		}
		parent::tear_down();
	}

	/** @return array<string, array{0: array|WP_Error, 1: bool, 2: string}> */
	public function single_signup_provider() {
		return array(
			'subscribed'         => array(
				array(
					'success' => true,
					'status'  => 'subscribed',
					'message' => 'Successfully subscribed',
				),
				true,
				"You're subscribed. Thanks for signing up!",
			),
			'already subscribed' => array(
				array(
					'success' => false,
					'status'  => 'already_subscribed',
					'message' => 'Already subscribed',
				),
				true,
				"You're already subscribed. Thanks for reading!",
			),
			'invalid'            => array(
				array(
					'success' => false,
					'status'  => 'invalid',
					'message' => 'Invalid email address',
				),
				false,
				'Please enter a valid email address.',
			),
			'failed'             => array(
				array(
					'success' => false,
					'status'  => 'failed',
					'message' => 'Sendy said no',
				),
				false,
				"We couldn't sign you up right now. Please try again in a moment.",
			),
			'wp error'           => array(
				new WP_Error( 'sendy_down', 'Sendy unreachable' ),
				false,
				"We couldn't sign you up right now. Please try again in a moment.",
			),
		);
	}

	/**
	 * @dataProvider single_signup_provider
	 *
	 * @param array|WP_Error $result           Ability result.
	 * @param bool           $expected_success Expected success flag.
	 * @param string         $expected_message Expected reader-facing message.
	 */
	public function test_single_public_signup_message( $result, $expected_success, $expected_message ) {
		$this->ability_result = $result;

		$data = $this->call_handler( array( array( 'email' => 'listener@example.com' ) ) );

		$this->assertSame( $expected_message, $data['message'] );
		$this->assertSame( $expected_success, $data['success'] );
		$this->assertArrayHasKey( 'subscribed', $data );
		$this->assertArrayHasKey( 'already_subscribed', $data );
		$this->assertArrayHasKey( 'failed', $data );
		$this->assertArrayHasKey( 'errors', $data );
	}

	public function test_multiple_emails_keep_count_message() {
		$this->ability_result = array(
			'success' => true,
			'status'  => 'subscribed',
		);

		$data = $this->call_handler(
			array(
				array( 'email' => 'one@example.com' ),
				array( 'email' => 'two@example.com' ),
			)
		);

		$this->assertSame( 'Processed 2 emails: 2 subscribed, 0 already subscribed, 0 failed', $data['message'] );
	}

	public function test_admin_single_email_keeps_count_message() {
		$this->ability_result = array(
			'success' => true,
			'status'  => 'subscribed',
		);

		$data = $this->call_handler( array( array( 'email' => 'one@example.com' ) ), array( 'list_id' => 'abc123' ) );

		$this->assertSame( 'Processed 1 emails: 1 subscribed, 0 already subscribed, 0 failed', $data['message'] );
	}

	/**
	 * @param array<int, array<string, string>> $emails Email entries.
	 * @param array<string, string>             $params Extra params.
	 * @return array<string, mixed>
	 */
	private function call_handler( array $emails, array $params = array( 'context' => 'homepage' ) ) {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/newsletter/subscribe' );
		$request->set_param( 'emails', $emails );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = extrachill_api_newsletter_subscribe_handler( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		return $response->get_data();
	}

	private function unregister_ability() {
		if ( isset( wp_get_abilities()['extrachill/subscribe'] ) ) {
			wp_unregister_ability( 'extrachill/subscribe' );
		}
	}

	private function register_subscribe_ability() {
		$test = $this;
		if ( ! isset( wp_get_ability_categories()['test'] ) ) {
			WP_Ability_Categories_Registry::get_instance()->register(
				'test',
				array(
					'label'       => 'Test',
					'description' => 'Test-only ability contracts.',
				)
			);
		}

		WP_Abilities_Registry::get_instance()->register(
			'extrachill/subscribe',
			array(
				'label'               => 'Test subscribe',
				'description'         => 'Stand-in for the extrachill-newsletter subscribe ability.',
				'category'            => 'test',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => static function () use ( $test ) {
					return $test->ability_result();
				},
			)
		);
	}

	/** @return array|WP_Error */
	public function ability_result() {
		return $this->ability_result;
	}
}
