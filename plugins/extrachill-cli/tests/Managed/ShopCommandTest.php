<?php
/**
 * `wp extrachill shop` commands: their input to the Shop's abilities and what they print.
 *
 * The Shop plugin needs WooCommerce, which the sandbox does not run, so its abilities
 * are registered here with the Shop's own input schemas.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Shop\BoostCommand;
use ExtraChill\CLI\Commands\Shop\FeesCommand;
use ExtraChill\CLI\Commands\Shop\OrderCommand;
use ExtraChill\CLI\Commands\Shop\OrdersCommand;
use ExtraChill\CLI\Commands\Shop\SellerCommand;
use ExtraChill\CLI\Commands\Shop\SellersCommand;
use ExtraChill\CLI\Commands\Shop\WebhookCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class ShopCommandTest extends CommandTestCase {
	use TestAbilities;

	private const ID = array(
		'type'    => 'integer',
		'minimum' => 1,
	);

	private const SELLER = array(
		'type'                 => 'object',
		'properties'           => array(
			'type' => array(
				'type' => 'string',
				'enum' => array( 'artist', 'venue', 'promoter' ),
			),
			'id'   => self::ID,
		),
		'required'             => array( 'type', 'id' ),
		'additionalProperties' => false,
	);

	/** An order sold by an artist. */
	private const ORDER = array(
		'id'             => 55,
		'seller'         => array(
			'type' => 'artist',
			'id'   => 12,
		),
		'total'          => 30.0,
		'currency'       => 'USD',
		'total_refunded' => 0,
		'items'          => array(
			array(
				'item_id'        => 1,
				'priority_boost' => array(
					'event'   => 'show',
					'granted' => false,
				),
			),
		),
		'refunds'        => array(),
	);

	private const REFUND = array(
		'success'       => true,
		'order_id'      => 55,
		'refund_amount' => 30.0,
	);

	private const FEES = array(
		'scope'    => 'event',
		'event_id' => 4521,
		'seller'   => array(
			'type' => 'venue',
			'id'   => 1524,
		),
		'override' => array( 'ticket_percent' => 0.0 ),
		'global'   => array(
			'ticket_percent' => 0.0,
			'merch_percent'  => 10.0,
		),
		'resolved' => array(
			'ticket_percent' => 0.0,
			'merch_percent'  => 10.0,
		),
	);

	/** @var string[] Shop abilities this test answers for. */
	private array $answered = array();

	protected static function network_site_keys(): array {
		return array( 'shop' );
	}

	public function set_up() {
		parent::set_up();
		$this->answered = array();
		switch_to_blog( (int) ec_get_blog_id( 'shop' ) );
	}

	/** Answer for a Shop ability that takes these properties. */
	private function answer( string $name, array $properties, array $required, $result ): void {
		$this->answered[] = "extrachill/{$name}";
		$this->register_ability(
			"extrachill/{$name}",
			array(
				'type'                 => 'object',
				'properties'           => $properties,
				'required'             => $required,
				'additionalProperties' => false,
			),
			static fn() => $result
		);
	}

	private function answer_order( $order ): void {
		$this->answer( 'shop-get-order', array( 'id' => self::ID ), array( 'id' ), $order );
	}

	/** Answer for the refund of an order. */
	private function answer_refund( $order = self::ORDER ): void {
		$this->answer_order( $order );
		$this->answer(
			'shop-refund-order',
			array(
				'id'     => array( 'type' => 'integer' ),
				'seller' => self::SELLER,
				'reason' => array( 'type' => 'string' ),
				'amount' => array( 'type' => 'number' ),
			),
			array( 'id', 'seller' ),
			self::REFUND
		);
	}

	private function answer_boost( array $item ): void {
		$result = array(
			'order_id' => 77,
			'items'    => array( array( 'item_id' => 1 ) + $item ),
		);
		$this->answer( 'shop-retry-priority-boost', array( 'order_id' => self::ID ), array( 'order_id' ), $result );
	}

	/** Answer for the fee abilities, which know the network's real fee fields. */
	private function answer_fees(): void {
		$target = array(
			'scope'    => array(
				'type' => 'string',
				'enum' => array( 'event', 'seller' ),
			),
			'event_id' => self::ID,
			'seller'   => self::SELLER,
		);
		$fees   = array();
		foreach ( ec_commerce_fee_fields() as $field => $is_percent ) {
			$fees[ $field ] = array(
				'type'    => array( $is_percent ? 'number' : 'integer', 'null' ),
				'minimum' => 0,
			);
		}
		$fees = array(
			'type'                 => 'object',
			'properties'           => $fees,
			'additionalProperties' => false,
			'minProperties'        => 1,
		);
		$this->answer( 'get-commerce-fee-override', $target, array( 'scope' ), self::FEES );
		$this->answer( 'clear-commerce-fee-override', $target, array( 'scope' ), self::FEES );
		$this->answer( 'set-commerce-fee-override', $target + array( 'fees' => $fees ), array( 'scope', 'fees' ), self::FEES );
	}

	/** Assert the only input a Shop ability ran with, types included. */
	private function assert_input( string $name, array $expected ): void {
		$this->assertSame( array( $expected ), $this->ability_inputs( "extrachill/{$name}" ) );
	}

	private function assert_nothing_ran(): void {
		foreach ( $this->answered as $name ) {
			$this->assertSame( array(), $this->ability_inputs( $name ), $name );
		}
	}

	private function assert_error( string $expected, callable $command ): void {
		$this->assertStringContainsString( $expected, $this->command_error( $command ) );
	}

	private function refund( array $flags ): callable {
		return static fn() => ( new OrderCommand() )->refund( array( '55' ), $flags );
	}

	private function set_fees( string $target, array $flags ): callable {
		return static fn() => ( new FeesCommand() )->set( array( $target ), $flags );
	}

	private function seller( string $type, int $id ): array {
		return array(
			'type' => $type,
			'id'   => $id,
		);
	}

	private function answer_sellers(): void {
		$sellers = array(
			array(
				'key'      => 'artist:12',
				'name'     => 'Band',
				'products' => 2,
			),
		);
		$type    = array(
			'type' => 'string',
			'enum' => array( 'artist', 'venue', 'promoter' ),
		);
		$this->answer( 'shop-list-sellers', array( 'type' => $type ), array(), array( 'sellers' => $sellers ) );
	}

	public function test_requires_the_shop_site(): void {
		$this->answer_sellers();

		$this->assert_requires_site( 'shop', static fn() => ( new SellersCommand() )->list_( array(), array() ) );
	}

	public function test_sellers_list_filters_by_type_and_prints_a_table(): void {
		$this->answer_sellers();

		$this->run_cli( static fn() => ( new SellersCommand() )->list_( array(), array( 'type' => 'artist' ) ) );

		$this->assert_input( 'shop-list-sellers', array( 'type' => 'artist' ) );
		$this->assertSame(
			array(
				array(
					'seller'    => 'artist:12',
					'name'      => 'Band',
					'products'  => '2',
					'stripe'    => '',
					'status'    => '',
					'onboarded' => 'no',
					'ship_from' => 'no',
					'platform'  => 'no',
				),
			),
			$this->cli->tables()[0]
		);
	}

	private function answer_seller_status(): void {
		$stripe = array(
			'connected' => true,
			'status'    => 'active',
		);
		$ship   = array(
			'is_set'  => false,
			'address' => array( 'city' => '' ),
		);
		$this->answer( 'shop-stripe-status', array( 'seller' => self::SELLER ), array(), $stripe );
		$this->answer( 'shop-get-shipping-address', array( 'seller' => self::SELLER ), array(), $ship );
	}

	public function test_seller_status_rejects_invalid_sellers(): void {
		$this->answer_seller_status();

		$this->assert_error( 'Invalid seller', static fn() => ( new SellerCommand() )->status( array( 'artist:abc' ), array() ) );
		$this->assert_error( 'Invalid seller', static fn() => ( new SellerCommand() )->status( array( 'label:5' ), array() ) );
		$this->assert_nothing_ran();
	}

	public function test_seller_status_reads_stripe_and_ship_from(): void {
		$this->answer_seller_status();

		$this->run_cli( static fn() => ( new SellerCommand() )->status( array( 'venue:1524' ), array() ) );

		$input = array( 'seller' => $this->seller( 'venue', 1524 ) );
		$this->assert_input( 'shop-stripe-status', $input );
		$this->assert_input( 'shop-get-shipping-address', $input );
		$fields = array_column( $this->cli->tables()[0], 'value', 'field' );
		$this->assertSame( array( 'yes', 'active', 'not set' ), array( $fields['stripe_connected'], $fields['stripe_status'], $fields['ship_from'] ) );
	}

	private function answer_orders(): void {
		$properties = array(
			'seller'   => self::SELLER,
			'status'   => array(
				'type'    => 'string',
				'enum'    => array( 'any', 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ),
				'default' => 'any',
			),
			'page'     => self::ID + array( 'default' => 1 ),
			'per_page' => self::ID + array(
				'default' => 20,
				'maximum' => 100,
			),
		);
		$none       = array(
			'orders'      => array(),
			'total'       => 0,
			'total_pages' => 0,
			'page'        => 1,
		);
		$this->answer( 'shop-operator-list-orders', $properties, array(), $none );
	}

	public function test_orders_list_defaults_to_the_first_page_of_every_status(): void {
		$this->answer_orders();

		$this->run_cli( static fn() => ( new OrdersCommand() )->list_( array(), array() ) );

		$this->assert_input(
			'shop-operator-list-orders',
			array(
				'status'   => 'any',
				'page'     => 1,
				'per_page' => 20,
			)
		);
		$this->assertSame( array( 'No orders found.' ), $this->cli->output );
	}

	public function test_orders_list_filters_by_seller_and_status(): void {
		$this->answer_orders();
		$flags = array(
			'seller'   => 'promoter:8',
			'status'   => 'processing',
			'per-page' => '5',
		);

		$this->run_cli( static fn() => ( new OrdersCommand() )->list_( array(), $flags ) );

		$this->assert_input(
			'shop-operator-list-orders',
			array(
				'status'   => 'processing',
				'page'     => 1,
				'per_page' => 5,
				'seller'   => $this->seller( 'promoter', 8 ),
			)
		);
	}

	public function test_orders_list_rejects_a_bad_page(): void {
		$this->answer_orders();

		$this->assert_error( '--page', static fn() => ( new OrdersCommand() )->list_( array(), array( 'page' => '0' ) ) );
		$this->assert_nothing_ran();
	}

	public function test_order_show_prints_the_order(): void {
		$this->answer_order( self::ORDER );

		$this->run_cli( static fn() => ( new OrderCommand() )->show( array( '55' ), array() ) );

		$this->assert_input( 'shop-get-order', array( 'id' => 55 ) );
		$fields = array_column( $this->cli->tables()[0], 'value', 'field' );
		$this->assertSame( array( 'artist:12', '30 USD' ), array( $fields['seller'], $fields['total'] ) );
		$this->assertSame( array( 'show (NOT granted)' ), array_column( $this->cli->tables()[1], 'boost' ) );
	}

	public function test_order_show_rejects_a_bad_id(): void {
		$this->answer_order( self::ORDER );

		$this->assert_error( 'Order ID', static fn() => ( new OrderCommand() )->show( array( '5x' ), array() ) );
		$this->assert_nothing_ran();
	}

	public function test_ability_errors_become_command_errors(): void {
		$this->answer_order( new \WP_Error( 'order_not_found', 'Order not found.' ) );

		$this->assert_error( 'Order not found.', static fn() => ( new OrderCommand() )->show( array( '9' ), array() ) );
	}

	public function test_declined_refund_changes_nothing(): void {
		$this->answer_refund();

		$this->assertTrue( $this->cli->decline( $this->refund( array( 'reason' => 'Damaged' ) ) ) );

		$this->assertCount( 1, $this->ability_inputs( 'extrachill/shop-get-order' ) );
		$this->assertSame( array(), $this->ability_inputs( 'extrachill/shop-refund-order' ) );
		$this->assertStringContainsString( 'Refund the full amount of order 55 (artist:12, total 30 USD', $this->cli->questions[0] );
	}

	public function test_refund_uses_the_order_seller(): void {
		$this->answer_refund();
		$flags = array(
			'reason' => 'Damaged',
			'yes'    => true,
		);

		$this->run_cli( $this->refund( $flags ) );

		$this->assertSame( array(), $this->cli->questions );
		$this->assert_input(
			'shop-refund-order',
			array(
				'id'     => 55,
				'reason' => 'Damaged',
				'seller' => $this->seller( 'artist', 12 ),
			)
		);
		$this->assertSame( array( 'Success: Refunded 30 on order 55.' ), $this->cli->output );
	}

	public function test_refund_seller_flag_overrides_the_order_seller(): void {
		$this->answer_refund();
		$flags = array(
			'seller' => 'venue:3',
			'yes'    => true,
		);

		$this->run_cli( $this->refund( $flags ) );

		$this->assertSame( $this->seller( 'venue', 3 ), $this->ability_inputs( 'extrachill/shop-refund-order' )[0]['seller'] );
	}

	public function test_refund_takes_a_positive_amount(): void {
		$this->answer_refund();
		$flags = array( 'yes' => true );

		$this->assert_error( 'positive number', $this->refund( $flags + array( 'amount' => '-1' ) ) );
		$this->assert_nothing_ran();

		$this->run_cli( $this->refund( $flags + array( 'amount' => '5.50' ) ) );
		$this->assertSame( 5.5, $this->ability_inputs( 'extrachill/shop-refund-order' )[0]['amount'] );
	}

	public function test_platform_orders_are_not_refunded(): void {
		$this->answer_refund(
			array(
				'id'     => 55,
				'seller' => null,
			)
		);

		$this->assert_error( 'platform order', $this->refund( array( 'yes' => true ) ) );
		$this->assertSame( array(), $this->ability_inputs( 'extrachill/shop-refund-order' ) );
	}

	private function answer_webhook(): void {
		$properties = array(
			'event_id' => array(
				'type'    => 'string',
				'pattern' => '^evt_[A-Za-z0-9]+$',
			),
			'account'  => array(
				'type'    => 'string',
				'pattern' => '^acct_[A-Za-z0-9]+$',
			),
		);
		$result     = array(
			'event_id' => 'evt_1',
			'type'     => 'checkout.session.completed',
			'account'  => 'acct_9',
			'livemode' => false,
			'routed'   => true,
		);
		$this->answer( 'shop-replay-webhook', $properties, array( 'event_id' ), $result );
	}

	public function test_webhook_replay_rejects_other_ids(): void {
		$this->answer_webhook();

		$this->assert_error( 'evt_', static fn() => ( new WebhookCommand() )->replay( array( 'pi_123' ), array() ) );
		$this->assert_error( 'acct_', static fn() => ( new WebhookCommand() )->replay( array( 'evt_1' ), array( 'account' => 'cus_1' ) ) );
		$this->assert_nothing_ran();
	}

	public function test_webhook_replay_reports_the_event(): void {
		$this->answer_webhook();

		$this->run_cli( static fn() => ( new WebhookCommand() )->replay( array( 'evt_1' ), array( 'account' => 'acct_9' ) ) );

		$this->assert_input(
			'shop-replay-webhook',
			array(
				'event_id' => 'evt_1',
				'account'  => 'acct_9',
			)
		);
		$this->assertSame( array( 'Success: Replayed evt_1 (checkout.session.completed on acct_9, test).' ), $this->cli->output );
	}

	public function test_boost_retry_reports_success(): void {
		$this->answer_boost( array( 'result' => 'granted' ) );

		$this->run_cli( static fn() => ( new BoostCommand() )->retry( array( '77' ), array() ) );

		$this->assert_input( 'shop-retry-priority-boost', array( 'order_id' => 77 ) );
		$this->assertSame( 'Success: Every Priority Boost on this order is granted.', end( $this->cli->output ) );
	}

	public function test_boost_retry_fails_while_a_grant_fails(): void {
		$this->answer_boost(
			array(
				'result' => 'error',
				'error'  => 'rest_forbidden',
			)
		);

		$this->assert_error( '1 Priority Boost grant(s) still failing', static fn() => ( new BoostCommand() )->retry( array( '77' ), array() ) );
	}

	public function test_fees_get_reads_an_event(): void {
		$this->answer_fees();

		$this->run_cli( static fn() => ( new FeesCommand() )->get( array( 'event:4521' ), array() ) );

		$this->assert_input(
			'get-commerce-fee-override',
			array(
				'scope'    => 'event',
				'event_id' => 4521,
			)
		);
		$this->assertSame(
			array(
				array(
					'field'    => 'ticket_percent',
					'global'   => '0',
					'override' => '0',
					'resolved' => '0',
				),
				array(
					'field'    => 'merch_percent',
					'global'   => '10',
					'override' => 'inherit',
					'resolved' => '10',
				),
			),
			$this->cli->tables()[0]
		);
	}

	public function test_fees_get_reads_a_seller(): void {
		$this->answer_fees();

		$this->run_cli( static fn() => ( new FeesCommand() )->get( array( 'venue:1524' ), array() ) );

		$this->assert_input(
			'get-commerce-fee-override',
			array(
				'scope'  => 'seller',
				'seller' => $this->seller( 'venue', 1524 ),
			)
		);
	}

	public function test_fees_get_rejects_invalid_targets(): void {
		$this->answer_fees();

		$this->assert_error( 'Event ID', static fn() => ( new FeesCommand() )->get( array( 'event:abc' ), array() ) );
		$this->assert_error( 'Invalid seller', static fn() => ( new FeesCommand() )->get( array( 'label:5' ), array() ) );
		$this->assert_nothing_ran();
	}

	public function test_fees_set_zero_sets_every_field(): void {
		$this->answer_fees();
		$flags = array(
			'zero' => true,
			'yes'  => true,
		);

		$this->run_cli( $this->set_fees( 'event:4521', $flags ) );

		$this->assert_input(
			'set-commerce-fee-override',
			array(
				'scope'    => 'event',
				'event_id' => 4521,
				'fees'     => array_map( static fn( $is_percent ) => $is_percent ? 0.0 : 0, ec_commerce_fee_fields() ),
			)
		);
		$this->assertSame( 'Success: Fee override saved for event:4521.', end( $this->cli->output ) );
	}

	public function test_fees_set_passes_numbers_cents_and_inherit(): void {
		$this->answer_fees();
		$flags = array(
			'ticket_percent'              => '2.5',
			'ticket_buyer_fee_flat_minor' => '100',
			'merch_percent'               => 'inherit',
			'yes'                         => true,
		);

		$this->run_cli( $this->set_fees( 'venue:1524', $flags ) );

		$this->assertSame(
			array(
				'ticket_percent'              => 2.5,
				'ticket_buyer_fee_flat_minor' => 100,
				'merch_percent'               => null,
			),
			$this->ability_inputs( 'extrachill/set-commerce-fee-override' )[0]['fees']
		);
	}

	public function test_fees_set_rejects_invalid_fees(): void {
		$this->answer_fees();
		$yes = array( 'yes' => true );

		$this->assert_error( 'Unknown fee field --bogus', $this->set_fees( 'venue:1524', $yes + array( 'bogus' => '1' ) ) );
		$this->assert_error( 'at least 0', $this->set_fees( 'venue:1524', $yes + array( 'merch_percent' => '-1' ) ) );
		$this->assert_error( 'whole number', $this->set_fees( 'venue:1524', $yes + array( 'processing_fixed_minor' => '2.5' ) ) );
		$this->assert_error( 'at least one', $this->set_fees( 'venue:1524', $yes ) );
		$this->assert_nothing_ran();
	}

	public function test_declined_fee_change_sets_nothing(): void {
		$this->answer_fees();

		$this->assertTrue( $this->cli->decline( $this->set_fees( 'event:4521', array( 'zero' => true ) ) ) );
		$this->assert_nothing_ran();
	}

	public function test_fees_clear_passes_the_target(): void {
		$this->answer_fees();

		$this->run_cli( static fn() => ( new FeesCommand() )->clear( array( 'promoter:8' ), array( 'yes' => true ) ) );

		$this->assert_input(
			'clear-commerce-fee-override',
			array(
				'scope'  => 'seller',
				'seller' => $this->seller( 'promoter', 8 ),
			)
		);
	}
}
