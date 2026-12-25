<?php
/**
 * Purging during a WordPress autosave request, which defines DOING_AUTOSAVE.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

final class NativeAutosaveTest extends CacheTestCase {

	public function test_an_autosave_does_not_purge(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = self::factory()->post->create();
		$this->cache_page( home_url( '/' ) );

		$autosave_id = wp_autosave(
			array(
				'post_id'      => $post_id,
				'post_type'    => 'post',
				'post_title'   => 'Unsaved title',
				'post_content' => 'Unsaved content',
				'_wpnonce'     => wp_create_nonce( 'update-post_' . $post_id ),
			)
		);

		$this->assertSame( $post_id, wp_is_post_autosave( $autosave_id ) );
		$this->assertTrue( DOING_AUTOSAVE );
		$this->assert_cached( home_url( '/' ) );

		extrachill_cache_purge_post( $post_id );
		$this->assert_cached( home_url( '/' ), 0, 'The published post itself is not purged either' );
	}
}
