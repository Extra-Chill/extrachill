<?php
/**
 * Tests for the /submit landing section (#959).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers ::extrachill_events_render_submit_landing */
final class SubmitLandingTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** Warm the calendar stats cache with production-sized counts. */
	public function set_up(): void {
		$this->enter_events_site();
		set_transient(
			'extrachill_calendar_stats',
			array(
				'events'    => 33658,
				'venues'    => 4100,
				'locations' => 787,
			)
		);
	}

	/** Render the submission block with the given attributes. */
	private function render_block_template( array $attributes = array() ): string {
		ob_start();
		( static function () use ( $attributes ): void {
			include EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/event-submission/render.php';
		} )();
		return (string) ob_get_clean();
	}

	public function test_intro_is_short_and_points_to_paths(): void {
		$html = extrachill_events_render_submit_landing( 'ec-event-form-1' );

		// The page title is the only heading; the landing adds none (#987).
		$this->assertDoesNotMatchRegularExpression( '/<h[1-6]\b/', $html );
		$this->assertStringNotContainsString( 'Get your show on the calendar', $html );
		$this->assertStringContainsString( 'href="#' . EXTRACHILL_EVENTS_SUBMIT_HOW_ANCHOR . '"', $html );
		$this->assertStringContainsString( 'Have a whole calendar or tour?', $html );
		$this->assertStringContainsString( 'Just one show?', $html );
		// The explanation lives below the form, not in the intro.
		$this->assertStringNotContainsString( 'Most of the calendar fills itself', $html );
		$this->assertStringNotContainsString( '<dl', $html );
	}

	public function test_how_it_works_explains_the_mechanics(): void {
		$html = extrachill_events_render_submit_how_it_works();

		$this->assertStringContainsString( 'id="' . EXTRACHILL_EVENTS_SUBMIT_HOW_ANCHOR . '"', $html );
		$this->assertSame( 7, substr_count( $html, '<dt>' ) );
		foreach ( array( 'Most of the calendar fills itself.', 'What we need.', 'A person checks it.', 'You get the link.', 'Your account.', 'Whole calendars and tours.', 'The weekly email.' ) as $heading ) {
			$this->assertStringContainsString( $heading, $html );
		}

		// Only the three essentials are visible; the rest is behind <details> (#987).
		$details = strpos( $html, '<details' );
		$this->assertNotFalse( $details );
		$this->assertSame( 3, substr_count( substr( $html, 0, $details ), '<dt>' ) );
		$this->assertLessThan( $details, strpos( $html, 'What we need.' ) );
		$this->assertGreaterThan( $details, strpos( $html, 'Your account.' ) );
		$this->assertStringContainsString( 'skip review', $html );
		$this->assertStringContainsString( 'weekly email', $html );
	}

	public function test_reach_line_uses_calendar_stats(): void {
		$html = extrachill_events_render_submit_landing( 'ec-event-form-1' );

		$this->assertStringContainsString( '33,658 upcoming events across 787 cities and regions', $html );
	}

	public function test_reach_line_is_omitted_without_stats(): void {
		// Cold cache on a calendar with no events.
		delete_transient( 'extrachill_calendar_stats' );

		$this->assertSame( '', extrachill_events_submit_landing_reach() );
		$this->assertStringNotContainsString( 'upcoming events across', extrachill_events_render_submit_landing( 'ec-event-form-1' ) );
	}

	public function test_paths_link_in_page_and_are_tracked(): void {
		$html = extrachill_events_render_submit_landing( 'ec-event-form-7' );

		$this->assertStringContainsString( 'href="#' . EXTRACHILL_EVENTS_SUBMIT_IMPORT_ANCHOR . '"', $html );
		$this->assertStringContainsString( 'href="#ec-event-form-7"', $html );
		$this->assertSame( 3, substr_count( $html, 'data-ec-track="events_submit_landing"' ) );
		$this->assertStringContainsString( 'data-ec-track-placement="how_it_works"', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="import"', $html );
		$this->assertStringContainsString( 'data-ec-track-placement="manual"', $html );
	}

	public function test_block_renders_landing_above_and_mechanics_below_the_form(): void {
		$block = json_decode( (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'blocks/event-submission/block.json' ), true );
		$this->assertTrue( $block['attributes']['landing']['default'] );

		$html = $this->render_block_template(
			array(
				'headline'    => 'Submit an Event',
				'description' => 'Tell us about it.',
			)
		);

		$this->assertSame( 1, preg_match( '/<form\s+id="(ec-event-form-\d+)"/', $html, $form ) );
		$this->assertStringContainsString( 'href="#' . $form[1] . '"', $html, 'The landing links to this form.' );
		$this->assertLessThan( strpos( $html, '<form' ), strpos( $html, 'class="ec-submit-landing"' ) );
		$this->assertGreaterThan( strpos( $html, '</form>' ), strpos( $html, 'class="ec-submit-how"' ), 'How it works must render after the form.' );
		$this->assertStringContainsString( 'id="' . $form[1] . '-contact-email-hint"', $html );
		$this->assertStringContainsString( 'id="' . $form[1] . '-flyer-hint"', $html );
		// The block's own headline/description are suppressed under the landing (#987).
		$this->assertStringNotContainsString( 'Submit an Event', $html );
		$this->assertStringNotContainsString( 'Tell us about it.', $html );
	}

	public function test_event_link_opens_a_short_form_for_that_listing(): void {
		$id = $this->create_event( array( 'post_title' => 'Wednesday Workshop' ) );
		$this->go_to( add_query_arg( array( 'post_type' => 'data_machine_events', 'p' => $id ), home_url( '/' ) ) );
		ob_start();
		extrachill_events_render_correction_link( $id );
		$link = ob_get_clean();
		$this->assertStringContainsString( 'Suggest a correction', $link );
		$this->assertStringContainsString( 'submit_correction=' . $id, $link );
		$this->assertStringContainsString( 'rel="nofollow"', $link );

		$_GET['submit_correction'] = (string) $id;
		try {
			$html = $this->render_block_template();
			$this->assertStringContainsString( 'Wednesday Workshop', $html );
			$this->assertStringContainsString( 'name="correction_event_id" value="' . $id . '"', $html );
			$this->assertStringContainsString( 'name="correction_problem"', $html );
			$this->assertStringContainsString( 'name="correction_detail"', $html );
			$this->assertStringContainsString( 'name="correction_source"', $html );
			$this->assertStringContainsString( 'name="contact_email"', $html );
			$this->assertStringContainsString( 'data-email-endpoint="' . esc_url( rest_url( 'extrachill/v1/event-submissions/email' ) ) . '"', $html );
			$this->assertStringContainsString( 'data-ec-event-email-contact hidden', $html );
			$this->assertStringContainsString( 'data-ec-event-email hidden', $html );
			$this->assertStringNotContainsString( 'name="contact_name"', $html );
			$this->assertStringNotContainsString( 'name="flyer"', $html );
			$this->assertStringContainsString( 'data-member="0"', $html );
			$this->assertStringContainsString( 'ec-event-submission__turnstile', $html );

			// Members submit with their nonce, so their form carries no challenge.
			wp_set_current_user( self::factory()->user->create() );
			$member = $this->render_block_template();
			wp_set_current_user( 0 );
			$this->assertStringContainsString( 'data-member="1"', $member );
			$this->assertStringContainsString( 'admin-ajax.php?action=rest-nonce', $member );
			$this->assertStringNotContainsString( 'ec-event-submission__turnstile', $member );
			$this->assertStringNotContainsString( 'data-ec-event-email', $member );
			$this->assertStringNotContainsString( 'name="contact_email"', $member );
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'private',
				)
			);
			$this->assertStringNotContainsString( '<form', $this->render_block_template() );
		} finally {
			unset( $_GET['submit_correction'] );
		}
	}

	public function test_block_keeps_its_headline_without_the_landing(): void {
		$html = $this->render_block_template(
			array(
				'landing'     => false,
				'headline'    => 'Submit an Event',
				'description' => 'Tell us about it.',
			)
		);

		$this->assertStringContainsString( 'Submit an Event', $html );
		$this->assertStringContainsString( 'Tell us about it.', $html );
		$this->assertStringNotContainsString( 'ec-submit-landing', $html );
		$this->assertStringNotContainsString( 'ec-submit-how', $html );
	}

	public function test_import_panel_has_the_landing_anchor_signed_in_and_signed_out(): void {
		$anchor = 'id="' . EXTRACHILL_EVENTS_SUBMIT_IMPORT_ANCHOR . '"';
		$this->assertSame( 1, substr_count( $this->render_block_template(), $anchor ) );

		wp_set_current_user( $this->create_user() );
		$this->assertSame( 1, substr_count( $this->render_block_template(), $anchor ) );
	}
}
