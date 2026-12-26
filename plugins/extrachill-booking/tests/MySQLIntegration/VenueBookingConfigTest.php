<?php
/**
 * Venue booking settings: validation, stored migrations and public projection.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingAttachmentReadiness;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Core\VenueBookingEmbed;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/FaultInjectingPrivateFileProvider.php';

/** Proves settings are normalized once, old versions migrate, and anything ambiguous is refused. */
final class VenueBookingConfigTest extends BookingStateTestCase {
	private const RETIRED_GUIDE = array(
		'version' => 1,
		'entries' => array(
			array(
				'key'        => 'load_in',
				'title'      => 'When is load-in?',
				'body'       => 'Retired venue-authored guidance.',
				'visibility' => 'public',
			),
		),
	);

	private VenueBookingConfig $service;
	private ?FaultInjectingPrivateFileProvider $provider = null;

	public function set_up(): void {
		// Venues live on the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$this->service = new VenueBookingConfig();
	}

	public function tear_down(): void {
		if ( $this->provider ) {
			$this->provider->destroy();
			$this->provider = null;
		}
		parent::tear_down();
	}

	public function test_config_handles_unchanged_values_and_rejects_wrong_term_or_versions(): void {
		$config = $this->service->normalize( array( 'enabled' => true ) );
		$this->assertIsArray( $config );
		$this->assertSame( $config, $this->service->normalize( $config ) );
		$this->assertErrorCode( 'invalid_booking_config_venue', $this->service->get( self::factory()->category->create() ) );
		$migrated = $this->service->normalize(
			array(
				'version' => 1,
				'enabled' => true,
			)
		);
		$this->assertSame( VenueBookingConfig::VERSION, $migrated['version'] );
		$this->assertArrayHasKey( 'correspondence', $migrated );
		foreach ( array( VenueBookingConfig::VERSION + 1, '1junk' ) as $version ) {
			$this->assertErrorCode( 'booking_config_version_unsupported', $this->service->normalize( array( 'version' => $version ) ) );
		}
		foreach ( array( 'intake', 'correspondence' ) as $section ) {
			$this->assertErrorCode( 'booking_config_section_version_unsupported', $this->service->normalize( array( $section => array( 'version' => 2 ) ) ), $section );
		}
		$this->store( array( 'version' => 99 ) );
		$this->assertErrorCode( 'booking_config_version_unsupported', $this->service->get( $this->venue_id ) );
	}

	public function test_attachment_policy_migrates_disabled_and_rejects_ambiguous_subsets(): void {
		$migrated = $this->service->normalize(
			array(
				'version'            => VenueBookingConfig::PRE_ATTACHMENT_POLICY_VERSION,
				'enabled'            => true,
				'marketing_triggers' => array(),
			)
		);
		$this->assertSame( VenueBookingConfig::VERSION, $migrated['version'] );
		$this->assertSame( $this->attachment_policy( false, array() ), $migrated['attachment_policy'] );

		$duplicated = array(
			array(
				'key'         => 'stage_plot',
				'requirement' => 'invited',
			),
			array(
				'key'         => 'stage_plot',
				'requirement' => 'required',
			),
		);
		$this->assertNormalizeError( 'invalid_booking_attachment_policy_purpose', array( 'attachment_policy' => $this->attachment_policy( true, $duplicated ) ) );
		$this->assertNormalizeError( 'inconsistent_booking_attachment_policy', array( 'attachment_policy' => $this->attachment_policy( true, array() ) ) );
		$this->assertNormalizeError( 'inconsistent_booking_attachment_policy', array( 'attachment_policy' => $this->attachment_policy( false, array_slice( $duplicated, 0, 1 ) ) ) );
	}

	public function test_attachment_public_projection_is_allowlisted_and_governance_closed(): void {
		$this->provider = new FaultInjectingPrivateFileProvider();
		add_filter( 'extrachill_events_booking_private_file_provider', fn() => $this->provider );
		$purposes = array(
			array(
				'key'         => 'stage_plot',
				'requirement' => 'required',
			),
			array(
				'key'         => 'epk',
				'requirement' => 'invited',
			),
		);
		$this->store(
			array(
				'enabled'            => true,
				'revision'           => 7,
				'updated_by_user_id' => 44,
				'updated_at'         => '2026-08-21 20:00:00',
				'attachment_policy'  => $this->attachment_policy( true, $purposes ),
			) + $this->service->defaults()
		);

		$closed = $this->service->get_public_projection( $this->venue_id )['attachments'];
		$this->assertFalse( $closed['ready'], 'A healthy provider cannot bypass incomplete #336 governance.' );

		$ready = ( new VenueBookingConfig( null, new BookingAttachmentReadiness( '__return_true' ) ) )->get_public_projection( $this->venue_id )['attachments'];
		$this->assertTrue( $ready['ready'] );
		$this->assertSame(
			array( 'version', 'enabled', 'ready', 'config_revision', 'purposes', 'allowed_extensions', 'allowed_mime_types', 'max_files', 'max_file_bytes', 'max_aggregate_bytes', 'privacy_notice', 'retention_notice' ),
			array_keys( $ready )
		);
		$this->assertSame( array( 'key', 'label', 'required' ), array_keys( $ready['purposes'][0] ) );
		$this->assertSame( array( true, false ), array_column( $ready['purposes'], 'required' ) );
		$this->assertSame( 7, $ready['config_revision'] );
		$this->assertSame( 5, $ready['max_files'] );
		$this->assertSame( 52428800, $ready['max_aggregate_bytes'] );
	}

	public function test_config_normalizes_exact_https_embed_origins_and_migrates_version_four(): void {
		$config                                    = $this->service->defaults();
		$config['embed']['allowed_parent_origins'] = array( 'https://Venue.Example', 'https://venue.example' );
		$this->assertSame( array( 'https://venue.example' ), $this->service->normalize( $config )['embed']['allowed_parent_origins'] );
		foreach ( array( 'http://venue.example', 'https://venue.example/path', 'https://user@venue.example', 'https://*.example', 'https://localhost', 'https://127.0.0.1', 'https://venue.example:8443', 'https://venue.example#frame' ) as $origin ) {
			$config['embed']['allowed_parent_origins'] = array( $origin );
			$this->assertErrorCode( 'invalid_booking_embed_origin', $this->service->normalize( $config ), $origin );
		}

		$version_four = array( 'booking_guide' => self::RETIRED_GUIDE ) + $this->config_from_version( VenueBookingConfig::RETIRED_GUIDE_CONFIG_VERSION );
		unset( $version_four['embed'] );
		$migrated = $this->service->normalize( $version_four );
		$this->assertSame( VenueBookingConfig::VERSION, $migrated['version'] );
		$this->assertSame( array(), $migrated['embed']['allowed_parent_origins'] );
		$this->assertArrayNotHasKey( 'booking_guide', $migrated );

		$this->store(
			array(
				'revision'      => 9,
				'booking_guide' => self::RETIRED_GUIDE,
			) + $this->config_from_version( VenueBookingConfig::EMBED_CONFIG_VERSION )
		);
		$migrated = $this->service->get( $this->venue_id );
		$this->assertSame( VenueBookingConfig::VERSION, $migrated['version'] );
		$this->assertSame( 9, $migrated['revision'] );
		$this->assertArrayNotHasKey( 'booking_guide', $migrated );
		$this->assertStoredRepair( $migrated );
	}

	public function test_config_migrates_version_seven_without_retired_public_requirements(): void {
		$retired  = array( 'public_requirements' => array( 'Send a stage plot.' ) );
		$migrated = $this->service->normalize( $retired + $this->config_from_version( VenueBookingConfig::RETIRED_REQUIREMENTS_VERSION ) );
		$this->assertSame( VenueBookingConfig::VERSION, $migrated['version'] );
		$this->assertArrayNotHasKey( 'public_requirements', $migrated );
		$this->assertArrayNotHasKey( 'public_requirements', $this->service->defaults() );
		$this->assertNormalizeError( 'booking_config_version_field_invalid', $retired );
	}

	public function test_config_migrates_version_eight_and_retires_only_appearance(): void {
		$retired = array(
			'appearance' => array(
				'mode'             => 'custom',
				'background_color' => '#aabbcc',
			),
		);
		$config  = $retired + array( 'revision' => 12 ) + $this->config_from_version( VenueBookingConfig::RETIRED_APPEARANCE_VERSION );

		$config['intake']['fields'] = array(
			array(
				'key'          => 'press_links',
				'label'        => 'Press links',
				'type'         => 'url',
				'required'     => false,
				'options'      => array(),
				'visible_when' => null,
			),
		);
		$this->store( $config );

		$loaded = $this->service->get( $this->venue_id );
		$this->assertSame( $this->service->normalize( $config ), $loaded );
		$this->assertSame( VenueBookingConfig::VERSION, $loaded['version'] );
		$this->assertSame( 12, $loaded['revision'] );
		$this->assertArrayNotHasKey( 'appearance', $loaded );
		$this->assertSame( 'press_links', $loaded['intake']['fields'][0]['key'] );
		$this->assertStoredRepair( $loaded );
		$this->assertArrayNotHasKey( 'appearance', $this->service->defaults() );
		$this->assertNormalizeError( 'booking_config_version_field_invalid', $retired );
	}

	public function test_embed_admission_and_frame_policy_fail_closed(): void {
		$config                                    = $this->service->defaults();
		$config['embed']['allowed_parent_origins'] = array( 'https://venue.example' );
		$this->assertFalse( VenueBookingEmbed::is_origin_allowed( $config, 'https://venue.example' ) );
		$config['enabled'] = true;
		$this->assertTrue( VenueBookingEmbed::is_origin_allowed( $config, 'https://venue.example' ) );
		$this->assertFalse( VenueBookingEmbed::is_origin_allowed( $config, 'https://attacker.example' ) );
		$this->assertSame( "frame-ancestors 'none'", VenueBookingEmbed::frame_ancestors_policy() );
		$this->assertSame( "frame-ancestors 'self' https://venue.example", VenueBookingEmbed::frame_ancestors_policy( 'https://venue.example' ) );
	}

	public function test_config_accepts_fourteen_day_holds_and_rejects_longer_values(): void {
		$this->assertSame( 20160, $this->service->normalize( array( 'hold_ttl_minutes' => 20160 ) )['hold_ttl_minutes'] );
		$this->assertErrorCode( 'invalid_booking_hold_ttl', $this->service->normalize( array( 'hold_ttl_minutes' => 20161 ) ) );
		$this->assertSame( 1440, $this->service->defaults()['hold_ttl_minutes'] );
	}

	public function test_config_detects_truncated_collisions_and_validates_channels_currency(): void {
		$one    = str_repeat( 'a', 64 ) . 'x';
		$two    = str_repeat( 'a', 64 ) . 'y';
		$spaces = array(
			array(
				'key'  => $one,
				'name' => 'One',
			),
			array(
				'key'  => $two,
				'name' => 'Two',
			),
		);
		$fields = array(
			array(
				'key'   => $one,
				'label' => 'One',
			),
			array(
				'key'   => $two,
				'label' => 'Two',
			),
		);
		$markup = array(
			array(
				'key'   => 'bio',
				'label' => '<b></b>',
			),
		);
		$this->assertIsArray( $this->service->normalize( array( 'spaces' => array_slice( $spaces, 0, 1 ) ) ) );
		$this->assertErrorCode( 'invalid_booking_space', $this->service->normalize( array( 'spaces' => $spaces ) ) );
		$this->assertIsArray( $this->service->normalize( array( 'intake' => array( 'fields' => array_slice( $fields, 0, 1 ) ) ) ) );
		$this->assertErrorCode( 'invalid_booking_intake_field', $this->service->normalize( array( 'intake' => array( 'fields' => $fields ) ) ) );
		$this->assertErrorCode( 'invalid_booking_intake_field', $this->service->normalize( array( 'intake' => array( 'fields' => $markup ) ) ) );
		$this->assertErrorCode( 'invalid_booking_marketing_channels', $this->service->normalize( array( 'marketing_channels' => array_fill( 0, 21, 'email' ) ) ) );
		$this->assertErrorCode( 'invalid_booking_marketing_channel', $this->service->normalize( array( 'marketing_channels' => array( $one, $two ) ) ) );
		$this->assertErrorCode( 'invalid_booking_currency', $this->service->normalize( array( 'default_deal' => array( 'currency' => 'US1' ) ) ) );
	}

	public function test_correspondence_config_validates_templates_policies_and_safe_preview(): void {
		$config        = $this->service->defaults();
		$template      = &$config['correspondence']['templates']['follow_up'];
		$template      = array(
			'version' => 3,
			'subject' => 'Re: {{artist_name}} at {{venue_name}}',
			'body'    => "Hello {{contact_name}},\n\n{{message}}",
		) + $template;
		$config['correspondence']['booking_address']                           = 'booking@example.com';
		$config['correspondence']['reminder_policies']['follow_up']['enabled'] = true;

		$normalized = $this->service->normalize( $config );
		$this->assertSame( 'booking@example.com', $normalized['correspondence']['booking_address'] );
		$this->assertSame( 3, $normalized['correspondence']['templates']['follow_up']['version'] );
		$this->assertTrue( $normalized['correspondence']['reminder_policies']['follow_up']['enabled'] );
		$this->store( $normalized );

		$preview = $this->service->preview(
			$this->venue_id,
			'follow_up',
			3,
			array(
				'artist_name'  => '<b>Test Band</b>',
				'venue_name'   => 'The Room',
				'contact_name' => "Agent\r\nBcc: attacker@example.com",
				'message'      => '{{venue_name}} stays literal after one pass.',
			)
		);
		$this->assertSame( 'Re: Test Band at The Room', $preview['subject'] );
		$this->assertStringNotContainsString( "\nBcc:", $preview['body'] );
		$this->assertStringContainsString( '{{venue_name}} stays literal', $preview['body'] );
		$this->assertErrorCode( 'booking_correspondence_template_version_conflict', $this->service->preview( $this->venue_id, 'follow_up', 2, array() ) );

		foreach (
			array(
				"Unsafe\nBcc: attacker@example.com" => 'invalid_booking_correspondence_template',
				'{{unsupported}}'                   => 'invalid_booking_correspondence_variable',
				'{{bad-variable}}'                  => 'invalid_booking_correspondence_variable',
			) as $subject => $code
		) {
			$template['subject'] = $subject;
			$this->assertErrorCode( $code, $this->service->normalize( $config ), $subject );
		}
		$config = $this->service->defaults();
		$config['correspondence']['reminder_policies']['follow_up']['expected_statuses'] = array( 'not_a_status' );
		$this->assertErrorCode( 'invalid_booking_reminder_policy', $this->service->normalize( $config ) );
	}

	public function test_intake_answer_shapes_match_the_editor_contract(): void {
		$this->assertSame( array( 'text', 'textarea', 'url', 'select' ), VenueBookingConfig::INTAKE_FIELD_TYPES );
		$field = array(
			'key'      => 'x',
			'label'    => 'X',
			'required' => false,
			'options'  => array(),
		);
		$this->assertIsArray( $this->service->normalize( array( 'intake' => array( 'fields' => array( array( 'type' => 'text' ) + $field ) ) ) ) );
		foreach ( array( 'email', 'phone', 'number', 'checkbox', 'url_list' ) as $retired ) {
			$this->assertErrorCode( 'invalid_booking_intake_field', $this->service->normalize( array( 'intake' => array( 'fields' => array( array( 'type' => $retired ) + $field ) ) ) ), "{$retired} must be rejected" );
		}
	}

	public function test_new_venues_start_with_a_short_answerable_booking_form(): void {
		delete_term_meta( $this->venue_id, VenueBookingConfig::META_KEY );
		$config = $this->service->get( $this->venue_id );
		$fields = $config['intake']['fields'];
		$this->assertSame( array( 'listen_link', 'socials_link' ), array_column( $fields, 'key' ), 'A venue that never opens the form editor asks only for a listen link and socials.' );
		$this->assertSame( array( true, false ), array_column( $fields, 'required' ) );
		$this->assertSame( array( 'url', 'url' ), array_column( $fields, 'type' ) );
		$this->assertSame( array( null, null ), array_column( $fields, 'visible_when' ) );

		$normalized = $this->service->normalize( $config );
		$this->assertIsArray( $normalized, 'The starter questions must satisfy the same contract as venue-authored ones.' );
		$this->assertSame( $fields, $normalized['intake']['fields'] );
	}

	public function test_default_message_field_asks_for_the_show_vision(): void {
		$this->assertArrayNotHasKey( 'presentation', $this->service->defaults()['intake'], 'Built-in field labels are fixed, not venue-configurable.' );

		$view = file_get_contents( EXTRACHILL_BOOKING_PLUGIN_DIR . 'blocks/venue-booking-inquiry/src/view.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source file.
		$this->assertStringContainsString( 'label="What\'s your vision for the show?"', $view );
		$this->assertStringNotContainsString( 'config.presentation', $view );
	}

	/** Store exactly these settings for the venue. */
	private function store( array $config ): void {
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $config );
	}

	/** Assert reading old settings also rewrote them, minus the copy address kept only for readers. */
	private function assertStoredRepair( array $loaded ): void {
		unset( $loaded['correspondence']['cc_address'] );
		$this->assertSame( $loaded, get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true ) );
	}

	/** Default settings as a version without attachment policies wrote them. */
	private function config_from_version( int $version ): array {
		$config            = $this->service->defaults();
		$config['version'] = $version;
		unset( $config['attachment_policy'] );
		return $config;
	}

	private function attachment_policy( bool $enabled, array $purposes ): array {
		return array(
			'version'  => 1,
			'enabled'  => $enabled,
			'purposes' => $purposes,
		);
	}

	/** Assert the default settings are refused once these fields are changed. */
	private function assertNormalizeError( string $code, array $changes ): void {
		$this->assertErrorCode( $code, $this->service->normalize( $changes + $this->service->defaults() ) );
	}
}
