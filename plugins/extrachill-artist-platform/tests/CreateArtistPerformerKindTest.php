<?php
/**
 * Tests performer kind selection during artist creation.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

/**
 * Covers explicit Comedy, invalid kinds, and the implicit Music default.
 */
final class CreateArtistPerformerKindTest extends EC_Artist_Platform_TestCase {
	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	/**
	 * Authenticate as a user who can create artist profiles.
	 */
	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->create_admin_user( 'superadmin' ) );
	}

	/**
	 * Comedy is persisted and has no genre even if the caller submits one.
	 */
	public function test_create_comedy_artist(): void {
		$this->ec_require_mysql_advisory_locks();
		$create = wp_get_ability( 'extrachill/create-artist' );
		$this->assertNotNull( $create );
		$result = $create->execute(
			array(
				'name'           => 'Comedy on King',
				'performer_kind' => 'comedy',
				'genres'         => array( 'rock' ),
			)
		);
		$this->assertNotWPError( $result );
		$this->assertIsArray( $result );
		$this->assertSame( 'comedy', $result['performer_kind'] );
		$this->assertSame( array(), $result['genres'] );
		$this->assertSame( array(), $result['genre_labels'] );

		switch_to_blog( $this->artist_blog_id() );
		try {
			$this->assertSame( 'comedy', get_post_meta( $result['id'], EC_ARTIST_PERFORMER_KIND_META, true ) );
			$data = ec_get_artist_profile_data( $result['id'] );
			$this->assertSame( 'PerformingGroup', $data['schema_type'] );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * An invalid performer kind returns the domain error without inserting a post.
	 */
	public function test_create_rejects_invalid_kind_before_inserting(): void {
		$create = wp_get_ability( 'extrachill/create-artist' );
		$this->assertNotNull( $create );
		$result = $create->execute(
			array(
				'name'           => 'Invalid Performer',
				'performer_kind' => 'opera',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_performer_kind', $result->get_error_code() );

		switch_to_blog( $this->artist_blog_id() );
		try {
			$this->assertSame(
				array(),
				get_posts(
					array(
						'post_type'   => 'artist_profile',
						'post_status' => 'any',
						'title'       => 'Invalid Performer',
					)
				)
			);
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Existing callers may omit performer kind and still create a music profile.
	 */
	public function test_create_defaults_to_music_without_meta(): void {
		$this->ec_require_mysql_advisory_locks();
		$create = wp_get_ability( 'extrachill/create-artist' );
		$this->assertNotNull( $create );
		$result = $create->execute( array( 'name' => 'Music on King' ) );
		$this->assertNotWPError( $result );
		$this->assertIsArray( $result );
		$this->assertSame( 'music', $result['performer_kind'] );

		switch_to_blog( $this->artist_blog_id() );
		try {
			$this->assertFalse( metadata_exists( 'post', $result['id'], EC_ARTIST_PERFORMER_KIND_META ) );
		} finally {
			restore_current_blog();
		}
	}
}
