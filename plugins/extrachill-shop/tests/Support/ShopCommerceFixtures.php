<?php
/**
 * Shop fixtures for managed WordPress tests.
 *
 * @package ExtraChillShop\Tests\Support
 */

namespace ExtraChillShop\Tests\Support;

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillNetwork\Commerce\Auth\ShippoAuthProvider;
use ExtraChillNetwork\Commerce\Auth\StripeAuthProvider;

/**
 * Runs a WP_UnitTestCase on the Shop site with real products, orders and sellers.
 *
 * Only the network edges are answered here: Stripe's HTTP client, requests to
 * the sites that own sellers, and outgoing mail. Any other request fails the test.
 */
trait ShopCommerceFixtures {

	private StripeHttpDouble $stripe;

	/** @var array{type:string,id:int} The venue most tests sell for. */
	private array $seller;

	/** @var int User who owns the seller's finances. */
	private int $owner;

	/** @var string The seller's connected account. */
	private string $account;

	/** @var array<string,callable> Answers for owner abilities, by ability name. */
	private array $owner_abilities = array();

	/** @var array<int,array{ability:string,method:string,input:array,user:int,service:string}> Owner requests made. */
	private array $owner_requests = array();

	/** @var string[] HTTP requests nothing in the test answers. */
	private array $unexpected_http = array();

	/** @var array[] Mail WordPress was asked to send. */
	private array $mail = array();

	/** Shop is the main test site; Events, Community and Artist are real sites, as on the network. */
	public static function wpSetUpBeforeClass( $factory ): void {
		global $wpdb;
		// The managed runtime installs the main site without its network row.
		if ( ! get_site( EC_BLOG_ID_SHOP ) ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Completes the disposable network.
				$wpdb->blogs,
				array(
					'blog_id' => EC_BLOG_ID_SHOP,
					'site_id' => get_current_network_id(),
					'domain'  => WP_TESTS_DOMAIN,
					'path'    => '/',
				)
			);
			clean_blog_cache( EC_BLOG_ID_SHOP );
		}
		foreach ( array( EC_BLOG_ID_EVENTS => '/events/', EC_BLOG_ID_COMMUNITY => '/community/', EC_BLOG_ID_ARTIST => '/artist/' ) as $blog_id => $path ) {
			if ( ! get_site( $blog_id ) ) {
				self::assertSame( $blog_id, $factory->blog->create( array( 'path' => $path ) ) );
			}
		}
	}

	/** Open the shop to everyone and connect a venue that can take payments. */
	public function set_up(): void {
		parent::set_up();
		require_once EXTRACHILL_SHOP_PLUGIN_DIR . 'vendor/autoload.php';
		require_once __DIR__ . '/StripeHttpDouble.php';
		extrachill_users_install_teams_table();
		foreach ( array( 'shop', 'venue_booking' ) as $feature ) {
			update_site_option( 'ec_feature_tier_' . $feature, 'public' );
		}
		$this->assertTrue( extrachill_network_load_commerce_auth_providers() );
		( new StripeAuthProvider() )->save_config( array( 'secret_key' => 'sk_test_shop' ) );
		// WooCommerce loads these on `after_setup_theme`; its order emails need them.
		WC()->include_template_functions();
		// Order notes schedule a homepage projection on the Shop blog, which has a
		// network row but no tables here; the failed query would end the test transaction.
		remove_action( 'wp_insert_comment', 'ec_owner_projection_comment_inserted' );

		$this->owner_abilities = array(
			'extrachill/get-commerce-seller'    => array( $this, 'answer_commerce_seller' ),
			'extrachill/notify-commerce-seller' => static fn(): array => array( 'sent' => 1 ),
		);
		add_filter( 'pre_http_request', array( $this, 'answer_http' ), 1, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 1, 2 );
		add_filter( 'query', array( $this, 'spell_out_stock_hold' ) );
		$this->stripe = new StripeHttpDouble();
		\Stripe\ApiRequestor::setHttpClient( $this->stripe );
		extrachill_shop_reset_seller_permission_cache();

		$this->owner   = self::factory()->user->create();
		$this->seller  = $this->create_venue( 'Lo-Fi' );
		$this->account = 'acct_venue_' . $this->seller['id'];
		$this->add_member( $this->seller, $this->owner );
		$this->connect_seller( $this->seller, $this->account );
	}

	/** Every request must have been answered on purpose. */
	public function assert_post_conditions(): void {
		parent::assert_post_conditions();
		$this->assertSame( array(), $this->unexpected_http, 'No request leaves the test.' );
		$this->assertSame( array(), $this->stripe->unexpected, 'Every Stripe request is expected.' );
	}

	/** Forget request state that outlives a test. */
	public function tear_down(): void {
		\Stripe\ApiRequestor::setHttpClient( null );
		extrachill_shop_reset_seller_permission_cache();
		unset( $GLOBALS['extrachill_shop_pending_refund_id'] );
		if ( taxonomy_exists( 'promoter' ) ) {
			unregister_taxonomy( 'promoter' );
		}
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'wc_notices', array() );
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	/** Answer requests to owner sites; record and refuse everything else. */
	public function answer_http( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre; // Another double answered.
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! preg_match( '#/wp-json/wp-abilities/v1/abilities/(.+)/run$#', $path, $match ) || ! isset( $this->owner_abilities[ $match[1] ] ) ) {
			$this->unexpected_http[] = $args['method'] . ' ' . $url;
			return new \WP_Error( 'http_refused', $url );
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$body    = json_decode( (string) ( $args['body'] ?? '' ), true );

		$assertion = ec_cross_site_service_assertion_headers();
		$request   = array(
			'ability' => $match[1],
			'method'  => $args['method'],
			'input'   => $query['input'] ?? ( $body['input'] ?? array() ),
			'user'    => (int) ( $args['headers']['X-EC-Internal-User'] ?? 0 ),
			'service' => empty( $args['headers'][ $assertion['signature'] ] ) ? '' : $args['headers'][ $assertion['service_id'] ],
		);

		$this->owner_requests[] = $request;
		$answer                 = ( $this->owner_abilities[ $match[1] ] )( $request['input'], $request['user'] );
		$code                   = 200;
		if ( is_wp_error( $answer ) ) {
			$code   = (int) ( $answer->get_error_data()['status'] ?? 500 );
			$answer = array(
				'code'    => $answer->get_error_code(),
				'message' => $answer->get_error_message(),
				'data'    => array( 'status' => $code ),
			);
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $answer ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** Configure Shippo and answer its API. */
	private function connect_shippo(): ShippoHttpDouble {
		require_once __DIR__ . '/ShippoHttpDouble.php';
		( new ShippoAuthProvider() )->save_config( array( 'api_key' => 'shippo_test_shop' ) );
		$shippo = new ShippoHttpDouble();
		add_filter( 'pre_http_request', array( $shippo, 'answer' ), 0, 3 );
		return $shippo;
	}

	/** Let a seller print labels: Shippo sells one, and the seller has a ship-from address. */
	private function connect_labels( array $seller ): ShippoHttpDouble {
		$shippo        = $this->connect_shippo();
		$shippo->label = array(
			'object_id'             => 'tx_1',
			'status'                => 'SUCCESS',
			'tracking_number'       => '9400',
			'label_url'             => 'https://labels.example/1.pdf',
			'tracking_url_provider' => 'https://track.example/9400',
		);
		extrachill_shop_set_seller_shipping_address(
			$seller,
			array(
				'name'    => 'Venue',
				'street1' => '1 Main',
				'street2' => '',
				'city'    => 'Charleston',
				'state'   => 'SC',
				'zip'     => '29401',
				'country' => 'US',
			)
		);
		return $shippo;
	}

	/** Give an order the buyer's address. */
	private function ship_to_buyer( \WC_Order $order ): \WC_Order {
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->set_address(
				array(
					'first_name' => 'Test',
					'last_name'  => 'Buyer',
					'address_1'  => '456 Destination',
					'city'       => 'Austin',
					'state'      => 'TX',
					'postcode'   => '78701',
					'country'    => 'US',
				),
				$type
			);
		}
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();
		return $order;
	}

	/** Charge a buyer something that is neither a product nor shipping. */
	private function add_order_fee( \WC_Order $order, string $amount ): \WC_Order {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Handling' );
		$fee->set_total( $amount );
		$order->add_item( $fee );
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/** Keep mail instead of sending it. */
	public function capture_mail( $pre, $atts ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Filter signature.
		$this->mail[] = $atts;
		return true;
	}

	/**
	 * Write WooCommerce's stock hold expiry as DATE_ADD().
	 *
	 * The sandbox database is SQLite, whose MySQL layer cannot run
	 * `NOW() + INTERVAL n MINUTE`; the hold would fail as if stock had run out.
	 */
	public function spell_out_stock_hold( $query ) {
		return str_contains( (string) $query, 'wc_reserved_stock' )
			? preg_replace( '/\(\s*NOW\(\) \+ INTERVAL (\d+) MINUTE\s*\)/', 'DATE_ADD( NOW(), INTERVAL $1 MINUTE )', $query )
			: $query;
	}

	/** What Events answers for a seller, from its real term and finance policy. */
	private function answer_commerce_seller( array $input, int $user_id ) {
		$type = (string) $input['type'];
		$term = ec_with_blog( EC_BLOG_ID_EVENTS, static fn() => isset( $input['slug'] ) ? get_term_by( 'slug', $input['slug'], $type ) : get_term( (int) $input['id'], $type ) );
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'commerce_seller_not_found', 'Seller not found.', array( 'status' => 404 ) );
		}
		$id = $term->term_id;
		return array(
			'type'                => $type,
			'id'                  => $id,
			'name'                => $term->name,
			'slug'                => $term->slug,
			'url'                 => 'https://events.extrachill.com/' . $type . '/' . $term->slug . '/',
			'can_manage_finances' => extrachill_events_can_manage_seller_finances( $type, $id, $user_id ),
		);
	}

	/** Owner requests for one ability, oldest first. */
	private function requests_to( string $ability ): array {
		return array_values( array_filter( $this->owner_requests, static fn( $request ) => 'extrachill/' . $ability === $request['ability'] ) );
	}

	/** Give Shop its production address. Here it is the main site, so it would answer as extrachill.com. */
	private function use_shop_domain(): void {
		add_filter( 'ec_site_url_override', static fn( $url, $key ) => 'shop' === $key ? 'https://shop.extrachill.com' : $url, 10, 2 );
	}

	/** Create a venue seller on the Events site. */
	private function create_venue( string $name ): array {
		return $this->create_events_seller( 'venue', $name );
	}

	/** Create an active promoter seller on the Events site. Only Events registers the taxonomy. */
	private function create_promoter( string $name ): array {
		if ( ! taxonomy_exists( 'promoter' ) ) {
			register_taxonomy( 'promoter', 'data_machine_events' );
		}
		$promoter = $this->create_events_seller( 'promoter', $name );
		ec_with_blog( EC_BLOG_ID_EVENTS, static fn() => update_term_meta( $promoter['id'], '_ec_promoter_status', 'active' ) );
		return $promoter;
	}

	/** Create a seller's term on the Events site. */
	private function create_events_seller( string $taxonomy, string $name ): array {
		// Rolled-back IDs are handed out again, and Shop remembers sellers by ID for the whole request.
		$unique_id = static fn( array $data ): array => $data + array( 'term_id' => 100000 + (int) wp_unique_id() );
		add_filter( 'wp_insert_term_data', $unique_id );
		$id = ec_with_blog(
			EC_BLOG_ID_EVENTS,
			static fn(): int => self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
				)
			)
		);
		remove_filter( 'wp_insert_term_data', $unique_id );
		return array(
			'type' => $taxonomy,
			'id'   => $id,
		);
	}

	/** Create a published artist profile seller on the Artist site, with one finance owner. */
	private function create_artist( string $name, int $owner = 0 ): array {
		$artist = array(
			'type' => 'artist',
			'id'   => ec_with_blog(
				EC_BLOG_ID_ARTIST,
				static fn(): int => self::factory()->post->create(
					array(
						'post_type'  => 'artist_profile',
						'post_title' => $name,
						// Rolled-back IDs are handed out again, and Shop remembers sellers by ID for the whole request.
						'import_id'  => 100000 + (int) wp_unique_id(),
					)
				)
			),
		);
		if ( $owner ) {
			$this->add_member( $artist, $owner );
		}

		$this->owner_abilities['extrachill/artist-get'] = static function ( array $input ) {
			$post = ec_with_blog( EC_BLOG_ID_ARTIST, static fn() => get_post( (int) $input['id'] ) );
			return $post instanceof \WP_Post ? array(
				'id'        => $post->ID,
				'name'      => $post->post_title,
				'slug'      => $post->post_name,
				'permalink' => 'https://artist.extrachill.com/' . $post->post_name . '/',
			) : new \WP_Error( 'artist_not_found', 'Artist not found.', array( 'status' => 404 ) );
		};
		return $artist;
	}

	/** Add an active member to a seller's team. */
	private function add_member( array $seller, int $user_id, bool $is_owner = true ): void {
		$store = new TeamMembershipRepository();
		$this->assertNotFalse( $store->insert( $seller['type'], $store->new_row( $seller['type'], $seller['id'], $user_id, $is_owner, $user_id, 'active' ) ) );
	}

	/** Sign in as a network admin. */
	private function become_network_admin(): int {
		$admin = self::factory()->user->create();
		// The managed runtime stores this option as text.
		update_site_option( 'site_admins', array( get_userdata( $admin )->user_login ) );
		wp_set_current_user( $admin );
		return $admin;
	}

	/** Store a seller's connected account as Stripe last reported it. */
	private function connect_seller( array $seller, string $account, array $changes = array() ): void {
		delete_option( 'extrachill_shop_stripe_seller_' . $seller['type'] . ':' . $seller['id'] );
		$this->assertTrue(
			extrachill_shop_set_seller_stripe_account_record(
				$seller,
				array_merge(
					array(
						'account_id'          => $account,
						'status'              => 'active',
						'onboarding_complete' => true,
						'status_synced_at'    => gmdate( 'c' ),
						'fee_payer'           => 'account',
						'charges_enabled'     => true,
						'payouts_enabled'     => true,
						'details_submitted'   => true,
					),
					$changes
				)
			)
		);
	}

	/** Create a published product; a null seller makes it a platform product. */
	private function create_product( ?array $seller, string $price = '10', array $props = array() ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_props(
			array_merge(
				array(
					'name'          => 'Shirt',
					'status'        => 'publish',
					'regular_price' => $price,
				),
				$props
			)
		);
		$product->save();
		if ( $seller ) {
			$this->assertTrue( extrachill_shop_set_product_seller( $product->get_id(), $seller ) );
		}
		return $product;
	}

	/**
	 * Create a published product with sizes, through the product writer sellers use.
	 *
	 * @param array                $seller Seller.
	 * @param array<string,string> $prices Price by size name.
	 * @param string               $name   Product name.
	 * @return array{0:int,1:array<string,int>} Product ID and variation IDs by size name.
	 */
	private function create_sized_product( array $seller, array $prices, string $name = 'Shirt' ): array {
		$product = $this->create_product( $seller, '10', array( 'name' => $name ) )->get_id();
		$sizes   = array_map(
			static fn( $size ) => array(
				'name'  => $size,
				'stock' => 20,
			),
			array_keys( $prices )
		);
		$this->assertTrue( extrachill_shop_setup_product_variations( $product, $sizes, 10.0 ) );
		$ids = array();
		foreach ( wc_get_product( $product )->get_children() as $id ) {
			$size         = get_term_by( 'slug', get_post_meta( $id, 'attribute_pa_size', true ), 'pa_size' )->name;
			$ids[ $size ] = $id;
			$variation    = wc_get_product( $id );
			$variation->set_regular_price( $prices[ $size ] );
			$variation->save();
		}
		return array( $product, $ids );
	}

	/**
	 * Create a pending merch order the way checkout leaves it.
	 *
	 * @param \WC_Product $product  Product bought.
	 * @param int         $quantity Quantity.
	 * @param string      $shipping Shipping charged; '0' adds no shipping line.
	 */
	private function create_order( \WC_Product $product, int $quantity = 2, string $shipping = '5' ): \WC_Order {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->add_product( $product, $quantity );
		if ( (float) $shipping > 0 ) {
			$line = new \WC_Order_Item_Shipping();
			$line->set_method_title( 'Shipping' );
			$line->set_method_id( 'extrachill_artist_shipping' );
			$line->set_total( $shipping );
			$order->add_item( $line );
		}
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_payment_method( 'extrachill_stripe_checkout' );
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/** Read an order again from the database. */
	private function reload( \WC_Order $order ): \WC_Order {
		return wc_get_order( $order->get_id() );
	}

	/** Route a Stripe event for an object, as the webhook does once its signature is verified. */
	private function stripe_event( string $type, array $data, ?string $account = null ) {
		$event = array(
			'id'     => 'evt_test',
			'object' => 'event',
			'type'   => $type,
			'data'   => array( 'object' => $data ),
		);
		if ( '' !== $account ) {
			$event['account'] = $account ?? $this->account;
		}
		return extrachill_shop_route_webhook_event( \Stripe\Event::constructFrom( $event ) );
	}

	/** A Session as Stripe reports it once paid, with more fields on top. */
	private function paid_session( string $session_id, array $fields = array(), string $intent = 'pi_test' ): array {
		$this->stripe->sessions[ $session_id ] = array_merge(
			$this->stripe->sessions[ $session_id ],
			array(
				'status'         => 'complete',
				'payment_status' => 'paid',
				'payment_intent' => $intent,
			)
		);
		return array_merge( $this->stripe->sessions[ $session_id ], $fields );
	}

	/** Start hosted checkout for an order and return the new Session's ID. */
	private function start_checkout( \WC_Order $order ): string {
		$session = extrachill_shop_start_merch_checkout( $order );
		$this->assertNotWPError( $session );
		return $session->id;
	}

	/** Start checkout and pay it, as the buyer does on Stripe. Returns the paid order. */
	private function pay( \WC_Order $order, string $intent = 'pi_test' ): \WC_Order {
		$session = $this->start_checkout( $order );
		$account = $this->stripe->sessions[ $session ]['account'];
		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', $this->paid_session( $session, array(), $intent ), $account ) );
		$order = $this->reload( $order );
		$this->assertSame( $intent, $order->get_meta( '_extrachill_payment_intent' ) );
		return $order;
	}

	/** Refund an order through WooCommerce and its gateway. */
	private function refund( \WC_Order $order, float $amount, string $reason = '' ) {
		return wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => $reason,
				'refund_payment' => true,
			)
		);
	}

	/** What a callback writes to the PHP error log. */
	private function logged( callable $callback ): string {
		$file     = wp_tempnam( 'shop-log' );
		$previous = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored below.
		try {
			$callback();
			return (string) file_get_contents( $file );
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log.
			wp_delete_file( $file );
		}
	}

	/** An order's notes, oldest first. */
	private function notes( \WC_Order $order ): array {
		return array_column( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'orderby' => 'date_created_gmt', 'order' => 'ASC' ) ), 'content' );
	}
}
