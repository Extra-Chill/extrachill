<?php
/**
 * Venue booking configuration permission tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\VenueBookingConfigAbilities;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers who can change a venue's booking settings, and that each change is versioned and audited. */
final class VenueBookingConfigTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_guest_list;
		tear_down as tear_down_guest_list;
	}

	private const ABILITIES = array( 'extrachill/get-venue-booking-config', 'extrachill/update-venue-booking-config', 'extrachill/preview-booking-correspondence-template' );

	/** @var int Venue term ID. */
	private int $venue;

	/** @var bool Whether this test registered the abilities. */
	private bool $registered = false;

	/** Create a venue and load booking, whose bootstrap the sandbox does not run. */
	public function set_up(): void {
		$this->set_up_guest_list();
		$this->venue = $this->create_term( 'venue', 'The Royal American' );
		foreach ( array( 'Core\\BookingRepository', 'Core\\BookingAttachmentPolicy', 'Core\\BookingAttachmentReadiness', 'Core\\VenueBookingConfig', 'Abilities\\VenueBookingConfigAbilities' ) as $class_name ) {
			if ( ! class_exists( 'ExtraChillEvents\\' . $class_name, false ) ) {
				require_once WP_PLUGIN_DIR . '/extrachill-booking/inc/' . str_replace( '\\', '/', $class_name ) . '.php';
			}
		}
		if ( ! wp_has_ability( self::ABILITIES[0] ) ) {
			global $wp_current_filter;
			$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
			( new VenueBookingConfigAbilities() )->register();
			array_pop( $wp_current_filter );
			$this->registered = true;
		}
	}

	/** Unregister what this test registered. */
	public function tear_down(): void {
		if ( $this->registered ) {
			array_map( 'wp_unregister_ability', self::ABILITIES );
		}
		$this->registered = false;
		$this->tear_down_guest_list();
	}

	/** Drop the fields the service owns, leaving what a caller submits. */
	private function settings( array $config ): array {
		return array_diff_key( $config, array_flip( array( 'revision', 'updated_by_user_id', 'updated_at' ) ) );
	}

	/** Stored audit records. */
	private function history(): array {
		return get_term_meta( $this->venue, VenueBookingConfig::HISTORY_META_KEY );
	}

	/** Save settings through the ability. */
	private function save( array $settings, int $revision ) {
		return wp_get_ability( 'extrachill/update-venue-booking-config' )->execute(
			array(
				'venue_term_id'     => $this->venue,
				'expected_revision' => $revision,
				'config'            => $settings,
			)
		);
	}

	/** Assert a stable error code. */
	private function assert_error( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/** Every stored version can be submitted, and only the current one is returned. */
	public function test_config_ability_contracts(): void {
		$inputs = wp_get_ability( 'extrachill/update-venue-booking-config' )->get_input_schema()['properties']['config']['oneOf'];
		$output = wp_get_ability( 'extrachill/get-venue-booking-config' )->get_output_schema();
		$this->assertCount( 11, $inputs );
		$this->assertSame( range( 1, VenueBookingConfig::VERSION ), array_map( static fn( $schema ) => $schema['properties']['version']['enum'][0], $inputs ) );
		$this->assertSame( array( VenueBookingConfig::RETIRED_APPEARANCE_VERSION ), $inputs[7]['properties']['version']['enum'] );
		$this->assertContains( 'appearance', $inputs[7]['required'] );
		$this->assertSame( '^#[0-9a-fA-F]{6}$', $inputs[7]['properties']['appearance']['properties']['background_color']['pattern'] );
		$this->assertSame( array( VenueBookingConfig::PRE_ATTACHMENT_POLICY_VERSION ), $inputs[8]['properties']['version']['enum'] );
		$this->assertNotContains( 'attachment_policy', $inputs[8]['required'] );
		$this->assertSame( array( VenueBookingConfig::RETIRED_PRESENTATION_VERSION ), $inputs[9]['properties']['version']['enum'] );
		$this->assertContains( 'presentation', $inputs[9]['properties']['intake']['required'] );
		$this->assertSame( array( VenueBookingConfig::VERSION ), $inputs[10]['properties']['version']['enum'] );
		$this->assertContains( 'attachment_policy', $inputs[10]['required'] );
		$this->assertNotContains( 'presentation', $inputs[0]['properties']['intake']['required'] );
		$this->assertNotContains( 'presentation', $inputs[10]['properties']['intake']['required'] );
		$this->assertArrayNotHasKey( 'appearance', $inputs[10]['properties'] );
		$this->assertNotContains( 'appearance', $inputs[10]['required'] );
		$this->assertSame( 20160, $inputs[10]['properties']['hold_ttl_minutes']['maximum'] );

		$properties = $output['properties'];
		$this->assertSame( array( VenueBookingConfig::VERSION ), $properties['version']['enum'] );
		$this->assertSame( 20160, $properties['hold_ttl_minutes']['maximum'] );
		$this->assertSame( array( 'invited', 'required' ), $properties['attachment_policy']['properties']['purposes']['items']['properties']['requirement']['enum'] );
		$this->assertSame( 6, $properties['correspondence']['properties']['variables']['maxItems'] );
		foreach ( array( 'cc_address', 'from_name', 'footer' ) as $field ) {
			$this->assertContains( $field, $properties['correspondence']['required'] );
		}
		$this->assertArrayNotHasKey( 'presentation', $properties['intake']['properties'] );
		$this->assertNotContains( 'presentation', $properties['intake']['required'] );
		$field = $properties['intake']['properties']['fields']['items']['properties'];
		$this->assertSame( array( 'text', 'textarea', 'url', 'select' ), $field['type']['enum'] );
		$this->assertSame( array( 'object', 'null' ), $field['visible_when']['type'] );
		foreach ( array( 'correspondence', 'consent', 'marketing_triggers' ) as $required ) {
			$this->assertContains( $required, $output['required'] );
		}
		foreach ( array( 'public_requirements', 'appearance', 'booking_guide' ) as $retired ) {
			$this->assertArrayNotHasKey( $retired, $properties );
			$this->assertNotContains( $retired, $output['required'] );
		}
	}

	/** A staffed member reads, saves and previews their venue's settings; stale saves are refused. */
	public function test_config_abilities_round_trip_revision_and_audit(): void {
		$this->add_team_member( 'venue', $this->venue, $this->create_user(), true );
		$member = $this->create_staff_user();
		$this->add_team_member( 'venue', $this->venue, $member, false );
		$other_venue = $this->create_term( 'venue', 'Music Farm' );
		$get         = wp_get_ability( 'extrachill/get-venue-booking-config' );
		$input       = array( 'venue_term_id' => $this->venue );
		$updated     = did_action( 'extrachill_events_venue_booking_config_updated' );

		wp_set_current_user( $member );
		$this->assertTrue( $get->check_permissions( $input ) );
		$this->assert_error( 'venue_action_forbidden', $get->check_permissions( array( 'venue_term_id' => $other_venue ) ) );

		$legacy            = $this->settings( ( new VenueBookingConfig() )->defaults() );
		$legacy['version'] = 1;
		unset( $legacy['correspondence'], $legacy['consent'], $legacy['marketing_triggers'], $legacy['embed'], $legacy['attachment_policy'] );
		update_term_meta( $this->venue, VenueBookingConfig::META_KEY, $legacy );
		$current = $get->execute( $input );
		$this->assertNotWPError( $current );
		$this->assertSame( VenueBookingConfig::VERSION, $current['version'] );
		$this->assertArrayNotHasKey( 'appearance', $current );
		$this->assertArrayNotHasKey( 'booking_guide', $current );
		$this->assertArrayNotHasKey( 'presentation', $current['intake'] );
		$this->assertArrayHasKey( 'correspondence', $current );
		$this->assertSame(
			array(
				'version'  => 1,
				'enabled'  => false,
				'purposes' => array(),
			),
			$current['attachment_policy']
		);
		$this->assertSame( array(), $current['marketing_triggers'] );
		$this->assertSame( 0, $current['revision'] );
		$this->assertNull( $current['updated_by_user_id'] );

		$settings                      = $this->settings( $current );
		$settings['enabled']           = true;
		$settings['attachment_policy'] = array(
			'version'  => 1,
			'enabled'  => true,
			'purposes' => array(
				array(
					'key'         => 'epk',
					'requirement' => 'invited',
				),
			),
		);

		$settings['correspondence']['booking_address']                          = 'booking@example.com';
		$settings['correspondence']['templates']['operator_message']['version'] = 2;
		$settings['correspondence']['templates']['operator_message']['subject'] = 'Booking update for {{artist_name}} at {{venue_name}}';

		$saved = $this->save( $settings, 0 );
		$this->assertNotWPError( $saved );
		$this->assertSame( 1, $saved['revision'] );
		$this->assertSame( $member, $saved['updated_by_user_id'] );
		$this->assertTrue( $saved['enabled'] );
		$this->assertCount( 1, $this->history() );
		$this->assertSame( array( 'enabled', 'attachment_policy', 'correspondence' ), $this->history()[0]['changed_fields'] );
		$this->assertSame( $updated + 1, did_action( 'extrachill_events_venue_booking_config_updated' ) );
		$public = ( new VenueBookingConfig() )->get_public_projection( $this->venue );
		$this->assertArrayNotHasKey( 'booking_guide', $public );
		$this->assertArrayNotHasKey( 'appearance', $public );
		$this->assertTrue( $public['attachments']['enabled'] );
		$this->assertFalse( $public['attachments']['ready'] );

		$stale = $this->save( $settings, 0 );
		$this->assert_error( 'booking_config_revision_conflict', $stale );
		$this->assertSame( 1, $stale->get_error_data()['current_revision'] );
		$this->assertSame( 1, $this->save( $settings, 1 )['revision'], 'Saving the current settings is a no-op.' );

		$unversioned = $settings;
		$unversioned['correspondence']['templates']['operator_message']['subject'] = 'Changed without a template version';

		$conflict = $this->save( $unversioned, 1 );
		$this->assert_error( 'booking_correspondence_item_version_conflict', $conflict );
		$this->assertSame( 2, $conflict->get_error_data()['current_version'] );
		$this->assertCount( 1, $this->history() );

		$rendered = wp_get_ability( 'extrachill/preview-booking-correspondence-template' )->execute(
			array(
				'venue_term_id'             => $this->venue,
				'template'                  => 'operator_message',
				'expected_template_version' => 2,
				'variables'                 => array(
					'artist_name' => 'Test Band',
					'message'     => 'A safe preview.',
				),
			)
		);
		$this->assertNotWPError( $rendered );
		$this->assertSame( 2, $rendered['template_version'] );
		$this->assertSame( 1, $rendered['config_revision'] );
		$this->assertStringContainsString( 'Test Band', $rendered['subject'] );
		$this->assertStringContainsString( 'A safe preview.', $rendered['body'] );
	}

	/** Access revoked while saving is refused, and a failed audit undoes the save. */
	public function test_config_update_reauthorizes_and_rolls_back_failed_audit(): void {
		$owner = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $owner, true );
		$config              = new VenueBookingConfig();
		$settings            = $this->settings( $config->defaults() );
		$settings['enabled'] = true;

		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_team_member( 'venue', $this->venue, $owner, array( 'status' => 'revoked' ) ) );
		$this->assert_error( 'venue_action_forbidden', $config->update( $this->venue, $settings, 0, $owner ) );
		$this->assertSame( '', get_term_meta( $this->venue, VenueBookingConfig::META_KEY, true ) );

		$this->set_team_member( 'venue', $this->venue, $owner, array( 'status' => 'active' ) );
		$this->fail_query( '/^INSERT INTO .*' . VenueBookingConfig::HISTORY_META_KEY . '/s' );
		$this->assert_error( 'booking_config_audit_failed', $config->update( $this->venue, $settings, 0, $owner ) );
		$this->assertSame( '', get_term_meta( $this->venue, VenueBookingConfig::META_KEY, true ) );
		$this->assertSame( array(), $this->history() );

		$this->assertSame( 1, $config->update( $this->venue, $settings, 0, $owner )['revision'], 'The same save works once the audit can be written.' );
	}
}
