<?php
/**
 * Buyer-facing paid ticket checkout composition.
 *
 * @package ExtraChillEvents
 */
defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/Abilities/TicketTypes.php';

// phpcs:disable WordPress.Security.NonceVerification.Recommended
/**
 * Read the Stripe return state for display. The state alone never authorizes
 * cancellation; Shop requires the signed token from this checkout.
 *
 * @return string 'success', 'cancelled' or ''.
 */
function extrachill_events_ticket_return_state(): string {
	if ( ! is_singular( 'data_machine_events' ) || ! isset( $_GET['tickets'] ) || ! is_string( $_GET['tickets'] ) ) {
		return '';
	}
	$state = sanitize_text_field( wp_unslash( $_GET['tickets'] ) );
	if ( 'cancelled' === $state ) {
		return $state;
	}
	if ( 'success' === $state && isset( $_GET['session_id'] ) && is_string( $_GET['session_id'] ) && '' !== trim( $_GET['session_id'] ) ) {
		return $state;
	}
	return '';
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended

/** Read the bearer token without changing the signed value. */
function extrachill_events_ticket_cancel_token(): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Shop verifies the signed token; do not normalize the signature.
	return isset( $_GET['cancel_token'] ) && is_string( $_GET['cancel_token'] ) ? wp_unslash( $_GET['cancel_token'] ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}

/**
 * Forward the signed cancellation to Shop.
 *
 * @param int $event_id Current event ID.
 * @return string 'cancelled' when Back closed the checkout, 'expired' when its
 *                hold had already run out, or '' when Shop did not confirm.
 */
function extrachill_events_cancel_ticket_checkout( int $event_id ): string {
	$token = extrachill_events_ticket_cancel_token();
	if ( $event_id <= 0 || ! function_exists( 'ec_ticket_checkout_cancel_annotations' ) || ! function_exists( 'ec_cross_site_rest_request_http' )
		|| ! defined( 'EXTRACHILL_SIGNED_TOKEN_MAX_LENGTH' ) || strlen( $token ) > EXTRACHILL_SIGNED_TOKEN_MAX_LENGTH
		|| ! preg_match( '/^' . EXTRACHILL_SIGNED_TOKEN_PATTERN_BODY . '$/D', $token ) ) {
		return '';
	}
	$endpoint = ec_ticket_ability_endpoint( 'cancel-ticket-checkout', ec_ticket_checkout_cancel_annotations() );
	$input    = array(
		'input' => array(
			'event' => $event_id,
			'token' => $token,
		),
	);
	$result   = ec_cross_site_rest_request_http( 'shop', $endpoint['method'], $endpoint['route'], array(
		'user_id' => 0,
		( in_array( $endpoint['method'], array( 'GET', 'DELETE' ), true ) ? 'query' : 'body' ) => $input,
	) );
	if ( ! is_array( $result ) || true !== ( $result['cancelled'] ?? false ) ) {
		return '';
	}
	delete_transient( 'extrachill_events_ticket_holds_v2_' . $event_id );
	return true === ( $result['expired'] ?? false ) ? 'expired' : 'cancelled';
}

/** Handle the Stripe return before rendering or caching the show page. */
function extrachill_events_handle_ticket_cancel_return(): void {
	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() || 'cancelled' !== extrachill_events_ticket_return_state() || '' === extrachill_events_ticket_cancel_token() ) {
		return;
	}
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	$event_id = get_queried_object_id();
	$outcome  = isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD'] ? extrachill_events_cancel_ticket_checkout( $event_id ) : '';
	if ( '' !== $outcome ) {
		set_query_var( 'extrachill_ticket_cancel_confirmed', $event_id );
		set_query_var( 'extrachill_ticket_checkout_expired', 'expired' === $outcome ? $event_id : 0 );
	}
}
add_action( 'template_redirect', 'extrachill_events_handle_ticket_cancel_return', 0 );

/**
 * Terms of Service URL shown on the ticket form.
 *
 * Shop owns the legal documents and records the accepted Terms version on
 * the ticket order. Shop is not active on Events, so this links the same
 * network Terms page unless Shop's helper happens to be loaded.
 *
 * @return string
 */
function extrachill_events_ticket_terms_url(): string {
	if ( function_exists( 'extrachill_shop_legal_document' ) ) {
		$url = extrachill_shop_legal_document( 'terms', 'url' );
	} else {
		$main = function_exists( 'ec_get_site_url' ) ? ec_get_site_url( 'main' ) : null;
		$url  = ( $main ? trailingslashit( $main ) : 'https://extrachill.com/' ) . 'terms-of-service/';
	}

	/**
	 * Filter the Terms of Service URL on the ticket checkout form.
	 *
	 * @param string $url Terms of Service URL.
	 */
	return (string) apply_filters( 'extrachill_events_ticket_terms_url', $url );
}

/** Subscribe only explicit, paid checkout consent to the immutable seller venue. */
function extrachill_events_ticket_subscribe_venue( array $seller, int $buyer, bool $consent, string $email = '' ): void {
	if ( $consent && $buyer <= 0 && function_exists( 'wp_get_ability' ) ) {
		$resolve = wp_get_ability( 'extrachill/resolve-account-by-email' );
		$account = $resolve ? $resolve->execute( array(
			'email'               => $email,
			'registration_source' => 'venue_show_updates',
		) ) : null;
		$buyer   = is_array( $account ) ? (int) ( $account['user_id'] ?? 0 ) : 0;
	}
	if ( ! $consent || $buyer <= 0 || 'venue' !== ( $seller['type'] ?? '' ) || ! function_exists( 'extrachill_users_subscribe_to_entity' ) ) {
		return;
	}
	$venue = get_term( (int) ( $seller['id'] ?? 0 ), 'venue' );
	if ( $venue instanceof WP_Term ) {
		$definition = extrachill_events_digest_scope( 'venue' );
		extrachill_users_subscribe_to_entity( $buyer, $definition['entity'], $definition['taxonomy'], $venue->slug );
	}
}

/**
 * Read the public offer through its owner ability.
 *
 * @param int    $post_id Event post ID.
 * @param string $code    Code the buyer entered ('' for none).
 * @return array|\WP_Error|null
 */
function extrachill_events_checkout_offer( $post_id, string $code = '' ) {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/get-event-ticket-offer' ) : null;
	$input   = array( 'event' => (int) $post_id );
	if ( '' !== $code ) {
		$input['code'] = $code;
	}
	return $ability ? $ability->execute( $input ) : null;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended
/**
 * The code a buyer entered on the event page. A read-only GET field that
 * only changes which prices are shown, so it needs no nonce.
 *
 * @return string
 */
function extrachill_events_checkout_entered_code(): string {
	if ( ! isset( $_GET['ticket_code'] ) || ! is_string( $_GET['ticket_code'] ) ) {
		return '';
	}
	return substr( strtoupper( trim( sanitize_text_field( wp_unslash( $_GET['ticket_code'] ) ) ) ), 0, 32 );
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended

/**
 * Read advisory checkout holds from Shop's owning runtime.
 *
 * Cache failures as zero too: checkout still enforces live inventory on Shop.
 *
 * @param int $event_id Event post ID.
 * @return int Held ticket quantity.
 */
function extrachill_events_checkout_held_quantity( int $event_id ): int {
	return extrachill_events_checkout_holds( $event_id )['held'];
}

/**
 * Advisory checkout holds for a show, in total and per ticket type.
 *
 * @param int $event_id Event post ID.
 * @return array{held: int, by_type: array<string,int>}
 */
function extrachill_events_checkout_holds( int $event_id ): array {
	$key    = 'extrachill_events_ticket_holds_v2_' . $event_id;
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return array(
			'held'    => max( 0, (int) ( $cached['held'] ?? 0 ) ),
			'by_type' => array_map( 'intval', (array) ( $cached['by_type'] ?? array() ) ),
		);
	}
	$result = function_exists( 'ec_cross_site_rest_request_http' ) ? ec_cross_site_rest_request_http(
		'shop',
		'GET',
		'/wp-abilities/v1/abilities/extrachill/get-event-ticket-holds/run',
		array(
			'user_id' => 0,
			'query'   => array( 'input' => array( 'event' => $event_id ) ),
		)
	) : null;
	$holds  = array(
		'held'    => is_array( $result ) ? max( 0, (int) ( $result['held'] ?? 0 ) ) : 0,
		'by_type' => is_array( $result ) ? array_map( 'intval', (array) ( $result['by_type'] ?? array() ) ) : array(),
	);
	set_transient( $key, $holds, 60 );
	return $holds;
}

/**
 * The offer's buyer-visible ticket types. An offer without any lists its
 * single price as one type.
 *
 * @param array $offer Public ticket offer.
 * @return array[]
 */
function extrachill_events_checkout_offer_types( array $offer ): array {
	if ( isset( $offer['ticket_types'] ) && is_array( $offer['ticket_types'] ) ) {
		return array_values( $offer['ticket_types'] );
	}
	return array(
		array(
			'id'               => 'general',
			'name'             => __( 'General admission', 'extrachill-events' ),
			'price_minor'      => (int) $offer['price_minor'],
			'unit_price_minor' => (int) $offer['price_minor'],
			'remaining'        => $offer['remaining'],
			'code_applies'     => false,
		),
	);
}

/** Read the buyer-facing price breakdown from Shop, without buyer details. */
function extrachill_events_checkout_prices( int $post_id, string $code, string $currency ): array {
	$input = array( 'event' => $post_id );
	if ( '' !== $code ) {
		$input['code'] = $code;
	}
	// The Shop ability is readonly, so the core ability runner exposes it on GET.
	$result = function_exists( 'ec_cross_site_rest_request_http' ) ? ec_cross_site_rest_request_http(
		'shop',
		'GET',
		'/wp-abilities/v1/abilities/extrachill/get-ticket-checkout-prices/run',
		array(
			'user_id' => 0,
			'query'   => array( 'input' => $input ),
		)
	) : null;
	return is_array( $result ) && ( $result['currency'] ?? null ) === $currency && is_array( $result['prices'] ?? null ) ? $result['prices'] : array();
}

/** Point buyers to Shop without passing any ticket or buyer information. */
function extrachill_events_render_lost_tickets_link(): void {
	$shop = function_exists( 'ec_get_site_url' ) ? ec_get_site_url( 'shop' ) : '';
	if ( $shop ) {
		echo '<p><a class="button-secondary button-small" href="' . esc_url( add_query_arg( 'recover-tickets', '1', trailingslashit( $shop ) ) ) . '">' . esc_html__( 'Lost your tickets?', 'extrachill-events' ) . '</a></p>';
	}
}

/**
 * Tell a returning fan their checkout timed out, and whether they can retry.
 *
 * @param bool $available Whether the show still has tickets to buy now.
 */
function extrachill_events_render_expired_checkout_notice( bool $available ): void {
	$message = $available
		? __( 'Your checkout timed out and expired, so the tickets you were holding were released. You can try again now.', 'extrachill-events' )
		: __( 'Your checkout timed out and expired, so the tickets you were holding were released. No tickets are available to buy right now.', 'extrachill-events' );
	echo '<div class="notice notice-info" role="status">' . esc_html( $message ) . '</div>';
}

/** Add to, rather than replace, the external ticket link. */
function extrachill_events_render_ticket_checkout( $post_id, $ticket_url = '', $timing = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature; the external link renders separately.
	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() ) {
		return;
	}
	$state = extrachill_events_ticket_return_state();
	if ( 'success' === $state ) {
		echo '<div class="notice notice-success" role="status"><strong>' . esc_html__( 'Your tickets are on the way', 'extrachill-events' ) . '</strong><p>' . esc_html__( 'Your passes arrive by email. Please check your inbox.', 'extrachill-events' ) . '</p></div>';
		extrachill_events_render_lost_tickets_link();
		return;
	}
	$entered_code = extrachill_events_checkout_entered_code();
	$offer        = extrachill_events_checkout_offer( $post_id, $entered_code );
	if ( is_array( $offer ) && ! empty( $offer['cancelled'] ) ) {
		echo '<p class="notice notice-info" role="status">' . esc_html__( 'This show has been cancelled.', 'extrachill-events' ) . '</p>';
		return;
	}
	// The availability-dependent expiry notice renders once stock is known.
	$expired = 'cancelled' === $state && get_query_var( 'extrachill_ticket_checkout_expired' ) === (int) $post_id;
	if ( 'cancelled' === $state && ! $expired ) {
		$message = '' === extrachill_events_ticket_cancel_token() || get_query_var( 'extrachill_ticket_cancel_confirmed' ) === (int) $post_id
			? __( 'Checkout was cancelled. You can try again when you are ready.', 'extrachill-events' )
			: __( 'We couldn’t confirm that checkout was cancelled. If you paid, check your email for your tickets. Otherwise, you can try again when tickets are available.', 'extrachill-events' );
		echo '<div class="notice notice-info" role="status">' . esc_html( $message ) . '</div>';
	}
	if ( ! is_array( $offer ) || empty( $offer['enabled'] ) ) {
		if ( $expired ) {
			extrachill_events_render_expired_checkout_notice( false );
		}
		return;
	}
	extrachill_events_render_lost_tickets_link();
	if ( empty( $offer['sale_open'] ) ) {
		if ( $expired ) {
			extrachill_events_render_expired_checkout_notice( false );
		}
		// Closed for other reasons (the show is over) renders nothing, not "Sold out".
		if ( 0 === $offer['remaining'] ) {
			echo '<p class="notice notice-info">' . esc_html__( 'Sold out', 'extrachill-events' ) . '</p>';
		}
		return;
	}
	// Keep the owner offer's remaining and sale_open unchanged for fulfilment.
	$available = $offer['remaining'];
	$offered   = extrachill_events_checkout_offer_types( $offer );
	$capped    = null !== $available || array_filter( $offered, static fn( $type ) => null !== $type['remaining'] );
	$holds     = $capped ? extrachill_events_checkout_holds( (int) $post_id ) : array(
		'held'    => 0,
		'by_type' => array(),
	);
	if ( null !== $available && $available > 0 ) {
		$available = max( 0, (int) $available - $holds['held'] );
		if ( 0 === $available ) {
			if ( $expired ) {
				extrachill_events_render_expired_checkout_notice( false );
			}
			echo '<p class="notice notice-info">' . esc_html__( 'All remaining tickets are being held in checkout. Check back in a few minutes.', 'extrachill-events' ) . '</p>';
			return;
		}
	}
	// Each type's own count, less its holds and never above the show's.
	$ticket_types = array();
	foreach ( $offered as $type ) {
		if ( null !== $type['remaining'] ) {
			$type['remaining'] = max( 0, (int) $type['remaining'] - (int) ( $holds['by_type'][ $type['id'] ] ?? 0 ) );
			$type['remaining'] = null === $available ? $type['remaining'] : min( $type['remaining'], (int) $available );
		}
		$ticket_types[] = $type;
	}
	if ( $expired ) {
		extrachill_events_render_expired_checkout_notice( (bool) array_filter( $ticket_types, static fn( $type ) => null === $type['remaining'] || $type['remaining'] > 0 ) );
	}
	$maximum         = null === $available ? 10 : min( 10, (int) $available );
	$is_partner_rsvp = function_exists( 'ec_events_is_partner_rsvp' ) && ec_events_is_partner_rsvp( (int) $post_id, $timing );
	$purchase_class  = 'past' === $timing || $is_partner_rsvp ? 'button-secondary' : 'button-primary';
	$prices          = extrachill_events_checkout_prices( (int) $post_id, (string) ( $offer['code']['code'] ?? '' ), $offer['currency'] );
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/ticket-checkout.php';
}
add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_ticket_checkout', 7, 3 );

/**
 * First-party tickets replace the external ticket link, never sit beside it.
 *
 * @param bool $show    Whether Data Machine Events would show its ticket button.
 * @param int  $post_id Event post ID.
 * @return bool
 */
function extrachill_events_hide_external_ticket_button( $show, $post_id ) {
	if ( ! $show || ! class_exists( \ExtraChillEvents\Abilities\TicketAbilities::class ) ) {
		return $show;
	}
	return empty( \ExtraChillEvents\Abilities\TicketAbilities::settings( (int) $post_id )['tickets_enabled'] );
}
add_filter( 'data_machine_events_show_ticket_button', 'extrachill_events_hide_external_ticket_button', 10, 2 );

/**
 * Advertise the first-party ticket offer instead of the scraped vendor.
 *
 * @param array $offers     Incoming Offer schema.
 * @param int   $post_id    Event post ID.
 * @param array $event_data Event data supplied by Data Machine Events.
 * @return array
 */
function extrachill_events_ticket_offer_schema( $offers, $post_id, $event_data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	if ( ! class_exists( \ExtraChillEvents\Abilities\TicketAbilities::class ) || empty( \ExtraChillEvents\Abilities\TicketAbilities::settings( (int) $post_id )['tickets_enabled'] ) ) {
		return $offers;
	}
	$offer = extrachill_events_checkout_offer( $post_id );
	if ( ! is_array( $offer ) ) {
		return $offers;
	}
	if ( ! empty( $offer['cancelled'] ) ) {
		return array();
	}
	$schema = array(
		'@type'         => 'Offer',
		'url'           => get_permalink( $post_id ),
		'price'         => ec_currency_from_minor( (int) $offer['price_minor'], $offer['currency'] ),
		'priceCurrency' => strtoupper( $offer['currency'] ),
		'availability'  => 0 === $offer['remaining'] ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
	);
	if ( isset( $offers['validFrom'] ) ) {
		$schema['validFrom'] = $offers['validFrom'];
	}
	return $schema;
}
add_filter( 'data_machine_events_offer_schema', 'extrachill_events_ticket_offer_schema', 10, 3 );

/**
 * Lead an event's share description with its current ticket state.
 *
 * Uses the same public offer state and wording as the calendar listings
 * ("Buy tickets — USD 30.00", "Sold out", "Cancelled"). Past shows and
 * events without native tickets keep their description unchanged.
 *
 * @param array $data Open Graph properties; Twitter cards reuse them.
 * @return array
 */
function extrachill_events_ticket_share_data( array $data ): array {
	if ( ! is_singular( 'data_machine_events' ) || ! function_exists( 'wp_get_ability' ) ) {
		return $data;
	}
	$ability = wp_get_ability( 'extrachill/get-calendar-ticket-offers' );
	$result  = $ability ? $ability->execute( array( 'events' => array( (int) get_queried_object_id() ) ) ) : null;
	$label   = is_array( $result ) ? (string) ( $result['offers'][0]['label'] ?? '' ) : '';
	if ( '' === $label ) {
		return $data;
	}
	$data['og:description'] = trim( $label . '. ' . ( $data['og:description'] ?? '' ) );
	return $data;
}
add_filter( 'extrachill_seo_open_graph_data', 'extrachill_events_ticket_share_data' );

/** Checkout runs on Shop, where the protected payment ability lives. */
function extrachill_events_enqueue_ticket_checkout() {
	if ( ! is_singular( 'data_machine_events' ) || ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() || 'success' === extrachill_events_ticket_return_state() ) {
		return;
	}
	$offer = extrachill_events_checkout_offer( get_queried_object_id(), extrachill_events_checkout_entered_code() );
	if ( ! is_array( $offer ) || empty( $offer['sale_open'] ) || ! function_exists( 'ec_get_site_url' ) ) {
		return;
	}
	wp_enqueue_script( 'ec-ticket-checkout', EXTRACHILL_EVENTS_PLUGIN_URL . 'assets/js/ticket-checkout.js', array(), EXTRACHILL_EVENTS_VERSION, true );
	wp_localize_script( 'ec-ticket-checkout', 'ecTicketCheckout', array(
		'url'   => trailingslashit( ec_get_site_url( 'shop' ) ) . 'wp-json/extrachill/v1/events/tickets/checkout',
		'error' => __( 'Unable to start checkout. Please try again.', 'extrachill-events' ),
		'terms' => __( 'Please agree to the Terms of Service to buy tickets.', 'extrachill-events' ),
		// Logged-in buyers send the network-wide auth cookie plus a REST nonce
		// so Shop records the order under their account (My Account > Tickets).
		'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
	) );
	if ( function_exists( 'ec_enqueue_turnstile_script' ) ) {
		ec_enqueue_turnstile_script();
	}
}
add_action( 'wp_enqueue_scripts', 'extrachill_events_enqueue_ticket_checkout' );
