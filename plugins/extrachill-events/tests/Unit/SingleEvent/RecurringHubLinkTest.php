<?php
/**
 * Recurring artist/venue hub link tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** The link follows extrachill-seo's real recurring-event window. */
final class RecurringHubLinkTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Render the hub link on the page of the first of several shows by one artist at one venue. */
	private function render_for_shows( int $count, bool $visit = true ): array {
		$artist = $this->create_term( 'artist', 'Residency Band' );
		$terms  = array(
			'artist' => $artist,
			'venue'  => $this->create_term( 'venue', 'The Pour House' ),
		);
		$first  = $this->create_event( array(), '+2 days', $terms );
		for ( $day = 3; $day < $count + 2; $day++ ) {
			$this->create_event( array(), "+{$day} days", $terms );
		}
		$this->go_to( $visit ? add_query_arg( array( 'post_type' => 'data_machine_events', 'p' => $first ), home_url( '/' ) ) : home_url( '/' ) );
		$this->assertSame( $visit, is_singular( 'data_machine_events' ) );

		ob_start();
		ec_events_recurring_hub_link( $first );
		return array( (string) ob_get_clean(), (string) get_term_link( $artist, 'artist' ) );
	}

	public function test_links_to_the_artist_when_shows_exceed_the_window(): void {
		$limit              = \ExtraChill\SEO\Core\ec_seo_recurring_event_limit();
		list( $html, $url ) = $this->render_for_shows( $limit + 1 );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $html );
		$this->assertStringContainsString( sprintf( 'All %d dates at The Pour House', $limit + 1 ), $html );
	}

	public function test_no_link_while_every_show_fits_the_window(): void {
		$this->assertSame( '', $this->render_for_shows( \ExtraChill\SEO\Core\ec_seo_recurring_event_limit() )[0] );
	}

	public function test_no_link_outside_the_event_page(): void {
		$this->assertSame( '', $this->render_for_shows( \ExtraChill\SEO\Core\ec_seo_recurring_event_limit() + 1, false )[0] );
	}
}
