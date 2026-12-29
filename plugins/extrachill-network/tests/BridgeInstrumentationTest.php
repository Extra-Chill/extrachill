<?php
/**
 * Bridge click and impression tracking loads only on views that can hold bridge links.
 *
 * @package ExtraChillNetwork
 */

final class BridgeInstrumentationTest extends WP_UnitTestCase {

	private const HANDLE = 'extrachill-bridge-instrumentation';

	/** @var WP_Scripts|null */
	private $original_scripts;

	private int $post_id;

	public function set_up() {
		parent::set_up();
		$this->original_scripts = $GLOBALS['wp_scripts'] ?? null;
		$this->post_id          = self::factory()->post->create();
	}

	public function tear_down() {
		$GLOBALS['wp_scripts'] = $this->original_scripts;
		parent::tear_down();
	}

	/** Whether visiting a URL loads the script. */
	private function loads_on( string $url ): bool {
		$GLOBALS['wp_scripts'] = null;
		$this->go_to( $url );
		do_action( 'wp_enqueue_scripts' );

		return wp_script_is( self::HANDLE, 'enqueued' );
	}

	private function create_page(): int {
		return self::factory()->post->create( array( 'post_type' => 'page' ) );
	}

	public function test_singular_views_load_the_script(): void {
		$this->assertTrue( $this->loads_on( get_permalink( $this->post_id ) ) );
		$this->assertTrue( is_singular() );

		$data = (string) wp_scripts()->get_data( self::HANDLE, 'data' );
		$this->assertStringContainsString( '"sourcePost":"' . $this->post_id . '"', $data );
		$this->assertStringContainsString( '"sourceSite":"main"', $data );
	}

	public function test_headline_placement_preserves_destination_campaign(): void {
		$url = extrachill_network_bridge_tag_url( 'https://wire.extrachill.com/news/story/', 'wire', 'extrachill_events', 'event_lineup' );
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $params );
		$this->assertSame( 'wire', $params['utm_campaign'] );
		$this->assertSame( 'event_lineup', $params['utm_medium'] );

		$legacy_url = extrachill_network_bridge_tag_url( 'https://wire.extrachill.com/news/', 'wire', 'extrachill_events' );
		$this->assertStringContainsString( 'utm_medium=network_bridge', $legacy_url );
	}

	public function test_front_page_loads_the_script(): void {
		$this->assertTrue( $this->loads_on( home_url( '/' ) ) );
		$this->assertTrue( is_front_page() );
		$this->assertFalse( is_singular() );
	}

	public function test_posts_page_loads_the_script(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->create_page() );
		$posts_page = $this->create_page();
		update_option( 'page_for_posts', $posts_page );

		$this->assertTrue( $this->loads_on( get_permalink( $posts_page ) ) );
		$this->assertTrue( is_home() );
		$this->assertFalse( is_front_page() );
		$this->assertFalse( is_singular() );
	}

	public function test_archives_do_not_load_the_script(): void {
		$this->assertFalse( $this->loads_on( get_category_link( (int) get_option( 'default_category' ) ) ) );
		$this->assertTrue( is_archive() );
	}

	public function test_previews_do_not_load_the_script(): void {
		$this->assertFalse( $this->loads_on( add_query_arg( 'preview', 'true', home_url( '/' ) ) ) );
		$this->assertTrue( is_front_page() );
		$this->assertTrue( is_preview() );
	}

	public function test_admin_does_not_load_the_script(): void {
		$this->assertTrue( $this->loads_on( home_url( '/' ) ) );
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_scripts'] = null;
		extrachill_bridge_enqueue_instrumentation();

		$this->assertTrue( is_admin() );
		$this->assertTrue( is_front_page() );
		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
	}
}
