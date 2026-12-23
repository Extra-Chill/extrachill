<?php
/**
 * Venue Link Pages on the real Link Pages plugin.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\VenueLinkPages;
use ExtraChillEvents\Tests\Support\TeamLinkPageFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';
require_once __DIR__ . '/Support/TeamLinkPageFixtures.php';

/** Covers venue ownership, saves, refreshes, failures and public output. */
final class VenueLinkPagesCoordinatedRuntimeTest extends WP_UnitTestCase {
	use TeamLinkPageFixtures {
		set_up as set_up_link_pages;
		tear_down as tear_down_link_pages;
	}

	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/** @var int Venue term ID. */
	private int $venue;

	/** @var int Second venue term ID. */
	private int $other_venue;

	/** @var int Member of the first venue. */
	private int $owner;

	/** @var int Member of the second venue only. */
	private int $other_owner;

	/** @var array<int,int[]> Attachments added by the test, as [site, ID]. */
	private array $attachments = array();

	/** Create two venues with one member each, and act as the first. */
	public function set_up(): void {
		$this->set_up_link_pages();
		add_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$this->venue       = $this->create_term( 'venue', 'The Royal American' );
		$this->other_venue = $this->create_term( 'venue', 'Other Venue' );
		wp_update_term( $this->venue, 'venue', array( 'description' => 'Independent live music venue.' ) );
		foreach ( array( $this->venue, $this->other_venue ) as $venue ) {
			update_term_meta( $venue, '_venue_city', 'Charleston' );
			update_term_meta( $venue, '_venue_state', 'SC' );
		}
		update_term_meta( $this->venue, '_venue_website', 'https://venue.example' );
		$this->owner       = $this->create_staff_user();
		$this->other_owner = $this->create_staff_user();
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
		$this->add_team_member( 'venue', $this->other_venue, $this->other_owner, true );
		wp_set_current_user( $this->owner );
		add_action(
			'add_attachment',
			function ( $id ): void {
				$this->attachments[] = array( get_current_blog_id(), (int) $id );
			}
		);
	}

	/** Remove uploaded files. */
	public function tear_down(): void {
		foreach ( $this->attachments as list( $site, $id ) ) {
			ec_with_blog( $site, static fn() => wp_delete_attachment( $id, true ) );
		}
		$this->attachments = array();
		remove_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$this->tear_down_link_pages();
	}

	/** Owner reference of the first venue. */
	private function reference(): string {
		return VenueLinkPages::owner_reference( $this->venue );
	}

	/** Provision the first venue's page and return its ID. */
	private function provision(): int {
		$created = $this->run_link_page_ability( 'provision-venue-link-page', array( 'venue_term_id' => $this->venue ) );
		$this->assertNotWPError( $created );
		$this->assertTrue( $created['created'] );
		return $created['link_page']['link_page_id'];
	}

	/** Read the first venue's page as the current user. */
	private function read(): array {
		$read = $this->run_link_page_ability( 'get-venue-link-page', array( 'venue_term_id' => $this->venue ) );
		$this->assertNotWPError( $read );
		return $read;
	}

	/** Patch the first venue's page through its ability. */
	private function patch( string $revision, array $changes ) {
		return $this->run_link_page_ability(
			'patch-venue-link-page',
			array(
				'venue_term_id'     => $this->venue,
				'expected_revision' => $revision,
			) + $changes
		);
	}

	/** Save the first venue's page through the generic Link Pages operation. */
	private function save( array $data ) {
		return ec_save_link_page( $this->reference(), $data );
	}

	/** Source version of the stored snapshot. */
	private function snapshot_version( int $page_id ): string {
		return $this->page_meta( $page_id, VenueLinkPages::SNAPSHOT_META_KEY )['source']['version'];
	}

	/** Canonical revision of the first venue's profile. */
	private function venue_revision(): string {
		return data_machine_events_get_venue_profile( $this->venue )['revision'];
	}

	/** Upload an image file on the current site. */
	private function upload_image( string $name, int $import_id = 0 ): int {
		$upload = wp_upload_bits( $name, null, base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- One-pixel image.
		$this->assertFalse( $upload['error'] );
		return self::factory()->attachment->create_object(
			$upload['file'],
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $name,
				'import_id'      => $import_id,
			)
		);
	}

	/** Stored image, whether an editor chose it, and the venue logo it was copied from. */
	private function image_state( int $page_id ): array {
		return array(
			(int) $this->page_meta( $page_id, '_link_page_profile_image_id' ),
			(bool) $this->page_meta( $page_id, '_link_page_profile_image_is_owned' ),
			(int) $this->page_meta( $page_id, '_link_page_profile_image_source_id' ),
		);
	}

	/** Attachment IDs on the Link Pages site. */
	private function storage_images(): array {
		return $this->on_storage(
			static fn() => get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}

	/** The real plugins register both owner kinds with every registry. */
	public function test_both_owner_kinds_are_registered(): void {
		foreach ( $this->link_page_provider_names() as $names ) {
			$this->assertContains( 'events-venues', $names );
			$this->assertContains( 'events-promoters', $names );
		}
		$this->assertNotSame( (int) ec_get_blog_id( 'events' ), ec_get_link_page_storage_blog_id() );
	}

	/** Link Pages stays an optional plugin. */
	public function test_link_pages_is_not_a_hard_plugin_dependency(): void {
		$header = get_file_data( dirname( __DIR__ ) . '/extrachill-events.php', array( 'requires' => 'Requires Plugins' ) );
		$this->assertStringContainsString( 'data-machine-events', $header['requires'] );
		$this->assertStringNotContainsString( 'extrachill-link-pages', $header['requires'] );
	}

	/** A later duplicate is detected before any earlier registry changes. */
	public function test_provider_registration_preflight_prevents_partial_state(): void {
		$this->assert_registration_preflight( 'events-venues' );
	}

	/** Every ability has a closed schema, is visible in REST, and enforces its limits. */
	public function test_ability_contracts_are_closed_and_bounded(): void {
		$this->assert_ability_contracts( 'venue' );
	}

	/** A member provisions one page, which later calls reuse. */
	public function test_member_provisions_and_reads_one_page(): void {
		$page_id = $this->provision();
		$again   = $this->run_link_page_ability( 'provision-venue-link-page', array( 'venue_term_id' => $this->venue ) );
		$this->assertFalse( $again['created'] );
		$this->assertSame( $page_id, $again['link_page']['link_page_id'] );

		$events = (int) ec_get_blog_id( 'events' );
		$this->assertSame( "term:$events:venue:$this->venue", $this->reference() );
		$this->assertSame( array( $this->reference() ), $this->on_storage( static fn() => ec_get_stored_link_page_owner_references( $page_id ) ) );
		$this->assertSame( 'the-royal-american', $this->on_storage( static fn() => get_post_field( 'post_name', $page_id ) ) );
		$this->assertSame( 'Independent live music venue.', $this->page_meta( $page_id, '_link_page_bio_text' ) );
		$this->assertSame( $this->venue, $this->read()['venue']['term_id'] );
	}

	/** Only a member of the exact venue reads, saves, provisions, refreshes or sees analytics. */
	public function test_outsiders_are_denied(): void {
		$page_id = $this->provision();
		$binding = array(
			'link_page_id'    => $page_id,
			'owner_reference' => $this->reference(),
		);
		foreach ( array( $this->other_owner, $this->create_user( 'administrator' ) ) as $outsider ) {
			wp_set_current_user( $outsider );
			$this->assertNotTrue( wp_get_ability( 'extrachill/get-venue-link-page' )->check_permissions( array( 'venue_term_id' => $this->venue ) ) );
			foreach ( array(
				ec_read_link_page( $binding ),
				$this->save( array( 'bio' => 'Outsider' ) ),
				VenueLinkPages::provision( $this->venue ),
				VenueLinkPages::refresh_snapshot( $this->venue ),
				VenueLinkPages::analytics( $this->venue ),
			) as $result ) {
				$this->assert_error( 'venue_action_forbidden', $result );
			}
		}
		$this->assertSame( 'Independent live music venue.', $this->page_meta( $page_id, '_link_page_bio_text' ) );
	}

	/** One patch saves links, styles and the default tab together, with one set of success hooks. */
	public function test_patch_saves_every_field_once(): void {
		$page_id = $this->provision();
		$saved   = $this->run_link_page_ability(
			'save-venue-link-page-links',
			array(
				'venue_term_id'     => $this->venue,
				'expected_revision' => $this->read()['link_page']['revision'],
				'links'             => array( $this->link_section( 'Tickets', 'Calendar', 'https://venue.example/events' ) ),
			)
		);
		$this->assertNotWPError( $saved );
		$section = $saved['link_page']['links'][0];
		$this->assertSame( 'Calendar', $section['links'][0]['link_text'] );

		$this->add_tabs( $page_id );
		$before  = $this->read()['link_page']['revision'];
		$patched = null;
		$hooks   = $this->success_hooks(
			function () use ( &$patched, $before, $section ): void {
				$patched = $this->patch(
					$before,
					array(
						'default_tab_id' => 'events',
						'links'          => array( array( 'section_title' => 'Atomic' ) + $section ),
						'css_vars'       => array( '--link-page-background-color' => '#000000' ),
					)
				);
			}
		);
		$this->assertNotWPError( $patched );
		$this->assertSame( array( 1, 1, 0 ), $hooks );
		$this->assertSame( 'Atomic', $patched['link_page']['links'][0]['section_title'] );
		$this->assertSame( 'events', $patched['link_page']['default_tab_id'] );
		$this->assertSame( '#000000', $patched['link_page']['css_vars']['--link-page-background-color'] );
		$this->assertNotSame( $before, $patched['link_page']['revision'] );
	}

	/** A save based on an old revision changes nothing, even if the change lands just before the page lock. */
	public function test_stale_revisions_are_refused(): void {
		$page_id = $this->provision();
		$first   = $this->read()['link_page']['revision'];
		$saved   = $this->patch( $first, array( 'links' => array( $this->link_section( 'Kept', 'Calendar', 'https://venue.example/events' ) ) ) );
		$this->assertNotWPError( $saved );

		$this->before_page_lock( fn() => $this->on_storage( static fn() => update_post_meta( $page_id, '_link_page_bio_text', 'Concurrent winner' ) ) );
		$this->assert_error(
			'venue_link_page_revision_conflict',
			$this->patch( $saved['link_page']['revision'], array( 'links' => array( $this->link_section( 'Concurrent loser', 'Lost', 'https://venue.example/lost' ) ) ) )
		);
		$this->assertSame( 'Concurrent winner', $this->page_meta( $page_id, '_link_page_bio_text' ) );
		$this->assertSame( 'Kept', $this->page_meta( $page_id, '_link_page_links' )[0]['section_title'] );

		$stale = $this->save(
			array(
				'expected_revision' => $first,
				'bio'               => 'Stale overwrite',
			)
		);
		$this->assert_error( 'venue_link_page_revision_conflict', $stale );
		$this->assertSame( 409, $stale->get_error_data()['status'] );
		$this->assertSame( 'Concurrent winner', $this->page_meta( $page_id, '_link_page_bio_text' ) );
	}

	/** Analytics are answered on the Link Pages site and the caller stays on Events. */
	public function test_analytics_run_on_the_storage_site(): void {
		$this->provision();
		$sites = $this->answer_analytics( 12 );
		$this->assertSame( 12, VenueLinkPages::analytics( $this->venue )['summary']['total_views'] );
		$this->assertSame( array( ec_get_link_page_storage_blog_id() ), $sites->getArrayCopy() );
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id() );
	}

	/** Taken slugs fall back to the city, then to the venue ID. */
	public function test_slug_collisions_fall_back_to_the_venue_id(): void {
		$events = (int) ec_get_blog_id( 'events' );
		foreach ( array( 'other-venue', 'other-venue-charleston-sc' ) as $slug ) {
			$term = $this->create_term( 'festival', 'Collision ' . $slug );
			$this->assertNotWPError( ec_create_owned_link_page( "term:$events:festival:$term", 'Collision', $slug ) );
		}
		wp_set_current_user( $this->other_owner );
		$created = VenueLinkPages::provision( $this->other_venue );
		$this->assertNotWPError( $created );
		$this->assertStringEndsWith( "/other-venue-venue-$this->other_venue/", $created['link_page']['public_url'] );
	}

	/** A failed snapshot write or final hook restores the page and announces nothing. */
	public function test_failed_saves_are_rolled_back(): void {
		$page_id = $this->provision();
		$bio     = $this->page_meta( $page_id, '_link_page_bio_text' );
		$version = $this->snapshot_version( $page_id );
		update_term_meta( $this->venue, '_venue_city', 'North Charleston' );

		$allow = $this->refuse_meta_writes( array( VenueLinkPages::SNAPSHOT_META_KEY => array( 1 ) ) );
		$hooks = $this->success_hooks(
			function () use ( $page_id ): void {
				$purges = $this->page_purges( $page_id, fn() => $this->assert_error( 'venue_link_page_snapshot_save_failed', $this->save( array( 'bio' => 'Must roll back' ) ) ) );
				$this->assertSame( 0, $purges );
			}
		);
		$allow();
		$this->assertSame( array( 0, 0, 0 ), $hooks );
		$this->assertSame( $bio, $this->page_meta( $page_id, '_link_page_bio_text' ) );
		$this->assertSame( $version, $this->snapshot_version( $page_id ) );

		$mend = $this->break_final_hook();
		$this->assert_error( 'venue_link_page_final_hook_failed', $this->save( array( 'bio' => 'Must compensate final hook' ) ) );
		$mend();
		$this->assertSame( $bio, $this->page_meta( $page_id, '_link_page_bio_text' ) );
		$this->assertSame( $version, $this->snapshot_version( $page_id ) );
	}

	/** Members refresh the snapshot; access is checked again under the page lock. */
	public function test_refresh_rechecks_access_under_the_page_lock(): void {
		$page_id = $this->provision();
		update_term_meta( $this->venue, '_venue_city', 'North Charleston' );
		$refreshed = $this->run_link_page_ability( 'refresh-venue-link-page-snapshot', array( 'venue_term_id' => $this->venue ) );
		$this->assertNotWPError( $refreshed );
		$this->assertSame( $this->venue_revision(), $refreshed['venue']['snapshot']['source']['version'] );
		$this->assertSame( 'North Charleston', $refreshed['venue']['snapshot']['location']['city'] );

		$version = $this->snapshot_version( $page_id );
		update_term_meta( $this->venue, '_venue_city', 'Folly Beach' );
		$this->before_page_lock( fn() => $this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'revoked' ) ) );
		$this->assert_error( 'venue_action_forbidden', VenueLinkPages::refresh_snapshot( $this->venue ) );
		$this->assertSame( $version, $this->snapshot_version( $page_id ) );
	}

	/** Editing the venue refreshes the snapshot without a signed-in member, and keeps the page's own title. */
	public function test_venue_edits_refresh_the_snapshot(): void {
		$page_id = $this->provision();
		$version = $this->snapshot_version( $page_id );
		wp_set_current_user( 0 );
		wp_update_term( $this->venue, 'venue', array( 'name' => 'Renamed venue' ) );

		$this->assertNotSame( $version, $this->snapshot_version( $page_id ) );
		$this->assertSame( $this->venue_revision(), $this->snapshot_version( $page_id ) );
		$this->assertSame( 'Renamed venue', $this->page_meta( $page_id, VenueLinkPages::SNAPSHOT_META_KEY )['title'] );
		$this->assertSame( 'The Royal American', ec_get_link_page_public_projection( $page_id )['display_title'] );
	}

	/**
	 * Without the Events providers, the stored projection still renders the venue.
	 *
	 * @dataProvider instagram_profile_cases
	 */
	public function test_stored_projection_describes_the_venue( string $instagram, string $expected_url ): void {
		update_term_meta( $this->venue, '_venue_instagram', $instagram );
		$page_id = $this->provision();
		wp_set_current_user( 0 );
		$this->clear_link_page_providers();
		$projection = ec_get_link_page_public_projection( $page_id );
		$this->assertNotWPError( $projection );
		$entity = $projection['seo']['schema'][0];
		$html   = $expected_url ? call_user_func( $projection['social_renderer'], $projection['social_links'] ) : '';

		$this->assertSame( 'The Royal American', $projection['display_title'] );
		$this->assertSame( 'venue', $projection['body_attributes']['data-extrch-owner-type'] );
		$this->assertArrayNotHasKey( 'data-extrch-artist-id', $projection['body_attributes'] );
		$this->assertSame( array(), $projection['components'] );
		$this->assertSame( 'MusicVenue', $entity['@type'] );
		$this->assertSame( 'Charleston', $entity['address']['addressLocality'] );

		$snapshot = $this->page_meta( $page_id, VenueLinkPages::SNAPSHOT_META_KEY );
		$this->assertSame( $this->venue, $snapshot['source']['venue_term_id'] );
		if ( '' === $expected_url ) {
			$this->assertSame( array(), $snapshot['social_links'] );
			$this->assertSame( array( 'https://venue.example' ), $entity['sameAs'] );
			return;
		}
		$this->assertSame(
			array(
				array(
					'type' => 'instagram',
					'url'  => $expected_url,
				),
			),
			$snapshot['social_links']
		);
		$this->assertSame( array( 'https://venue.example', $expected_url ), $entity['sameAs'] );
		$this->assertStringContainsString( 'extrch-link-page-socials', $html );
		$this->assertStringContainsString( 'href="' . $expected_url . '"', $html );
	}

	/** Stored venue Instagram value and the profile URL shown. */
	public static function instagram_profile_cases(): array {
		$profile_url = 'https://www.instagram.com/lofibrewing/';
		return array(
			'bare handle' => array( 'lofibrewing', $profile_url ),
			'legacy URL'  => array( $profile_url, $profile_url ),
			'empty'       => array( '', '' ),
		);
	}

	/** A stored projection whose owner checksum is wrong is never shown. */
	public function test_corrupt_stored_projection_is_refused(): void {
		$page_id = $this->provision();
		$this->clear_link_page_providers();
		$record                   = $this->page_meta( $page_id, EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY );
		$record['owner_checksum'] = str_repeat( '0', 64 );
		$this->on_storage( static fn() => update_post_meta( $page_id, EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY, $record ) );
		$this->assert_error( 'link_page_public_snapshot_corrupt', ec_get_link_page_public_projection( $page_id ) );
	}

	/** Deleting the venue drafts its page, records why, and purges it. */
	public function test_venue_deletion_withdraws_the_page(): void {
		$page_id   = $this->provision();
		$reference = $this->reference();
		$purges    = $this->page_purges( $page_id, fn() => $this->assertTrue( wp_delete_term( $this->venue, 'venue' ) ) );

		$this->assertGreaterThanOrEqual( 1, $purges );
		$this->assertSame( 'draft', $this->page_status( $page_id ) );
		$audit = $this->page_meta( $page_id, VenueLinkPages::ORPHAN_META_KEY );
		$this->assertSame( array( 'draft_on_owner_deletion', $reference, 'The Royal American' ), array( $audit['policy'], $audit['owner_reference'], $audit['venue_name'] ) );

		$this->clear_link_page_providers();
		$projection = ec_get_link_page_public_projection( $page_id );
		$this->assert_error( 'invalid_link_page_owner_object', $projection );
		$this->assertSame( 404, $projection->get_error_data()['status'] );
	}

	/** The page copies the venue logo until a member picks an image, and follows it again after a reset. */
	public function test_profile_image_follows_the_venue_until_overridden(): void {
		$first  = $this->upload_image( 'first.png' );
		$second = $this->upload_image( 'second.png', 900001 );
		update_term_meta( $this->venue, '_venue_logo_attachment_id', $first );
		$page_id = $this->provision();
		$seed    = $this->image_state( $page_id );
		$this->assertSame( array( false, $first ), array_slice( $seed, 1 ) );
		$this->assertSame( 'first.png', $this->on_storage( static fn() => get_the_title( $seed[0] ) ) );
		$this->assertFileExists( $this->on_storage( static fn() => get_attached_file( $seed[0] ) ) );

		wp_set_current_user( 0 );
		update_term_meta( $this->venue, '_venue_logo_attachment_id', $second );
		wp_update_term( $this->venue, 'venue', array( 'description' => 'New logo.' ) );
		wp_set_current_user( $this->owner );
		$followed = $this->image_state( $page_id );
		$this->assertSame( array( false, $second ), array_slice( $followed, 1 ) );
		$this->assertNotSame( $seed[0], $followed[0] );
		$url        = $this->on_storage( static fn() => wp_get_attachment_url( $followed[0] ) );
		$projection = ec_get_link_page_public_projection( $page_id );
		$this->assertStringContainsString( wp_basename( $url, '.png' ), $projection['profile_img_url'] );
		$this->assertSame( $projection['profile_img_url'], $projection['seo']['schema'][0]['image'] );
		$this->assertNotWPError( VenueLinkPages::refresh_snapshot( $this->venue ) );
		$this->assertSame( $followed, $this->image_state( $page_id ), 'An unchanged logo is not copied again.' );

		list( $chosen, $document ) = $this->on_storage(
			fn() => array(
				$this->upload_image( 'chosen.png' ),
				self::factory()->attachment->create_object( 'notes.txt', 0, array( 'post_mime_type' => 'text/plain' ) ),
			)
		);
		foreach ( array( -1, $second, $document ) as $invalid ) { // Negative, from another site, and not an image.
			$this->assert_error( 'venue_link_page_invalid_profile_image', $this->save( array( 'profile_image_id' => $invalid ) ) );
		}
		wp_set_current_user( $this->other_owner );
		$this->assert_error( 'venue_action_forbidden', $this->save( array( 'profile_image_id' => $chosen ) ) );
		wp_set_current_user( $this->owner );
		$this->assertSame( $followed, $this->image_state( $page_id ) );

		$revision   = $this->read()['link_page']['revision'];
		$overridden = $this->patch( $revision, array( 'profile_image_id' => $chosen ) );
		$this->assertNotWPError( $overridden );
		$this->assertSame( array( $chosen, true ), array_slice( $this->image_state( $page_id ), 0, 2 ) );
		$this->assert_error( 'venue_link_page_revision_conflict', $this->patch( $revision, array( 'profile_image_id' => 0 ) ) );
		update_term_meta( $this->venue, '_venue_logo_attachment_id', $first );
		$this->assertNotWPError( VenueLinkPages::refresh_snapshot( $this->venue ) );
		$override = $this->image_state( $page_id );
		$this->assertSame( array( $chosen, true ), array_slice( $override, 0, 2 ), 'A chosen image survives a new logo.' );

		$images = $this->storage_images();
		$mend   = $this->break_final_hook();
		$this->assert_error( 'venue_link_page_final_hook_failed', $this->save( array( 'profile_image_id' => 0 ) ) );
		$mend();
		$this->assertSame( $override, $this->image_state( $page_id ) );
		$this->assertSame( $images, $this->storage_images(), 'The copy made by the failed save is deleted.' );

		$this->assertNotWPError( $this->patch( $this->read()['link_page']['revision'], array( 'profile_image_id' => 0 ) ) );
		$this->assertSame( array( false, $first ), array_slice( $this->image_state( $page_id ), 1 ) );
		delete_term_meta( $this->venue, '_venue_logo_attachment_id' );
		$this->assertNotWPError( VenueLinkPages::refresh_snapshot( $this->venue ) );
		$this->assertSame( array( 0, false, 0 ), $this->image_state( $page_id ) );
	}
}
