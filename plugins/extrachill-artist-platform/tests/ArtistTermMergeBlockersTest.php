<?php
/**
 * Test merge vetoes from the network-loaded Artist Platform contract.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistTermMergeBlockersTest extends EC_Artist_Platform_TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		extrachill_users_install_teams_table();
	}

	public function test_profile_binding_blocks_in_either_direction(): void {
		ec_with_blog(
			$this->main_blog_id(),
			function (): void {
				$source  = self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) );
				$target  = self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) );
				$profile = ec_with_blog( $this->artist_blog_id(), static fn() => self::factory()->post->create( array( 'post_type' => 'artist_profile', 'post_status' => 'draft' ) ) );
				$this->assertSame( array(), $this->blocker_codes( $source, $target ) );

				update_term_meta( $source->term_id, '_artist_profile_id', $profile );
				$this->assertContains( 'artist_profile_binding', $this->blocker_codes( $source, $target ) );
				$this->assertSame( array(), $this->blocker_codes( $target, $source ) );

				delete_term_meta( $source->term_id, '_artist_profile_id' );
				ec_with_blog( $this->artist_blog_id(), static fn() => update_post_meta( $profile, '_artist_term_id', $source->term_id ) );
				$this->assertContains( 'artist_profile_binding', $this->blocker_codes( $source, $target ) );
			}
		);
	}

	public function test_mapping_protects_both_endpoints_and_claim_blocks_its_events_anchor(): void {
		global $wpdb;
		$events_site = (int) ec_get_blog_id( 'events' );
		$make_pair   = static fn() => array( self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) ), self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) ) );
		list( $main, $main_target ) = ec_with_blog( $this->main_blog_id(), $make_pair );
		list( $events, $events_target ) = ec_with_blog( $events_site, $make_pair );
		$on_main   = fn() => ec_with_blog( $this->main_blog_id(), fn() => $this->blocker_codes( $main, $main_target ) );
		$on_events = static fn( $check ) => ec_with_blog( $events_site, $check );
		$this->assertSame( array(), $on_main() );
		$this->assertSame( array(), $on_events( fn() => $this->blocker_codes( $events, $events_target ) ) );

		ec_with_blog( $this->main_blog_id(), static fn() => update_term_meta( $main->term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $events->term_id ) );
		$this->assertContains( 'artist_events_mapping', $on_main() );
		$this->assertContains( 'artist_events_mapping', $on_events( fn() => $this->blocker_codes( $events, $events_target ) ) );

		$this->assertSame(
			1,
			$wpdb->insert(
				\ExtraChill\Users\Teams\TeamMembershipRepository::claims_table(),
				array(
					'public_id'        => wp_generate_uuid4(),
					'team_type'        => EC_ARTIST_CLAIM_TEAM_TYPE,
					'team_id'          => $events->term_id,
					'claimant_user_id' => self::factory()->user->create(),
					'created_at'       => current_time( 'mysql', true ),
					'updated_at'       => current_time( 'mysql', true ),
				)
			)
		);
		$this->assertContains( 'artist_claim', $on_events( fn() => $this->blocker_codes( $events, $events_target ) ) );
		$this->assertSame( array(), $on_events( fn() => $this->blocker_codes( $events_target, $events ) ) );
	}

	/** Run the filter and return only the codes contributed by Extra Chill. */
	private function blocker_codes( WP_Term $source, WP_Term $target ): array {
		$existing = array( 'code' => 'existing', 'message' => 'Existing blocker' );
		$blockers = apply_filters( 'datamachine_term_merge_blockers', array( $existing ), $source, $target );
		$this->assertSame( $existing, array_shift( $blockers ) );
		return array_column( $blockers, 'code' );
	}
}
