<?php
/**
 * Users consumers of the artist contract's ec_get_artist_identity().
 *
 * @package ExtraChill\Users
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

// Shared fixture helpers (mapped sites, team rows).
require_once dirname( __DIR__ ) . '/support/fixtures.php';

/**
 * Membership, management and seller reads keep their publication policy and
 * record shape without switching to the artist blog once identities are cached.
 */
class Test_Artist_Identity_Consumers extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private int $band;
	private int $draft;
	private int $broken_image;
	private int $no_image;
	private int $missing;
	private string $image_url;

	private int $member;
	private int $draft_member;
	private int $bandmate;
	private int $admin;

	public static function wpSetUpBeforeClass(): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'artist' ) );
	}

	public function set_up(): void {
		parent::set_up();

		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		register_post_type( 'artist_profile', array( 'public' => true ) );
		$this->band         = $this->create_profile( 'The Band' );
		$this->draft        = $this->create_profile( 'Draft Band', 'draft' );
		$this->broken_image = $this->create_profile( 'Broken Image' );
		$this->no_image     = $this->create_profile( 'No Image' );
		$this->missing      = $this->create_profile( 'Deleted Band' );
		wp_delete_post( $this->missing, true );

		$image_id = self::factory()->attachment->create_object( 'thumb.jpg', $this->band, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $this->band, '_thumbnail_id', $image_id );
		$this->image_url = (string) wp_get_attachment_url( $image_id );
		$deleted_image   = self::factory()->attachment->create_object( 'gone.jpg', $this->broken_image, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_delete_attachment( $deleted_image, true );
		update_post_meta( $this->broken_image, '_thumbnail_id', $deleted_image );
		restore_current_blog();

		$this->member       = self::factory()->user->create();
		$this->draft_member = self::factory()->user->create();
		$this->bandmate     = self::factory()->user->create();
		$this->admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		ec_users_tests_set_user_artists( $this->member, array( $this->band, $this->draft, $this->broken_image, $this->no_image, $this->missing, 0 ) );
		ec_users_tests_set_user_artists( $this->draft_member, array( $this->draft ) );
		// A bandmate joined without finance access (extrachill#2672).
		$repository = new TeamMembershipRepository();
		$this->assertSame( 1, $repository->insert( 'artist', $repository->new_row( 'artist', $this->band, $this->bandmate, false, 0 ) ) );
	}

	private function create_profile( string $name, string $status = 'publish' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'artist_profile',
				'post_title'  => $name,
				'post_name'   => sanitize_title( $name ),
				'post_status' => $status,
			)
		);
	}

	public function test_memberships_keep_only_existing_published_profiles(): void {
		$this->assertEqualSets( array( $this->band, $this->broken_image, $this->no_image ), ec_get_artists_for_user( $this->member ) );
		$this->assertContainsOnly( 'int', ec_get_artists_for_user( $this->member ) );
		$this->assertSame( array(), ec_get_artists_for_user( $this->draft_member ), 'A draft-only roster yields no artists.' );
		$this->assertSame( array(), ec_get_artists_for_user( 0 ), 'No user yields no artists.' );
	}

	public function test_management_requires_a_published_profile_and_membership(): void {
		$this->assertTrue( ec_can_manage_artist( $this->member, $this->band ) );
		$this->assertFalse( ec_can_manage_artist( $this->member, $this->draft ) );
		$this->assertFalse( ec_can_manage_artist( $this->member, $this->missing ) );
		$this->assertFalse( ec_can_manage_artist( $this->draft_member, $this->band ) );
		$this->assertTrue( ec_can_manage_artist( $this->admin, $this->no_image ) );
		$this->assertFalse( ec_can_manage_artist( $this->admin, $this->draft ) );
	}

	public function test_a_bandmate_without_finance_access_manages_the_profile_but_not_its_money(): void {
		$this->assertTrue( ec_can_manage_artist( $this->bandmate, $this->band ) );
		$this->assertFalse( ec_can_manage_artist_finances( $this->bandmate, $this->band ) );
		$this->assertSame( array(), ec_get_artist_finance_ids_for_user( $this->bandmate ) );
		$this->assertSame( array(), ec_get_manageable_shop_artist_sellers( $this->bandmate ) );

		$this->assertTrue( ec_can_manage_artist_finances( $this->member, $this->band ) );
		$this->assertFalse( ec_can_manage_artist_finances( $this->member, $this->draft ) );
		$this->assertTrue( ec_can_manage_artist_finances( $this->admin, $this->no_image ) );
	}

	public function test_artist_sellers_carry_the_published_profile_names(): void {
		$manage_url = untrailingslashit( ec_get_site_url( 'artist' ) ) . '/manage-artist';
		$expected   = array();
		foreach ( array(
			$this->band         => 'The Band',
			$this->broken_image => 'Broken Image',
			$this->no_image     => 'No Image',
		) as $id => $name ) {
			$expected[] = array(
				'type'       => 'artist',
				'id'         => $id,
				'name'       => $name,
				'manage_url' => $manage_url,
			);
		}

		$this->assertEqualSets( $expected, ec_get_manageable_shop_artist_sellers( $this->member ) );
	}

	public function test_ability_keeps_the_record_shape_and_image_semantics(): void {
		wp_set_current_user( $this->member );
		$ability = wp_get_ability( 'extrachill/get-user-artists' );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$artists = $ability->execute( array( 'user_id' => $this->member ) );
		$this->assertNotWPError( $artists );
		$this->assertEqualSets(
			array(
				array(
					'id'                => $this->band,
					'name'              => 'The Band',
					'slug'              => 'the-band',
					'profile_image_url' => $this->image_url,
				),
				array(
					'id'                => $this->broken_image,
					'name'              => 'Broken Image',
					'slug'              => 'broken-image',
					'profile_image_url' => false,
				),
				array(
					'id'                => $this->no_image,
					'name'              => 'No Image',
					'slug'              => 'no-image',
					'profile_image_url' => null,
				),
			),
			$artists
		);
		$images = array_column( $artists, 'profile_image_url', 'id' );
		$this->assertFalse( $images[ $this->broken_image ], 'An image that no longer resolves is false.' );
		$this->assertNull( $images[ $this->no_image ], 'No featured image is null.' );

		$denied = $ability->execute( array( 'user_id' => $this->draft_member ) );
		$this->assertWPError( $denied );
		$this->assertSame( 'rest_forbidden', $denied->get_error_code() );
	}

	public function test_consumers_do_not_switch_blogs_once_identities_are_cached(): void {
		foreach ( array( $this->band, $this->draft, $this->broken_image, $this->no_image, $this->missing ) as $profile_id ) {
			ec_get_artist_identity( array( 'profile_id' => $profile_id ) );
		}
		wp_set_current_user( $this->member );

		$switches = array();
		add_action(
			'switch_blog',
			static function ( $blog_id ) use ( &$switches ): void {
				$switches[] = $blog_id;
			}
		);
		$this->assertCount( 3, ec_get_artists_for_user( $this->member ) );
		$this->assertTrue( ec_can_manage_artist( $this->member, $this->band ) );
		$this->assertTrue( ec_can_manage_artist_finances( $this->member, $this->band ) );
		$this->assertCount( 3, ec_get_manageable_shop_artist_sellers( $this->member ) );
		$this->assertCount( 3, extrachill_users_ability_get_user_artists( array( 'user_id' => $this->member ) ) );

		$this->assertSame( array(), $switches );
	}
}
