<?php
/**
 * Moderation Helpers
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

function extrachill_users_moderation_meta_key() {
	return 'extrachill_user_moderation';
}

/**
 * Old ban setting key. Nothing stores or reads it any more.
 *
 * Plugins deploy one after another, and the Community version live before this
 * change still calls this function.
 *
 * @removal-condition Remove once the Community version that stopped calling this is live: https://github.com/Extra-Chill/extrachill/issues/2765
 *
 * @return string
 */
function extrachill_users_legacy_ban_meta_key() {
	return 'extrachill_user_ban';
}
