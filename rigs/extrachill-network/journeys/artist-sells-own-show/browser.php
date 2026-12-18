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

/**
 * The rig has no dependable async cron. Run this site's pending actions for
 * the given hooks inside action_scheduler_run_queue, as the real queue runner
 * would (Data Machine authorizes system mail only there), without letting the
 * stock runner claim unrelated work.
 */
function artist_show_drain( array $hooks, string $group = '' ): int {
	if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_QueueRunner' ) ) {
		return 0;
	}
	global $wp_filter;
	$runner = ActionScheduler_QueueRunner::instance();
	$processed = 0;
	$drain = static function () use ( $runner, $hooks, $group, &$processed ) {
		for ( $pass = 0; $pass < 5; ++$pass ) {
			$found = false;
			foreach ( $hooks as $hook ) {
				$query = array( 'hook' => $hook, 'status' => 'pending', 'per_page' => 20 ) + ( '' === $group ? array() : array( 'group' => $group ) );
				foreach ( as_get_scheduled_actions( $query, 'ids' ) as $id ) {
					$runner->process_action( $id, 'Artist sells own show' );
					++$processed;
					$found = true;
				}
			}
			if ( ! $found ) {
				break;
			}
		}
	};
	$callbacks = $wp_filter['action_scheduler_run_queue'] ?? null;
	unset( $wp_filter['action_scheduler_run_queue'] );
	add_action( 'action_scheduler_run_queue', $drain );
	try {
		do_action( 'action_scheduler_run_queue', 'Artist sells own show' );
	} finally {
		unset( $wp_filter['action_scheduler_run_queue'] );
		if ( null !== $callbacks ) {
			$wp_filter['action_scheduler_run_queue'] = $callbacks;
		}
	}
	return $processed;
}

function artist_show_drain_mail(): void {
	artist_show_drain( array( 'datamachine_send_email_worker' ), 'data-machine-email' );
}

/** The artist's submitted show, in review or published. */
function artist_show_event(): ?WP_Post {
	$posts = get_posts( array( 'post_type' => 'data_machine_events', 'post_status' => array( 'pending', 'draft', 'publish' ), 'title' => ARTIST_SHOW_TITLE, 'numberposts' => 1 ) );
	return $posts[0] ?? null;
}

/** The new artist's profile, once they have made exactly one. */
function artist_show_artist_id(): int {
	$user = get_user_by( 'email', ARTIST_SHOW_EMAIL );
	$artists = $user && function_exists( 'ec_get_artists_for_user' ) ? ec_get_artists_for_user( $user->ID ) : array();
	return count( $artists ) === 1 ? (int) reset( $artists ) : 0;
}

add_action( 'plugins_loaded', static function () {
	if ( ! get_site_option( 'artist_show_fixture' ) ) {
		return;
	}
	// No cron in the rig: once the submission request returns, drain only the
	// workflow steps it queued, as WP-Cron's queue runner would (no browser user).
	add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
		if ( '/extrachill/v1/event-submissions' !== $request->get_route() || ARTIST_SHOW_TITLE !== $request->get_param( 'event_title' ) ) {
			return $response;
		}
		$job_id = (int) ( $response->get_data()['job_id'] ?? 0 );
		$evidence = array( 'actor' => get_current_user_id(), 'status' => $response->get_status(), 'job_id' => $job_id );
		if ( $job_id && function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler_QueueRunner' ) ) {
			$runner = ActionScheduler_QueueRunner::instance();
			$processed = array();
			$drain = static function () use ( $job_id, $runner, &$processed ) {
				$available = static fn( $value, $provider ) => 'openai' === $provider ? true : $value;
				add_filter( 'datamachine_wp_ai_client_availability', $available, 10, 2 );
				try {
					for ( $i = 0; $i < 5; ++$i ) {
						$found = false;
						foreach ( as_get_scheduled_actions( array( 'hook' => 'datamachine_execute_step', 'group' => 'data-machine', 'status' => 'pending', 'per_page' => 20 ) ) as $id => $action ) {
							if ( $job_id === (int) ( $action->get_args()['job_id'] ?? 0 ) ) {
								$runner->process_action( $id, 'Artist sells own show' );
								$processed[] = (int) $id;
								$found = true;
							}
						}
						if ( ! $found ) {
							break;
						}
					}
				} finally {
					remove_filter( 'datamachine_wp_ai_client_availability', $available );
				}
			};
			global $wp_filter;
			$user = get_current_user_id();
			$callbacks = $wp_filter['action_scheduler_run_queue'] ?? null;
			unset( $wp_filter['action_scheduler_run_queue'] );
			add_action( 'action_scheduler_run_queue', $drain );
			wp_set_current_user( 0 );
			try {
				do_action( 'action_scheduler_run_queue', 'Artist sells own show' );
			} finally {
				wp_set_current_user( $user );
				unset( $wp_filter['action_scheduler_run_queue'] );
				if ( null !== $callbacks ) {
					$wp_filter['action_scheduler_run_queue'] = $callbacks;
				}
			}
			// Evidence only: why the drained job ended where it did.
			global $wpdb;
			$evidence['drained_actions'] = $processed;
			foreach ( array_unique( array( $wpdb->prefix, $wpdb->base_prefix ) ) as $prefix ) {
				if ( $prefix . 'datamachine_jobs' === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'datamachine_jobs' ) ) ) ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, status_reason FROM %i WHERE job_id = %d AND engine_data LIKE %s', $prefix . 'datamachine_jobs', $job_id, '%' . $wpdb->esc_like( ARTIST_SHOW_TITLE ) . '%' ), ARRAY_A );
					$evidence['job'] = $row ?: ( $evidence['job'] ?? null );
				}
				if ( $prefix . 'datamachine_logs' === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'datamachine_logs' ) ) ) ) {
					$logs = $wpdb->get_results( $wpdb->prepare( "SELECT level, message, context FROM %i WHERE level IN ('error','warning','critical') AND message NOT LIKE %s ORDER BY id DESC LIMIT 8", $prefix . 'datamachine_logs', 'OAuth Encryption%' ), ARRAY_A );
					$evidence['logs'][ $prefix ] = array_map( static fn( $row ) => $row['level'] . ': ' . $row['message'] . ' ' . substr( (string) $row['context'], 0, 400 ), $logs );
				}
			}
			$show = artist_show_event();
			$evidence['show'] = $show ? array( 'id' => $show->ID, 'status' => $show->post_status, 'author' => (int) $show->post_author ) : null;
		}
		update_site_option( 'artist_show_workflow', $evidence );
		return $response;
	}, 10, 3 );

	// Replace inference only, not the workflow or the real event upsert.
	add_filter( 'datamachine_wp_ai_client_text_result', static function ( $result, $request ) {
		foreach ( $request['messages'] ?? array() as $message ) {
			if ( 'tool' === ( $message['role'] ?? '' ) ) {
				return str_contains( wp_json_encode( $request['messages'] ), ARTIST_SHOW_TITLE ) ? array( 'content' => 'Event processed.' ) : $result;
			}
		}
		foreach ( $request['messages'] ?? array() as $message ) {
			$content = $message['content'] ?? '';
			if ( ! is_string( $content ) || ! str_contains( $content, 'Title: ' . ARTIST_SHOW_TITLE ) || ! preg_match( '/^Date: (\d{4}-\d{2}-\d{2})/m', $content, $date ) ) {
				continue;
			}
			preg_match( '/^Show time \(start\): (\d{2}:\d{2})/m', $content, $time );
			preg_match( '/^Venue: (.+)$/m', $content, $venue );
			// Like a real model, bill the lineup the artist typed.
			preg_match( '/^Lineup: (.+)$/m', $content, $lineup );
			preg_match( '/^Notes: (.+)$/m', $content, $notes );
			$description = $notes[1] ?? trim( $lineup[1] ?? '' ) . ' plays ' . trim( $venue[1] ?? '' ) . '.';
			return array( 'tool_calls' => array( array( 'id' => 'far_signal_event', 'name' => 'upsert_event', 'parameters' => array( 'title' => ARTIST_SHOW_TITLE, 'startDate' => $date[1], 'startTime' => $time[1] ?? '', 'venue' => trim( $venue[1] ?? '' ), 'performer' => trim( $lineup[1] ?? '' ), 'description' => $description ) ) ) );
		}
		return $result;
	}, 10, 2 );
}, 1 );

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
		$entry = array( 'actor' => get_current_user_id(), 'value' => $data['value'] ?? null );
		if ( function_exists( 'ec_is_events_site' ) && ec_is_events_site() ) {
			$show = artist_show_event();
			$entry['show'] = $show ? array( 'id' => $show->ID, 'status' => $show->post_status, 'author' => (int) $show->post_author, 'offer' => get_post_meta( $show->ID, '_extrachill_ticket_offer', true ) ) : null;
		}
		if ( function_exists( 'ec_artist_shows_gather' ) ) {
			// What the profile's Shows section reads: the bound artist and its listed shows.
			$artist = artist_show_artist_id();
			$term = $artist ? (int) get_post_meta( $artist, '_artist_term_id', true ) : 0;
			$entry['profile_shows'] = array( 'artist' => $artist, 'term' => $term, 'shows' => $term ? ec_artist_shows_gather( $term ) : null );
		}
		$log[ sanitize_key( $data['label'] ?? '' ) ] = $entry;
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
	if ( 'inbox' === $action ) {
		// Captured mail for the signed-in person only; queued mail is sent first.
		$user = wp_get_current_user();
		artist_show_drain( array( 'extrachill_users_deliver_team_invitation', 'datamachine_send_email_worker' ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Test inbox</title><main><h1>Test inbox</h1>';
		foreach ( get_site_option( 'ticket_night_mail', array() ) as $mail ) {
			if ( $user->exists() && in_array( $user->user_email, (array) $mail['to'], true ) ) {
				echo '<article><h2>' . esc_html( $mail['subject'] ) . '</h2>' . wp_kses_post( make_clickable( $mail['message'] ) ) . '</article>';
			}
		}
		echo '</main>';
		exit;
	}
	if ( 'profile' === $action && get_current_blog_id() === $fixture['sites']['artist.extrachill.com'] ) {
		$artist = artist_show_artist_id();
		$url = $artist ? get_permalink( $artist ) : '';
		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}
		wp_die( 'No artist profile has been created.', '', array( 'response' => 404 ) );
	}
	if ( in_array( $action, array( 'review', 'show', 'door' ), true ) && ec_is_events_site() ) {
		// Navigation only: each lands on a real product screen, which does its own permission checks.
		$show = artist_show_event();
		if ( ! $show ) {
			status_header( 404 );
			echo 'The submitted show does not exist.';
			exit;
		}
		$url = match ( $action ) {
			'review' => get_edit_post_link( $show->ID, 'raw' ),
			'door' => extrachill_events_guest_list_url( $show->ID ),
			default => get_permalink( $show ),
		};
		wp_safe_redirect( $url ?: home_url( '/' ) );
		exit;
	}
	if ( 'checkout' === $action && function_exists( 'extrachill_shop_is_shop_site' ) && extrachill_shop_is_shop_site() ) {
		$id = sanitize_text_field( $_GET['session'] ?? '' );
		$sessions = get_option( 'ticket_night_sessions', array() );
		$session = $sessions[ $id ] ?? null;
		if ( ! $session || 'artist' !== ( $session['metadata']['seller_type'] ?? '' ) || artist_show_artist_id() !== (int) ( $session['metadata']['seller_id'] ?? 0 ) ) {
			wp_die( 'This checkout is not available.', '', array( 'response' => 404 ) );
		}
		$order = wc_get_order( (int) ( $session['metadata']['order_id'] ?? 0 ) );
		if ( ! $order ) {
			wp_die( 'This order is not available.', '', array( 'response' => 404 ) );
		}
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			check_admin_referer( 'artist_show_checkout_' . $id );
			if ( 'open' === $session['status'] ) {
				$session['status'] = 'complete';
				$session['payment_status'] = 'paid';
				$sessions[ $id ] = $session;
				update_option( 'ticket_night_sessions', $sessions, false );
				$payload = wp_json_encode( array( 'id' => 'evt_' . $id . '_completed', 'object' => 'event', 'type' => 'checkout.session.completed', 'account' => ARTIST_SHOW_ACCOUNT, 'data' => array( 'object' => $session ) ) );
				$time = time();
				$result = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array(
					'headers' => array( 'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $time . ',v1=' . hash_hmac( 'sha256', "$time.$payload", TICKET_NIGHT_SECRET ) ),
					'body' => $payload,
				) );
				update_option( 'artist_show_payment_' . $id, (int) wp_remote_retrieve_response_code( $result ), false );
			}
			wp_safe_redirect( str_replace( '{CHECKOUT_SESSION_ID}', $id, $session['success_url'] ), 303 );
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		printf( '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Test checkout</title><main><h1>Test Stripe checkout</h1><p>Total including fees: %s</p><form method="post">', esc_html( number_format( (float) $order->get_total(), 2, '.', '' ) ) );
		wp_nonce_field( 'artist_show_checkout_' . $id );
		echo '<button>Pay test order</button></form></main>';
		exit;
	}
	if ( 'bandmate-setup' === $action && ec_is_events_site() ) {
		// Navigation only: the bandmate's own show's ticket setup screen checks its own permissions.
		wp_safe_redirect( extrachill_events_ticket_setup_url( (int) $fixture['bandmate_event'] ) );
		exit;
	}
	if ( 'targets' === $action ) {
		// IDs a person could read off the page, for the forced sell-as-artist attempt.
		$show = function_exists( 'ec_is_events_site' ) && ec_is_events_site() ? artist_show_event() : null;
		wp_send_json( array( 'artist' => artist_show_artist_id(), 'show' => $show ? $show->ID : 0, 'bandmate_event' => (int) $fixture['bandmate_event'] ) );
	}
	if ( 'control' === $action && current_user_can( 'manage_options' ) && ec_is_events_site() ) {
		wp_safe_redirect( extrachill_events_ticket_setup_url( $fixture['control_event'] ) );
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
