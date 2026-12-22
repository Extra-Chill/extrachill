<?php
// phpcs:ignoreFile -- Standalone CLI smoke test with WordPress stubs.
/**
 * Run with: php tests/avatar-menu-notifications-smoke.php
 */
define( 'ABSPATH', '/' );
$logged_in = false;
$unread    = 0;
function add_action() {}
function home_url( $p ) { return $p; }
function user_trailingslashit( $p ) { return $p; }
function apply_filters( $h, $v ) { return $v; }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function get_current_user_id() { return 1; }
function wp_get_current_user() { return (object) array( 'ID' => 1 ); }
function get_avatar() { return '<img class="avatar">'; }
function ec_icon() { return '<svg></svg>'; }
function ec_get_site_url() { return 'https://community.example'; }
function esc_url( $v ) { return $v; }
function esc_attr( $v ) { return $v; }
function esc_html( $v ) { return $v; }
function esc_html_e( $v ) { echo $v; }
function extrachill_users_get_unread_notification_count() { return $GLOBALS['unread']; }
require dirname( __DIR__ ) . '/inc/avatar-menu.php';

function check( $ok, $message ) {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}
function render( $in, $count ) {
	$GLOBALS['logged_in'] = $in;
	$GLOBALS['unread']    = $count;
	ob_start();
	extrachill_display_user_avatar_menu();
	return ob_get_clean();
}

$out = render( false, 5 );
check( ! str_contains( $out, 'has-unread' ) && ! str_contains( $out, 'avatar-menu-notifications' ), 'Logged-out menu has no notifications.' );
$read = render( true, 0 );
check( ! str_contains( $read, 'has-unread' ) && ! str_contains( $read, 'unread-count' ), 'No dot or count when all read.' );
check( str_contains( $read, 'href="https://community.example/notifications"' ), 'Notifications link always present when logged in.' );
$new = render( true, 3 );
check( str_contains( $new, 'user-avatar-toggle has-unread' ) && str_contains( $new, '<span class="unread-count">3' ), 'Dot and count when unread.' );
echo "PASS: avatar menu notifications\n";
if ( in_array( '--html', $argv, true ) ) { echo $new; }
