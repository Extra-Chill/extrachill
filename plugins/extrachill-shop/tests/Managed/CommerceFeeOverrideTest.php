<?php
/**
 * Commerce fees resolve global → seller → event overrides (#1698), on real WordPress.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class CommerceFeeOverrideTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const ZERO = array(
		'merch_percent'                     => 0,
		'ticket_percent'                    => 0,
		'ticket_buyer_fee_per_ticket_minor' => 0,
		'ticket_buyer_fee_flat_minor'       => 0,
		'ticket_buyer_fee_percent'          => 0,
		'processing_percent'                => 0,
		'processing_fixed_minor'            => 0,
	);

	private array $artist;
	private int $event;

	public function set_up(): void {
		$this->set_up_shop();
		$this->artist = $this->create_artist( 'The Band' );
		$this->event  = $this->create_events_post( 'data_machine_events' );
		$this->become_network_admin();
		$this->owner_abilities['extrachill/get-event-ticket-offer'] = fn( array $input ): array => array( 'event_id' => (int) $input['event'], 'seller' => $this->seller );
	}

	/** Every switch_to_blog() must be restored. */
	public function assert_post_conditions(): void {
		parent::assert_post_conditions();
		$this->assertSame( array(), $this->unexpected_http, 'No request leaves the test.' );
		$this->assertSame( EC_BLOG_ID_SHOP, get_current_blog_id() );
		$this->assertFalse( ms_is_switched(), 'Every switch_to_blog() is restored.' );
	}

	private function create_events_post( string $type, int $import_id = 0 ): int {
		return ec_with_blog( EC_BLOG_ID_EVENTS, static fn(): int => self::factory()->post->create( array( 'post_type' => $type, 'import_id' => $import_id ) ) );
	}

	private function stored_seller_override( array $seller ) {
		return get_option( EC_COMMERCE_FEE_SELLER_OPTION_PREFIX . $seller['type'] . ':' . $seller['id'] );
	}

	private function stored_event_override() {
		return ec_with_blog( EC_BLOG_ID_EVENTS, fn() => get_post_meta( $this->event, EC_COMMERCE_FEE_EVENT_META, true ) );
	}

	private function seller_override( array $seller, array $values ): void {
		update_option( EC_COMMERCE_FEE_SELLER_OPTION_PREFIX . $seller['type'] . ':' . $seller['id'], $values );
	}

	private function event_override( array $values ): void {
		ec_with_blog( EC_BLOG_ID_EVENTS, fn() => update_post_meta( $this->event, EC_COMMERCE_FEE_EVENT_META, $values ) );
	}

	/** Global settings variants, from the shipped defaults to a custom setup. */
	public static function globals(): array {
		return array(
			'defaults' => array( array() ),
			'custom'   => array( array( 'merch_percent' => 12.5, 'ticket_percent' => 2, 'ticket_buyer_fee_flat_minor' => 100, 'ticket_buyer_fee_percent' => 3, 'processing_percent' => 3.1 ) ),
			'zero'     => array( self::ZERO ),
		);
	}

	/** @dataProvider globals */
	public function test_no_override_is_identical_to_the_global_settings( array $global ): void {
		update_site_option( 'extrachill_commerce_fees', $global );
		$expected = ec_commerce_fee_global_settings();
		foreach ( array( array(), array( 'seller' => $this->seller ), array( 'kind' => 'extrachill_ticket', 'seller' => $this->seller, 'event_id' => $this->event ), array( 'seller' => null, 'event_id' => 0 ) ) as $context ) {
			$this->assertSame( $expected, ec_commerce_fee_settings( $context ) );
		}
		foreach ( array( 'account', 'application_express', '' ) as $payer ) {
			foreach ( array( array( 1000, 1 ), array( 2000, 4 ), array( 99, 10 ) ) as list( $subtotal, $quantity ) ) {
				$this->assertSame(
					extrachill_commerce_ticket_fee( $subtotal, $quantity, $expected, $payer ),
					extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $this->seller, $quantity, $payer, array( 'event_id' => $this->event ) )
				);
			}
			$merch = extrachill_commerce_merch_fee( 2500, 3000, $this->seller, $payer, 500 );
			$this->assertSame( (int) round( 2500 * $expected['merch_percent'] / 100 ), $merch['commission'] );
			$this->assertSame( str_starts_with( $payer, 'application' ) ? (int) round( 3000 * $expected['processing_percent'] / 100 ) + $expected['processing_fixed_minor'] : 0, $merch['processing'] );
			$this->assertSame( $merch['commission'] + $merch['processing'] + 500, $merch['application_fee'] );
		}
		$this->assertSame( extrachill_shop_seller_fee_rates(), extrachill_shop_seller_fee_rates( $this->seller ) );
	}

	public function test_overrides_layer_global_then_seller_then_event_field_by_field(): void {
		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 10, 'ticket_percent' => 0, 'ticket_buyer_fee_flat_minor' => 50 ) );
		$this->seller_override( $this->seller, array( 'merch_percent' => 20, 'ticket_percent' => 5, 'ticket_buyer_fee_per_ticket_minor' => 200 ) );
		$this->event_override( array( 'ticket_percent' => 1 ) );

		$global = ec_commerce_fee_global_settings();
		$seller = ec_commerce_fee_settings( array( 'seller' => $this->seller ) );
		$this->assertSame( array( 20.0, 5.0, 200, 50 ), array( $seller['merch_percent'], $seller['ticket_percent'], $seller['ticket_buyer_fee_per_ticket_minor'], $seller['ticket_buyer_fee_flat_minor'] ) );
		$this->assertSame( array_diff_key( $global, array_flip( array( 'merch_percent', 'ticket_percent', 'ticket_buyer_fee_per_ticket_minor' ) ) ), array_diff_key( $seller, array_flip( array( 'merch_percent', 'ticket_percent', 'ticket_buyer_fee_per_ticket_minor' ) ) ) );

		$event = ec_commerce_fee_settings( array( 'seller' => $this->seller, 'event_id' => $this->event ) );
		$this->assertSame( 1.0, $event['ticket_percent'], 'The event wins over the seller.' );
		$this->assertSame( 200, $event['ticket_buyer_fee_per_ticket_minor'], 'Fields the event does not set come from the seller.' );
		$this->assertSame( 50, $event['ticket_buyer_fee_flat_minor'], '...and then from the global settings.' );
		$this->assertSame( array_keys( $global ), array_keys( $event ) );

		// Event without seller: global → event. Another seller is not affected.
		$this->assertSame( array_merge( $global, array( 'ticket_percent' => 1.0 ) ), ec_commerce_fee_settings( array( 'event_id' => $this->event ) ) );
		$this->assertSame( $global, ec_commerce_fee_settings( array( 'seller' => $this->artist ) ) );
	}

	public function test_overrides_use_the_global_sanitizer(): void {
		$this->assertSame(
			array( 'merch_percent' => 100.0, 'ticket_buyer_fee_flat_minor' => 125, 'processing_percent' => 50.0, 'processing_fixed_minor' => 0 ),
			ec_commerce_fee_sanitize_override( array( 'merch_percent' => '250', 'ticket_percent' => 'abc', 'ticket_buyer_fee_flat_minor' => '124.6', 'ticket_processing_percent' => 99, 'processing_fixed_minor' => -4, 'unknown' => 5 ) )
		);
		$this->assertSame( array(), ec_commerce_fee_sanitize_override( 'garbage' ) );
		$this->event_override( array( 'merch_percent' => 'x', 'ticket_percent' => 500 ) );
		$this->assertSame( array( 'ticket_percent' => 100.0 ), ec_commerce_fee_get_override( 'event', $this->event ) );
	}

	public function test_resolved_filter_runs_last_and_is_sanitized(): void {
		$this->event_override( array( 'ticket_percent' => 4 ) );
		$seen = null;
		add_filter(
			'ec_commerce_fee_settings_resolved',
			static function ( $settings, $context, $layers ) use ( &$seen ) {
				$seen                       = array( $context, $layers );
				$settings['merch_percent']  = -5;
				$settings['ticket_percent'] = 'nonsense';
				return $settings;
			},
			10,
			3
		);
		$resolved = ec_commerce_fee_settings( array( 'kind' => 'extrachill_ticket', 'event_id' => $this->event ) );
		$this->assertSame( 0.0, $resolved['merch_percent'], 'Filtered values are clamped.' );
		$this->assertSame( 4.0, $resolved['ticket_percent'], 'An invalid filtered value keeps the resolved one.' );
		$this->assertSame( array( array( 'kind' => 'extrachill_ticket', 'event_id' => $this->event ), array( 'event' => array( 'ticket_percent' => 4.0 ) ) ), $seen );
	}

	public function test_a_filter_returning_garbage_keeps_the_resolved_settings(): void {
		$this->event_override( array( 'ticket_percent' => 4 ) );
		add_filter( 'ec_commerce_fee_settings_resolved', static fn() => 'broken' );
		$this->assertSame( array_merge( ec_commerce_fee_global_settings(), array( 'ticket_percent' => 4.0 ) ), ec_commerce_fee_settings( array( 'event_id' => $this->event ) ) );
	}

	public function test_zero_fee_event_takes_nothing(): void {
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_percent' => 5, 'ticket_buyer_fee_flat_minor' => 100 ) );
		$this->event_override( self::ZERO );
		foreach ( array( 'account', 'application_express', '' ) as $payer ) {
			foreach ( array( array( 1000, 1 ), array( 8000, 4 ) ) as list( $subtotal, $quantity ) ) {
				$this->assertSame(
					array( 'buyer_fee' => 0, 'application_fee' => 0 ),
					extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $this->seller, $quantity, $payer, array( 'event_id' => $this->event ) )
				);
			}
		}
		// Other shows keep the global fees.
		$this->assertNotSame( 0, extrachill_commerce_fee( 'extrachill_ticket', 1000, $this->seller, 1 )['application_fee'] );
	}

	public function test_merch_and_seller_rates_use_the_seller_override(): void {
		$this->seller_override( $this->artist, array( 'merch_percent' => 0, 'processing_percent' => 0, 'processing_fixed_minor' => 0 ) );
		$this->assertSame( array( 'buyer_fee' => 0, 'application_fee' => 0 ), extrachill_commerce_fee( 'extrachill_merch', 2500, $this->artist ) );
		$parts = extrachill_commerce_merch_fee( 2500, 3000, $this->artist, 'application_express', 500 );
		$this->assertSame( array( 0, 0, 500, 500 ), array( $parts['commission'], $parts['processing'], $parts['shipping_hold'], $parts['application_fee'] ), 'The shipping hold is not a fee rate.' );
		$this->assertSame( 250, extrachill_commerce_fee( 'extrachill_merch', 2500, $this->seller )['application_fee'], 'Other sellers keep the global 10%.' );

		$rates = extrachill_shop_seller_fee_rates( $this->artist );
		$this->assertSame( 0.0, $rates['merch_percent'] );
		$this->assertSame( 'Merch fee: 0% of the item price (shipping not included) + card processing on the whole order.', $rates['merch_summary'] );
		$this->assertSame( 10.0, extrachill_shop_seller_fee_rates()['merch_percent'] );
	}

	public function test_stripe_status_reports_the_sellers_effective_rates(): void {
		$this->seller_override( $this->artist, array( 'merch_percent' => 7 ) );
		$this->assertSame( 7.0, extrachill_shop_ability_stripe_status( array( 'seller' => $this->artist ) )['fees']['merch_percent'] );
	}

	public function test_update_is_partial_null_inherits_and_empty_deletes(): void {
		$this->assertSame( array( 'merch_percent' => 5.0, 'ticket_percent' => 0.0 ), ec_commerce_fee_update_override( 'seller', $this->seller, array( 'ticket_percent' => 0, 'merch_percent' => 5 ) ) );
		$this->assertSame( array( 'merch_percent' => 6.0, 'ticket_percent' => 0.0 ), ec_commerce_fee_update_override( 'seller', $this->seller, array( 'merch_percent' => 6 ) ) );
		$this->assertSame( array( 'merch_percent' => 6.0 ), ec_commerce_fee_update_override( 'seller', $this->seller, array( 'ticket_percent' => null ) ) );
		$this->assertSame( array(), ec_commerce_fee_update_override( 'seller', $this->seller, array( 'merch_percent' => null ) ) );
		$this->assertFalse( $this->stored_seller_override( $this->seller ), 'An empty override is deleted, not stored.' );

		ec_commerce_fee_update_override( 'event', $this->event, array( 'ticket_buyer_fee_per_ticket_minor' => 0 ) );
		$this->assertSame( array( 'ticket_buyer_fee_per_ticket_minor' => 0 ), $this->stored_event_override() );
		$this->assertTrue( ec_commerce_fee_delete_override( 'event', $this->event ) );
		$this->assertSame( array(), ec_commerce_fee_get_override( 'event', $this->event ) );
		$this->assertFalse( ec_commerce_fee_update_override( 'seller', array( 'type' => 'label', 'id' => 1 ), array( 'merch_percent' => 1 ) ) );
		$this->assertFalse( ec_commerce_fee_delete_override( 'product', 5 ) );
	}

	public function test_abilities_are_registered_for_network_admins_only(): void {
		$input = array( 'scope' => 'seller', 'seller' => $this->seller );
		foreach ( array( 'get', 'set', 'clear' ) as $action ) {
			$ability = wp_get_ability( 'extrachill/' . $action . '-commerce-fee-override' );
			$this->assertNotNull( $ability, $action );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
			$this->assertIsArray( $ability->execute( 'set' === $action ? $input + array( 'fees' => array( 'merch_percent' => 9 ) ) : $input ), $action );
		}
		$fees = wp_get_ability( 'extrachill/set-commerce-fee-override' )->get_input_schema()['properties']['fees'];
		$this->assertSame( array_keys( ec_commerce_fee_fields() ), array_keys( $fees['properties'] ) );
		$this->assertSame( 50.0, $fees['properties']['processing_percent']['maximum'] );

		$this->assertTrue( extrachill_shop_fee_override_permission() );
		ec_commerce_fee_delete_override( 'seller', $this->seller );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		foreach ( array( 'subscriber', 'shop_manager', 'administrator' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 'subscriber' !== $role, current_user_can( 'shop_manager' === $role ? 'manage_woocommerce' : 'manage_options' ) );
			$this->assertSame( 'forbidden', extrachill_shop_fee_override_permission()->get_error_code(), 'Shop operators and sellers cannot set fees.' );
			foreach ( array( 'get', 'set', 'clear' ) as $action ) {
				$this->assertWPError( wp_get_ability( 'extrachill/' . $action . '-commerce-fee-override' )->execute( 'set' === $action ? $input + array( 'fees' => array( 'merch_percent' => 1 ) ) : $input ) );
			}
		}
		$this->assertFalse( $this->stored_seller_override( $this->seller ) );
	}

	public function test_event_validation_uses_the_events_blog_not_a_colliding_shop_post(): void {
		$event = $this->create_events_post( 'data_machine_events', 50101 );
		$post  = $this->create_events_post( 'post', 50202 );
		$this->assertSame( $event, self::factory()->post->create( array( 'post_type' => 'product', 'import_id' => $event ) ) );
		$this->assertSame( $post, self::factory()->post->create( array( 'post_type' => 'data_machine_events', 'import_id' => $post ) ) );
		$this->assertTrue( extrachill_shop_fee_override_target_exists( array( 'scope' => 'event', 'target' => $event ) ) );
		$this->assertSame( 'event_not_found', extrachill_shop_fee_override_target_exists( array( 'scope' => 'event', 'target' => $post ) )->get_error_code() );
	}

	public function test_set_get_and_clear_an_event_override(): void {
		$result = extrachill_shop_ability_set_fee_override( array( 'scope' => 'event', 'event_id' => $this->event, 'fees' => self::ZERO ) );
		$this->assertSame( 'event', $result['scope'] );
		$this->assertSame( $this->event, $result['event_id'] );
		$this->assertSame( $this->seller, $result['seller'], 'Resolved with the ticket seller checkout uses.' );
		$this->assertSame( ec_commerce_fee_sanitize_override( self::ZERO ), $result['override'] );
		$this->assertCount( 7, $result['override'], 'A zero is an override, not "inherit".' );
		$this->assertSame( ec_commerce_fee_sanitize( self::ZERO, array() ), $result['resolved'] );
		$this->assertSame( ec_commerce_fee_global_settings(), $result['global'] );

		$this->assertSame( $result, extrachill_shop_ability_get_fee_override( array( 'scope' => 'event', 'event_id' => $this->event ) ) );

		$cleared = extrachill_shop_ability_clear_fee_override( array( 'scope' => 'event', 'event_id' => $this->event ) );
		$this->assertSame( array(), $cleared['override'] );
		$this->assertSame( $cleared['global'], $cleared['resolved'], 'Cleared: every field inherits.' );
	}

	public function test_set_a_seller_override_partially(): void {
		extrachill_shop_ability_set_fee_override( array( 'scope' => 'seller', 'seller' => $this->seller, 'fees' => array( 'ticket_percent' => 2.5 ) ) );
		$result = extrachill_shop_ability_set_fee_override( array( 'scope' => 'seller', 'seller' => $this->seller, 'fees' => array( 'merch_percent' => 8 ) ) );
		$this->assertSame( array( 'merch_percent' => 8.0, 'ticket_percent' => 2.5 ), $result['override'] );
		$this->assertSame( 2.5, $result['resolved']['ticket_percent'] );
		$this->assertSame( null, $result['event_id'] );
	}

	public function test_set_rejects_bad_targets_and_fees(): void {
		$post  = $this->create_events_post( 'post' );
		$cases = array(
			'invalid_fee_override_scope'  => array( 'scope' => 'product', 'fees' => array( 'merch_percent' => 1 ) ),
			'invalid_fee_override_target' => array( 'scope' => 'event', 'seller' => $this->seller, 'fees' => array( 'merch_percent' => 1 ) ),
			'event_not_found'             => array( 'scope' => 'event', 'event_id' => $post, 'fees' => array( 'merch_percent' => 1 ) ),
			'invalid_seller'              => array( 'scope' => 'seller', 'seller' => array( 'type' => 'venue', 'id' => '5' ), 'fees' => array( 'merch_percent' => 1 ) ),
			'invalid_fee_override'        => array( 'scope' => 'seller', 'seller' => $this->seller, 'fees' => array( 'bogus' => 1 ) ),
		);
		foreach ( $cases as $code => $input ) {
			$this->assertSame( $code, extrachill_shop_ability_set_fee_override( $input )->get_error_code(), $code );
		}
		$this->assertSame( 'invalid_fee_override', extrachill_shop_ability_set_fee_override( array( 'scope' => 'seller', 'seller' => $this->seller, 'fees' => array( 'merch_percent' => -1 ) ) )->get_error_code() );
		$this->assertSame( 'invalid_fee_override', extrachill_shop_ability_set_fee_override( array( 'scope' => 'seller', 'seller' => $this->seller, 'fees' => array() ) )->get_error_code() );
		$this->assertSame( '', $this->stored_event_override() );
		$this->assertFalse( $this->stored_seller_override( $this->seller ) );
	}

	public function test_unknown_seller_is_not_stored(): void {
		$unknown = array( 'type' => 'promoter', 'id' => 77 );
		$this->assertSame( 'commerce_seller_not_found', extrachill_shop_ability_set_fee_override( array( 'scope' => 'seller', 'seller' => $unknown, 'fees' => array( 'merch_percent' => 1 ) ) )->get_error_code() );
		$this->assertFalse( $this->stored_seller_override( $unknown ) );
	}

	public function test_network_payments_page_edits_the_global_settings_only(): void {
		extrachill_network_boot_administration_provider();
		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 10, 'ticket_percent' => 3 ) );
		$expected = array_merge( ec_commerce_fee_global_settings(), array( 'merch_percent' => 12.0 ) );
		// Neither a seller override nor a filter may leak into the saved setting.
		$this->seller_override( $this->seller, array( 'ticket_percent' => 40 ) );
		add_filter( 'ec_commerce_fee_settings_resolved', static fn( $settings ) => array_merge( $settings, array( 'ticket_percent' => 50 ) ) );
		// The page exits after redirecting.
		add_filter(
			'wp_redirect',
			static function ( $url ) {
				throw new RuntimeException( esc_url_raw( $url ) );
			}
		);
		$nonce    = wp_create_nonce( 'ec_payments_settings' );
		$previous = array( $_POST, $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification -- Restored below.
		$_POST    = array( 'ec_payments_nonce' => $nonce, 'ec_commerce_fees' => array( 'merch_percent' => '12' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification -- The page verifies it.
		$redirect = '';
		try {
			ec_handle_network_payments_save();
		} catch ( RuntimeException $error ) {
			$redirect = $error->getMessage();
		} finally {
			list( $_POST, $_REQUEST ) = $previous;
		}
		$this->assertNotSame( '', $redirect, 'The save runs through to its redirect.' );
		$this->assertSame( $expected, get_site_option( 'extrachill_commerce_fees' ) );
		$this->assertSame( 50.0, ec_commerce_fee_settings( array( 'seller' => $this->seller ) )['ticket_percent'] );
	}
}
