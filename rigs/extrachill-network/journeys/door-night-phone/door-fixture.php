<?php
/**
 * Journey fixture mu-plugin: door-night-phone.
 *
 * Mounted only when this journey is selected. It replaces things the sandbox
 * does not have and records evidence. It never changes product behavior:
 * - No SMTP: wp_mail() reports success without sending.
 * - Evidence sink: what each phone SAW is posted to `?ec_door_observe=1`
 *   and kept in a site option the grade reads.
 * - Link hop: `?ec_door_go=<key>` redirects to a URL the seed stored (a
 *   band invite link or a pass verify link), because browser steps are
 *   written before the seed creates those tokens.
 * - Second phone: `?ec_door_phone_b=<name>` checks that name in as the
 *   manager through the redeem-event-pass ability, the same call a second
 *   door phone's Check in tap makes, so one browser can stand for two
 *   phones racing on one name.
 * - Wholly Ticket file: `?ec_door_csv=1` returns the spreadsheet the seed
 *   imported, so the Setup re-upload step uploads the very same file.
 * - Error capture: a tiny inline script, first in <head>, records page
 *   errors and console.error calls in `window.__ecDoorErrors` so the grade
 *   can fail a step on console errors.
 *
 * @package ExtraChillNetwork
 */

add_filter( 'pre_wp_mail', '__return_true' );

add_action(
	'wp_loaded',
	static function () {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Sandbox-only evidence sink and link hop.
		if ( isset( $_GET['ec_door_observe'] ) ) {
			$body  = json_decode( (string) file_get_contents( 'php://input' ), true );
			$log   = get_site_option( 'ec_door_night_observations', array() );
			$log[] = is_array( $body ) ? $body : array( 'raw' => 'unparseable' );
			update_site_option( 'ec_door_night_observations', array_slice( $log, -400 ) );
			status_header( 204 );
			exit;
		}
		if ( isset( $_GET['ec_door_csv'] ) ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
			echo (string) get_site_option( 'ec_door_night_wholly_csv', '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Seed-written CSV fixture.
			exit;
		}
		if ( isset( $_GET['ec_door_phone_b'] ) ) {
			$fixture = (array) get_site_option( 'ec_rig_journey_fixture_door_night_phone', array() );
			$name    = sanitize_text_field( wp_unslash( (string) $_GET['ec_door_phone_b'] ) );
			$code    = (string) ( $fixture['codes'][ $name ][0] ?? '' );
			$result  = null;
			if ( '' !== $code && function_exists( 'wp_get_ability' ) && wp_get_ability( 'extrachill/redeem-event-pass' ) ) {
				$previous = get_current_user_id();
				wp_set_current_user( (int) ( $fixture['staff']['manager'] ?? 0 ) );
				$result = wp_get_ability( 'extrachill/redeem-event-pass' )->execute(
					array(
						'event_id' => (int) ( $fixture['event_id'] ?? 0 ),
						'code'     => $code,
					)
				);
				wp_set_current_user( $previous );
			}
			$log   = get_site_option( 'ec_door_night_observations', array() );
			$log[] = array(
				'label' => 'phone-b:' . $name,
				'value' => is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result,
			);
			update_site_option( 'ec_door_night_observations', array_slice( $log, -400 ) );
			wp_send_json( is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result );
		}
		if ( isset( $_GET['ec_door_go'] ) ) {
			$links = (array) get_site_option( 'ec_door_night_links', array() );
			$key   = sanitize_key( wp_unslash( (string) $_GET['ec_door_go'] ) );
			if ( ! empty( $links[ $key ] ) ) {
				// Network hosts are http in the sandbox.
				wp_redirect( preg_replace( '#^https://#', 'http://', (string) $links[ $key ] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Seed-stored network URL.
				exit;
			}
			status_header( 404 );
			exit;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	},
	0
);

add_action(
	'wp_head',
	static function () {
		echo "<script>window.__ecDoorErrors=[];addEventListener('error',function(e){window.__ecDoorErrors.push(String(e.message||e.type))});addEventListener('unhandledrejection',function(e){window.__ecDoorErrors.push('unhandled: '+String(e.reason&&e.reason.message||e.reason))});(function(){var c=console.error;console.error=function(){window.__ecDoorErrors.push(Array.prototype.map.call(arguments,String).join(' '));return c.apply(console,arguments)}})();</script>\n";
	},
	0
);
