<?php
/**
 * Tests for the user artists route over real artist profiles and team memberships.
 *
 * @package ExtraChill\API\Tests
 */

/** Lists and adds memberships through /extrachill/v1/users/{id}/artists. */
class UserArtistsRouteTest extends WP_UnitTestCase {

	private int $member;
	private int $band;
	private int $broken_image;
	private int $no_image;
	private int $draft;
	private int $missing;
	private string $image_url;

	/** Create profiles on the artist site and a member of all but the draft. */
	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();

		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		$this->band         = $this->create_profile( 'The Band' );
		$this->broken_image = $this->create_profile( 'Broken Image' );
		$this->no_image     = $this->create_profile( 'No Image' );
		$this->draft        = $this->create_profile( 'Draft Band', 'draft' );
		$this->missing      = $this->create_profile( 'Deleted Band' );

		$image = self::factory()->attachment->create_object( 'thumb.jpg', $this->band, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $this->band, '_thumbnail_id', $image );
		$this->image_url = (string) wp_get_attachment_url( $image );

		// Deleting the image clears references to it, so point at it afterwards.
		$deleted = self::factory()->attachment->create_object( 'gone.jpg', $this->broken_image, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_delete_attachment( $deleted, true );
		update_post_meta( $this->broken_image, '_thumbnail_id', $deleted );
		restore_current_blog();

		foreach ( array( $this->band, $this->broken_image, $this->no_image, $this->missing ) as $profile_id ) {
			$this->assertTrue( (bool) ec_add_artist_membership( $this->member, $profile_id ) );
		}
		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		// Artist Platform refuses to delete inside a caller's transaction, which the test case holds.
		$probe = static fn( $query ) => 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' === $query ? 'DO 0' : $query;
		add_filter( 'query', $probe );
		$this->assertInstanceOf( WP_Post::class, wp_delete_post( $this->missing, true ) );
		remove_filter( 'query', $probe );
		restore_current_blog();
	}

	/** GET lists existing profiles; no image is null and a deleted image is false. */
	public function test_get_lists_existing_profiles_with_image_semantics(): void {
		wp_set_current_user( $this->member );

		$response = rest_do_request( $this->request( 'GET' ) );

		$this->assertSame( 200, $response->get_status() );
		$artists = array_column( $response->get_data(), null, 'id' );
		ksort( $artists );
		$this->assertSame(
			array(
				$this->band         => array(
					'id'                => $this->band,
					'name'              => 'The Band',
					'slug'              => 'the-band',
					'profile_image_url' => $this->image_url,
				),
				$this->broken_image => array(
					'id'                => $this->broken_image,
					'name'              => 'Broken Image',
					'slug'              => 'broken-image',
					'profile_image_url' => false,
				),
				$this->no_image     => array(
					'id'                => $this->no_image,
					'name'              => 'No Image',
					'slug'              => 'no-image',
					'profile_image_url' => null,
				),
			),
			$artists
		);
	}

	/** POST adds a membership to an existing profile. */
	public function test_post_adds_a_membership(): void {
		$other = self::factory()->user->create();
		$this->become_admin();

		$response = rest_do_request( $this->request( 'POST', $this->band, $other ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertSame( array( $this->band ), ec_get_artists_for_user( $other ) );
	}

	/** The route finds a profile in any status; Artist Platform then refuses an unpublished one. */
	public function test_post_finds_a_draft_profile_that_membership_refuses(): void {
		$this->become_admin();

		$response = rest_do_request( $this->request( 'POST', $this->draft ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'relationship_failed', $response->get_data()['code'] );
		$this->assertSame( 'invalid_artist_profile', ec_get_artist_membership_failure()->get_error_code() );
	}

	/** POST rejects a missing profile before any membership write. */
	public function test_post_rejects_a_missing_profile_before_writing(): void {
		$this->become_admin();
		$writes = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|REPLACE|DELETE)\b/i', $query ) && str_contains( $query, \ExtraChill\Users\Teams\TeamMembershipRepository::table() ) ) {
					$writes[] = $query;
				}
				return $query;
			}
		);

		$response = rest_do_request( $this->request( 'POST', $this->missing ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'invalid_artist', $response->get_data()['code'] );
		$this->assertSame( array(), $writes );
	}

	/** Cached identities are read without switching to the artist site. */
	public function test_route_never_switches_blogs(): void {
		foreach ( array( $this->band, $this->broken_image, $this->no_image, $this->missing ) as $profile_id ) {
			ec_get_artist_identity( array( 'profile_id' => $profile_id ) );
		}
		$this->become_admin();
		$switches = array();
		add_action(
			'switch_blog',
			static function ( $blog_id ) use ( &$switches ) {
				$switches[] = $blog_id;
			}
		);

		$this->assertCount( 3, rest_do_request( $this->request( 'GET' ) )->get_data() );
		$this->assertSame( 404, rest_do_request( $this->request( 'POST', $this->missing ) )->get_status() );
		$this->assertSame( array(), $switches );
	}

	/** Create a profile on the current site. */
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

	/** Only administrators add memberships. */
	private function become_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Build a request for a user's artists. */
	private function request( string $method, int $artist_id = 0, int $user_id = 0 ): WP_REST_Request {
		$request = new WP_REST_Request( $method, '/extrachill/v1/users/' . ( $user_id ? $user_id : $this->member ) . '/artists' );
		if ( $artist_id ) {
			$request->set_body_params( array( 'artist_id' => $artist_id ) );
		}
		return $request;
	}
}
