<?php
/**
 * Fixture: shows adapter discovery with neither WordPress nor extrachill-network loaded.
 *
 * Run in a fresh PHP process so the adapter can be absent.
 *
 * @package ExtraChillLinkPages
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['direct_shows_input'] = null;
function add_action() {}
require_once dirname( __DIR__, 2 ) . '/inc/integrations/platform-feeds.php';

if ( 'direct' === getenv( 'SHOWS_ADAPTER' ) ) {
	/** Mock the loaded Events adapter. */
	function extrachill_events_ability_upcoming_shows_for_owner( $input ) {
		$GLOBALS['direct_shows_input'] = $input;
		return array(
			'owner_type' => 'venue',
			'upcoming'   => array(
				array(
					'title'        => 'Local Show',
					'permalink'    => 'https://events.test/local-show/',
					'date_iso'     => '2030-06-14T20:00:00+00:00',
					'venue_name'   => 'Lo-Fi',
					'time_display' => '8:00 pm',
					'artist_names' => array( 'The Drin' ),
				),
			),
		);
	}
}

$items = ec_link_page_shows_feed_items( array( 'owner_reference' => 'term:7:venue:1524' ), array(), 3 );
echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone process; WordPress is not loaded.
	array(
		'items' => $items,
		'input' => $GLOBALS['direct_shows_input'],
	)
);
