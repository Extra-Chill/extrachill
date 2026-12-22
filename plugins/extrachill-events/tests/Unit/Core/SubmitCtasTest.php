<?php
/**
 * Tests for the context-aware "add your show" CTAs (#958).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers ::extrachill_events_submit_url */
final class SubmitCtasTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		tear_down as private leave_events_site;
	}

	/** Drop the simulated request. */
	public function tear_down(): void {
		$_GET = array();
		$this->leave_events_site();
	}

	/** Create a venue with a stored city. */
	private function venue( string $name, string $city ): int {
		$venue_id = $this->create_term( 'venue', $name );
		update_term_meta( $venue_id, '_venue_city', $city );
		return $venue_id;
	}

	private function render( callable $fn, ...$args ): string {
		ob_start();
		$fn( ...$args );
		return (string) ob_get_clean();
	}

	public function test_submit_url_carries_encoded_context(): void {
		$submit = home_url( '/submit' );
		$this->assertSame( $submit, extrachill_events_submit_url() );
		$this->assertSame( $submit . '?submit_venue=The%20Pour%20House&submit_city=Charleston', extrachill_events_submit_url( 'The Pour House', 'Charleston' ) );
		$this->assertSame( $submit . '?submit_city=Austin', extrachill_events_submit_url( '', 'Austin' ) );
	}

	public function test_submit_url_carries_encoded_lineup(): void {
		$submit = home_url( '/submit' );
		$lineup = 'Björk & Friends, The "Band"';
		$this->assertSame(
			$submit . '?submit_lineup=' . rawurlencode( $lineup ),
			extrachill_events_submit_url( '', '', $lineup )
		);
		$this->assertSame(
			$submit . '?submit_venue=The%20Pour%20House&submit_city=Charleston&submit_lineup=' . rawurlencode( $lineup ),
			extrachill_events_submit_url( 'The Pour House', 'Charleston', $lineup )
		);

		parse_str( (string) parse_url( extrachill_events_submit_url( '', '', $lineup ), PHP_URL_QUERY ), $_GET );
		$this->assertSame( $lineup, extrachill_events_submit_prefill()['lineup'] );
	}

	public function test_robots_rule_matches_prefilled_submit_urls_but_not_plain_submit(): void {
		$paths = apply_filters( 'extrachill_seo_robots_extra_disallow_paths', array( '/existing/' ) );
		$this->assertContains( '/existing/', $paths );
		$this->assertContains( '/*?submit_', $paths );

		// Robots rules match a path prefix, with * as a wildcard and ? as a literal.
		$pattern = '~^' . str_replace( '\\*', '.*', preg_quote( '/*?submit_', '~' ) ) . '~';
		foreach ( array( array( 'Some Venue' ), array( '', 'Austin' ), array( '', '', 'Some Band' ) ) as $args ) {
			$url_path = str_replace( home_url(), '', extrachill_events_submit_url( ...$args ) );
			$this->assertMatchesRegularExpression( $pattern, $url_path );
		}
		$this->assertDoesNotMatchRegularExpression( $pattern, str_replace( home_url(), '', extrachill_events_submit_url() ) );
	}

	public function test_venue_archive_cta_names_venue_and_prefills_city(): void {
		$this->visit_term( 'venue', $this->venue( 'The Pour House', 'Charleston' ) );

		$html = $this->render( 'extrachill_events_render_submit_cta_archive' );

		$this->assertStringContainsString( 'Missing a show at The Pour House?', $html );
		$this->assertStringContainsString( 'submit_venue=The%20Pour%20House&#038;submit_city=Charleston', $html );
		$this->assertStringContainsString( 'data-ec-track="events_submit_cta"', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="venue_archive"', $html );
	}

	public function test_location_archive_cta_names_city(): void {
		$this->visit_term( 'location', $this->create_term( 'location', 'Atlanta' ) );

		$html = $this->render( 'extrachill_events_render_submit_cta_archive' );

		$this->assertStringContainsString( 'Playing in Atlanta?', $html );
		$this->assertStringContainsString( '/submit?submit_city=Atlanta', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="location_archive"', $html );
	}

	public function test_other_archives_render_nothing(): void {
		$this->visit_term( 'artist', $this->create_term( 'artist', 'Some Band' ) );

		$this->assertSame( '', $this->render( 'extrachill_events_render_submit_cta_archive' ) );
	}

	public function test_single_event_link_uses_event_venue_and_city(): void {
		$event_id = $this->create_event( array(), '', array( 'venue' => $this->venue( 'Ours Studios', 'Decatur' ) ) );

		$html = $this->render( 'extrachill_events_render_submit_cta_single', $event_id, '' );

		$this->assertStringContainsString( 'Add a show at Ours Studios', $html );
		$this->assertStringContainsString( 'submit_venue=Ours%20Studios&#038;submit_city=Decatur', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="single_event"', $html );
	}

	public function test_single_event_without_venue_falls_back_to_location(): void {
		$event_id = $this->create_event( array(), '', array( 'location' => $this->create_term( 'location', 'Oakland' ) ) );

		$html = $this->render( 'extrachill_events_render_submit_cta_single', $event_id, '' );

		$this->assertStringContainsString( '>Add a show<', $html );
		$this->assertStringContainsString( '/submit?submit_city=Oakland', $html );
	}

	public function test_prefill_is_sanitized_and_capped(): void {
		$_GET = array(
			'submit_venue' => '<b>The Pour House</b>',
			'submit_city'  => str_repeat( 'x', 500 ),
		);

		$prefill = extrachill_events_submit_prefill();

		$this->assertSame( 'The Pour House', $prefill['venue'] );
		$this->assertSame( EXTRACHILL_EVENTS_SUBMIT_PREFILL_MAX, strlen( $prefill['city'] ) );
	}

	public function test_lineup_prefill_is_sanitized_and_capped(): void {
		$_GET = array( 'submit_lineup' => '  <b>The Band</b>  ' );
		$this->assertSame( 'The Band', extrachill_events_submit_prefill()['lineup'] );

		$_GET['submit_lineup'] = str_repeat( 'x', 500 );
		$this->assertSame( str_repeat( 'x', EXTRACHILL_EVENTS_SUBMIT_PREFILL_MAX ), extrachill_events_submit_prefill()['lineup'] );
	}

	public function test_lineup_prefill_defaults_to_empty_and_rejects_arrays(): void {
		$this->assertSame( '', extrachill_events_submit_prefill()['lineup'] );

		$_GET = array( 'submit_lineup' => array( 'The Band' ) );
		$this->assertSame( '', extrachill_events_submit_prefill()['lineup'] );
	}

	public function test_prefill_ignores_non_scalar_input(): void {
		$_GET = array( 'submit_venue' => array( 'x' ) );

		$this->assertSame( '', extrachill_events_submit_prefill()['venue'] );
	}

	/**
	 * #963: a bare `?venue=` is the venue taxonomy's query var, so WordPress
	 * resolved the CTA target as a venue archive instead of /submit/.
	 */
	public function test_submit_url_carries_no_taxonomy_query_var(): void {
		$reserved = array( 'venue', 'location', 'artist', 'festival', 'genre', 'promoter', 'event_type', 'tag', 'category_name', 'taxonomy', 'term' );

		$query = (string) parse_url( extrachill_events_submit_url( 'The Pour House', 'Charleston' ), PHP_URL_QUERY );
		parse_str( $query, $args );

		$this->assertSame( array( 'submit_venue', 'submit_city' ), array_keys( $args ) );
		$this->assertSame( array(), array_intersect( array_keys( $args ), $reserved ) );
		$this->assertSame( array(), array_intersect( array_values( EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS ), $reserved ) );

		$this->create_term( 'venue', 'The Pour House' );
		$this->go_to( extrachill_events_submit_url( 'The Pour House', 'Charleston' ) );
		$this->assertFalse( is_tax(), 'The CTA target must not resolve as a term archive.' );
	}

	public function test_prefill_ignores_bare_taxonomy_args(): void {
		$_GET = array(
			'venue'  => 'The Pour House',
			'city'   => 'Charleston',
			'lineup' => 'The Band',
		);

		$this->assertSame(
			array(
				'venue'  => '',
				'city'   => '',
				'lineup' => '',
			),
			extrachill_events_submit_prefill()
		);
	}

	public function test_hooks_are_registered_at_expected_priorities(): void {
		$this->assertSame( 15, has_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_submit_cta_archive' ) );
		$this->assertSame( 25, has_action( 'data_machine_events_action_buttons', 'extrachill_events_render_submit_cta_single' ) );
	}
}
