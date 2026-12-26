<?php
/**
 * Homepage Latest Stories thumbnails per device class (#2375).
 *
 * Desktop renders one lead thumbnail so the three columns stay equal height;
 * mobile renders one per story with an image.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class HomepageStoryThumbnailsTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const MOBILE_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';

	/** The homepage's stories and the visitor's user agent before the test. */
	private array $originals;

	protected static function network_site_keys(): array {
		return array( 'events', 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		require_once WP_PLUGIN_DIR . '/extrachill-cache/inc/cache-store.php';
		$this->originals = array( $GLOBALS['latest_blog_posts'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null );
		$this->load_homepage_queries();

		// Story 3 has no featured image.
		$GLOBALS['latest_blog_posts'] = array();
		foreach ( array( true, true, false, true ) as $index => $has_image ) {
			$number  = $index + 1;
			$post_id = self::factory()->post->create( array( 'post_title' => 'Story ' . $number ) );
			if ( $has_image ) {
				set_post_thumbnail( $post_id, $this->create_image( 'story-' . $number ) );
			}
			$GLOBALS['latest_blog_posts'][] = get_post( $post_id );
		}
	}

	public function tear_down() {
		list( $GLOBALS['latest_blog_posts'], $agent ) = $this->originals;
		if ( null === $agent ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $agent;
		}
		$this->tear_down_network_sites();
	}

	/** Create an image that has a medium and a thumbnail size. */
	private function create_image( string $name ): int {
		$image_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$size     = static fn ( int $width, int $height ): array => array(
			'file'      => "{$name}-{$width}x{$height}.jpg",
			'width'     => $width,
			'height'    => $height,
			'mime-type' => 'image/jpeg',
		);
		update_attached_file( $image_id, $name . '.jpg' );
		wp_update_attachment_metadata(
			$image_id,
			array(
				'file'   => $name . '.jpg',
				'width'  => 1200,
				'height' => 800,
				'sizes'  => array(
					'medium'    => $size( 300, 200 ),
					'thumbnail' => $size( 150, 150 ),
				),
			)
		);
		return $image_id;
	}

	private function render_grid( string $user_agent = '' ): string {
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		return $this->render(
			static function (): void {
				include EXTRACHILL_BLOG_PLUGIN_DIR . 'inc/home/templates/section-3x3-grid.php';
			}
		);
	}

	private function assert_lead_thumbnail( string $html ): void {
		$this->assertMatchesRegularExpression( '~<span class="home-3x3-thumb"><img [^>]*src="[^"]*/story-1-300x200\.jpg"~', $html );
	}

	public function test_cold_network_reads_render_their_empty_states_without_http(): void {
		$html = $this->render_grid();
		$this->assertStringContainsString( 'No dispatches yet.', $html );
		$this->assertStringContainsString( 'Calendar loading', $html );
		$this->assertStringNotContainsString( 'home-city-badges', $html );
		$this->assertSame( array(), $this->requests );
	}

	public function test_each_device_gets_its_thumbnails(): void {
		$desktop = $this->render_grid();
		$this->assertSame( 1, substr_count( $desktop, '<img ' ) );
		$this->assert_lead_thumbnail( $desktop );
		$this->assertStringContainsString( '<span class="home-3x3-label">News Wire</span>', $desktop );
		$this->assertStringNotContainsString( 'compact', $desktop );
		$this->assertSame( 4, substr_count( $desktop, 'class="home-3x3-card home-3x3-card-link" aria-label="Story ' ) );

		$mobile = $this->render_grid( self::MOBILE_AGENT );
		$this->assertSame( 3, substr_count( $mobile, '<img ' ), 'One per story with an image.' );
		$this->assert_lead_thumbnail( $mobile );
		$this->assertSame( 2, substr_count( $mobile, 'class="home-3x3-card home-3x3-card-link home-3x3-card-compact"' ) );
		preg_match_all( '~<span class="home-3x3-thumb home-3x3-thumb-compact"><img [^>]*src="[^"]*/([^"/]+)"~', $mobile, $compact );
		$this->assertSame( array( 'story-2-150x150.jpg', 'story-4-150x150.jpg' ), $compact[1] );
	}
}
