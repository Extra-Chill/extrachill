<?php
/**
 * Venue profile, venue logo and managed venue voice tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\ManagedVenueVoicesAbilities;
use ExtraChillEvents\Core\VenueProfile;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers who can read, edit and speak for one venue, on Data Machine Events' real venue profile. */
final class VenueProfileTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_guest_list;
		tear_down as tear_down_guest_list;
	}

	/** @var int Active owner of the first venue. */
	private int $owner;

	/** @var int First venue term ID. */
	private int $venue;

	/** @var int Second venue term ID. */
	private int $other_venue;

	/** Create two venues and the first one's owner. */
	public function set_up(): void {
		$this->set_up_guest_list();
		add_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$this->venue       = $this->create_term( 'venue', 'The Royal American' );
		$this->other_venue = $this->create_term( 'venue', 'Music Farm' );
		wp_update_term( $this->venue, 'venue', array( 'description' => 'Neighborhood venue.' ) );
		$this->owner = $this->member( $this->venue, true );
	}

	/** Stop hiding the test transaction. */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$this->tear_down_guest_list();
	}

	/** Store one venue relationship and return its account. */
	private function member( int $venue, bool $is_owner, string $status = 'active', bool $staff = false ): int {
		$user_id = $staff ? $this->create_staff_user() : $this->create_user();
		$this->add_team_member( 'venue', $venue, $user_id, $is_owner, $status );
		return $user_id;
	}

	/** Current canonical revision of the first venue. */
	private function revision(): string {
		return data_machine_events_get_venue_profile( $this->venue )['revision'];
	}

	/** Stored audit records of the first venue. */
	private function history(): array {
		return get_term_meta( $this->venue, VenueProfile::HISTORY_META_KEY );
	}

	/** Assert a stable error code. */
	private function assert_error( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
	}

	/** Only active members of the exact venue read or update its profile. */
	public function test_profile_abilities_authorize_exact_active_venue_members(): void {
		$member  = $this->member( $this->venue, false, 'active', true );
		$invited = $this->member( $this->other_venue, true, 'invited', true );
		$get     = wp_get_ability( 'extrachill/get-venue-profile' );
		$update  = wp_get_ability( 'extrachill/update-venue-profile' );
		$own     = array( 'venue_term_id' => $this->venue );
		$other   = array( 'venue_term_id' => $this->other_venue );
		$change  = array(
			'expected_revision' => $this->revision(),
			'profile'           => array( 'phone' => '843-555-0100' ),
		);

		wp_set_current_user( $member );
		$this->assertTrue( $get->check_permissions( $own ) );
		$this->assertTrue( $update->check_permissions( $own + $change ) );
		$this->assert_error( 'venue_action_forbidden', $get->check_permissions( $other ) );
		$this->assert_error( 'venue_action_forbidden', $update->check_permissions( $other + $change ) );
		$this->assertSame( 'The Royal American', $get->execute( $own )['name'] );

		foreach ( array(
			array( $invited, $other ),
			array( $this->create_user( 'administrator' ), $own ),
		) as list( $user_id, $input ) ) {
			wp_set_current_user( $user_id );
			$this->assert_error( 'venue_action_forbidden', $get->check_permissions( $input ) );
			$this->assert_error( 'venue_action_forbidden', call_user_func( ( new ReflectionProperty( WP_Ability::class, 'execute_callback' ) )->getValue( $get ), $input ) );
		}
	}

	/** The registered contracts stay strict and describe the whole document. */
	public function test_profile_ability_contracts(): void {
		$get    = wp_get_ability( 'extrachill/get-venue-profile' );
		$update = wp_get_ability( 'extrachill/update-venue-profile' );
		$output = $get->get_output_schema();
		$input  = $update->get_input_schema()['properties'];

		$this->assertSame( 'extrachill-events', $get->get_category() );
		$this->assertTrue( $get->get_meta_item( 'annotations' )['readonly'] );
		$this->assertTrue( $update->get_meta_item( 'annotations' )['destructive'] );
		$this->assertFalse( $get->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $input['profile']['additionalProperties'] );
		$this->assertSame( 'string', $input['expected_revision']['type'] );
		$this->assertSame( 'string', $output['properties']['ticketing_url']['type'] );
		$this->assertSame( 'integer', $output['properties']['logo_attachment_id']['type'] );
		$this->assertSame( array( 'object', 'null' ), $output['properties']['logo']['type'] );
		$this->assertSame( array( 'attachment_id', 'site_id', 'url', 'alt', 'mime_type', 'width', 'height' ), $output['properties']['logo']['required'] );
		foreach ( array( 'ticketing_url', 'logo_attachment_id', 'logo' ) as $field ) {
			$this->assertContains( $field, $output['required'] );
		}
		// DME's editable `instagram` field is part of the document (extrachill#1693).
		$this->assertSame( 'string', $output['properties']['instagram']['type'] );
		$this->assertNotContains( 'instagram', $output['required'] );
		$changes = $input['profile']['properties'];
		$this->assertSame( 'string', $changes['instagram']['type'] );
		$this->assertSame( 'integer', $changes['logo_attachment_id']['type'] );
		$this->assertSame( 0, $changes['logo_attachment_id']['minimum'] );
		$this->assertSame( 'string', $changes['ticketing_url']['type'] );
		$this->assertSame( $output, $update->get_output_schema()['properties']['profile'] );
	}

	/** Owners without the core upload capability can upload their own venue's logo, only on the Events site. */
	public function test_venue_logo_upload_requires_membership_on_events_site(): void {
		$other   = $this->member( $this->other_venue, true, 'active', true );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/media' );
		$request->set_param( 'context', 'venue_logo' );
		$request->set_param( 'target_id', $this->venue );

		wp_set_current_user( $this->owner );
		$this->assertFalse( user_can( $this->owner, 'upload_files' ) );
		$this->assertTrue( extrachill_api_media_permission_check( $request ) );
		foreach ( array(
			array( $other, 403 ),
			array( 0, 401 ),
		) as list( $user_id, $status ) ) {
			wp_set_current_user( $user_id );
			$result = extrachill_api_media_permission_check( $request );
			$this->assertWPError( $result );
			$this->assertSame( $status, $result->get_error_data()['status'] );
		}

		wp_set_current_user( $this->owner );
		$this->assert_error( 'canonical_events_site_required', ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => extrachill_api_media_permission_check( $request ) ) );
	}

	/** The ability sets the ticketing link and logo, and clears the logo with 0. */
	public function test_update_venue_profile_ability_saves_logo_and_ticketing_url(): void {
		$logo    = $this->create_image( 'logo.png' );
		$ability = wp_get_ability( 'extrachill/update-venue-profile' );
		$updates = array();
		add_action(
			'extrachill_events_venue_profile_updated',
			static function ( $venue, $actor, $result, $audit ) use ( &$updates ): void {
				$updates[] = array( $venue, $actor, $audit['changed_fields'] );
			},
			10,
			4
		);

		wp_set_current_user( $this->owner );
		foreach ( array(
			array(
				'logo_attachment_id' => $logo,
				'ticketing_url'      => 'https://tickets.example/venue',
			),
			array( 'logo_attachment_id' => 0 ),
		) as $changes ) {
			$result = $ability->execute(
				array(
					'venue_term_id'     => $this->venue,
					'profile'           => $changes,
					'expected_revision' => $this->revision(),
				)
			);
			$this->assertNotWPError( $result );
			$this->assertSame( $changes['logo_attachment_id'], $result['profile']['logo_attachment_id'] );
			$this->assertSame( 'https://tickets.example/venue', $result['profile']['ticketing_url'] );
		}

		$this->assertCount( 2, $updates );
		$this->assertSame( array( $this->venue, $this->owner ), array_slice( $updates[0], 0, 2 ) );
		$this->assertEqualsCanonicalizing( array( 'logo_attachment_id', 'ticketing_url' ), $updates[0][2] );
		$this->assertSame( array( 'logo_attachment_id' ), $updates[1][2] );
	}

	/** An authorized read returns the canonical document and records nothing. */
	public function test_profile_read_returns_the_canonical_document(): void {
		$result = ( new VenueProfile() )->get( $this->venue, $this->owner );
		$this->assertSame( data_machine_events_get_venue_profile( $this->venue ), $result );
		$this->assertSame( 'Neighborhood venue.', $result['description'] );
		$this->assertSame( array(), $this->history() );
	}

	/** Data Machine Events' own rejections reach the caller and are not audited. */
	public function test_profile_propagates_owner_rejections_without_audit(): void {
		$profile = new VenueProfile();
		$this->assert_error( 'venue_logo_not_found', $profile->update( $this->venue, array( 'logo_attachment_id' => PHP_INT_MAX ), $this->revision(), $this->owner ) );
		$this->assert_error( 'venue_revision_conflict', $profile->update( $this->venue, array( 'phone' => '843-555-0100' ), str_repeat( 'a', 64 ), $this->owner ) );
		$this->assertSame( array(), $this->history() );
	}

	/** Someone without active access changes nothing. */
	public function test_profile_authorization_denial_prevents_mutation(): void {
		$revision = $this->revision();
		foreach ( array(
			$this->member( $this->venue, true, 'revoked', true ),
			$this->member( $this->venue, true, 'invited', true ),
			$this->member( $this->other_venue, true ),
			$this->create_user(),
		) as $user_id ) {
			$this->assert_error( 'venue_action_forbidden', ( new VenueProfile() )->update( $this->venue, array( 'name' => 'Blocked' ), $revision, $user_id ) );
		}
		$this->assertSame( 'The Royal American', get_term( $this->venue, 'venue' )->name );
		$this->assertSame( $revision, $this->revision() );
	}

	/** Saving the current values succeeds without an audit record. */
	public function test_profile_noop_update_does_not_create_audit(): void {
		$result = ( new VenueProfile() )->update( $this->venue, array( 'name' => 'The Royal American' ), $this->revision(), $this->owner );
		$this->assertNotWPError( $result );
		$this->assertSame( array(), $result['updated_fields'] );
		$this->assertSame( array(), $this->history() );
	}

	/** Moving a venue re-derives its timezone, and the audit names only the fields the member changed. */
	public function test_profile_update_audits_only_member_fields_across_timezones(): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'cookies'  => array(),
				'filename' => null,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => '[]',
			)
		);
		update_term_meta( $this->venue, '_venue_timezone', 'America/New_York' );
		$previous = $this->revision();

		$result = ( new VenueProfile() )->update(
			$this->venue,
			array(
				'address' => '800 West Olympic Boulevard',
				'city'    => 'Los Angeles',
				'state'   => 'CA',
			),
			$previous,
			$this->owner
		);

		$this->assertNotWPError( $result );
		$this->assertSame( $this->revision(), $result['revision'] );
		$this->assertNotSame( $previous, $result['revision'] );
		$this->assertSame( 'America/Los_Angeles', get_term_meta( $this->venue, '_venue_timezone', true ) );
		$this->assertContains( 'timezone', $result['updated_fields'] );
		$this->assertCount( 1, $this->history() );
		$audit = $this->history()[0];
		$this->assertSame( array( 'address', 'city', 'state' ), $audit['changed_fields'] );
		$this->assertSame( $previous, $audit['previous_revision'] );
		$this->assertSame( $result['revision'], $audit['revision'] );
		$this->assertSame( $this->owner, $audit['actor_user_id'] );
	}

	/** A failed audit write says the change itself was saved. */
	public function test_profile_audit_failure_reports_committed_mutation(): void {
		add_filter( 'add_term_metadata', static fn( $check, $term_id, $key ) => VenueProfile::HISTORY_META_KEY === $key ? false : $check, 10, 3 );
		$result = ( new VenueProfile() )->update( $this->venue, array( 'phone' => '843-555-0100' ), $this->revision(), $this->owner );
		$this->assert_error( 'venue_profile_audit_failed', $result );
		$this->assertTrue( $result->get_error_data()['mutation_committed'] );
		$this->assertSame( $this->revision(), $result->get_error_data()['revision'] );
		$this->assertSame( '843-555-0100', get_term_meta( $this->venue, '_venue_phone', true ) );
	}

	/** Even an owner manages the profile only on the Events site. */
	public function test_profile_requires_canonical_events_site(): void {
		$this->assert_error( 'canonical_events_site_required', ec_with_blog( (int) ec_get_blog_id( 'main' ), fn() => ( new VenueProfile() )->get( $this->venue, $this->owner ) ) );
	}

	/** A user speaks only for their own venues, and only public fields are returned. */
	public function test_managed_venue_voices_are_self_scoped_public_and_rest_exposed(): void {
		$this->member( $this->other_venue, true );
		$ability = wp_get_ability( 'extrachill/get-managed-venue-voices' );
		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
		$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
		$this->assertSame( array(), $ability->get_input_schema()['default'] );

		wp_set_current_user( $this->owner );
		$term = get_term( $this->venue, 'venue' );
		$this->assertSame(
			array(
				'voices' => array(
					array(
						'reference'   => 'venue:' . $this->venue,
						'term_id'     => $this->venue,
						'name'        => 'The Royal American',
						'slug'        => $term->slug,
						// The suite's rewrite rules belong to the main site, so get_term_link() is not canonical here.
						'url'         => home_url( '/venue/' . $term->slug . '/' ),
						'description' => 'Neighborhood venue.',
					),
				),
			),
			$ability->execute( array() )
		);
	}

	/** Anonymous callers and claims to be someone else are refused. */
	public function test_managed_venue_voices_reject_anonymous_and_spoofed_identity(): void {
		$abilities = new ManagedVenueVoicesAbilities();
		wp_set_current_user( 0 );
		$this->assert_error( 'managed_venue_voice_authentication_required', $abilities->execute( array() ) );
		wp_set_current_user( $this->create_user() );
		$this->assert_error( 'managed_venue_voice_identity_claim_forbidden', $abilities->authorize( array( 'user_id' => $this->owner ) ) );
		$this->assert_error( 'managed_venue_voice_identity_claim_forbidden', $abilities->execute( array( 'user_id' => $this->owner ) ) );
	}

	/** Invited and revoked relationships do not speak for a venue. */
	public function test_managed_venue_voices_exclude_invited_and_revoked_memberships(): void {
		$user_id = $this->member( $this->venue, true, 'revoked' );
		$this->add_team_member( 'venue', $this->other_venue, $user_id, true, 'invited' );
		wp_set_current_user( $user_id );
		$this->assertSame( array( 'voices' => array() ), ( new ManagedVenueVoicesAbilities() )->execute( array() ) );
	}

	/** Another site gets the same voices in-process, and a failed read is an error. */
	public function test_managed_venue_voices_are_read_in_process_from_another_site(): void {
		global $wpdb;
		$stranger = $this->create_user();
		$this->answer_site_requests( static fn() => new WP_Error( 'unexpected_http', 'No HTTP.' ) );
		wp_set_current_user( $this->owner );
		$voices = ( new ManagedVenueVoicesAbilities() )->execute( array() );
		$main   = (int) ec_get_blog_id( 'main' );
		ec_with_blog(
			$main,
			function () use ( $main, $voices, $stranger ): void {
				$this->assertSame( $voices, ( new ManagedVenueVoicesAbilities() )->execute( array() ) );
				$this->assertSame( $voices['voices'], extrachill_events_managed_venue_voices( $this->owner ) );
				$this->assertSame( array( 'venue:' . $this->venue ), array_column( $voices['voices'], 'reference' ) );
				$this->assertSame( array(), extrachill_events_managed_venue_voices( $stranger ) );
				$this->assert_error( 'managed_venue_voice_authentication_required', extrachill_events_managed_venue_voices( 0 ) );
				$this->assertSame( $main, get_current_blog_id() );
			}
		);
		$this->assertSame( array(), $this->site_requests );

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', static fn( $query ) => str_contains( $query, 'tt.description' ) ? 'SELECT unavailable FROM ' . $wpdb->terms : $query );
		$this->assert_error( 'events_team_terms_read_failed', extrachill_events_managed_venue_voices( $this->owner ) );
		$wpdb->suppress_errors( $suppressed );
	}
}
