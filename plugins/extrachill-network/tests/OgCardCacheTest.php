<?php
/**
 * Content-addressed OG card files, rendered by the real event template (#247).
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use ExtraChillNetwork\OgCards\OgCardGenerationTask;
use ExtraChillNetwork\Tests\Support\OgCardFixtures;

use function ExtraChillNetwork\OgCards\resolve_card_data;

require_once __DIR__ . '/support/OgCardFixtures.php';

/**
 * @group og-cards
 */
class OgCardCacheTest extends WP_UnitTestCase {

	use OgCardFixtures;

	/**
	 * The URL embeds the data signature, so only changed data moves the card.
	 */
	public function test_card_url_follows_the_data_signature(): void {
		wp_set_current_user( 0 );
		$post   = $this->card_post( 'Original Title' );
		$prefix = 'b' . get_current_blog_id() . "-og_card_test-{$post->ID}-";
		$digest = substr( OgCardGenerationTask::signature_for( resolve_card_data( $post ) ), 0, 8 );

		$first = OgCardGenerationTask::render_for_post( $post );
		$this->assertArrayNotHasKey( 'error', $first, 'Rendering does not depend on the current user.' );
		$this->assertStringEndsWith( "/og-cards/{$prefix}{$digest}.png", $first['cached_url'] );
		$this->assertFileExists( $first['cached_path'] );
		$this->assertSame( array( 1200, 630 ), array_slice( getimagesize( $first['cached_path'] ), 0, 2 ) );
		$this->assertSame( 1, $this->renders );

		$same = OgCardGenerationTask::render_for_post( $post );
		$this->assertSame( $first['cached_url'], $same['cached_url'] );
		$this->assertTrue( $same['reused_cache'] );
		$this->assertSame( 1, $this->renders, 'Unchanged data is not rendered again.' );
		$this->assertFileExists( $first['cached_path'] );

		$post    = $this->retitle( $post, 'Corrected Title After Fix' );
		$changed = OgCardGenerationTask::render_for_post( $post );
		$this->assertArrayNotHasKey( 'error', $changed );
		$this->assertNotSame( $first['cached_url'], $changed['cached_url'] );
		$this->assertFalse( $changed['reused_cache'] );
		$this->assertSame( 2, $this->renders );
		$this->assertFileExists( $changed['cached_path'] );
		$this->assertFileDoesNotExist( $first['cached_path'], 'The replaced file is deleted.' );
		$this->assertCount( 1, $this->card_files( $prefix . '*.png' ) );

		$again = OgCardGenerationTask::render_for_post( $post );
		$this->assertSame( $changed['cached_url'], $again['cached_url'] );
		$this->assertTrue( $again['reused_cache'] );
		$this->assertSame( 2, $this->renders );
	}

	/**
	 * Files named before signatures were added are replaced through the stored URL.
	 */
	public function test_legacy_file_is_replaced(): void {
		$post   = $this->card_post( 'Legacy Post Title' );
		$legacy = $this->put_card_file( 'b' . get_current_blog_id() . "-og_card_test-{$post->ID}.png", 'legacy-bytes' );
		$url    = 'https://example.test/wp-content/uploads/og-cards/' . basename( $legacy );
		update_post_meta( $post->ID, OgCardGenerationTask::META_URL, $url );
		update_post_meta( $post->ID, OgCardGenerationTask::META_SIGNATURE, 'stale-legacy-signature' );

		$this->assertSame( $url, OgCardGenerationTask::inspect_for_post( $post )['existing_url'], 'The stored URL stays readable.' );
		$result = OgCardGenerationTask::render_for_post( $post );
		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertNotSame( $url, $result['cached_url'] );
		$this->assertFileDoesNotExist( $legacy );
		$this->assertFileExists( $result['cached_path'] );
	}

	/**
	 * Keys stay usable without a signature and never collide between sites.
	 */
	public function test_cache_key_has_a_site_prefix_and_a_digest(): void {
		$post = $this->card_post( 'Key' );
		$main = get_current_blog_id();
		$this->assertSame( "b{$main}-og_card_test-{$post->ID}-nosig000", OgCardGenerationTask::cache_key_for( $post, '' ) );
		$this->assertSame( "b{$main}-og_card_test-{$post->ID}-abcdef12", OgCardGenerationTask::cache_key_for( $post, 'abcdef1234567890' ) );

		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$key = OgCardGenerationTask::cache_key_for( $post, 'abcdef1234567890' );
		restore_current_blog();
		$this->assertSame( "b{$other}-og_card_test-{$post->ID}-abcdef12", $key );
	}

	/**
	 * Inspection predicts what a render would do without doing it (#250).
	 */
	public function test_inspection_reports_without_rendering(): void {
		$post   = $this->card_post( 'Inspect Me' );
		$before = OgCardGenerationTask::inspect_for_post( $post );
		$this->assertSame( 'event_og_card', $before['template_id'] );
		$this->assertSame( '', $before['existing_url'] );
		$this->assertFalse( $before['is_current'] );
		$this->assertSame( 0, $this->renders );
		$this->assertFileDoesNotExist( $before['cached_path'] );

		$predicted = OgCardGenerationTask::cached_url_for( $post, $before['signature'] );
		$rendered  = OgCardGenerationTask::render_for_post( $post );
		$this->assertSame( $rendered['cached_url'], $predicted );

		$after = OgCardGenerationTask::inspect_for_post( $post );
		$this->assertTrue( $after['is_current'] );
		$this->assertSame( $rendered['cached_url'], $after['existing_url'] );

		$changed = OgCardGenerationTask::inspect_for_post( $this->retitle( $post, 'Inspect Me — Changed' ) );
		$this->assertFalse( $changed['is_current'] );
		$this->assertSame( 1, $this->renders, 'Detecting a stale card does not render it.' );
	}
}
