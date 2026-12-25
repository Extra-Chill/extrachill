<?php
/**
 * Shop's outbound ticket requests against WordPress core's ability run
 * controller and the abilities Events and Booking register.
 *
 * @package ExtraChillShop
 */

use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Abilities\TicketSettlementAbilities;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class TicketServiceContractTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
		tear_down as tear_down_shop;
	}

	/** @var string[] Abilities registered before the test. */
	private array $registered;

	private bool $added_category = false;

	/** Register the owners' real abilities, as their site does. */
	public function set_up(): void {
		global $wp_current_filter;
		$this->set_up_shop();
		$this->registered = array_keys( wp_get_abilities() );
		if ( ! wp_has_ability_category( 'extrachill-events' ) ) {
			$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
			wp_register_ability_category( 'extrachill-events', array( 'label' => 'Events', 'description' => 'Events' ) );
			array_pop( $wp_current_filter );
			$this->added_category = true;
		}
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		( new TicketAbilities() )->register();
		// Registering only names its callbacks; its services need the whole Booking plugin.
		( new ReflectionClass( TicketSettlementAbilities::class ) )->newInstanceWithoutConstructor()->register();
		array_pop( $wp_current_filter );
	}

	public function tear_down(): void {
		foreach ( array_diff( array_keys( wp_get_abilities() ), $this->registered ) as $name ) {
			wp_unregister_ability( $name );
		}
		if ( $this->added_category ) {
			wp_unregister_ability_category( 'extrachill-events' );
		}
		$this->tear_down_shop();
	}

	public function test_shop_and_events_grant_the_same_nine_operations(): void {
		$sources = array_column( extrachill_shop_register_ticket_source_grants( array() ), 'method', 'route' );
		$this->assertCount( 9, extrachill_shop_ticket_service_operations() );
		$this->assertCount( 9, $sources );
		$this->assertSame( $sources, array_column( extrachill_events_ticket_target_grants(), 'method', 'route' ) );
	}

	public function test_core_accepts_every_ticket_operation_as_shop_sends_it(): void {
		$controller = new WP_REST_Abilities_V1_Run_Controller();
		$methods    = array_column( extrachill_shop_register_ticket_source_grants( array() ), 'method', 'route' );
		$sent       = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$sent ) {
				$sent[] = array( $args, $url );
				return $pre;
			},
			0,
			3
		);
		$input = array( 'order_reference' => 'cs_test' );
		foreach ( extrachill_shop_ticket_service_operations() as $operation ) {
			$ability = 'extrachill/' . $operation;
			$route   = '/wp-abilities/v1/abilities/' . $ability . '/run';
			$sent    = array();

			$this->owner_abilities[ $ability ] = static fn() => array( 'ok' => true );
			$this->assertSame( array( 'ok' => true ), extrachill_shop_execute_ticket_owner_ability( $operation, $input ), $ability );

			$this->assertCount( 1, $sent, $ability );
			list( $args, $url ) = $sent[0];
			$annotations        = wp_get_ability( $ability )->get_meta()['annotations'];
			$this->assertTrue( $controller->validate_request_method( $args['method'], $annotations ), $ability );
			$this->assertSame( $methods[ $route ], $args['method'], $ability );
			$this->assertSame( 'events.extrachill.com', $args['headers']['Host'], $ability );
			$this->assertSame( '/wp-json' . $route, wp_parse_url( $url, PHP_URL_PATH ), $ability );
			$this->assertNotEmpty( $args['headers'][ ec_cross_site_service_assertion_headers()['signature'] ] ?? '', $ability . ' is signed.' );

			// Input goes in the body of a POST, and in the query of anything else.
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$body = json_decode( (string) ( $args['body'] ?? '' ), true );
			$this->assertSame( 'POST' === $args['method'] ? $input : null, $body['input'] ?? null, $ability );
			$this->assertSame( 'POST' === $args['method'] ? null : $input, $query['input'] ?? null, $ability );
		}
	}
}
