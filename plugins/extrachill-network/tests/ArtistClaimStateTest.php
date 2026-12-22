<?php
/**
 * Where an Events artist term stands: its canonical main term and bound profile.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class ArtistClaimStateTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private int $events_blog;
	private int $events_term;

	protected static function network_site_keys(): array {
		return array( 'artist', 'events' );
	}

	/** Claims are read from the Events site, so every test starts there. */
	public function set_up() {
		$this->set_up_network_sites();
		$this->register_owner_post_type( 'artist_profile' );
		$this->events_blog = (int) ec_get_blog_id( 'events' );
		switch_to_blog( $this->events_blog );
		// Offset the site-local IDs so an Events ID never passes for a main one.
		$this->create_artist_term( 'padding-act', 'Padding Act' );
		$this->create_artist_term( 'second-padding-act', 'Second Padding Act' );
		$this->events_term = $this->create_artist_term( 'susto', 'Susto' );
	}

	public function tear_down() {
		unset( $GLOBALS['ec_artist_binding_lock'] );
		$this->tear_down_network_sites();
	}

	public function assert_post_conditions() {
		$this->assert_blog_context( $this->events_blog, 1, 'Every read restores the caller blog.' );
		parent::assert_post_conditions();
	}

	private function create_main_term( string $slug = 'susto', string $name = 'Susto' ): int {
		return $this->on_site( 'main', fn (): int => $this->create_artist_term( $slug, $name ) );
	}

	private function set_main_term_meta( int $term_id, string $key, $value ): void {
		$this->on_site( 'main', static fn () => update_term_meta( $term_id, $key, $value ) );
	}

	/** Bind a profile and a main term to each other. */
	private function bind_profile( int $term_id, array $post = array() ): int {
		$profile_id = $this->create_artist_profile( $post, $term_id );
		$this->set_main_term_meta( $term_id, '_artist_profile_id', $profile_id );
		return $profile_id;
	}

	private function assert_state( int $canonical_term_id, int $artist_id ): void {
		$this->assertSame(
			array(
				'canonical_term_id' => $canonical_term_id,
				'artist_id'         => $artist_id,
			),
			ec_artist_claim_term_state( $this->events_term )
		);
	}

	private function assert_state_error( string $code, int $term_id ): void {
		$state = ec_artist_claim_term_state( $term_id );
		$this->assertWPError( $state );
		$this->assertSame( $code, $state->get_error_code() );
	}

	public function test_network_contract_values(): void {
		$this->assertSame(
			array(
				'artist' => EC_BLOG_ID_ARTIST,
				'main'   => EC_BLOG_ID_MAIN,
			),
			ec_artist_binding_blog_ids()
		);
		$this->assertSame( '_extrachill_events_artist_term_id', EC_ARTIST_CLAIM_EVENTS_MAPPING_META );
	}

	public function test_events_terms_are_read_with_decoded_names(): void {
		$term_id = $this->create_artist_term( 'susto-friends', 'Susto &amp; Friends' );

		$this->assertSame(
			array(
				'id'   => $term_id,
				'name' => 'Susto & Friends',
				'slug' => 'susto-friends',
			),
			$this->on_site( 'main', static fn (): array => ec_artist_claim_read_events_term( $term_id ) )
		);
		$this->assertSame( array(), ec_artist_claim_read_events_term( 999999 ) );
		$this->assertSame( array(), ec_artist_claim_read_events_term( 0 ) );
	}

	public function test_unknown_events_term_is_an_invalid_anchor(): void {
		$this->assert_state_error( 'invalid_artist_claim_term', 999999 );
	}

	public function test_no_canonical_term_means_unclaimed(): void {
		$this->assert_state( 0, 0 );
	}

	public function test_same_slug_main_term_is_canonical(): void {
		$this->assert_state( $this->create_main_term(), 0 );
	}

	public function test_explicit_mapping_wins_over_the_slug_match(): void {
		$same_slug = $this->create_main_term();
		$mapped    = $this->create_main_term( 'susto-band', 'Susto (band)' );
		$this->set_main_term_meta( $mapped, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $this->events_term );
		$profile_id = $this->bind_profile(
			$mapped,
			array(
				'post_title' => 'Profile Susto',
				'post_name'  => 'profile-susto',
			)
		);
		$this->on_site(
			'main',
			static function () use ( $mapped ): void {
				foreach ( self::factory()->post->create_many( 3 ) as $post_id ) {
					wp_set_object_terms( $post_id, array( $mapped ), 'artist' );
				}
			}
		);

		$this->assertSame( $mapped, ec_artist_claim_canonical_term_id( $this->events_term ) );
		$this->assert_state( $mapped, $profile_id );
		$this->assertSame(
			array(
				'id'         => $mapped,
				'profile_id' => $profile_id,
				'slug'       => 'susto-band',
				'count'      => 3,
			),
			ec_artist_binding_read_term( $mapped, EC_BLOG_ID_MAIN )
		);
		$this->assertSame(
			array(
				'id'      => $profile_id,
				'term_id' => $mapped,
				'slug'    => 'profile-susto',
				'title'   => 'Profile Susto',
				'status'  => 'publish',
			),
			ec_artist_binding_read_profile( $profile_id, EC_BLOG_ID_ARTIST )
		);

		$this->set_main_term_meta( $same_slug, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $this->events_term );
		$this->assert_state_error( 'artist_claim_mapping_conflict', $this->events_term );
	}

	public function test_slug_match_mapped_elsewhere_is_a_conflict(): void {
		$this->set_main_term_meta( $this->create_main_term(), EC_ARTIST_CLAIM_EVENTS_MAPPING_META, 999999 );

		$this->assert_state_error( 'artist_claim_mapping_conflict', $this->events_term );
	}

	public function test_mapping_query_failure_is_an_error_not_unclaimed(): void {
		add_filter(
			'terms_pre_query',
			static fn ( $terms, WP_Term_Query $query ) => EC_ARTIST_CLAIM_EVENTS_MAPPING_META === ( $query->query_vars['meta_key'] ?? '' )
				? new WP_Error( 'db_error', 'Database error.' )
				: $terms,
			10,
			2
		);

		$this->assertWPError( ec_artist_claim_term_state( $this->events_term ) );
	}

	/** @dataProvider unusable_profiles */
	public function test_unusable_profile_does_not_claim_the_term( array $post, bool $one_sided ): void {
		$term_id    = $this->create_main_term();
		$profile_id = $this->bind_profile( $term_id, $post );
		if ( $one_sided ) {
			$this->on_site( 'artist', static fn () => update_post_meta( $profile_id, '_artist_term_id', 999999 ) );
		}

		$this->assertSame( 0, ec_artist_claim_bound_profile_id( $term_id ) );
	}

	public static function unusable_profiles(): array {
		return array(
			'trash'      => array( array( 'post_status' => 'trash' ), false ),
			'auto-draft' => array( array( 'post_status' => 'auto-draft' ), false ),
			'wrong type' => array( array( 'post_type' => 'post' ), false ),
			'one-sided'  => array( array(), true ),
		);
	}

	public function test_draft_reciprocal_profile_claims_the_term(): void {
		$term_id    = $this->create_main_term();
		$profile_id = $this->bind_profile( $term_id, array( 'post_status' => 'draft' ) );

		$this->assertSame( $profile_id, ec_artist_claim_bound_profile_id( $term_id ) );
		$this->assertSame( 0, ec_artist_claim_bound_profile_id( 0 ) );
		$this->assertSame( 0, ec_artist_claim_bound_profile_id( 999999 ) );
	}

	public function test_only_locked_reads_invalidate_both_caches_first(): void {
		$term_id     = $this->create_main_term();
		$profile_id  = $this->bind_profile( $term_id );
		$invalidated = array();
		add_action(
			'clean_term_cache',
			static function ( $ids ) use ( &$invalidated ): void {
				$invalidated[] = array( 'term', (array) $ids, get_current_blog_id() );
			}
		);
		add_action(
			'clean_post_cache',
			static function ( $id ) use ( &$invalidated ): void {
				$invalidated[] = array( 'profile', array( $id ), get_current_blog_id() );
			}
		);

		ec_artist_claim_bound_profile_id( $term_id );
		$this->assertSame( array(), $invalidated, 'Unlocked reads keep the caches.' );

		$GLOBALS['ec_artist_binding_lock'] = 'test-lock';
		$this->assertSame( $profile_id, ec_artist_claim_bound_profile_id( $term_id ) );
		$this->assertSame(
			array(
				array( 'term', array( $term_id ), EC_BLOG_ID_MAIN ),
				array( 'profile', array( $profile_id ), EC_BLOG_ID_ARTIST ),
			),
			$invalidated
		);
	}
}
