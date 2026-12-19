<?php
/**
 * Render the guest list templates and check their contextual docs links.
 *
 * @package ExtraChillEvents\Tests
 */

define( 'ABSPATH', __DIR__ );

require_once __DIR__ . '/Unit/Core/Stubs/wp-stubs.php';
require_once dirname( __DIR__ ) . '/inc/core/docs-links.php';
require_once dirname( __DIR__ ) . '/inc/core/guest-list-door.php';

/**
 * Stub the form action's WordPress admin URL.
 *
 * @param string $path Admin path.
 */
function admin_url( string $path ): string {
	return 'https://events.example/wp-admin/' . $path;
}

/**
 * Stub the guest list URL for the meta box.
 *
 * @param int $event_id Event ID.
 */
function extrachill_events_guest_list_url( int $event_id ): string {
	return 'https://events.example/events/' . $event_id . '/guest-list/';
}

/** Render the disabled guest list state. */
function extrachill_events_has_guest_list_page(): bool {
	return false;
}

/**
 * Verify exactly one help anchor with the expected URL, tracking and label.
 *
 * @param string $html  Rendered template markup.
 * @param string $slug  Docs page slug.
 * @param string $track Tracking slug.
 */
function assert_guest_list_docs_link( string $html, string $slug, string $track ): void {
	$link = '<a href="https://community.example/events-calendar/' . $slug . '" data-ec-track="docs-help-' . $track . '">How does this work?</a>';
	if ( 1 !== substr_count( $html, $link ) ) {
		throw new RuntimeException( 'Missing or duplicated docs link: ' . $track );
	}
}

$templates = dirname( __DIR__ ) . '/templates/';
$event_id  = 42;
$settings  = false;
$part      = '';
$counts    = array(
	'claimed'    => 0,
	'checked_in' => 0,
	'spots_left' => null,
);

ob_start();
require $templates . 'guest-list-management.php';
assert_guest_list_docs_link( ob_get_clean(), 'hosting-a-guest-list', 'hosting-a-guest-list-admin' );

$settings = true;
$part     = 'bands';
ob_start();
require $templates . 'guest-list-management.php';
$bands_html = ob_get_clean();

$event_title       = 'Example show';
$door_url          = 'https://events.example/guest-list/';
$heading           = array(
	'back_url' => '',
	'when'     => '',
	'doors'    => '',
);
$has_guest_list    = false;
$guest_list_on     = false;
$open_section      = 'bands';
$image_review      = null;
$added_counts      = null;
$import_html       = '';
$team              = null;
$door_bands        = array();
$settings_saved    = false;
$settings_html     = '';
$going_rows        = array();
$ticket_setup_url  = '';
$share_html        = '';
$buy_tickets_qr    = '';
$owners_html       = '';
$door_list_csv_url = '';

ob_start();
require $templates . 'guest-list-setup.php';
$setup_html = ob_get_clean();
assert_guest_list_docs_link( $setup_html, 'hosting-a-guest-list', 'hosting-a-guest-list' );
assert_guest_list_docs_link( $setup_html, 'inviting-bands-to-the-guest-list', 'inviting-bands-to-the-guest-list' );

$door_context = array();
$door_rows    = array();
$door_count   = array(
	'in'    => 0,
	'total' => 0,
);
$setup_url    = '';

ob_start();
require $templates . 'guest-list-door.php';
assert_guest_list_docs_link( ob_get_clean(), 'working-the-door', 'working-the-door' );

echo "Rendered all four tracked guest list help links.\n";
