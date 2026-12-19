<?php
/**
 * Network 404 content: per-site link filter and design-system markup.
 *
 * The 404 buttons are a filterable list (`extrachill_404_links`) so a site
 * such as events can point lost visitors at its own pages. The markup renders
 * inside the theme and ships no CSS, so its class vocabulary is pinned against
 * the theme stylesheet (pattern: extrachill-users OAuthTemplateDesignSystemTest).
 *
 * @package ExtraChill\Network
 */

declare( strict_types=1 );

/**
 * @group not-found
 */
class NotFoundContentTest extends WP_UnitTestCase {

	private const SOURCE = 'inc/theme/404-content.php';

	/**
	 * Classes the 404 markup may use. Each must be defined in
	 * themes/extrachill/style.css; adding one is a deliberate decision.
	 *
	 * @var string[]
	 */
	private const ALLOWED = array(
		'error-404-links',
		'button-secondary',
		'button-medium',
	);

	public function set_up(): void {
		parent::set_up();
		require_once EXTRACHILL_NETWORK_PLUGIN_DIR . self::SOURCE;
	}

	private function source(): string {
		return (string) file_get_contents( EXTRACHILL_NETWORK_PLUGIN_DIR . self::SOURCE );
	}

	public function test_default_links_are_contact_docs_and_support(): void {
		$links = extrachill_network_404_links();

		$this->assertSame(
			array( 'Contact Us', 'Browse Documentation', 'Tech Support Forum' ),
			array_column( $links, 'label' )
		);
		$this->assertStringEndsWith( '/contact/', $links[0]['url'] );
		$this->assertStringEndsWith( '/r/tech-support', $links[2]['url'] );
	}

	public function test_filter_replaces_links(): void {
		$replace = static function (): array {
			return array(
				array(
					'label' => 'Events Calendar',
					'url'   => 'https://events.example/',
				),
			);
		};
		add_filter( 'extrachill_404_links', $replace );

		$links = extrachill_network_404_links();
		remove_filter( 'extrachill_404_links', $replace );

		$this->assertSame(
			array(
				array(
					'label' => 'Events Calendar',
					'url'   => 'https://events.example/',
				),
			),
			$links
		);
	}

	public function test_malformed_items_are_dropped(): void {
		$bad = static function ( array $links ): array {
			$links[] = array( 'label' => 'No URL' );
			$links[] = array( 'url' => 'https://example.test/' );
			$links[] = array(
				'label' => '',
				'url'   => 'https://example.test/',
			);
			$links[] = 'not-an-array';
			return $links;
		};
		add_filter( 'extrachill_404_links', $bad );

		$links = extrachill_network_404_links();
		remove_filter( 'extrachill_404_links', $bad );

		$this->assertCount( 3, $links );
	}

	public function test_non_array_filter_result_renders_no_links(): void {
		$broken = static fn() => 'nope';
		add_filter( 'extrachill_404_links', $broken );

		$links = extrachill_network_404_links();
		remove_filter( 'extrachill_404_links', $broken );

		$this->assertSame( array(), $links );
	}

	public function test_render_outputs_filtered_links_with_escaping(): void {
		$replace = static function (): array {
			return array(
				array(
					'label' => 'Near <Me>',
					'url'   => 'https://events.example/near-me/',
				),
			);
		};
		add_filter( 'extrachill_404_links', $replace );

		ob_start();
		extrachill_network_404_content_links();
		$html = (string) ob_get_clean();
		remove_filter( 'extrachill_404_links', $replace );

		$this->assertStringContainsString( '<div class="error-404-links">', $html );
		$this->assertStringContainsString( 'href="https://events.example/near-me/" class="button-secondary button-medium"', $html );
		$this->assertStringContainsString( 'Near &lt;Me&gt;', $html );
		$this->assertStringNotContainsString( 'Tech Support Forum', $html );
	}

	public function test_markup_uses_only_allowed_theme_classes(): void {
		preg_match_all( '/class="([^"]+)"/', $this->source(), $matches );

		$used = array();
		foreach ( $matches[1] as $attr ) {
			foreach ( preg_split( '/\s+/', trim( $attr ) ) as $class ) {
				$used[] = $class;
			}
		}

		$this->assertNotEmpty( $used );
		$this->assertSame( array(), array_values( array_diff( array_unique( $used ), self::ALLOWED ) ) );
	}

	public function test_allowed_classes_exist_in_theme_stylesheet(): void {
		$stylesheet = dirname( EXTRACHILL_NETWORK_PLUGIN_DIR, 2 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $stylesheet ) ) {
			$stylesheet = get_theme_root() . '/extrachill/style.css';
		}
		if ( ! is_readable( $stylesheet ) ) {
			$this->markTestSkipped( 'extrachill theme stylesheet not available in this environment.' );
		}

		$css = (string) file_get_contents( $stylesheet );
		foreach ( self::ALLOWED as $class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '\b/', $css, ".{$class} is not defined by the theme" );
		}
	}

	public function test_hooks_are_registered_once_and_font_preload_lives_elsewhere(): void {
		$source = $this->source();

		$this->assertSame( 1, substr_count( $source, "add_filter( 'extrachill_404_heading'" ) );
		$this->assertSame( 1, substr_count( $source, "add_filter( 'extrachill_404_message'" ) );
		$this->assertStringNotContainsString( 'extrachill_preload_fonts', $source );
		$this->assertStringContainsString(
			"add_filter( 'extrachill_preload_fonts'",
			(string) file_get_contents( EXTRACHILL_NETWORK_PLUGIN_DIR . 'inc/theme/font-preload.php' )
		);
	}
}
