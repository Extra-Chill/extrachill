<?php
/**
 * Plugin Name: Extra Chill Socials
 * Plugin URI: https://extrachill.com
 * Description: Owner-neutral connected account and campaign ownership runtime for the Extra Chill network.
 * Version: 0.1.0
 * Author: Extra Chill
 * Author URI: https://extrachill.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: extrachill-socials
 * Requires at least: 6.5
 * Requires PHP: 8.3
 * Network: true
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;

define( 'EXTRACHILL_SOCIALS_VERSION', '0.1.0' );

require_once __DIR__ . '/inc/owners.php';
require_once __DIR__ . '/inc/accounts.php';
require_once __DIR__ . '/inc/campaigns.php';
require_once __DIR__ . '/inc/quotas.php';
require_once __DIR__ . '/inc/campaign-abilities.php';
require_once __DIR__ . '/inc/campaign-destination.php';
require_once __DIR__ . '/inc/screen.php';

add_action( 'wp_abilities_api_categories_init', 'ec_socials_register_ability_category' );
add_action( 'wp_abilities_api_init', 'ec_socials_register_campaign_abilities' );
add_action( 'template_redirect', 'ec_socials_render_screen', 1 );

add_filter( 'datamachine_auth_owner_types', 'ec_socials_register_owner_types' );
add_filter( 'datamachine_auth_can_use_owner_account', 'ec_socials_filter_use_owner_account', 10, 5 );
add_filter( 'datamachine_socials_can_use_account', 'ec_socials_filter_use_account', 10, 5 );
add_filter( 'datamachine_socials_can_add_account', 'ec_socials_filter_add_account', 10, 3 );
add_filter( 'datamachine_socials_can_enable_keyword_dm', 'ec_socials_filter_enable_keyword_dm', 10, 4 );

add_action( 'add_option_' . EC_SOCIALS_KEYWORD_DM_OPTION, 'ec_socials_campaign_option_added', 10, 2 );
add_action( 'update_option_' . EC_SOCIALS_KEYWORD_DM_OPTION, 'ec_socials_campaign_option_updated', 10, 2 );
add_action( 'delete_option', 'ec_socials_campaign_option_deleting' );
