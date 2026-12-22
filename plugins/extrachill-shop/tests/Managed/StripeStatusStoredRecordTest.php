<?php
/**
 * Payout status from the stored seller record, on real WordPress (extrachill#2813).
 *
 * Stripe is counted at the SDK's HTTP client, below every Shop function.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

final class StripeStatusStoredRecordTest extends WP_UnitTestCase {
	private const ACCOUNT = 'acct_status_test';

	/** @var object Stripe HTTP client double. */
	private $stripe;
	private array $seller;
	private int $owner;
	private array $http = array();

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
		$this->assertNotSame( EC_BLOG_ID_EVENTS, get_current_blog_id() );
		update_site_option( 'ec_feature_tier_shop', 'public' );
		update_site_option( 'ec_feature_tier_venue_booking', 'public' );
		$this->assertTrue( extrachill_network_load_commerce_auth_providers() );
		( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array( 'secret_key' => 'sk_test_status' ) );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1, 3 );

		$this->stripe = new class() implements \Stripe\HttpClient\ClientInterface {
			public array $calls   = array();
			public array $account = array(
				'charges_enabled'   => true,
				'payouts_enabled'   => true,
				'details_submitted' => true,
			);

			public function request( $method, $url, $headers, $params, $has_file ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				$this->calls[] = strtoupper( $method ) . ' ' . wp_parse_url( $url, PHP_URL_PATH );
				$body          = array(
					'object'     => 'account',
					'id'         => basename( $url ),
					'controller' => array( 'fees' => array( 'payer' => 'account' ) ),
				);
				return array( wp_json_encode( $body + $this->account ), 200, array() );
			}
		};
		\Stripe\ApiRequestor::setHttpClient( $this->stripe );

		$this->owner  = self::factory()->user->create();
		$this->seller = array(
			'type' => 'venue',
			'id'   => $this->create_venue(),
		);
		$this->add_member( 'venue', $this->seller['id'], $this->owner, true );
		wp_set_current_user( $this->owner );
	}

	public function tear_down(): void {
		\Stripe\ApiRequestor::setHttpClient( null );
		parent::tear_down();
	}

	public function refuse_http( $pre, $args, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->http[] = $url;
		return new WP_Error( 'http_refused', $url );
	}

	private function create_venue(): int {
		return ec_with_blog( EC_BLOG_ID_EVENTS, static fn(): int => self::factory()->term->create( array( 'taxonomy' => 'venue' ) ) );
	}

	private function add_member( string $type, int $team_id, int $user_id, bool $is_owner, string $status = 'active' ): void {
		$store = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$this->assertNotFalse( $store->insert( $type, $store->new_row( $type, $team_id, $user_id, $is_owner, $user_id, $status ) ) );
	}

	private function key(): string {
		return 'extrachill_shop_stripe_seller_venue:' . $this->seller['id'];
	}

	/** Save a fresh, complete, active record, then apply raw changes (null removes a key). */
	private function store( array $changes = array() ): void {
		$this->assertTrue( extrachill_shop_set_seller_stripe_account_record( $this->seller, array(
			'account_id'          => self::ACCOUNT,
			'status'              => 'active',
			'onboarding_complete' => true,
			'status_synced_at'    => gmdate( 'c' ),
			'fee_payer'           => 'account',
			'charges_enabled'     => true,
			'payouts_enabled'     => true,
			'details_submitted'   => true,
		) ) );
		if ( $changes ) {
			update_option( $this->key(), array_filter( array_merge( get_option( $this->key() ), $changes ), static fn( $value ) => null !== $value ), false );
		}
	}

	private function status(): array {
		$result = wp_get_ability( 'extrachill/shop-stripe-status' )->execute( array( 'seller' => $this->seller ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	private function assert_one_live_read_then_stored(): void {
		$live = $this->status();
		$this->assertSame( array( 'GET /v1/accounts/' . self::ACCOUNT ), $this->stripe->calls );
		$this->assertSame( $live, $this->status(), 'The stored answer is identical to the live one.' );
		$this->assertCount( 1, $this->stripe->calls, 'The live read is stored and reused.' );
	}

	public function test_fresh_active_record_makes_no_stripe_or_cross_site_request(): void {
		$this->store();
		$result = $this->status();
		$fees   = $result['fees'];
		unset( $result['fees'] );
		$this->assertSame( array(
			'connected'            => true,
			'status'               => 'active',
			'can_receive_payments' => true,
			'charges_enabled'      => true,
			'payouts_enabled'      => true,
			'details_submitted'    => true,
		), $result );
		$this->assertSame( extrachill_shop_seller_fee_rates( $this->seller ), $fees );
		$this->assertSame( array(), $this->stripe->calls );
		$this->assertSame( array(), $this->http, 'Permission and status need no second site request.' );
	}

	public function test_missing_account_is_not_connected(): void {
		$result = $this->status();
		$this->assertFalse( $result['connected'] );
		$this->assertNull( $result['status'] );
		$this->assertSame( array(), $this->stripe->calls );
	}

	public function test_stale_record_is_checked_live(): void {
		$this->store( array( 'status_synced_at' => gmdate( 'c', time() - EXTRACHILL_SHOP_STRIPE_STATUS_FRESH_TTL ) ) );
		$this->assert_one_live_read_then_stored();
	}

	public function test_never_synced_record_is_checked_live(): void {
		$this->store( array( 'status_synced_at' => '' ) );
		$this->assert_one_live_read_then_stored();
	}

	public function test_future_sync_time_is_checked_live(): void {
		$this->store( array( 'status_synced_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ) ) );
		$this->assert_one_live_read_then_stored();
	}

	/** @dataProvider flags */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'flags' )]
	public function test_older_record_without_a_flag_is_checked_live_once( string $flag ): void {
		$this->store( array( $flag => null ) );
		$this->assert_one_live_read_then_stored();
	}

	public static function flags(): array {
		return array( array( 'charges_enabled' ), array( 'payouts_enabled' ), array( 'details_submitted' ) );
	}

	public function test_missing_payouts_flag_never_reads_as_enabled(): void {
		$this->store( array( 'payouts_enabled' => null ) );
		$this->stripe->account['payouts_enabled'] = false;
		$result                                   = $this->status();
		$this->assertFalse( $result['payouts_enabled'] );
		$this->assertFalse( $result['can_receive_payments'] );
		$this->assertSame( 'restricted', $result['status'] );
	}

	public function test_inactive_record_is_checked_live_every_time(): void {
		$this->stripe->account['payouts_enabled'] = false;
		$this->store( array(
			'status'          => 'restricted',
			'payouts_enabled' => false,
		) );
		$this->status();
		$this->status();
		$this->assertCount( 2, $this->stripe->calls );
	}

	public function test_record_for_another_account_is_not_trusted(): void {
		$this->store();
		$this->assertNotNull( extrachill_shop_get_fresh_account_status( $this->seller, self::ACCOUNT ) );
		$this->assertNull( extrachill_shop_get_fresh_account_status( $this->seller, 'acct_other' ) );

		// The account is bound to a different seller, so webhooks update that one.
		update_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', self::ACCOUNT ), array(
			'type' => 'venue',
			'id'   => $this->seller['id'] + 1,
		), false );
		$this->status();
		$this->assertCount( 1, $this->stripe->calls );
	}

	public function test_webhook_updates_the_stored_flags(): void {
		$this->store( array(
			'status'            => 'pending',
			'charges_enabled'   => null,
			'payouts_enabled'   => null,
			'details_submitted' => null,
		) );
		$account = array( 'id' => self::ACCOUNT ) + $this->stripe->account;
		extrachill_shop_handle_account_updated( \Stripe\Account::constructFrom( $account ) );
		$this->assertTrue( $this->status()['payouts_enabled'] );
		$this->assertSame( array(), $this->stripe->calls, 'The webhook alone makes the record trustworthy.' );

		extrachill_shop_handle_account_updated( \Stripe\Account::constructFrom( array( 'payouts_enabled' => false ) + $account ) );
		$record = get_option( $this->key() );
		$this->assertSame( array( 'restricted', true, false, true ), array( $record['status'], $record['charges_enabled'], $record['payouts_enabled'], $record['details_submitted'] ) );
	}

	public function test_only_an_active_owner_may_read_a_venue(): void {
		$this->store();
		$member = self::factory()->user->create();
		$paused = self::factory()->user->create();
		$this->add_member( 'venue', $this->seller['id'], $member, false );
		$this->add_member( 'venue', $this->seller['id'], $paused, true, 'paused' );
		$input = array( 'seller' => $this->seller );
		$this->assertTrue( extrachill_shop_authorize_seller_read_input( $input ) );
		foreach ( array( $member, $paused, self::factory()->user->create() ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( 'cannot_manage_seller', extrachill_shop_authorize_seller_read_input( $input )->get_error_code() );
		}
		wp_set_current_user( 0 );
		$this->assertSame( 'rest_not_logged_in', extrachill_shop_authorize_seller_read_input( $input )->get_error_code() );
	}

	public function test_promoter_owner_may_read_while_the_organization_is_active(): void {
		global $wpdb;
		// Shop does not register the promoter taxonomy, so store the row as Events does.
		$term = $this->create_venue();
		$this->assertFalse( taxonomy_exists( 'promoter' ) );
		$this->add_member( 'promoter', $term, $this->owner, true );
		ec_with_blog( EC_BLOG_ID_EVENTS, static function () use ( $wpdb, $term ): void {
			$wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => 'promoter' ), array( 'term_id' => $term ) );
			clean_term_cache( $term );
		} );
		$can = static fn( int $user_id, string $type = 'promoter' ): bool => extrachill_events_can_manage_seller_finances( $type, $term, $user_id );
		$this->assertFalse( $can( $this->owner ), 'An unverified organization has no finance authority.' );

		$set_status = static fn( string $status ) => ec_with_blog( EC_BLOG_ID_EVENTS, static function () use ( $term, $status ): void {
			update_term_meta( $term, '_ec_promoter_status', $status );
		} );
		$set_status( 'active' );
		$this->assertTrue( $can( $this->owner ) );
		$this->assertFalse( $can( self::factory()->user->create() ) );
		$this->assertFalse( $can( $this->owner, 'venue' ) );
		$set_status( 'revoked' );
		$this->assertFalse( $can( $this->owner ) );
	}
}
