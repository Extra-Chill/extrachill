<?php
/**
 * Tests for the public event publication email integration.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Providers\EventPublicationEmailProvider;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers \ExtraChillEvents\Providers\EventPublicationEmailProvider */
final class EventPublicationEmailProviderTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	private const SUBMITTER = 'alex@example.test';

	/** Create an event with submission metadata. */
	private function submitted_event( array $meta, array $args = array() ): WP_Post {
		return get_post( $this->create_event( array_merge( $args, array( 'meta_input' => $meta ) ) ) );
	}

	/** Build the branded email body for an event. */
	private function body( WP_Post $post ): string {
		return EventPublicationEmailProvider::context( array(), $post, self::SUBMITTER, 'default' )['body_html'];
	}

	/** Set the network ticket fee schedule. */
	private function set_ticket_fees( array $fees ): void {
		update_site_option(
			'extrachill_commerce_fees',
			array_merge(
				array(
					'ticket_percent'                    => 0,
					'ticket_buyer_fee_per_ticket_minor' => 100,
					'ticket_buyer_fee_flat_minor'       => 0,
					'ticket_buyer_fee_percent'          => 0,
				),
				$fees
			)
		);
	}

	/** Collect mail to the submitter at the delivery edge. */
	private function capture_mail( array &$mail ): void {
		add_filter(
			'pre_wp_mail',
			static function ( $sent, array $atts ) use ( &$mail ) {
				unset( $sent );
				if ( in_array( self::SUBMITTER, (array) $atts['to'], true ) ) {
					$mail[] = $atts;
				}
				return true;
			},
			10,
			2
		);
	}

	public function test_direct_publish_of_submitted_event_sends_publish_email(): void {
		$mail = array();
		$this->capture_mail( $mail );
		$this->submitted_event( array( '_datamachine_submitter_email' => self::SUBMITTER ), array( 'post_title' => 'Trusted Show' ) );

		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'Trusted Show', $mail[0]['subject'] );
		$this->assertStringContainsString( 'Share your event with your fans and audience', $mail[0]['message'] );
	}

	/** Data Machine Events owns the pending transition, so exactly one email goes out. */
	public function test_pending_to_publish_is_left_to_data_machine_events(): void {
		$mail = array();
		$this->capture_mail( $mail );
		$post = $this->submitted_event( array( '_datamachine_submitter_email' => self::SUBMITTER ), array( 'post_status' => 'pending' ) );
		$this->assertCount( 0, $mail );

		EventPublicationEmailProvider::on_direct_publish( 'publish', 'pending', $post );
		EventPublicationEmailProvider::on_direct_publish( 'publish', 'publish', $post );
		$this->assertCount( 0, $mail );

		wp_publish_post( $post->ID );
		$this->assertCount( 1, $mail );
		wp_update_post(
			array(
				'ID'         => $post->ID,
				'post_title' => 'Edited after publishing',
			)
		);
		$this->assertCount( 1, $mail );
	}

	public function test_direct_publish_without_submitter_or_wrong_type_sends_nothing(): void {
		$mail = array();
		$this->capture_mail( $mail );
		$this->create_event();
		$this->submitted_event( array( '_datamachine_submitter_email' => self::SUBMITTER ), array( 'post_type' => 'page' ) );
		$this->assertCount( 0, $mail );
	}

	public function test_submitted_event_uses_branded_template_and_actionable_context(): void {
		$post = $this->submitted_event(
			array(
				'_datamachine_submitted_by'    => $this->create_user(),
				'_datamachine_submitter_name'  => 'Alex',
				'_datamachine_submitter_email' => self::SUBMITTER,
			),
			array( 'post_title' => 'Community Show' )
		);

		$this->assertSame( 'extrachill/branded', EventPublicationEmailProvider::template( 'default', $post ) );
		$context = EventPublicationEmailProvider::context( array(), $post, self::SUBMITTER, 'extrachill/branded' );

		$this->assertStringContainsString( esc_url( get_permalink( $post ) ), $context['body_html'] );
		$this->assertStringContainsString( 'Community Show', $context['body_html'] );
		$this->assertStringContainsString( 'Share your event with your fans and audience', $context['body_html'] );
		$this->assertStringContainsString( 'Create or claim your artist profile', $context['body_html'] );
		$this->assertStringContainsString( 'Submit your next show', $context['body_html'] );
		$this->assertStringContainsString( 'Join the Extra Chill community', $context['body_html'] );
		$this->assertSame( 'Alex', $context['recipient_name'] );
	}

	public function test_claim_copy_is_only_included_for_unclaimed_submitter(): void {
		$user_id = $this->create_user();
		$post    = $this->submitted_event( array( '_datamachine_submitted_by' => $user_id ) );

		$this->assertStringNotContainsString( 'Set or reset your password', $this->body( $post ) );

		update_user_meta( $user_id, 'ec_unclaimed', '1' );
		$unclaimed = $this->body( $post );
		$this->assertStringContainsString( 'Set or reset your password to log in and manage your events', $unclaimed );
		$this->assertStringContainsString( 'Set my password', $unclaimed );
		$this->assertStringNotContainsString( 'already existed', $unclaimed );
	}

	public function test_ticket_offer_links_to_recipient_host_tools_with_campaign_and_configured_fee(): void {
		$user_id  = $this->create_user();
		$venue_id = $this->create_term( 'venue', 'Managed Hall' );
		$this->add_team_member( 'venue', $venue_id, $user_id, false );
		$this->set_ticket_fees( array( 'ticket_buyer_fee_per_ticket_minor' => 150 ) );
		$post = $this->submitted_event( array( '_datamachine_submitted_by' => $user_id ) );
		wp_set_object_terms( $post->ID, array( $venue_id ), 'venue' );
		$fee_contexts = array();
		add_filter(
			'ec_commerce_fee_settings_resolved',
			static function ( array $settings, array $context ) use ( &$fee_contexts ): array {
				$fee_contexts[] = $context;
				return $settings;
			},
			10,
			2
		);

		$body = $this->body( $post );

		$host_tools = extrachill_events_guest_list_host_tools_url( $post->ID, 'ec-guest-list-management' );
		$this->assertStringContainsString( 'Sell tickets for this show on Extra Chill', $body );
		$this->assertStringContainsString( esc_url( strtok( $host_tools, '?' ) ), $body );
		$this->assertStringContainsString( '#ec-guest-list-management', $body );
		$this->assertStringContainsString( 'utm_campaign=submission_email_tickets', $body );
		$this->assertStringContainsString( 'No platform fee for you, buyers pay a $1.50 service fee', $body );
		$this->assertSame(
			array(
				array(
					'kind'     => 'extrachill_ticket',
					'event_id' => $post->ID,
				),
			),
			$fee_contexts
		);
	}

	public function test_ticket_offer_falls_back_to_docs_without_management_permission(): void {
		$body = $this->body( $this->submitted_event( array( '_datamachine_submitted_by' => $this->create_user() ) ) );
		$this->assertStringContainsString( esc_url( rtrim( ec_get_site_url( 'docs' ), '/' ) . '/shop/selling-event-tickets/' ) . '?', $body );
		$this->assertStringContainsString( 'placement=submission_email_tickets', $body );
	}

	public function test_ticket_offer_is_omitted_when_tickets_are_enabled(): void {
		$post = $this->submitted_event(
			array(
				'_datamachine_submitted_by' => $this->create_user(),
				'_extrachill_ticket_offer'  => array( 'tickets_enabled' => true ),
			)
		);
		$this->assertStringNotContainsString( 'Sell tickets for this show', $this->body( $post ) );
	}

	/** @dataProvider external_urls */
	public function test_ticket_offer_is_omitted_when_the_event_has_an_external_url( string $url ): void {
		$post = $this->submitted_event( array( '_datamachine_submitted_by' => $this->create_user() ) );
		$this->assertStringContainsString( 'Sell tickets for this show', $this->body( $post ) );

		update_post_meta( $post->ID, '_datamachine_ticket_url', $url );
		$body = $this->body( $post );
		$this->assertStringNotContainsString( 'Sell tickets for this show', $body );
		$this->assertStringNotContainsString( 'service fee', $body );
	}

	public static function external_urls(): array {
		return array(
			'affiliate ticket link' => array( 'https://www.ticketmaster.com/show' ),
			'other ticket link'     => array( 'https://dice.fm/show' ),
			'info page'             => array( 'https://promoter.example/parties/friday' ),
		);
	}

	/** A direct publish emails before the block's link reaches post meta. */
	public function test_direct_publish_email_reads_the_external_url_from_the_event_block(): void {
		$mail = array();
		$this->capture_mail( $mail );
		$this->submitted_event(
			array( '_datamachine_submitter_email' => self::SUBMITTER ),
			array( 'post_content' => '<!-- wp:data-machine-events/event-details {"startDate":"2030-08-01","ticketUrl":"https://promoter.example/parties/friday"} /-->' )
		);

		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'Submit your next show', $mail[0]['message'] );
		$this->assertStringNotContainsString( 'Sell tickets for this show', $mail[0]['message'] );
	}

	public function test_ticket_offer_without_an_external_url_says_it_is_optional(): void {
		$this->set_ticket_fees( array() );
		$body = $this->body( $this->submitted_event( array( '_datamachine_submitted_by' => $this->create_user() ) ) );
		$this->assertStringContainsString( 'Sell tickets for this show on Extra Chill</a> — This is optional. Your event stays listed either way. No platform fee for you, buyers pay a $1 service fee per ticket.</li>', $body );
	}

	public function test_calendar_line_links_to_the_doc_that_explains_it(): void {
		$body = $this->body( $this->submitted_event( array( '_datamachine_submitter_email' => self::SUBMITTER ) ) );
		$this->assertStringContainsString( '<a href="' . esc_url( extrachill_events_docs_url( 'add-your-tour' ) ) . '">Connect your venue’s public calendar', $body );
		$this->assertFileExists( EXTRACHILL_EVENTS_PLUGIN_DIR . 'docs/user/add-your-tour.md' );
	}

	public function test_nonstandard_fee_schedule_omits_fee_promise_not_ticket_offer(): void {
		$this->set_ticket_fees( array( 'ticket_percent' => 5 ) );
		$body = $this->body( $this->submitted_event( array( '_datamachine_submitted_by' => $this->create_user() ) ) );
		$this->assertStringContainsString( 'Sell tickets for this show', $body );
		$this->assertStringContainsString( 'This is optional.', $body );
		$this->assertStringNotContainsString( 'No platform fee', $body );
	}

	public function test_posts_without_submitter_metadata_are_left_untouched(): void {
		$post     = get_post( $this->create_event() );
		$original = array( 'body_html' => '<p>Existing content</p>' );

		$this->assertSame( 'default', EventPublicationEmailProvider::template( 'default', $post ) );
		$this->assertSame( $original, EventPublicationEmailProvider::context( $original, $post, '', 'default' ) );
	}
}
