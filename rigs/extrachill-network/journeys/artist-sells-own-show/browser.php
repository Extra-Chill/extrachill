<?php
/** Disposable provider boundary and read-only browser evidence. */
defined( 'ABSPATH' ) || exit;

const ARTIST_SHOW_EMAIL = 'signalroomtour@example.test';
const ARTIST_SHOW_ACCOUNT = 'acct_artist_show_fixture';
const ARTIST_SHOW_TITLE = 'Far Signal Tour at Signal Room';

function artist_show_account( bool $ready ): array {
	return array(
		'id' => ARTIST_SHOW_ACCOUNT, 'object' => 'account', 'charges_enabled' => $ready,
		'payouts_enabled' => $ready, 'details_submitted' => $ready,
		'controller' => array( 'fees' => array( 'payer' => 'account' ) ),
	);
}

add_filter( 'ticket_night_stripe_fixture_response', static function ( $response, $request, $params ) {
	if ( ! get_site_option( 'artist_show_fixture' ) ) {
		return $response;
	}
	if ( 'POST /v1/accounts' === $request ) {
		return artist_show_account( false );
	}
	if ( 'GET /v1/accounts/' . ARTIST_SHOW_ACCOUNT === $request ) {
		return artist_show_account( (bool) get_option( 'artist_show_stripe_completed' ) );
	}
	if ( 'POST /v1/account_links' === $request && ARTIST_SHOW_ACCOUNT === ( $params['account'] ?? '' ) ) {
		return array( 'object' => 'account_link', 'url' => home_url( '/?artist_show=provider' ), 'expires_at' => time() + 300 );
	}
	return $response;
}, 10, 3 );

add_filter( 'extrachill_bypass_turnstile_verification', static fn( $bypass ) => $bypass || (bool) get_site_option( 'artist_show_fixture' ) );

add_action( 'extrachill_event_submission', static function ( $submission, $job ) {
	if ( ARTIST_SHOW_TITLE === ( $submission['event_title'] ?? '' ) && get_site_option( 'artist_show_fixture' ) ) {
		update_site_option( 'artist_show_submission', array_intersect_key( $submission, array_flip( array( 'user_id', 'authenticated', 'event_title', 'event_date', 'venue_term_id' ) ) ) + array( 'job_id' => (int) $job['job_id'] ) );
	}
}, 10, 2 );

function artist_show_drain_mail(): void {
	if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_QueueRunner' ) ) {
		return;
	}
	$runner = ActionScheduler_QueueRunner::instance();
	$core = array( $runner, 'run' );
	$priority = has_action( 'action_scheduler_run_queue', $core );
	if ( false !== $priority ) {
		remove_action( 'action_scheduler_run_queue', $core, $priority );
	}
	$drain = static function () use ( $runner ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => 'datamachine_send_email_worker', 'group' => 'data-machine-email', 'status' => 'pending', 'per_page' => 20 ), 'ids' ) as $id ) {
			$runner->process_action( $id, 'Artist sells own show' );
		}
	};
	add_action( 'action_scheduler_run_queue', $drain );
	try {
		do_action( 'action_scheduler_run_queue', 'Artist sells own show' );
	} finally {
		remove_action( 'action_scheduler_run_queue', $drain );
		if ( false !== $priority ) {
			add_action( 'action_scheduler_run_queue', $core, $priority );
		}
	}
}

// The CLI seed switches sites without re-running their init hooks, so no
// fixture site has rules for its own post types and endpoints yet. Rebuild
// once per site in a real request. Hook wp_loaded at priority 1: a flush at
// init is deferred to wp_loaded 10, and the fixture redirects below exit
// before it would run, leaving the routes marked rebuilt but stale.
add_action( 'wp_loaded', static function () {
	$fixture = get_site_option( 'artist_show_fixture' );
	if ( $fixture && in_array( get_current_blog_id(), array_map( 'intval', $fixture['sites'] ), true ) && ! get_option( 'artist_show_routes' ) ) {
		flush_rewrite_rules( false );
		update_option( 'artist_show_routes', true );
	}
}, 1 );

add_action( 'wp_loaded', static function () {
	$fixture = get_site_option( 'artist_show_fixture' );
	$action = sanitize_key( $_GET['artist_show'] ?? '' );
	if ( ! $fixture || ! $action ) {
		return;
	}
	if ( 'observe' === $action && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'artist_show_browser', array() );
		$log[ sanitize_key( $data['label'] ?? '' ) ] = array( 'actor' => get_current_user_id(), 'value' => $data['value'] ?? null );
		if ( 'submission' === ( $data['label'] ?? '' ) ) {
			artist_show_drain_mail();
		}
		update_site_option( 'artist_show_browser', $log );
		wp_send_json( true );
	}
	if ( 'date' === $action ) {
		wp_send_json( $fixture['date'] );
	}
	if ( 'public-link' === $action && get_current_blog_id() === $fixture['sites']['extrachill.link'] ) {
		$user = get_user_by( 'email', ARTIST_SHOW_EMAIL );
		$artists = $user ? ec_get_artists_for_user( $user->ID ) : array();
		$page = count( $artists ) === 1 ? ec_users_get_artist_link_page_id( (int) reset( $artists ) ) : 0;
		$url = $page ? ec_get_link_page_public_url( $page ) : '';
		if ( $url && 'extrachill.link' === wp_parse_url( $url, PHP_URL_HOST ) ) {
			wp_safe_redirect( $url );
			exit;
		}
		wp_die( 'No public Link Page has been created.', '', array( 'response' => 404 ) );
	}
	if ( 'control' === $action && current_user_can( 'manage_options' ) && ec_is_events_site() ) {
		wp_safe_redirect( extrachill_events_ticket_setup_url( $fixture['control_event'] ) );
		exit;
	}
	if ( 'own-show' === $action && ec_is_events_site() ) {
		$events = get_posts( array( 'post_type' => 'data_machine_events', 'title' => ARTIST_SHOW_TITLE, 'post_status' => 'publish', 'author' => get_current_user_id(), 'numberposts' => 1, 'fields' => 'ids' ) );
		if ( is_user_logged_in() && $events ) {
			wp_safe_redirect( extrachill_events_ticket_setup_url( (int) reset( $events ) ) );
			exit;
		}
		status_header( 404 );
		echo 'The submitted show is not published under this account.';
		exit;
	}
	if ( 'provider' === $action && function_exists( 'extrachill_shop_is_shop_site' ) && extrachill_shop_is_shop_site() ) {
		$actor = wp_get_current_user();
		$calls = get_option( 'ticket_night_stripe_calls', array() );
		$links = array_values( array_filter( $calls, static fn( $call ) => 'POST /v1/account_links' === $call['call'] ) );
		$return = end( $links )['params']['return_url'] ?? '';
		if ( ARTIST_SHOW_EMAIL !== $actor->user_email || 'shop.extrachill.com' !== wp_parse_url( $return, PHP_URL_HOST ) ) {
			wp_die( 'No fake onboarding session.', '', array( 'response' => 403 ) );
		}
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			echo '<form method="post">';
			wp_nonce_field( 'artist_show_provider' );
			echo '<button>Finish test payout setup</button></form>';
			exit;
		}
		check_admin_referer( 'artist_show_provider' );
		update_option( 'artist_show_stripe_completed', true, false );
		$payload = wp_json_encode( array( 'id' => 'evt_artist_show_account', 'object' => 'event', 'type' => 'account.updated', 'account' => ARTIST_SHOW_ACCOUNT, 'data' => array( 'object' => artist_show_account( true ) ) ) );
		$time = time();
		$result = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array(
			'headers' => array( 'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $time . ',v1=' . hash_hmac( 'sha256', "$time.$payload", TICKET_NIGHT_SECRET ) ),
			'body' => $payload,
		) );
		$status = (int) wp_remote_retrieve_response_code( $result );
		update_option( 'artist_show_webhook_status', $status, false );
		if ( $status < 200 || $status >= 300 ) {
			wp_die( 'Fake payout setup could not finish.' );
		}
		wp_safe_redirect( $return );
		exit;
	}
} );
