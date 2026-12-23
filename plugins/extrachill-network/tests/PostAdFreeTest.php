<?php
/**
 * The per-post ad-free flag on the network ad policy filter.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

/**
 * @group ads
 */
final class PostAdFreeTest extends WP_UnitTestCase {

	private int $flagged;
	private int $unflagged;

	public function set_up() {
		parent::set_up();
		// The suite unregisters all meta after every test.
		$this->assertSame( 10, has_action( 'init', 'extrachill_register_post_ad_free_meta' ) );
		extrachill_register_post_ad_free_meta();
		$this->flagged   = self::factory()->post->create();
		$this->unflagged = self::factory()->post->create();
		update_post_meta( $this->flagged, EXTRACHILL_AD_FREE_META_KEY, '1' );
	}

	private function blocks_ads( int $blog_id, int $post_id, bool $already_blocked = false ): bool {
		return apply_filters(
			'extrachill_should_block_ads',
			$already_blocked,
			array(
				'blog_id' => $blog_id,
				'post_id' => $post_id,
			)
		);
	}

	public function test_flag_is_registered_for_rest_on_every_post_type(): void {
		$meta = get_registered_meta_keys( 'post' )['_extrachill_ad_free'] ?? null;

		$this->assertNotNull( $meta );
		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertFalse( get_post_meta( $this->unflagged, '_extrachill_ad_free', true ), 'The registered default is false.' );
	}

	public function test_only_a_flagged_post_blocks_ads(): void {
		$blog_id = get_current_blog_id();

		$this->assertTrue( $this->blocks_ads( $blog_id, $this->flagged ) );
		$this->assertFalse( $this->blocks_ads( $blog_id, $this->unflagged ) );
		$this->assertFalse( $this->blocks_ads( $blog_id, 0 ), 'No post.' );
		$this->assertFalse( extrachill_block_ads_on_ad_free_posts( false ), 'No context.' );
	}

	public function test_post_ids_of_another_blog_are_not_judged(): void {
		$this->assertFalse( $this->blocks_ads( (int) ec_get_blog_id( 'events' ), $this->flagged ) );
	}

	public function test_an_earlier_block_is_kept(): void {
		$this->assertTrue( $this->blocks_ads( get_current_blog_id(), $this->unflagged, true ) );
	}
}
