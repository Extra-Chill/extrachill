<?php
/**
 * Continuation tests using the production Seller Agreement gate.
 *
 * @package ExtraChillMcp
 */

use ExtraChillMcp\Server\AbilityCallTool;
use WP\MCP\Core\McpRequestContext;
use WP\MCP\Domain\Tools\McpInputRequired;
use WP\MCP\Domain\Tools\McpToolCallContext;
use WP\McpSchema\Schemas;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

final class AbilityCallConfirmationTest extends WP_UnitTestCase {
	private const SELLER = array(
		'type' => 'artist',
		'id'   => 12186,
	);
	private const INPUT  = array(
		'name'       => 'extrachill/shop-stripe-onboarding-link',
		'parameters' => array(
			'seller'                  => self::SELLER,
			'accept_seller_agreement' => true,
		),
	);

	public function set_up(): void {
		parent::set_up();
		$plugins = dirname( __DIR__, 2 );
		require_once $plugins . '/extrachill-network/inc/core/human-confirmation.php';
		require_once $plugins . '/extrachill-shop/inc/core/commerce-state.php';
		require_once $plugins . '/extrachill-shop/inc/core/legal-documents.php';
		require_once $plugins . '/extrachill-shop/inc/abilities/shop-stripe-onboarding-link.php';
		wp_set_current_user( self::factory()->user->create() );
	}

	private function call_tool( ?string $state = null, ?array $answer = null, bool $forms = true, array $input = self::INPUT, string $client = 'fixture-client' ) {
		$request = new McpRequestContext(
			Schemas::create()->forVersion( Schemas::V2026_07_28 ),
			$forms ? (object) array( 'elicitation' => (object) array( 'form' => new stdClass() ) ) : new stdClass(),
			null,
			'http'
		);
		$answers = $answer ? (object) array( 'confirm' => (object) $answer ) : new stdClass();
		return AbilityCallTool::dispatch(
			$input,
			new McpToolCallContext( $request, $answers, $state, null !== $state || null !== $answer ),
			static fn ( array $args ) => extrachill_shop_ability_stripe_onboarding_link( $args['parameters'] ),
			'extrachill-ability-call',
			static fn () => $client
		);
	}

	public function test_accept_records_provenance_and_state_cannot_be_replayed(): void {
		$challenge = $this->call_tool();
		$this->assertInstanceOf( McpInputRequired::class, $challenge );
		$form = $challenge->input_requests()['confirm'];
		$this->assertSame( 'elicitation/create', $form['method'] );
		$this->assertSame( array( 'accept' ), $form['params']['requestedSchema']['required'] );
		foreach ( array( 'Seller Agreement', '2026-11-14', 'https://extrachill.com/seller-agreement/', '12186' ) as $text ) {
			$this->assertStringContainsString( $text, $form['params']['message'] );
		}

		$answer = array(
			'action'  => 'accept',
			'content' => array( 'accept' => true ),
		);
		$state  = $challenge->request_state();
		$this->assertSame( 'invalid_confirmation_state', $this->call_tool( $state, $answer, true, self::INPUT, 'different-client' )->get_error_code() );
		$other = self::INPUT;
		++$other['parameters']['seller']['id'];
		$this->assertSame( 'invalid_confirmation_state', $this->call_tool( $state, $answer, true, $other )->get_error_code() );
		$this->assertFalse( extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() ) );

		// Stripe need not be loaded for acceptance to persist before onboarding.
		$this->call_tool( $state, $answer );
		$record = extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() );
		$this->assertSame( 'mcp_elicitation', $record['channel'] );
		$this->assertSame( get_current_user_id(), $record['user_id'] );
		$this->assertSame( '2026-11-14', $record['version'] );
		$this->assertEqualsWithDelta( time(), strtotime( $record['accepted_at'] ), 5 );
		$this->assertNotEmpty( $record['confirmation_reference'] );
		$this->assertSame( 'invalid_confirmation_state', $this->call_tool( $state, $answer )->get_error_code() );
	}

	public function test_decline_cancel_and_false_consume_state_without_accepting(): void {
		foreach ( array(
			'decline' => 'human_confirmation_declined',
			'cancel'  => 'human_confirmation_cancelled',
			'accept'  => 'human_confirmation_declined',
		) as $action => $code ) {
			$state  = $this->call_tool()->request_state();
			$answer = array( 'action' => $action );
			if ( 'accept' === $action ) {
				$answer['content'] = array( 'accept' => false );
			}
			$this->assertSame( $code, $this->call_tool( $state, $answer )->get_error_code() );
			$this->assertSame( 'invalid_confirmation_state', $this->call_tool( $state, $answer )->get_error_code() );
			$this->assertFalse( extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() ) );
		}
	}

	public function test_expired_state_and_changed_agreement_record_nothing(): void {
		$state  = $this->call_tool()->request_state();
		$answer = array(
			'action'  => 'accept',
			'content' => array( 'accept' => true ),
		);
		ec_human_confirmation_on_storage_site(
			static function () use ( $state ) {
				$key = '_ec_confirmation_' . $state;
				update_option( $key, array( 'expires' => time() - 1 ) + get_option( $key ) );
			}
		);
		$this->assertSame( 'invalid_confirmation_state', $this->call_tool( $state, $answer )->get_error_code() );

		$state          = $this->call_tool()->request_state();
		$change_version = static function ( array $documents ): array {
			$documents['seller_agreement']['version'] = 'new-version';
			return $documents;
		};
		add_filter( 'extrachill_shop_legal_documents', $change_version );
		try {
			$this->assertSame( 'seller_agreement_required', $this->call_tool( $state, $answer )->get_error_code() );
			$this->assertFalse( extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() ) );
		} finally {
			remove_filter( 'extrachill_shop_legal_documents', $change_version );
		}
	}

	public function test_wire_projects_form_and_accept_continuation(): void {
		$tool    = \WP\MCP\Domain\Tools\McpTool::fromArray(
			array(
				'name'       => 'confirmation-fixture',
				'permission' => '__return_true',
				'handler'    => static fn ( array $args, McpToolCallContext $context ) => AbilityCallTool::dispatch(
					$args,
					$context,
					static fn ( array $input ) => extrachill_shop_ability_stripe_onboarding_link( $input['parameters'] ),
					'confirmation-fixture',
					static fn () => 'fixture-client'
				),
			)
		);
		$server  = new \WP\MCP\Core\McpServer( 'fixture', 'fixture/v1', 'mcp', 'Fixture', 'Fixture', '1.0', array(), null, null, array( $tool ) );
		$factory = new \WP\MCP\Core\McpTransportFactory( $server );
		$http    = new \WP\MCP\Transport\HttpTransport( $factory->create_transport_context() );
		$post    = function ( array $extra ) use ( $http ): array {
			$request = new WP_REST_Request( 'POST', '/fixture/v1/mcp' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_header( 'Mcp-Method', 'tools/call' );
			$request->set_header( 'Mcp-Name', 'confirmation-fixture' );
			$request->set_header( 'MCP-Protocol-Version', Schemas::V2026_07_28 );
			$request->set_body(
				wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'tools/call',
						'params'  => $extra + array(
							'name'      => 'confirmation-fixture',
							'arguments' => self::INPUT,
							'_meta'     => array(
								'io.modelcontextprotocol/protocolVersion'     => Schemas::V2026_07_28,
								'io.modelcontextprotocol/clientCapabilities' => array( 'elicitation' => array( 'form' => new stdClass() ) ),
							),
						),
					)
				)
			);
			$response = $http->handle_request( $request );
			$json     = wp_json_encode( $response->get_data() );
			$this->assertSame( 200, $response->get_status(), $json );
			return json_decode( $json, true )['result'];
		};

		$initial = $post( array() );
		$this->assertSame( 'input_required', $initial['resultType'], wp_json_encode( $initial ) );
		$this->assertSame( 'elicitation/create', $initial['inputRequests']['confirm']['method'] );
		$this->assertFalse( extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() ) );
		$final = $post(
			array(
				'requestState'   => $initial['requestState'],
				'inputResponses' => array(
					'confirm' => array(
						'action'  => 'accept',
						'content' => array( 'accept' => true ),
					),
				),
			)
		);
		$this->assertSame( 'complete', $final['resultType'] );
		$this->assertSame( 'mcp_elicitation', extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() )['channel'] );
	}

	public function test_client_without_elicitation_cannot_assert_acceptance(): void {
		$error = $this->call_tool( null, null, false );
		$this->assertSame( 'seller_agreement_required', $error->get_error_code() );
		$this->assertStringContainsString( 'Payments tab', $error->get_error_message() );
		$this->assertFalse( extrachill_shop_get_seller_agreement_acceptance( self::SELLER, get_current_user_id() ) );
	}
}
