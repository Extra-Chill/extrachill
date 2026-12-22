<?php
/**
 * Payout status and sales totals in one read, on real WordPress and WooCommerce (extrachill#2829).
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

final class SellerTicketFinancesTest extends WP_UnitTestCase {
	private const ACCOUNT = 'acct_finances_test';

	private array $seller;

	/** Shop is the main test site; Events is a real second site, as on the network. */
	public static function wpSetUpBeforeClass( $factory ): void {
		global $wpdb;
		// The managed runtime installs the main site without its network row.
		if ( ! get_site( EC_BLOG_ID_SHOP ) ) {
			$wpdb->insert( $wpdb->blogs, array(
				'blog_id' => EC_BLOG_ID_SHOP,
				'site_id' => get_current_network_id(),
				'domain'  => WP_TESTS_DOMAIN,
				'path'    => '/',
			) );
			clean_blog_cache( EC_BLOG_ID_SHOP );
		}
		if ( ! get_site( EC_BLOG_ID_EVENTS ) ) {
			$factory->blog->create( array( 'path' => '/events/' ) );
		}
	}

	public function set_up(): void {
		parent::set_up();
		require_once EXTRACHILL_SHOP_PLUGIN_DIR . 'vendor/autoload.php';
		extrachill_users_install_teams_table();
		$this->assertNotNull( get_site( EC_BLOG_ID_EVENTS ), 'The Events test site exists.' );
		update_site_option( 'ec_feature_tier_shop', 'public' );
		update_site_option( 'ec_feature_tier_venue_booking', 'public' );
		$this->assertTrue( extrachill_network_load_commerce_auth_providers() );
		( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array( 'secret_key' => 'sk_test_finances' ) );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1, 3 );

		$owner        = self::factory()->user->create();
		$this->seller = array(
			'type' => 'venue',
			'id'   => ec_with_blog( EC_BLOG_ID_EVENTS, static fn(): int => self::factory()->term->create( array( 'taxonomy' => 'venue' ) ) ),
		);
		$store        = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$this->assertNotFalse( $store->insert( 'venue', $store->new_row( 'venue', $this->seller['id'], $owner, true, $owner, 'active' ) ) );
		wp_set_current_user( $owner );

		$this->store_account();
		// Order notes schedule a homepage projection on the Shop blog, which has a
		// network row but no tables here; the failed query would end the test transaction.
		remove_action( 'wp_insert_comment', 'ec_owner_projection_comment_inserted' );
		$this->create_paid_order();
	}

	public function tear_down(): void {
		\Stripe\ApiRequestor::setHttpClient( null );
		parent::tear_down();
	}

	public function refuse_http( $pre, $args, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		return new WP_Error( 'http_refused', $url );
	}

	public function fail_orders(): void {
		throw new RuntimeException( 'orders table is gone' );
	}

	/** A synced active record, which answers without Stripe unless it is stale. */
	private function store_account( ?string $synced_at = null ): void {
		$this->assertTrue( extrachill_shop_set_seller_stripe_account_record( $this->seller, array(
			'account_id'          => self::ACCOUNT,
			'status'              => 'active',
			'onboarding_complete' => true,
			'status_synced_at'    => $synced_at ?? gmdate( 'c' ),
			'fee_payer'           => 'account',
			'charges_enabled'     => true,
			'payouts_enabled'     => true,
			'details_submitted'   => true,
		) ) );
	}

	private function create_paid_order(): void {
		$order = extrachill_shop_create_ticket_order( array(
			'buyer'     => 0,
			'name'      => 'Ada Buyer',
			'email'     => 'ada@example.test',
			'seller'    => $this->seller,
			'account'   => self::ACCOUNT,
			'fee_payer' => 'account',
			'quantity'  => 2,
			'offer'     => array(
				'event_id' => 901,
				'title'    => 'Late Show',
				'url'      => 'https://events.test/late-show/',
			),
			'amounts'   => array(
				'subtotal_minor'        => 4000,
				'service_fee_minor'     => 720,
				'total_minor'           => 4720,
				'application_fee_minor' => 400,
				'currency'              => 'usd',
				'processing_payer'      => 'account',
			),
			'terms'     => array(),
		) );
		$this->assertInstanceOf( WC_Order::class, $order );
		$order->set_status( 'processing' );
		$order->save();
	}

	private function run_ability( string $name ): array {
		$result = wp_get_ability( $name )->execute( array( 'seller' => $this->seller ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	public function test_returns_both_parts_as_the_single_abilities_do(): void {
		$status = $this->run_ability( 'extrachill/shop-stripe-status' );
		$totals = $this->run_ability( 'extrachill/get-seller-ticket-sales-totals' );
		$this->assertTrue( $status['can_receive_payments'] );
		$this->assertSame( 901, $totals['events'][0]['event_id'] );
		$this->assertSame( 4720, $totals['events'][0]['totals'][0]['gross_minor'] );

		$this->assertSame(
			array(
				'payout_status' => $status,
				'sales_totals'  => $totals,
			),
			$this->run_ability( 'extrachill/get-seller-ticket-finances' )
		);
	}

	public function test_refuses_a_seller_the_caller_cannot_manage(): void {
		wp_set_current_user( self::factory()->user->create() );
		$ability = wp_get_ability( 'extrachill/get-seller-ticket-finances' );
		$input   = array( 'seller' => $this->seller );
		$refusal = $ability->check_permissions( $input );
		$this->assertWPError( $refusal );
		$this->assertSame( 'cannot_manage_seller', $refusal->get_error_code() );
		$this->assertSame( 403, $refusal->get_error_data()['status'] );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->assertWPError( $ability->execute( $input ) );
	}

	public function test_failed_payout_status_leaves_totals(): void {
		$totals = $this->run_ability( 'extrachill/get-seller-ticket-sales-totals' );
		$this->store_account( gmdate( 'c', time() - EXTRACHILL_SHOP_STRIPE_STATUS_FRESH_TTL ) );
		\Stripe\ApiRequestor::setHttpClient( new class() implements \Stripe\HttpClient\ClientInterface {
			public function request( $method, $url, $headers, $params, $has_file ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				throw new \Stripe\Exception\ApiConnectionException( 'Stripe is unreachable.' );
			}
		} );

		$this->assertSame(
			array(
				'payout_status' => array(
					'error' => array(
						'code'    => 'stripe_status_check_failed',
						'message' => 'Stripe is unreachable.',
					),
				),
				'sales_totals'  => $totals,
			),
			$this->run_ability( 'extrachill/get-seller-ticket-finances' )
		);
	}

	public function test_failed_totals_leave_payout_status(): void {
		$status = $this->run_ability( 'extrachill/shop-stripe-status' );
		add_filter( 'woocommerce_order_query_args', array( $this, 'fail_orders' ) );

		$result = $this->run_ability( 'extrachill/get-seller-ticket-finances' );
		$this->assertSame( $status, $result['payout_status'] );
		$this->assertSame( array( 'error' ), array_keys( $result['sales_totals'] ) );
		$this->assertSame( 'seller_finances_unavailable', $result['sales_totals']['error']['code'] );
		$this->assertNotSame( '', $result['sales_totals']['error']['message'] );
		$this->assertStringNotContainsString( 'orders table', $result['sales_totals']['error']['message'], 'Internal errors stay in the log.' );
	}
}
