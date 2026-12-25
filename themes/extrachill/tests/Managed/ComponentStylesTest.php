<?php
/**
 * The shared component stylesheet: its enqueue and its published classes.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class ComponentStylesTest extends WP_UnitTestCase {

	use RenderedUi;

	private const PUBLISHED = array(
		'ec-modal',
		'ec-modal__backdrop',
		'ec-modal__content',
		'ec-modal__header',
		'ec-modal__body',
		'ec-badge',
		'ec-inline-status',
		'ec-action-row',
		'ec-field-group',
		'ec-data-table',
		'ec-data-table__empty',
		'ec-pagination',
	);

	public function set_up(): void {
		parent::set_up();
		wp_deregister_style( 'extrachill-components' );
		wp_dequeue_style( 'extrachill-components' );
	}

	public function test_the_stylesheet_loads_after_the_root_tokens(): void {
		$this->assertSame( 5, has_action( 'wp_enqueue_scripts', 'extrachill_enqueue_root_styles' ) );
		$this->assertSame( 6, has_action( 'wp_enqueue_scripts', 'extrachill_enqueue_component_styles' ) );

		do_action( 'wp_enqueue_scripts' );

		$style = wp_styles()->registered['extrachill-components'];
		$this->assertTrue( wp_style_is( 'extrachill-components', 'enqueued' ) );
		$this->assertSame( get_template_directory_uri() . '/assets/css/components.css', $style->src );
		$this->assertSame( array( 'extrachill-root' ), $style->deps );
		$this->assertSame( (string) filemtime( get_template_directory() . '/assets/css/components.css' ), $style->ver );
	}

	public function test_an_unbuilt_checkout_does_not_enqueue_a_missing_file(): void {
		add_filter( 'template_directory', static fn() => get_temp_dir() . 'extrachill-unbuilt' );

		extrachill_enqueue_component_styles();

		$this->assertFalse( wp_style_is( 'extrachill-components', 'enqueued' ) );
	}

	public function test_the_design_system_documents_the_published_classes(): void {
		$reference = (string) file_get_contents( get_template_directory() . '/design-system.html' );

		$this->assertStringContainsString( 'href="assets/css/components.css"', $reference );
		foreach ( self::PUBLISHED as $css_class ) {
			$this->assertStringContainsString( "<code>.$css_class</code>", $reference );
		}
	}

	public function test_the_modal_only_uses_published_classes(): void {
		$source = (string) file_get_contents( get_template_directory() . '/inc/components/ui-modal.php' );
		preg_match_all( '/ec-modal[\w-]*/', $source, $matches );
		$rendered = $this->classes( extrachill_ui_modal( array( 'id' => 'published-classes' ) ) );

		$this->assertContains( 'ec-modal__content', $rendered );
		$this->assertSame( array(), array_values( array_diff( array_merge( $rendered, $matches[0] ), self::PUBLISHED ) ) );
	}

	public function test_the_shipped_stylesheet_styles_the_published_classes(): void {
		$css = (string) file_get_contents( get_template_directory() . '/assets/css/components.css' );

		$this->assert_classes_styled( self::PUBLISHED, '/assets/css/components.css' );
		$this->assertMatchesRegularExpression( '/\.ec-modal\[hidden\]\s*\{\s*display:\s*none\s*;/', $css, 'Closed modals stay hidden.' );
		$this->assertStringContainsString( '.ec-responsive-tabs:not(.ec-responsive-tabs--mobile):not(.ec-responsive-tabs--desktop)', $css, 'Server-rendered tabs are laid out.' );
	}
}
