<?php
/**
 * Journey fixture mu-plugin: musician-builds-tabbed-page.
 *
 * Opens the `link_page_tabs` rollout to every user so an ordinary musician
 * can author tabs, which is what self-serve would look like. Also records
 * "I got here" markers for grade.php, same contract as the other journeys.
 *
 * @package ExtraChillNetwork
 */

add_filter(
	'ec_feature_ceilings',
	static function ( $ceilings ) {
		$ceilings['link_page_tabs'] = 'public';
		return $ceilings;
	},
	100
);

add_action(
	'init',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sandbox-only evidence sink.
		$reached = isset( $_GET['tabbed_artist_reached'] ) ? sanitize_key( wp_unslash( $_GET['tabbed_artist_reached'] ) ) : '';
		if ( '' === $reached ) {
			return;
		}
		$log             = get_site_option( 'ec_rig_tabbed_artist_reached', array() );
		$log[ $reached ] = time();
		update_site_option( 'ec_rig_tabbed_artist_reached', $log );
		status_header( 204 );
		exit;
	},
	0
);
