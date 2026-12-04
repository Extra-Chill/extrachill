<?php
/**
 * Limited presale settings and shared inventory.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'ec_feature_ceilings', 'extrachill_shop_presale_ceiling' );

/** Keep presale authoring on the team rollout tier. */
function extrachill_shop_presale_ceiling( array $ceilings ): array {
	$ceilings['shop_presale'] = 'team';
	return $ceilings;
}

/** Whether the current seller/operator can configure presales. */
function extrachill_shop_can_configure_presale(): bool {
	return function_exists( 'ec_feature_available' ) && ec_feature_available( 'shop_presale' );
}

/** Product ability input/output properties. */
function extrachill_shop_presale_properties(): array {
	return array(
		'presale'                => array( 'type' => 'boolean' ),
		'presale_cap'            => array(
			'type'    => 'integer',
			'minimum' => 0,
		),
		'presale_ships_by'       => array( 'type' => 'string' ),
		'presale_acknowledgment' => array( 'type' => 'string' ),
	);
}

/** Read settings on the shop site, keyed by parent product ID. */
function extrachill_shop_presale_settings( int $product_id ): array {
	return array(
		'presale'                => 'yes' === get_post_meta( $product_id, '_extrachill_presale', true ),
		'presale_cap'            => (int) get_post_meta( $product_id, '_extrachill_presale_cap', true ),
		'presale_ships_by'       => (string) get_post_meta( $product_id, '_extrachill_presale_ships_by', true ),
		'presale_acknowledgment' => (string) get_post_meta( $product_id, '_extrachill_presale_acknowledgment', true ),
	);
}

/** Default acknowledgment template when no custom text is supplied. */
function extrachill_shop_presale_default_acknowledgment(): string {
	return __( "I understand this is a limited presale run of {cap}. It ships by {date}, and I'll be emailed when my order ships.", 'extrachill-shop' );
}

/** Validate before any writes without refilling an existing run. */
function extrachill_shop_prepare_presale( array $input, int $product_id = 0 ): array|WP_Error {
	$previous = $product_id ? extrachill_shop_presale_settings( $product_id ) : array( 'presale' => false );
	$changes  = array_intersect_key( $input, extrachill_shop_presale_properties() );
	if ( $changes && ! extrachill_shop_can_configure_presale() ) {
		return new WP_Error( 'presale_unavailable', __( 'Presale is not available to your account.', 'extrachill-shop' ), array( 'status' => 403 ) );
	}

	$settings = array_replace( $previous, $changes );
	if ( ! $settings['presale'] ) {
		return array(
			'presale' => false,
			'changed' => $previous['presale'],
		);
	}

	$cap   = (int) ( $settings['presale_cap'] ?? 0 );
	$date  = (string) ( $settings['presale_ships_by'] ?? '' );
	$parts = explode( '-', $date );
	if ( $cap < 1 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
		return new WP_Error( 'invalid_presale', __( 'A presale needs a positive cap and a valid ships-by date (YYYY-MM-DD).', 'extrachill-shop' ), array( 'status' => 400 ) );
	}
	if ( $changes && 'yes' !== get_option( 'woocommerce_manage_stock', 'yes' ) ) {
		return new WP_Error( 'presale_stock_disabled', __( 'Presales require WooCommerce inventory management.', 'extrachill-shop' ), array( 'status' => 400 ) );
	}
	// Once a run is enabled, keep its pool fixed. Never read and rewrite a live
	// stock count just to save a product form: WooCommerce owns all deductions.
	if ( $previous['presale'] && $cap !== $previous['presale_cap'] ) {
		return new WP_Error( 'presale_cap_locked', __( 'The cap cannot be changed on an existing presale.', 'extrachill-shop' ), array( 'status' => 400 ) );
	}

	$settings['presale_cap']            = $cap;
	$settings['presale_ships_by']       = $date;
	$settings['presale_acknowledgment'] = sanitize_text_field( $settings['presale_acknowledgment'] ?? '' );
	$settings['changed']                = (bool) $changes;
	$settings['initialize_stock']       = ! $previous['presale'];
	return $settings;
}

/** Persist settings and switch new presales to WooCommerce parent-managed stock. */
function extrachill_shop_save_presale( int $product_id, array $settings ): void {
	if ( $settings['changed'] ) {
		foreach ( array_keys( extrachill_shop_presale_properties() ) as $key ) {
			if ( $settings['presale'] ) {
				update_post_meta( $product_id, '_extrachill_' . $key, 'presale' === $key ? 'yes' : $settings[ $key ] );
			} else {
				delete_post_meta( $product_id, '_extrachill_' . $key );
			}
		}
	}

	if ( empty( $settings['initialize_stock'] ) ) {
		if ( ! $settings['presale'] && $settings['changed'] ) {
			delete_post_meta( $product_id, '_extrachill_presale_run' );
		}
		return;
	}
	update_post_meta( $product_id, '_extrachill_presale_run', wp_generate_uuid4() );

	// WooCommerce 11.1: WC_Product_Variation::get_stock_managed_by_id()
	// points at this parent when the variation's own manage_stock is off.
	$parent = wc_get_product( $product_id );
	if ( $parent instanceof WC_Product_Variable ) {
		foreach ( $parent->get_children() as $variation_id ) {
			extrachill_shop_presale_variation_stock( (int) $variation_id, 'instock' );
		}
	}
	if ( ! $parent ) {
		return;
	}
	$parent->set_manage_stock( true );
	$parent->set_backorders( 'no' );
	$parent->set_stock_quantity( $settings['presale_cap'] );
	$parent->set_stock_status( 'instock' );
	$parent->save();
}

/** Leave size variations to inherit the shared pool. */
function extrachill_shop_presale_variation_stock( int $variation_id, string $status ): void {
	$variation = wc_get_product( $variation_id );
	if ( ! $variation ) {
		return;
	}
	$variation->set_manage_stock( false );
	$variation->set_backorders( 'no' );
	$variation->set_stock_quantity( null );
	$variation->set_stock_status( $status );
	$variation->save();

	// Sizes are inserted as posts. A default false value may not be dirty on
	// the Woo object, but Woo's parent-to-child stock sync needs this meta row.
	update_post_meta( $variation_id, '_manage_stock', 'no' );
}

/** Public presale snapshot. The count is WooCommerce's remaining parent stock. */
function extrachill_shop_presale_display_data( int $product_id ): array {
	$settings = extrachill_shop_presale_settings( $product_id );
	return $settings['presale'] ? array(
		'presale_ships_by'  => $settings['presale_ships_by'],
		'presale_remaining' => max( 0, (int) get_post_meta( $product_id, '_stock', true ) ),
	) : array();
}

/** Display the presale in shop cards and the single-product summary. */
function extrachill_shop_render_presale( int $product_id ): void {
	$data = extrachill_shop_presale_display_data( $product_id );
	if ( ! $data ) {
		return;
	}
	printf(
		'<div class="taxonomy-badges"><strong class="taxonomy-badge">%s</strong><small>%s</small></div>',
		esc_html__( 'Presale', 'extrachill-shop' ),
		esc_html( sprintf( /* translators: 1: promised ship date, 2: remaining units. */ __( 'Ships by %1$s · %2$d remaining', 'extrachill-shop' ), $data['presale_ships_by'], $data['presale_remaining'] ) )
	);
}
