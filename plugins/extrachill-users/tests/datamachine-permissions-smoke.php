<?php
/**
 * Standalone smoke test for the Data Machine capability bridge.
 *
 * @package ExtraChill\Users
 */

// phpcs:ignoreFile -- Standalone WordPress doubles.
define( 'ABSPATH', __DIR__ . '/' );
define( 'EC_USERS_TEAM_ROLE', 'extra_chill_team' );

function add_filter( $hook, $callback, $priority, $accepted_args ) {
	if ( 'user_has_cap' === $hook && 4 === $accepted_args ) {
		$GLOBALS['ec_dm_smoke_filter'] = $callback;
	}
}

function ec_dm_smoke_check( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/inc/datamachine-permissions.php';

$filter = $GLOBALS['ec_dm_smoke_filter'] ?? null;
ec_dm_smoke_check( is_callable( $filter ), 'Registers a user_has_cap filter with four arguments.' );

$email_cap     = 'datamachine_send_site_email';
$analytics_cap = 'datamachine_view_analytics';
$editor_caps   = array( 'read' => true, 'edit_posts' => true, 'manage_options' => false );
$team_caps     = $editor_caps + array( $analytics_cap => true, $email_cap => true );
$team_user     = (object) array( 'roles' => array( 'editor', EC_USERS_TEAM_ROLE ) );
$editor        = (object) array( 'roles' => array( 'editor' ) );
$caps          = array( $email_cap );
$args          = array( $email_cap, 38 );

ec_dm_smoke_check( $team_caps === $filter( $editor_caps, $caps, $args, $team_user ), 'Team editors gain site email and retain analytics access without manage_options.' );
ec_dm_smoke_check( $team_caps === $filter( $editor_caps + array( $analytics_cap => true, $email_cap => false ), $caps, $args, $team_user ), 'An existing analytics grant does not block the site email grant.' );
ec_dm_smoke_check( $editor_caps === $filter( $editor_caps, $caps, $args, $editor ), 'Editors without the team role gain no capabilities.' );

ec_dm_smoke_check( $team_caps === $filter( $team_caps, $caps, $args, $team_user ), 'An existing site email grant is preserved for team users.' );

$granted_caps = $editor_caps + array( $email_cap => true );
ec_dm_smoke_check( $granted_caps === $filter( $granted_caps, $caps, $args, $editor ), 'An existing site email grant is preserved for non-team users.' );

echo "PASS: Data Machine team grants and existing capability preservation.\n";
