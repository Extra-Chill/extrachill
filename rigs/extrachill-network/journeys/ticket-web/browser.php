<?php
/** Fixture routing, evidence collection and simulated provider completion. */
defined( 'ABSPATH' ) || exit;

function ticket_web_sales( array $f, bool $complete ): array {
	$sessions = get_option( 'ticket_night_sessions', array() );
	foreach ( $sessions as $session ) {
		if ( (int) $session['metadata']['event_id'] !== $f['event'] ) {
			continue;
		}
		$id = $session['id'];
		$order = wc_get_order( (int) $session['metadata']['order_id'] );
		$result = array( 'session' => $id, 'status' => $session['status'], 'return' => str_replace( '{CHECKOUT_SESSION_ID}', $id, $session['success_url'] ) );
		if ( $complete && 'open' === $session['status'] && $order ) {
			$session['status'] = 'complete';
			$session['payment_status'] = 'paid';
			$sessions[ $id ] = $session;
			update_option( 'ticket_night_sessions', $sessions, false );
			$body = wp_json_encode( array( 'id' => 'evt_ticket_web_' . $id, 'object' => 'event', 'type' => 'checkout.session.completed', 'account' => TICKET_NIGHT_ACCOUNT, 'data' => array( 'object' => $session ) ) );
			$t = time();
			$response = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array( 'headers' => array(
				'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $t . ',v1=' . hash_hmac( 'sha256', "$t.$body", TICKET_NIGHT_SECRET ),
			), 'body' => $body ) );
			$result['webhook'] = is_wp_error( $response ) ? array( 'error' => $response->get_error_code() ) : array( 'status' => wp_remote_retrieve_response_code( $response ), 'code' => json_decode( wp_remote_retrieve_body( $response ), true )['code'] ?? '' );
			$order = wc_get_order( $order->get_id() );
		}
		if ( $order ) {
			$result['order'] = array( 'status' => $order->get_status(), 'customer' => $order->get_customer_id(), 'total' => $order->get_total(), 'currency' => $order->get_currency(), 'refunds' => count( $order->get_refunds() ) );
			foreach ( get_option( 'ticket_night_stripe_calls', array() ) as $call ) {
				if ( 'POST /v1/checkout/sessions' === $call['call'] && (int) ( $call['params']['metadata']['order_id'] ?? 0 ) === $order->get_id() ) {
					$result['lines'] = $call['params']['line_items'];
				}
			}
		}
		return $result;
	}
	return array( 'missing' => 'No checkout session for the fixture event.' );
}

/**
 * Read-only evidence for the listing surfaces: the taxonomy queries behind the
 * archives and artist rows, and the Link Page section as stored.
 */
function ticket_web_diagnostics( array $f ): array {
	global $wpdb;
	$errors = array();
	$watch  = static function ( $query ) use ( $wpdb, &$errors ) {
		if ( $wpdb->last_error ) {
			$errors[] = array( 'error' => $wpdb->last_error, 'query' => substr( (string) $wpdb->last_query, 0, 600 ) );
		}
		return $query;
	};
	add_filter( 'query', $watch );
	$out = array();
	if ( function_exists( 'data_machine_events_query_events' ) ) {
		foreach ( array( 'venue' => $f['venue'], 'location' => $f['city'], 'artist' => $f['artist_term'] ) as $taxonomy => $term ) {
			$rows = data_machine_events_query_events( array( 'scope' => 'upcoming', 'fields' => 'ids', 'per_page' => 10, 'tax_filters' => array( $taxonomy => array( $term ) ) ) );
			$count = data_machine_events_query_events( array( 'scope' => 'upcoming', 'fields' => 'count', 'tax_filters' => array( $taxonomy => array( $term ) ) ) );
			$out[ $taxonomy ] = array( 'ids' => $rows['posts'] ?? null, 'total' => $rows['total'] ?? null, 'count' => $count['total'] ?? null, 'error' => $wpdb->last_error );
		}
	}
	if ( class_exists( '\\DataMachineEvents\\Abilities\\CalendarAbilities' ) ) {
		$calendar = new \DataMachineEvents\Abilities\CalendarAbilities();
		foreach ( array( 'venue' => array( 'archive_taxonomy' => 'venue', 'archive_term_id' => $f['venue'] ), 'location' => array( 'archive_taxonomy' => 'location', 'archive_term_id' => $f['city'] ), 'near' => array( 'geo_lat' => '32.7765', 'geo_lng' => '-79.9311' ) ) as $key => $args ) {
			$page = $calendar->executeGetCalendarPage( $args + array( 'include_html' => false ) );
			$out[ 'calendar-' . $key ] = is_array( $page ) ? array( 'total' => $page['total_event_count'] ?? null, 'counts' => $page['event_counts'] ?? null, 'error' => $wpdb->last_error ) : array( 'result' => is_wp_error( $page ) ? $page->get_error_code() : gettype( $page ) );
		}
	}
	if ( function_exists( 'extrachill_events_ability_upcoming_shows_for_owner' ) ) {
		$out['owner-shows'] = extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => (string) ( $f['link_owner'] ?? '' ), 'limit' => 5 ) );
	}
	$out['link-refresh'] = array( 'seed' => $f['link_refresh'] ?? null, 'events' => get_site_option( 'ticket_web_link_refresh', null ) );
	// The archive calendar's date buckets come from this aggregate on SQLite.
	if ( class_exists( '\\DataMachineEvents\\Abilities\\EventDateQueryAbilities' ) && class_exists( '\\DataMachineEvents\\Blocks\\Calendar\\Grouping\\LateNightCutoff' ) ) {
		$start = \DataMachineEvents\Blocks\Calendar\Grouping\LateNightCutoff::sql_display_date_expression( 'ed.start_datetime' );
		$sql = ( new \DataMachineEvents\Abilities\EventDateQueryAbilities() )->buildMatchingEventDateAggregateSql( array( 'scope' => 'upcoming', 'tax_filters' => array( 'venue' => array( (int) $f['venue'] ) ), 'order' => 'ASC' ), $start, 'DATE(ed.end_datetime)' );
		$rows = '' === $sql ? null : $wpdb->get_results( $sql );
		$out['venue-aggregate'] = array( 'sql' => $sql, 'rows' => $rows, 'error' => $wpdb->last_error ? substr( wp_strip_all_tags( $wpdb->last_error ), 0, 1500 ) : '' );
	}
	if ( function_exists( 'ec_with_link_page_storage_blog' ) ) {
		$out['link-stored'] = ec_with_link_page_storage_blog( static fn() => get_post_meta( $f['link_page'], '_link_page_links', true ) );
	}
	remove_filter( 'query', $watch );
	$out['sql-errors'] = array_slice( $errors, 0, 5 );
	$out['loopback-errors'] = get_site_option( 'ticket_night_loopback_errors', array() );
	return $out;
}

// Rebuild each fixture site's rules once, in a real request. Hook wp_loaded
// at priority 1: a flush at init is deferred to wp_loaded 10, and the fixture
// handler below exits before it would run, leaving routes marked built but stale.
add_action( 'wp_loaded', static function () {
	$f = get_site_option( 'ticket_web_fixture' );
	if ( ! $f || ! in_array( get_current_blog_id(), array( $f['events'], $f['shop'], $f['artist'], $f['link'] ), true ) || get_option( 'ticket_web_routes' ) ) {
		return;
	}
	if ( ! get_option( 'permalink_structure' ) ) {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}
	flush_rewrite_rules( false );
	update_option( 'ticket_web_routes', true );
	// The upcoming-shows source registers only where Events loads, as when a
	// host saves the show there: build the artist's Link Page snapshot then.
	if ( get_current_blog_id() === $f['events'] && function_exists( 'ec_refresh_link_page_sections_for_source' ) ) {
		$refresh = ec_refresh_link_page_sections_for_source( 'upcoming_events', (string) ( $f['link_owner'] ?? '' ) );
		update_site_option( 'ticket_web_link_refresh', is_wp_error( $refresh ) ? $refresh->get_error_code() : $refresh );
	}
}, 1 );

add_action( 'wp_loaded', static function () {
	$f = get_site_option( 'ticket_web_fixture' );
	$action = sanitize_key( $_GET['ticket_web'] ?? '' );
	if ( ! $f || ! $action ) {
		return;
	}
	if ( 'observe' === $action && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'ticket_web_browser', array() );
		$log[ sanitize_key( $data['label'] ?? '' ) ] = $data['value'] ?? null;
		update_site_option( 'ticket_web_browser', $log );
		wp_send_json( true );
	}
	if ( get_current_blog_id() === $f['shop'] && (int) get_current_user_id() === $f['seller'] && 'POST' === $_SERVER['REQUEST_METHOD'] && in_array( $action, array( 'complete', 'sales' ), true ) ) {
		wp_send_json( ticket_web_sales( $f, 'complete' === $action ) );
	}
	if ( 'return' === $action && get_current_blog_id() === $f['shop'] && (int) get_current_user_id() === $f['buyer'] ) {
		$sale = ticket_web_sales( $f, false );
		if ( (int) ( $sale['order']['customer'] ?? 0 ) === $f['buyer'] && 'complete' === $sale['status'] && 'events.extrachill.com' === wp_parse_url( $sale['return'], PHP_URL_HOST ) ) {
			wp_redirect( $sale['return'] ); // The fenced Stripe fake's Events return URL.
			exit;
		}
	}
	if ( 'state' === $action && get_current_blog_id() === $f['events'] ) {
		$event = $f['event'];
		$settings = \ExtraChillEvents\Abilities\TicketAbilities::settings( $event );
		global $wpdb;
		$passes = $wpdb->get_results( $wpdb->prepare( 'SELECT code, status, user_id, order_reference FROM %i WHERE event_id = %d', $wpdb->prefix . 'ec_event_rsvp_passes', $event ), ARRAY_A );
		$mail = get_site_option( 'ticket_night_mail', array() );
		wp_send_json( array(
			'diag' => ticket_web_diagnostics( $f ),
			'price' => $settings['ticket_types'][0]['price_minor'] ?? null,
			'quantity' => $settings['ticket_quantity'], 'enabled' => $settings['tickets_enabled'],
			'cancelled' => (bool) get_post_meta( $event, \ExtraChillEvents\Abilities\TicketAbilities::CANCELLED_META, true ),
			'going' => ec_users_is_event_marked( $f['buyer'], $event, $f['events'] ),
			'passes' => $passes,
			'mailed' => (bool) array_filter( $mail, static fn( $m ) => in_array( 'ticket-web-buyer@example.invalid', (array) $m['to'], true ) && ! empty( $passes[0]['code'] ) && str_contains( $m['message'], $passes[0]['code'] ) ),
		) );
	}
	if ( in_array( $action, array( 'manifest', 'go' ), true ) ) {
		$blog = get_current_blog_id();
		if ( $blog === $f['artist'] ) {
			$out = array( 'artist' => get_permalink( $f['profile'] ) );
		}
		if ( $blog === $f['link'] ) {
			$out = array( 'link' => $f['link_url'] );
		}
		if ( $blog === $f['events'] ) {
			$event = $f['event'];
			$out = array( 'id' => $event, 'event' => get_permalink( $event ), 'venue' => get_term_link( $f['venue'], 'venue' ), 'city' => get_term_link( $f['city'], 'location' ), 'partnerKey' => $f['partner_key'] );
			if ( (int) get_current_user_id() === $f['seller'] ) {
				$out['setup'] = extrachill_events_ticket_setup_url( $event );
				$out['manage'] = ec_events_get_venue_settings_url( $f['venue'], 'tickets' );
			}
		}
		if ( 'manifest' === $action && isset( $out ) ) {
			wp_send_json( $out );
		}
		$url = $out[ sanitize_key( $_GET['surface'] ?? '' ) ] ?? null;
		if ( 'go' === $action && is_string( $url ) && wp_parse_url( $url, PHP_URL_HOST ) === get_site( $blog )->domain ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
	wp_send_json_error( null, 404 );
}, 0 );
