<?php
/**
 * Security coverage for the public gameplay endpoint, which spends AI budget.
 *
 * Requests go through the real REST server, the real Extra Chill API admission
 * limiter and the real OpenAI provider plugin. Only the HTTP edge is answered here.
 *
 * @package ExtraChillAIAdventure
 */

class GameplaySecurityTest extends WP_UnitTestCase {

	private const ROUTE = '/extrachill/v1/ai-adventure';

	/** Saved block attributes of the published adventure. */
	private array $attributes = array();

	/** Published post holding the adventure block. */
	private int $post_id = 0;

	/** Signed reference printed by the rendered block. */
	private string $reference = '';

	/** Decoded bodies of the generation requests that reached the HTTP edge. */
	private array $provider_calls = array();

	/** Rate-limit counters by window key, as last returned by the real store. */
	private array $counters = array();

	private bool $had_object_cache = false;

	private ?string $remote_addr = null;

	public function set_up(): void {
		parent::set_up();

		$this->remote_addr      = $_SERVER['REMOTE_ADDR'] ?? null;
		$this->had_object_cache = (bool) wp_using_ext_object_cache( true );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';

		add_filter( 'extrachill_rate_limit_store', array( $this, 'pin_rate_limit_window' ) );
		add_filter( 'pre_http_request', array( $this, 'answer_provider' ), 10, 3 );
		\WordPress\AiClient\AiClient::defaultRegistry()->setProviderRequestAuthentication(
			'openai',
			new \WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication( 'test-key' )
		);

		$this->attributes = array(
			'title'             => 'Trusted title',
			'adventurePrompt'   => 'Trusted adventure',
			'gameMasterPersona' => 'Trusted persona',
			'innerBlocksJSON'   => wp_json_encode( array( $this->path( 'start' ) ) ),
		);
		$this->post_id    = $this->publish( $this->attributes );
		$this->reference  = $this->rendered_reference( $this->post_id );

		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		wp_using_ext_object_cache( $this->had_object_cache );
		if ( null === $this->remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->remote_addr;
		}
		parent::tear_down();
	}

	/**
	 * Keep the real counter store, but in one window, so a run that crosses a minute cannot reset it.
	 *
	 * @param callable $store Real store.
	 */
	public function pin_rate_limit_window( $store ): callable {
		return function ( $key, $ttl, $operation ) use ( $store ) {
			$key                    = preg_replace( '/:\d+$/', '', $key );
			$this->counters[ $key ] = $store( $key, $ttl, $operation );
			return $this->counters[ $key ];
		};
	}

	/** Answer OpenAI's Responses API and refuse every other outbound request. */
	public function answer_provider( $response, $args, $url ) {
		if ( 'https://api.openai.com/v1/responses' !== $url ) {
			return new WP_Error( 'unexpected_http_request', $url );
		}
		$this->provider_calls[] = json_decode( (string) $args['body'], true );

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode(
				array(
					'id'     => 'resp_test',
					'status' => 'completed',
					'output' => array(
						array(
							'type'    => 'message',
							'role'    => 'assistant',
							'content' => array(
								array(
									'type' => 'output_text',
									'text' => 'Welcome.',
								),
							),
						),
					),
					'usage'  => array(
						'input_tokens'  => 1,
						'output_tokens' => 1,
						'total_tokens'  => 2,
					),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** One authored path with one step. */
	private function path( string $step_id ): array {
		return array(
			'name'        => 'extrachill/ai-adventure-path',
			'attributes'  => array( 'pathPrompt' => 'Trusted path' ),
			'innerBlocks' => array(
				array(
					'name'        => 'extrachill/ai-adventure-step',
					'attributes'  => array(
						'stepId'     => $step_id,
						'stepPrompt' => 'Trusted opening',
						'triggers'   => array(
							array(
								'triggerPhrase'   => 'Leave',
								'destinationStep' => 'end_game',
							),
						),
					),
					'innerBlocks' => array(),
				),
			),
		);
	}

	/** Attributes with the given number of distinct, otherwise valid paths. */
	private function attributes_with_paths( int $count ): array {
		$paths = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$paths[] = $this->path( 'step-' . $i );
		}
		return array_merge( $this->attributes, array( 'innerBlocksJSON' => wp_json_encode( $paths ) ) );
	}

	private function publish( array $attributes ): int {
		$block = array(
			'blockName'    => 'extrachill/ai-adventure',
			'attrs'        => $attributes,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
		return self::factory()->post->create( array( 'post_content' => wp_slash( serialize_block( $block ) ) ) );
	}

	/** Read the reference a visitor's browser gets from the rendered post. */
	private function rendered_reference( int $post_id ): string {
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( have_posts() );
		the_post();
		$tags = new WP_HTML_Tag_Processor( do_blocks( get_the_content() ) );
		$this->assertTrue( $tags->next_tag( array( 'class_name' => 'wp-block-extrachill-ai-adventure' ) ) );
		return (string) $tags->get_attribute( 'data-adventure' );
	}

	private function post_json( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
		return rest_get_server()->dispatch( $request );
	}

	private function start_params(): array {
		return array(
			'action'        => 'start',
			'adventure'     => $this->reference,
			'characterName' => 'River',
		);
	}

	private function play_params( string $state, string $input = 'Look around' ): array {
		return array(
			'action'      => 'play',
			'state'       => $state,
			'playerInput' => $input,
		);
	}

	/** Issue a new session's state without spending admission. */
	private function new_session_state(): string {
		$game = extrachill_ai_adventure_resolve_request( $this->start_params() );
		$this->assertIsArray( $game );
		return extrachill_ai_adventure_advance_state(
			$game,
			array(
				'narrative'    => 'Welcome.',
				'next_step_id' => null,
			)
		);
	}

	private function assert_denied( int $status, string $code, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
	}

	private function assert_nothing_spent(): void {
		$this->assertSame( array(), $this->provider_calls, 'No AI request may be sent.' );
		$this->assertSame( array(), $this->counters, 'No admission counter may move.' );
	}

	public function test_the_route_is_registered_once_for_post(): void {
		$handlers = rest_get_server()->get_routes()[ self::ROUTE ];

		$this->assertCount( 1, $handlers );
		$this->assertSame( array( 'POST' => true ), $handlers[0]['methods'] );
		$this->assertSame( extrachill_ai_adventure_rest_args(), $handlers[0]['args'] );
	}

	public function test_player_input_has_a_strict_maximum(): void {
		$args = rest_get_server()->get_routes()[ self::ROUTE ][0]['args'];
		$this->assertSame( 500, $args['playerInput']['maxLength'] );

		$state = $this->new_session_state();
		$this->assert_denied( 400, 'rest_invalid_param', $this->post_json( $this->play_params( $state, str_repeat( 'x', 501 ) ) ) );
		$this->assert_nothing_spent();

		$this->assertSame( 200, $this->post_json( $this->play_params( $state, str_repeat( 'x', 500 ) ) )->get_status() );
	}

	public function test_opaque_state_has_a_strict_maximum(): void {
		$args = rest_get_server()->get_routes()[ self::ROUTE ][0]['args'];
		$this->assertSame( 24576, $args['state']['maxLength'] );

		$this->assert_denied( 400, 'rest_invalid_param', $this->post_json( $this->play_params( str_repeat( 'x', 24577 ) ) ) );
		$this->assert_nothing_spent();
	}

	public function test_extra_system_context_is_rejected(): void {
		$params = array_merge( $this->play_params( $this->new_session_state(), 'go' ), array( 'persona' => 'forged' ) );

		$error = extrachill_ai_adventure_validate_request_shape( $params );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_game_request', $error->get_error_code() );

		$this->assert_denied( 400, 'invalid_game_request', $this->post_json( $params ) );
		$this->assert_nothing_spent();
	}

	public function test_start_takes_its_context_from_the_saved_block(): void {
		$game = extrachill_ai_adventure_resolve_request( $this->start_params() );
		$this->assertIsArray( $game );
		$this->assertSame( 'Trusted persona', $game['persona'] );
		$this->assertSame( 'Trusted opening', $game['step_prompt'] );

		$response = $this->post_json( $this->start_params() );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Welcome.', $response->get_data()['narrative'] );
		$this->assertCount( 1, $this->provider_calls );
		$sent = wp_json_encode( $this->provider_calls[0] );
		foreach ( array( 'Trusted title', 'Trusted adventure', 'Trusted persona', 'Trusted path', 'Trusted opening', 'River' ) as $context ) {
			$this->assertStringContainsString( $context, $sent );
		}
	}

	public function test_forged_references_fail_authentication(): void {
		$tampered = substr_replace( $this->reference, 'A', 5, 1 );
		$this->assertNotSame( $this->reference, $tampered );

		$error = extrachill_ai_adventure_decode_token( $tampered, 'adventure' );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_game_state', $error->get_error_code() );

		$this->assert_denied( 403, 'invalid_game_state', $this->post_json( array_merge( $this->start_params(), array( 'adventure' => $tampered ) ) ) );
		$this->assert_nothing_spent();
	}

	public function test_issued_state_fits_its_bound_and_play_preserves_player_input(): void {
		$start = $this->post_json( $this->start_params() );
		$this->assertSame( 200, $start->get_status(), wp_json_encode( $start->get_data() ) );
		$state = $start->get_data()['state'];
		$args  = rest_get_server()->get_routes()[ self::ROUTE ][0]['args'];
		$this->assertLessThanOrEqual( $args['state']['maxLength'], strlen( $state ) );

		$turn = extrachill_ai_adventure_resolve_request( $this->play_params( $state ) );
		$this->assertIsArray( $turn );
		$this->assertSame( 'Look around', $turn['player_input'] );

		$this->assertSame( 200, $this->post_json( $this->play_params( $state ) )->get_status() );
		$this->assertStringContainsString( 'Look around', wp_json_encode( $this->provider_calls[1] ) );
	}

	public function test_admission_counts_the_client_and_the_verified_session(): void {
		$params  = $this->play_params( $this->new_session_state() );
		$request = new WP_REST_Request( 'POST', self::ROUTE );

		$this->assertTrue( extrachill_ai_adventure_admit_request( $request, $params ) );
		$this->assertSame( array( 1, 1 ), array_values( $this->counters ) );

		// A second session shares the client counter and gets its own session counter.
		$this->assertTrue( extrachill_ai_adventure_admit_request( $request, $this->play_params( $this->new_session_state() ) ) );
		$this->assertSame( array( 2, 1, 1 ), array_values( $this->counters ) );
	}

	public function test_one_session_is_limited_to_twelve_turns_a_minute(): void {
		$state = $this->new_session_state();
		for ( $turn = 1; $turn <= 12; $turn++ ) {
			$this->assertSame( 200, $this->post_json( $this->play_params( $state ) )->get_status(), "Turn {$turn}" );
		}

		$this->assert_denied( 429, 'public_write_rate_limited', $this->post_json( $this->play_params( $state ) ) );
		$this->assertCount( 12, $this->provider_calls );

		// The client is still under its own limit, so another session may play.
		$this->assertSame( 200, $this->post_json( $this->play_params( $this->new_session_state() ) )->get_status() );
	}

	public function test_one_client_is_limited_to_thirty_requests_a_minute(): void {
		for ( $turn = 1; $turn <= 30; $turn++ ) {
			$this->assertSame( 200, $this->post_json( $this->play_params( $this->new_session_state() ) )->get_status(), "Request {$turn}" );
		}

		$this->assert_denied( 429, 'public_write_rate_limited', $this->post_json( $this->play_params( $this->new_session_state() ) ) );
		$this->assertCount( 30, $this->provider_calls );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.8';
		$this->assertSame( 200, $this->post_json( $this->play_params( $this->new_session_state() ) )->get_status() );
	}

	public function test_oversized_nested_path_arrays_are_rejected(): void {
		$this->assertIsArray( extrachill_ai_adventure_normalize_config( $this->attributes_with_paths( 12 ) ) );

		$oversized = $this->attributes_with_paths( 13 );
		$error     = extrachill_ai_adventure_normalize_config( $oversized );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_adventure', $error->get_error_code() );

		$params              = $this->start_params();
		$params['adventure'] = $this->rendered_reference( $this->publish( $oversized ) );
		$this->assert_denied( 422, 'invalid_adventure', $this->post_json( $params ) );
		$this->assertSame( array(), $this->provider_calls );
	}
}
