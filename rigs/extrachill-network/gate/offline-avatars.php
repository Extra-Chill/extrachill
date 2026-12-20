<?php
/**
 * Deploy-gate offline avatars. Mounted as a mu-plugin on gate boots only;
 * never deployed.
 *
 * The gate's browser probes block every off-site host and fail on console
 * errors. Once gate/seed.php creates content with an author (the community
 * topic), templates render that author's Gravatar, and the blocked request
 * logs net::ERR_BLOCKED_BY_CLIENT. That fails the probe even though the page
 * is fine. Serve avatars as an inline image so the markup is unchanged and
 * no request leaves the sandbox.
 *
 * @package ExtraChillNetwork
 */

if ( ! function_exists( 'ec_rig_gate_offline_avatar_url' ) ) {
	/**
	 * Replace any avatar URL with a 1x1 inline GIF.
	 *
	 * @return string
	 */
	function ec_rig_gate_offline_avatar_url() {
		return 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
	}
}

add_filter( 'get_avatar_url', 'ec_rig_gate_offline_avatar_url', PHP_INT_MAX );
