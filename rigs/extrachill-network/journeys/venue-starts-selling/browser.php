<?php
/** Browser observations, read-only links, and the local Stripe-hosted forms. */
defined( 'ABSPATH' ) || exit;

function venue_selling_show( array $fixture ): ?WP_Post {
	$posts = get_posts( array( 'post_type' => 'data_machine_events', 'post_status' => array( 'pending', 'publish' ), 'title' => $fixture['title'], 'numberposts' => 1 ) );
	return $posts[0] ?? null;
}

function venue_selling_webhook( string $type, array $object ): int {
	$payload = wp_json_encode( array( 'id' => 'evt_' . $object['id'] . '_' . $type, 'object' => 'event', 'type' => $type, 'account' => VENUE_SELLING_ACCOUNT, 'data' => array( 'object' => $object ) ) );
	$time = time();
	$result = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array( 'headers' => array( 'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $time . ',v1=' . hash_hmac( 'sha256', "$time.$payload", TICKET_NIGHT_SECRET ) ), 'body' => $payload ) );
	return (int) wp_remote_retrieve_response_code( $result );
}

add_action( 'plugins_loaded', static function () {
	if ( ! get_site_option( 'venue_selling_fixture' ) ) {
		return;
	}
	add_filter( 'extrachill_bypass_turnstile_verification', '__return_true' );
	add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
		$fixture = get_site_option( 'venue_selling_fixture' );
		if ( '/extrachill/v1/event-submissions' !== $request->get_route() || $fixture['title'] !== $request->get_param( 'event_title' ) ) {
			return $response;
		}
		$data = $response->get_data();
		$job_id = (int) ( $data['job_id'] ?? 0 );
		update_site_option( 'venue_selling_submission', array( 'actor' => get_current_user_id(), 'status' => $response->get_status(), 'job_id' => $job_id ) );
		if ( $job_id && function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler_QueueRunner' ) ) {
			$runner = ActionScheduler_QueueRunner::instance();
			$processed = array();
			// No cron in the rig: drain only the steps enqueued for this submission.
			$drain = static function () use ( $job_id, $runner, &$processed ) {
				$available = static fn( $value, $provider ) => 'openai' === $provider ? true : $value;
				add_filter( 'datamachine_wp_ai_client_availability', $available, 10, 2 );
				try {
					for ( $i = 0; $i < 5; ++$i ) {
						$found = false;
						foreach ( as_get_scheduled_actions( array( 'hook' => 'datamachine_execute_step', 'group' => 'data-machine', 'status' => 'pending', 'per_page' => 20 ) ) as $id => $action ) {
							if ( $job_id === (int) ( $action->get_args()['job_id'] ?? 0 ) ) {
								$runner->process_action( $id, 'Venue Starts Selling' );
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
			// Run as WP-Cron's queue runner would: no browser user, inside the
			// action_scheduler_run_queue context Data Machine authorizes, but
			// without letting the generic runner claim unrelated actions.
			global $wp_filter;
			$user = get_current_user_id();
			$queue_callbacks = $wp_filter['action_scheduler_run_queue'] ?? null;
			unset( $wp_filter['action_scheduler_run_queue'] );
			add_action( 'action_scheduler_run_queue', $drain );
			wp_set_current_user( 0 );
			try {
				do_action( 'action_scheduler_run_queue', 'Venue Starts Selling' );
			} finally {
				wp_set_current_user( $user );
				unset( $wp_filter['action_scheduler_run_queue'] );
				if ( null !== $queue_callbacks ) {
					$wp_filter['action_scheduler_run_queue'] = $queue_callbacks;
				}
			}
			// Evidence only: why the drained job ended where it did.
			global $wpdb;
			$diagnostics = array();
			foreach ( array_unique( array( $wpdb->prefix, $wpdb->base_prefix ) ) as $prefix ) {
				if ( $prefix . 'datamachine_jobs' === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'datamachine_jobs' ) ) ) ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, status_reason FROM %i WHERE job_id = %d AND engine_data LIKE %s', $prefix . 'datamachine_jobs', $job_id, '%' . $wpdb->esc_like( $fixture['title'] ) . '%' ), ARRAY_A );
					$diagnostics['job'] = $row ?: ( $diagnostics['job'] ?? null );
				}
				if ( $prefix . 'datamachine_logs' === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'datamachine_logs' ) ) ) ) {
					$logs = $wpdb->get_results( $wpdb->prepare( "SELECT level, message, context FROM %i WHERE level IN ('error','warning','critical') AND message NOT LIKE %s ORDER BY id DESC LIMIT 8", $prefix . 'datamachine_logs', 'OAuth Encryption%' ), ARRAY_A );
					$diagnostics['logs'][ $prefix ] = array_map( static fn( $row ) => $row['level'] . ': ' . $row['message'] . ' ' . substr( (string) $row['context'], 0, 400 ), $logs );
				}
			}
			update_site_option( 'venue_selling_submission', array_merge( get_site_option( 'venue_selling_submission', array() ), array( 'drained_actions' => $processed, 'diagnostics' => $diagnostics ) ) );
		}
		return $response;
	}, 10, 3 );

	// Replace inference, not the workflow or the real event upsert.
	add_filter( 'datamachine_wp_ai_client_text_result', static function ( $result, $request ) {
		$fixture = get_site_option( 'venue_selling_fixture' );
		foreach ( $request['messages'] ?? array() as $message ) {
			if ( 'tool' === ( $message['role'] ?? '' ) ) {
				return str_contains( wp_json_encode( $request['messages'] ), $fixture['title'] ) ? array( 'content' => 'Event processed.' ) : $result;
			}
		}
		foreach ( $request['messages'] ?? array() as $message ) {
			$content = $message['content'] ?? '';
			if ( ! is_string( $content ) || ! str_contains( $content, 'Title: ' . $fixture['title'] ) || ! preg_match( '/^Date: (\d{4}-\d{2}-\d{2})/m', $content, $date ) ) {
				continue;
			}
			preg_match( '/^Show time \(start\): (\d{2}:\d{2})/m', $content, $time );
			// Like a real model, describe the show from the submitter's notes.
			preg_match( '/^Notes: (.+)$/m', $content, $notes );
			return array( 'tool_calls' => array( array( 'id' => 'signal_room_event', 'name' => 'upsert_event', 'parameters' => array( 'title' => $fixture['title'], 'startDate' => $date[1], 'startTime' => $time[1] ?? '', 'venue' => $fixture['name'], 'description' => $notes[1] ?? '' ) ) ) );
		}
		return $result;
	}, 10, 2 );
}, 1 );

add_action( 'init', static function () {
	$fixture = get_site_option( 'venue_selling_fixture' );
	if ( $fixture && in_array( get_current_blog_id(), array_intersect_key( $fixture, array_flip( array( 'auth', 'community', 'events', 'shop' ) ) ), true ) && ! get_option( 'venue_selling_routes' ) ) {
		if ( ! get_option( 'permalink_structure' ) ) {
			$GLOBALS['wp_rewrite']->set_permalink_structure( '/%postname%/' );
		}
		flush_rewrite_rules( false );
		update_option( 'venue_selling_routes', true );
	}
}, 200 );

add_action( 'wp_loaded', static function () {
	$fixture = get_site_option( 'venue_selling_fixture' );
	$action = sanitize_key( $_GET['venue_selling'] ?? '' );
	if ( ! $fixture || ! $action ) {
		return;
	}
	$post = 'POST' === $_SERVER['REQUEST_METHOD'];
	if ( 'observe' === $action && $post ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'venue_selling_browser', array() );
		$label = sanitize_key( $data['label'] ?? '' );
		$entry = array( 'user' => get_current_user_id(), 'value' => $data['value'] ?? null );
		if ( $fixture['events'] === get_current_blog_id() ) {
			$show = venue_selling_show( $fixture );
			$entry['show'] = $show ? array( 'id' => $show->ID, 'status' => $show->post_status, 'venues' => wp_get_object_terms( $show->ID, 'venue', array( 'fields' => 'ids' ) ), 'offer' => get_post_meta( $show->ID, '_extrachill_ticket_offer', true ) ) : null;
		}
		$log[ $label ] = $entry;
		update_site_option( 'venue_selling_browser', $log );
		wp_send_json( true );
	}
	if ( $fixture['events'] === get_current_blog_id() ) {
		$show = venue_selling_show( $fixture );
		if ( 'review' === $action && get_current_user_id() === $fixture['reviewer'] && $show ) {
			wp_safe_redirect( get_edit_post_link( $show->ID, 'raw' ) );
		} elseif ( 'settings' === $action || 'claims' === $action ) {
			wp_safe_redirect( ec_events_get_venue_settings_url( $fixture['venue'], 'claims' === $action ? 'claims' : 'tickets' ) );
		} elseif ( $show && 'publish' === $show->post_status && in_array( $action, array( 'show', 'setup', 'door' ), true ) ) {
			$url = match ( $action ) {
				'setup' => extrachill_events_ticket_setup_url( $show->ID ),
				'door' => extrachill_events_guest_list_url( $show->ID ),
				default => get_permalink( $show ),
			};
			wp_safe_redirect( $url );
		} else {
			return;
		}
		exit;
	}
	if ( $fixture['shop'] !== get_current_blog_id() ) {
		return;
	}
	if ( 'onboarding' === $action ) {
		$link = get_option( 'venue_selling_account_link' );
		$account = get_option( 'venue_selling_stripe_account' );
		if ( ! $link || ! $account || (int) email_exists( $fixture['email'] ) !== get_current_user_id() || ! is_user_logged_in() ) {
			wp_die( 'This payout setup is not available.', '', array( 'response' => 403 ) );
		}
		if ( $post ) {
			check_admin_referer( 'venue_selling_onboarding' );
			$account['charges_enabled'] = $account['payouts_enabled'] = $account['details_submitted'] = true;
			update_option( 'venue_selling_stripe_account', $account, false );
			$status = venue_selling_webhook( 'account.updated', $account );
			update_option( 'venue_selling_account_webhook', $status, false );
			wp_safe_redirect( $link['return_url'] );
			exit;
		}
		echo '<h1>Test Stripe onboarding</h1><form method="post">';
		wp_nonce_field( 'venue_selling_onboarding' );
		echo '<button>Finish payout setup</button></form>';
		exit;
	}
	if ( 'checkout' === $action ) {
		$id = sanitize_text_field( $_GET['session'] ?? '' );
		$sessions = get_option( 'ticket_night_sessions', array() );
		$session = $sessions[ $id ] ?? null;
		if ( ! $session || (int) ( $session['metadata']['seller_id'] ?? 0 ) !== $fixture['venue'] || 'venue' !== $session['metadata']['seller_type'] ) {
			wp_die( 'This checkout is not available.', '', array( 'response' => 404 ) );
		}
		$order = wc_get_order( (int) $session['metadata']['order_id'] );
		if ( ! $order ) {
			wp_die( 'This order is not available.', '', array( 'response' => 404 ) );
		}
		if ( $post ) {
			check_admin_referer( 'venue_selling_checkout_' . $id );
			if ( 'open' === $session['status'] ) {
				$session['status'] = 'complete';
				$session['payment_status'] = 'paid';
				$sessions[ $id ] = $session;
				update_option( 'ticket_night_sessions', $sessions, false );
				update_option( 'venue_selling_payment_' . $id, venue_selling_webhook( 'checkout.session.completed', $session ), false );
			}
			wp_safe_redirect( str_replace( '{CHECKOUT_SESSION_ID}', $id, $session['success_url'] ), 303 );
			exit;
		}
		printf( '<h1>Test Stripe checkout</h1><p>Total including fees: %s</p><form method="post">', esc_html( number_format( (float) $order->get_total(), 2, '.', '' ) ) );
		wp_nonce_field( 'venue_selling_checkout_' . $id );
		echo '<button>Pay test order</button></form>';
		exit;
	}
}, 0 );
