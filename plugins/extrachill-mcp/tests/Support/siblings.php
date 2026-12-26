<?php
/**
 * Loads the real always-active sibling code this plugin calls.
 *
 * Production loads these files on `plugins_loaded`, before this plugin boots.
 * The isolated test site mounts the sibling plugins without activating them.
 *
 * @package ExtraChillMcp\Tests\Support
 */

declare( strict_types = 1 );

$extrachill_mcp_plugins = dirname( __DIR__, 3 );

require_once $extrachill_mcp_plugins . '/extrachill-network/inc/core/blog-ids.php';
require_once $extrachill_mcp_plugins . '/extrachill-network/inc/core/human-confirmation.php';
require_once $extrachill_mcp_plugins . '/extrachill-network/inc/core/cross-site-rest.php';
require_once $extrachill_mcp_plugins . '/extrachill-network/inc/core/ability-site-affinity.php';
require_once $extrachill_mcp_plugins . '/extrachill-users/inc/core/gating.php';
require_once $extrachill_mcp_plugins . '/extrachill-users/inc/team-members.php';
