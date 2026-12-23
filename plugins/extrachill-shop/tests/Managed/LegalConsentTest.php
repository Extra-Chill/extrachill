<?php
/**
 * Buyer Terms consent at checkout and Seller Agreement acceptance before
 * Stripe onboarding.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class LegalConsentTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** A venue without a Stripe account. */
	private array $venue;

	public function set_up(): void {
		$this->set_up_shop();
		$this->venue = $this->create_venue( 'New Room' );
		$this->add_member( $this->venue, $this->owner );
		wp_set_current_user( $this->owner );
	}

	private function onboard( array $extra = array() ) {
		return wp_get_ability( 'extrachill/shop-stripe-onboarding-link' )->execute( $extra + array( 'seller' => $this->venue ) );
	}

	/** Stored acceptances for a seller, or false. */
	private function acceptances( array $seller ) {
		return get_option( 'extrachill_shop_seller_agreement_' . $seller['type'] . ':' . $seller['id'] );
	}

	/** Publish a new Seller Agreement version. */
	private function publish_agreement( string $version ): void {
		add_filter(
			'extrachill_shop_legal_documents',
			static function ( $docs ) use ( $version ) {
				$docs['seller_agreement']['version'] = $version;
				return $docs;
			}
		);
	}

	public function test_legal_documents_are_one_filterable_source(): void {
		$documents = extrachill_shop_legal_documents();
		$this->assertSame( 'https://extrachill.com/terms-of-service/', $documents['terms']['url'] );
		$this->assertSame( '2026-11-14', $documents['terms']['version'] );
		$this->assertSame( 'https://extrachill.com/seller-agreement/', $documents['seller_agreement']['url'] );
		$this->assertSame( '2026-11-14', $documents['seller_agreement']['version'] );
		$this->assertSame( 'https://extrachill.com/privacy-policy/', $documents['privacy']['url'] );

		$this->publish_agreement( '2027-01-01' );
		$this->assertSame( '2027-01-01', extrachill_shop_legal_document( 'seller_agreement', 'version' ) );
		$this->assertSame( 'https://extrachill.com/seller-agreement/', extrachill_shop_legal_document( 'seller_agreement', 'url' ) );
	}

	public function test_onboarding_forwards_a_valid_network_return_url(): void {
		$url    = 'https://shop.extrachill.com/venue-settings/?venue_id=1524#tab-tickets';
		$result = $this->onboard( array( 'accept_seller_agreement' => true, 'return_to' => $url ) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $url, $this->stripe->requests( 'POST account_links' )[0]['params']['return_url'] );
	}

	public function test_onboarding_rejects_invalid_return_urls_before_contacting_stripe(): void {
		foreach ( array( 'https://example.com/', 'https://shop.extrachill.com.example.com/', '//shop.extrachill.com/', 'https://user@shop.extrachill.com/', 'https://shop.extrachill.com:8443/' ) as $url ) {
			$result = $this->onboard( array( 'accept_seller_agreement' => true, 'return_to' => $url ) );
			$this->assertSame( 'invalid_return_url', $result->get_error_code(), $url );
		}
		$this->assertSame( array(), $this->stripe->calls );
		$this->assertFalse( $this->acceptances( $this->venue ) );
	}

	public function test_onboarding_is_blocked_without_seller_agreement_acceptance(): void {
		$result = $this->onboard();

		$this->assertSame( 'seller_agreement_required', $result->get_error_code() );
		$this->assertSame( 'https://extrachill.com/seller-agreement/', $result->get_error_data()['seller_agreement_url'] );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'https://extrachill.com/seller-agreement/', $result->get_error_message() );

		$explicit_no = $this->onboard( array( 'accept_seller_agreement' => false ) );
		$this->assertSame( 'seller_agreement_required', $explicit_no->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls, 'No Stripe account or link before acceptance.' );
		$this->assertFalse( $this->acceptances( $this->venue ) );
	}

	public function test_accepting_records_acceptance_and_allows_onboarding(): void {
		$this->use_shop_domain();
		$result  = $this->onboard( array( 'accept_seller_agreement' => true ) );
		$account = extrachill_shop_get_seller_stripe_account_record( $this->venue )['account_id'];

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'https://connect.stripe.com/setup/e/' . $account, $result['url'] );
		$this->assertSame( '2026-11-14', $result['seller_agreement_version'] );
		$this->assertSame( array( 'POST accounts', 'POST account_links' ), array_column( $this->stripe->calls, 'call' ) );
		$payments = 'https://shop.extrachill.com/manage/?seller=venue%3A' . $this->venue['id'] . '&tab=payments';
		$this->assertSame(
			array(
				'account'     => $account,
				'refresh_url' => $payments . '&stripe_refresh=1',
				'return_url'  => $payments,
				'type'        => 'account_onboarding',
			),
			$this->stripe->calls[1]['params']
		);

		$record = $this->acceptances( $this->venue )[ $this->owner ];
		$this->assertSame( $this->owner, $record['user_id'] );
		$this->assertSame( 'web', $record['channel'] );
		$this->assertArrayNotHasKey( 'confirmation_reference', $record );
		$this->assertSame( $this->venue, $record['seller'] );
		$this->assertSame( '2026-11-14', $record['version'] );
		$this->assertNotFalse( strtotime( $record['accepted_at'] ) );

		// Acceptance persists: later links don't need the flag again.
		$this->assertTrue( $this->onboard()['success'] );
		$this->assertCount( 1, $this->stripe->requests( 'POST accounts' ), 'The account is reused.' );
	}

	public function test_agent_requires_confirmed_grant_and_records_its_provenance(): void {
		$input = array( 'seller' => $this->venue, 'accept_seller_agreement' => true );
		$call  = static fn() => wp_get_ability( 'extrachill/shop-stripe-onboarding-link' )->execute( $input );
		$error = ec_human_confirmation_with_context( array( 'can_confirm' => false ), $call );
		$this->assertSame( 'seller_agreement_required', $error->get_error_code() );
		$this->assertStringContainsString( 'Payments tab', $error->get_error_message() );
		$challenge = ec_human_confirmation_with_context( array( 'can_confirm' => true ), $call );
		$this->assertSame( 'human_confirmation_required', $challenge->get_error_code() );
		$this->assertFalse( $this->acceptances( $this->venue ) );
		$this->assertSame( array(), $this->stripe->calls );

		$handle  = ec_human_confirmation_store(
			'grant',
			array(
				'key'     => 'seller_agreement',
				'channel' => 'mcp_elicitation',
				'binding' => array(
					'ability' => 'extrachill/shop-stripe-onboarding-link',
					'input'   => ec_human_confirmation_digest( $input ),
					'version' => $challenge->get_error_data()['confirmation']['version'],
					'blog'    => get_current_blog_id(),
				),
			)
		);
		$context = ec_human_confirmation_rehydrate( $handle );
		$this->assertTrue( ec_human_confirmation_with_context( $context, $call )['success'] );
		$record = extrachill_shop_get_seller_agreement_acceptance( $this->venue, $this->owner );
		$this->assertSame( $this->owner, $record['user_id'] );
		$this->assertSame( '2026-11-14', $record['version'] );
		$this->assertEqualsWithDelta( time(), strtotime( $record['accepted_at'] ), 5 );
		$this->assertSame( 'mcp_elicitation', $record['channel'] );
		$this->assertSame( hash( 'sha256', $handle ), $record['confirmation_reference'] );
		$this->assertSame( 'seller_agreement_required', ec_human_confirmation_with_context( $context, $call )->get_error_code(), 'A grant is used once.' );
	}

	public function test_acceptance_is_per_user_per_seller_and_per_version(): void {
		$this->onboard( array( 'accept_seller_agreement' => true ) );

		// Another manager of the same venue has not accepted.
		$manager = self::factory()->user->create();
		$this->add_member( $this->venue, $manager );
		wp_set_current_user( $manager );
		$this->assertSame( 'seller_agreement_required', $this->onboard()->get_error_code() );

		// The same user has not accepted for a different seller.
		wp_set_current_user( $this->owner );
		$artist = $this->create_artist( 'The Band', $this->owner );
		$this->assertSame( 'seller_agreement_required', $this->onboard( array( 'seller' => $artist ) )->get_error_code() );

		// A new Seller Agreement version requires fresh acceptance.
		$this->publish_agreement( '2027-01-01' );
		$this->assertFalse( extrachill_shop_has_accepted_seller_agreement( $this->venue, $this->owner ) );
		$this->assertSame( 'seller_agreement_required', $this->onboard()->get_error_code() );
		$this->assertTrue( $this->onboard( array( 'accept_seller_agreement' => true ) )['success'] );
		$this->assertSame( '2027-01-01', extrachill_shop_get_seller_agreement_acceptance( $this->venue, $this->owner )['version'] );
	}

	public function test_onboarding_ability_input_schema_is_closed(): void {
		$ability = wp_get_ability( 'extrachill/shop-stripe-onboarding-link' );
		$schema  = $ability->get_input_schema();

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( 'boolean', $schema['properties']['accept_seller_agreement']['type'] );
		$this->assertArrayNotHasKey( 'artist_id', $schema['properties'] );

		$input = array( 'seller' => $this->venue );
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'cannot_manage_seller', $ability->check_permissions( $input )->get_error_code(), 'Onboarding access is decided by extrachill_shop_can_manage_seller().' );
	}

	public function test_store_api_checkout_records_terms_acceptance_meta(): void {
		$order = $this->create_order( $this->create_product( null ) );
		$this->assertSame( 10, has_action( 'woocommerce_store_api_checkout_order_processed', 'extrachill_shop_record_checkout_terms_acceptance' ) );

		extrachill_shop_record_checkout_terms_acceptance( $order );

		// Read before the reload: the sandbox's SQLite rewrites ISO dates it stores.
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $order->get_meta( '_extrachill_terms_accepted_at' ) );
		$order = $this->reload( $order );
		$this->assertEqualsWithDelta( time(), strtotime( $order->get_meta( '_extrachill_terms_accepted_at' ) ), 5 );
		$this->assertSame( '2026-11-14', $order->get_meta( '_extrachill_terms_version' ) );

		// Non-order payloads are ignored.
		extrachill_shop_record_checkout_terms_acceptance( null );
	}

	public function test_render_forces_required_checkbox_on_terms_block_only(): void {
		$block = apply_filters(
			'render_block_data',
			array(
				'blockName' => 'woocommerce/checkout-terms-block',
				'attrs'     => array(
					'checkbox'      => false,
					'showSeparator' => false,
				),
			),
			array(),
			null
		);
		$this->assertTrue( $block['attrs']['checkbox'] );
		$this->assertFalse( $block['attrs']['showSeparator'] );
		$this->assertStringContainsString( 'href="https://extrachill.com/terms-of-service/"', $block['attrs']['text'] );
		$this->assertStringContainsString( 'href="https://extrachill.com/privacy-policy/"', $block['attrs']['text'] );

		$other = array(
			'blockName' => 'woocommerce/checkout-actions-block',
			'attrs'     => array(),
		);
		$this->assertSame( $other, extrachill_shop_require_checkout_terms_block( $other ) );
	}

	/** Checkout page markup around the inner fields blocks. */
	private function checkout_markup( string $fields ): string {
		return "<!-- wp:woocommerce/checkout -->\n<div><!-- wp:woocommerce/checkout-fields-block -->\n<div>" . $fields
			. "<!-- wp:woocommerce/checkout-actions-block -->\n<div></div>\n<!-- /wp:woocommerce/checkout-actions-block --></div>\n<!-- /wp:woocommerce/checkout-fields-block --></div>\n<!-- /wp:woocommerce/checkout -->";
	}

	/** Provision a checkout page that holds some markup, and return what it stores. */
	private function provision( string $content ): string {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => wp_slash( $content ) ) );
		update_option( 'woocommerce_checkout_page_id', $page );
		delete_option( 'extrachill_shop_checkout_terms_provisioned' );
		extrachill_shop_maybe_provision_checkout_terms();
		return get_post( $page )->post_content;
	}

	public function test_provisioning_updates_existing_terms_block(): void {
		$content = $this->checkout_markup( "<!-- wp:woocommerce/checkout-terms-block {\"showSeparator\":false} -->\n<div class=\"wp-block-woocommerce-checkout-terms-block\"></div>\n<!-- /wp:woocommerce/checkout-terms-block -->\n\n" );
		$updated = extrachill_shop_ensure_checkout_terms_markup( $content );
		$attrs   = $this->terms_attrs( $updated );

		$this->assertTrue( $attrs['checkbox'] );
		$this->assertFalse( $attrs['showSeparator'] );
		$this->assertSame( extrachill_shop_checkout_terms_text(), $attrs['text'] );
		$this->assertSame( 1, substr_count( $updated, '<!-- wp:woocommerce/checkout-terms-block' ) );
		$this->assertStringNotContainsString( '<a href', substr( $updated, 0, strpos( $updated, '-->', strpos( $updated, 'checkout-terms-block' ) ) ), 'Delimiter JSON escapes HTML.' );
		$this->assertSame( $updated, extrachill_shop_ensure_checkout_terms_markup( $updated ), 'Provisioning is idempotent.' );

		// The page is saved on a visitor's request, so core's HTML filter reorders the link attributes.
		$stored = $this->terms_attrs( $this->provision( $content ) );
		$this->assertTrue( $stored['checkbox'] );
		$this->assertFalse( $stored['showSeparator'] );
		$this->assertSame( wp_kses_post( extrachill_shop_checkout_terms_text() ), $stored['text'] );
		$revisions = did_action( 'post_updated' );
		extrachill_shop_maybe_provision_checkout_terms();
		$this->assertSame( $revisions, did_action( 'post_updated' ), 'A provisioned page is left alone.' );
	}

	public function test_provisioning_inserts_missing_terms_block_before_actions(): void {
		$updated = $this->provision( $this->checkout_markup( '' ) );

		$this->assertTrue( $this->terms_attrs( $updated )['checkbox'] );
		$this->assertLessThan(
			strpos( $updated, '<!-- wp:woocommerce/checkout-actions-block' ),
			strpos( $updated, '<!-- wp:woocommerce/checkout-terms-block' )
		);
		$this->assertStringContainsString( '<!-- /wp:woocommerce/checkout-terms-block -->', $updated );

		$shortcode = '[woocommerce_checkout]';
		$this->assertSame( $shortcode, $this->provision( $shortcode ) );
	}

	/** Attributes of the terms block, as WordPress parses them. */
	private function terms_attrs( string $content ): array {
		$this->assertSame( 1, preg_match( '#<!-- wp:woocommerce/checkout-terms-block (\{.*?\}) -->#s', $content, $matches ) );
		return json_decode( $matches[1], true );
	}
}
