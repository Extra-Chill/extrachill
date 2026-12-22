<?php
/**
 * Deleting a main-site artist term removes the profile binding that names it.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class ArtistTermBindingDeletionTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private int $term_id;
	private int $other_term_id;

	protected static function network_site_keys(): array {
		return array( 'artist' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->register_owner_post_type( 'artist_profile' );
		$this->term_id       = $this->create_artist_term( 'deleted-act', 'Deleted Act' );
		$this->other_term_id = $this->create_artist_term( 'other-act', 'Other Act' );
	}

	/** Delete the term as WordPress does, and prove the caller's blog is restored. */
	private function delete_term(): void {
		$this->assertTrue( wp_delete_term( $this->term_id, 'artist' ) );
		$this->assert_blog_context( 1, 0, 'Cleanup restores the main blog.' );
	}

	public function test_cleanup_runs_before_term_meta_is_deleted(): void {
		$this->assertSame( 10, has_action( 'pre_delete_term', 'extrachill_network_delete_artist_term_profile_binding' ) );
	}

	public function test_reciprocal_binding_is_removed_without_an_inverse_lookup(): void {
		$profile_id = $this->create_artist_profile( array(), $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $profile_id );
		$lookups = 0;
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ) use ( &$lookups ): void {
				$lookups += '_artist_term_id' === $query->get( 'meta_key' ) ? 1 : 0;
			}
		);

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $profile_id ) );
		$this->assertSame( 0, $lookups );
	}

	/** @dataProvider profile_statuses */
	public function test_unique_one_sided_binding_is_removed( string $status ): void {
		$profile_id = $this->create_artist_profile( array( 'post_status' => $status ), $this->term_id );

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $profile_id ) );
	}

	public static function profile_statuses(): array {
		return array(
			'published'  => array( 'publish' ),
			'trashed'    => array( 'trash' ),
			'auto-draft' => array( 'auto-draft' ),
		);
	}

	public function test_profile_bound_to_another_term_is_untouched(): void {
		$profile_id = $this->create_artist_profile( array(), $this->other_term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $profile_id );

		$this->delete_term();

		$this->assertSame( (string) $this->other_term_id, $this->profile_term_id( $profile_id ) );
	}

	public function test_unique_inverse_is_removed_when_the_term_names_another_profile(): void {
		$referenced = $this->create_artist_profile( array(), $this->other_term_id );
		$inverse    = $this->create_artist_profile( array(), $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $referenced );

		$this->delete_term();

		$this->assertSame( (string) $this->other_term_id, $this->profile_term_id( $referenced ) );
		$this->assertSame( '', $this->profile_term_id( $inverse ) );
	}

	public function test_term_only_binding_deletes_no_profile_meta(): void {
		$unbound = $this->create_artist_profile();
		$deleted = 0;
		add_action(
			'deleted_post_meta',
			static function () use ( &$deleted ): void {
				++$deleted;
			}
		);
		update_term_meta( $this->term_id, '_artist_profile_id', $unbound );

		$this->delete_term();
		$this->assertSame( 0, $deleted, 'An unbound profile is not changed.' );

		$this->term_id = $this->create_artist_term( 'gone-act', 'Gone Act' );
		update_term_meta( $this->term_id, '_artist_profile_id', 999999 );
		$this->delete_term();
		$this->assertSame( 0, $deleted, 'A missing profile causes no deletion.' );
	}

	public function test_unique_inverse_is_removed_when_the_named_profile_is_missing(): void {
		$inverse = $this->create_artist_profile( array(), $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', 999999 );

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $inverse ) );
	}

	public function test_wrong_type_reference_and_colliding_main_post_are_untouched(): void {
		$shared_id = 4025;
		$this->create_artist_profile(
			array(
				'post_type' => 'post',
				'import_id' => $shared_id,
			)
		);
		$inverse = $this->create_artist_profile( array(), $this->term_id );
		$this->assertSame(
			$shared_id,
			self::factory()->post->create(
				array(
					'post_type' => 'artist_profile',
					'import_id' => $shared_id,
				)
			)
		);
		update_post_meta( $shared_id, '_artist_term_id', $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $shared_id );

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $inverse ) );
		$this->assertSame( (string) $this->term_id, get_post_meta( $shared_id, '_artist_term_id', true ), 'A colliding main-blog post is not changed.' );
	}

	public function test_colliding_main_post_does_not_prevent_cleanup(): void {
		$shared_id = $this->create_artist_profile( array( 'import_id' => 4026 ), $this->term_id );
		$this->assertSame( $shared_id, self::factory()->post->create( array( 'import_id' => 4026 ) ) );
		$main_meta = get_post_meta( $shared_id );

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $shared_id ) );
		$this->assertSame( $main_meta, get_post_meta( $shared_id ) );
	}

	public function test_ambiguous_one_sided_bindings_are_untouched(): void {
		$first  = $this->create_artist_profile( array(), $this->term_id );
		$second = $this->create_artist_profile( array(), $this->term_id );

		$this->delete_term();

		$this->assertSame( (string) $this->term_id, $this->profile_term_id( $first ) );
		$this->assertSame( (string) $this->term_id, $this->profile_term_id( $second ) );
	}

	public function test_ambiguous_inverses_of_a_stale_reference_are_untouched(): void {
		$referenced = $this->create_artist_profile( array(), $this->other_term_id );
		$first      = $this->create_artist_profile( array(), $this->term_id );
		$second     = $this->create_artist_profile( array(), $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $referenced );

		$this->delete_term();

		$this->assertSame( (string) $this->other_term_id, $this->profile_term_id( $referenced ) );
		$this->assertSame( (string) $this->term_id, $this->profile_term_id( $first ) );
		$this->assertSame( (string) $this->term_id, $this->profile_term_id( $second ) );
	}

	public function test_only_the_reciprocal_profile_is_cleaned_during_a_conflict(): void {
		$reciprocal = $this->create_artist_profile( array(), $this->term_id );
		$one_sided  = $this->create_artist_profile( array(), $this->term_id );
		update_term_meta( $this->term_id, '_artist_profile_id', $reciprocal );

		$this->delete_term();

		$this->assertSame( '', $this->profile_term_id( $reciprocal ) );
		$this->assertSame( (string) $this->term_id, $this->profile_term_id( $one_sided ) );
	}

	public function test_deletion_on_another_blog_is_ignored(): void {
		$artist_blog = (int) ec_get_blog_id( 'artist' );
		switch_to_blog( $artist_blog );
		$local_term = $this->create_artist_term( 'local-act', 'Local Act' );
		restore_current_blog();
		$profile_id = $this->create_artist_profile( array(), $local_term );

		switch_to_blog( $artist_blog );
		$this->assertTrue( wp_delete_term( $local_term, 'artist' ) );
		$this->assert_blog_context( $artist_blog, 1, 'An early return keeps the caller blog.' );
		restore_current_blog();

		$this->assertSame( (string) $local_term, $this->profile_term_id( $profile_id ) );
	}
}
