<?php
/**
 * Fixture: exercise local shows adapter discovery without the suite's REST double.
 *
 * Run in a fresh PHP process so the adapter can be absent.
 *
 * @package ExtraChillLinkPages
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/bootstrap.php';

if ( 'direct' === getenv( 'SHOWS_ADAPTER' ) ) {
	/** Mock the loaded Events adapter. */
	function extrachill_events_ability_upcoming_shows_for_owner( $input ) {
		$GLOBALS['ec_test']['direct_shows_input'] = $input;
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
echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON fixture output, not HTML.
	array(
		'items' => $items,
		'input' => $GLOBALS['ec_test']['direct_shows_input'] ?? null,
	)
);
