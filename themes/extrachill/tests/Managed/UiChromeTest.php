<?php
/**
 * The theme chrome pieces of the `extrachill/ui` store: the dropdown, the header search and back to top.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class UiChromeTest extends WP_UnitTestCase {

	use RenderedUi;

	public function set_up(): void {
		parent::set_up();
		$this->empty_module_queue();
	}

	private function dropdown(): string {
		return extrachill_ui_dropdown(
			array(
				'tag'               => 'span',
				'toggle'            => 'Blog <svg></svg>',
				'items'             => array( '<a href="https://community.example.com">Community</a>', '', '<a href="https://shop.example.com">Shop</a>' ),
				'toggle_class'      => 'sample-toggle',
				'context'           => array(
					'open'  => true,
					'extra' => 'kept',
				),
				'attributes'        => array(
					'data-ec-track-placement' => 'sample',
					'onclick"bad'             => 'x',
				),
				'toggle_attributes' => array( 'data-ec-track' => 'a"b' ),
			)
		);
	}

	private function rendered_back_to_top(): string {
		ob_start();
		extrachill_render_back_to_top();
		return (string) ob_get_clean();
	}

	/** Assert that style.css defines every class except the pinned hooks. */
	private function assert_theme_classes( string $html, array $hooks ): void {
		$this->assert_classes_styled( array_diff( $this->classes( $html ), $hooks ), '/style.css' );
	}

	/** @dataProvider pieces */
	public function test_each_piece_is_its_own_module( string $piece ): void {
		$this->assertSame( "extrachill/ui/$piece", extrachill_ui_enqueue_piece( $piece ) );
		$this->assertSame( array( "extrachill/ui/$piece" ), wp_script_modules()->get_queue() );
		$this->assert_theme_module( "extrachill/ui/$piece", "/assets/js/ui/$piece.js" );
		$this->assertStringContainsString( "store( 'extrachill/ui'", (string) file_get_contents( get_template_directory() . "/assets/js/ui/$piece.js" ) );
	}

	public static function pieces(): array {
		return array(
			'dropdown'    => array( 'dropdown' ),
			'share'       => array( 'share' ),
			'nav'         => array( 'nav' ),
			'back to top' => array( 'back-to-top' ),
			'title menu'  => array( 'title-menu' ),
		);
	}

	public function test_unknown_pieces_enqueue_nothing(): void {
		$this->assertSame( '', extrachill_ui_enqueue_piece( 'missing' ) );
		$this->assertSame( array(), wp_script_modules()->get_queue() );
	}

	public function test_the_title_is_a_plain_home_link_without_menu_items(): void {
		remove_all_filters( 'extrachill_title_menu_items' );

		$this->assertSame( array(), extrachill_title_menu_items() );
		$this->assertSame( '<a href="' . esc_url( home_url( '/' ) ) . '" rel="home">' . esc_html( extrachill_get_site_title() ) . '</a>', extrachill_ui_site_title() );
		$this->assertSame( '', extrachill_ui_title_menu( array() ) );
		$this->assertSame( array(), wp_script_modules()->get_queue() );
	}

	public function test_the_title_menu_starts_closed_and_keeps_the_home_link(): void {
		remove_all_filters( 'extrachill_title_menu_items' );
		add_filter(
			'extrachill_title_menu_items',
			static fn() => array(
				array(
					'label'   => 'Shop & More',
					'url'     => 'https://shop.example.com',
					'class'   => 'button-primary',
					'current' => true,
				),
				array( 'label' => 'No URL' ),
			)
		);
		$items = extrachill_title_menu_items();
		$this->assertCount( 1, $items );

		$link  = extrachill_ui_site_title( $items );
		$panel = extrachill_ui_title_menu( $items );

		$this->assert_contains_all(
			array( 'href="' . esc_url( home_url( '/' ) ) . '"', 'rel="home"', 'aria-expanded="false"', 'aria-controls="title-menu"', 'data-ec-track="title-menu-open"' ),
			$this->tag( $link, 'title-menu-toggle' )
		);
		$this->assertMatchesRegularExpression( '/<nav id="title-menu"[^>]*\shidden[\s>]/', $panel );
		$this->assert_contains_all( array( 'data-ec-track="title-menu-link"', 'aria-current="true"', 'class="button-primary button-small button-block"' ), $this->tag( $panel, 'https://shop.example.com' ) );
		$this->assertStringContainsString( '>Shop &amp; More</a>', $panel );
		$this->assertSame( array( 'extrachill/ui/title-menu' ), wp_script_modules()->get_queue() );
		$this->assert_classes_styled( array( 'title-menu', 'title-menu-grid', 'title-menu-toggle' ), '/assets/css/title-menu.css' );
		$this->assert_theme_classes( $panel, array( 'title-menu', 'title-menu-grid' ) );
	}

	public function test_a_dropdown_needs_a_toggle_and_items(): void {
		$this->assertSame( '', extrachill_ui_dropdown( array( 'toggle' => 'Menu' ) ) );
		$this->assertSame( '', extrachill_ui_dropdown( array( 'items' => array( '<a href="#">x</a>' ) ) ) );
		$this->assertSame( array(), wp_script_modules()->get_queue() );
	}

	public function test_the_dropdown_enqueues_only_its_piece(): void {
		$this->dropdown();

		$this->assertSame( array( 'extrachill/ui/dropdown' ), wp_script_modules()->get_queue() );
		$this->assert_theme_module( 'extrachill/ui/dropdown', '/assets/js/ui/dropdown.js' );
	}

	public function test_dropdown_directives_are_processed_on_the_server(): void {
		$html = extrachill_ui_dropdown(
			array(
				'toggle'  => 'Menu',
				'items'   => array( '<a href="#" data-wp-text="context.label">Before</a>' ),
				'context' => array( 'label' => 'From context' ),
			)
		);

		$this->assertStringContainsString( '>From context</a>', $html );
		$this->assertStringNotContainsString( 'Before', $html );
	}

	public function test_the_dropdown_wrapper_starts_closed(): void {
		$html    = $this->dropdown();
		$wrapper = $this->tag( $html, 'class="ec-mini-dropdown"' );

		$this->assertStringStartsWith( '<span class="ec-mini-dropdown"', $html );
		$this->assertStringEndsWith( '</ul></span>', $html );
		$this->assert_contains_all(
			array( 'aria-expanded="false"', 'data-wp-bind--aria-expanded="context.open"', 'data-wp-interactive="extrachill/ui"', 'data-ec-track-placement="sample"' ),
			$wrapper
		);
		$this->assertStringNotContainsString( 'bad', $wrapper, 'Invalid attribute names are dropped.' );
		$this->assertSame(
			array(
				'open'  => false,
				'extra' => 'kept',
			),
			$this->directive_context( $wrapper )
		);
	}

	public function test_an_unknown_dropdown_wrapper_falls_back_to_div(): void {
		$html = extrachill_ui_dropdown(
			array(
				'toggle' => 'x',
				'items'  => array( 'y' ),
				'tag'    => 'section',
			)
		);

		$this->assertStringStartsWith( '<div class="ec-mini-dropdown"', $html );
	}

	public function test_the_dropdown_toggle(): void {
		$this->assert_contains_all(
			array(
				'type="button"',
				'aria-haspopup="true"',
				'aria-expanded="false"',
				'data-wp-bind--aria-expanded="context.open"',
				'data-wp-on--click="actions.toggleDropdown"',
				'data-wp-on-document--click="actions.closeDropdownOnOutsideClick"',
				'data-wp-on-document--keydown="actions.closeDropdownOnEscape"',
				'data-ec-track="a&quot;b"',
			),
			$this->tag( $this->dropdown(), 'class="ec-mini-dropdown-toggle sample-toggle"' )
		);
	}

	public function test_dropdown_items_skip_empty_ones(): void {
		$this->assertStringContainsString(
			'<ul class="ec-mini-dropdown-menu" role="menu"><li role="menuitem"><a href="https://community.example.com">Community</a></li><li role="menuitem"><a href="https://shop.example.com">Shop</a></li></ul>',
			$this->dropdown()
		);
	}

	public function test_dropdown_classes_are_styled(): void {
		$this->assert_theme_classes( $this->dropdown(), array( 'ec-mini-dropdown-toggle', 'sample-toggle' ) );
	}

	public function test_the_header_search_enqueues_its_piece_and_starts_closed(): void {
		extrachill_ui_header_search();

		$this->assertSame( array( 'extrachill/ui/nav' ), wp_script_modules()->get_queue() );
		$this->assertFalse( wp_interactivity_state( 'extrachill/ui' )['searchOpen'] );
	}

	public function test_the_header_search_toggle(): void {
		$html = extrachill_ui_header_search();

		$this->assert_contains_all(
			array(
				'aria-haspopup="dialog"',
				'aria-controls="header-search-panel"',
				'aria-expanded="false"',
				'data-ec-track="header-search"',
				'data-wp-interactive="extrachill/ui"',
				'data-wp-on--click="actions.openSearch"',
				'data-wp-bind--aria-expanded="state.searchOpen"',
			),
			$this->tag( $html, 'class="search-icon header-right-icon"' )
		);
		$this->assertStringContainsString( '<span class="screen-reader-text">Open site search</span>', $html );
	}

	public function test_the_header_search_panel(): void {
		$html = extrachill_ui_header_search();

		$this->assert_contains_all(
			array(
				// No is-visible class: the panel is hidden on first paint.
				'class="header-search-panel"',
				'role="dialog"',
				'aria-modal="true"',
				'aria-label="Site Search"',
				'data-wp-interactive="extrachill/ui"',
				'data-wp-class--is-visible="state.searchOpen"',
				'data-wp-watch="callbacks.syncSearchPanel"',
				'data-wp-on--click="actions.closeSearchOnBackdrop"',
				'data-wp-on-document--keydown="actions.closeSearchOnEscape"',
			),
			$this->tag( $html, 'id="header-search-panel"' )
		);
		$this->assertStringContainsString( 'data-wp-on--click="actions.closeSearch"', $this->tag( $html, 'class="search-close-button"' ) );
		$this->assertStringContainsString( '<span class="screen-reader-text">Close site search</span>', $html );
	}

	public function test_the_header_search_renders_the_theme_form(): void {
		ob_start();
		extrachill_search_form();
		$form = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="s"', $this->tag( $form, 'type="search"' ) );
		$this->assertStringContainsString( $form, extrachill_ui_header_search() );
	}

	public function test_a_custom_search_form_is_kept_out_of_directive_processing(): void {
		$form = '<p data-wp-text="state.untouched">custom</p>';

		// Core would empty this element if it processed it.
		$this->assertStringNotContainsString( 'custom', $this->process_in_context( array(), $form ) );
		$this->assertStringContainsString( $form . '</div></div>', extrachill_ui_header_search( $form ) );
	}

	public function test_header_search_classes_are_styled(): void {
		// The icon and form modifiers are hooks without rules of their own.
		$this->assert_theme_classes( extrachill_ui_header_search(), array( 'ec-icon', 'search-top', 'search-close-icon', 'search-form', 'searchform', 'field', 'screen-reader-text' ) );
	}

	public function test_the_header_hook_renders_the_search(): void {
		ob_start();
		do_action( 'extrachill_header_top_right' );

		$this->assertStringContainsString( extrachill_ui_header_search(), (string) ob_get_clean() );
	}

	public function test_back_to_top_loads_on_singular_views(): void {
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', 'extrachill_enqueue_back_to_top' ) );
		$this->assertSame( 5, has_action( 'wp_footer', 'extrachill_render_back_to_top' ) );
		$this->go_to( get_permalink( self::factory()->post->create() ) );

		extrachill_enqueue_back_to_top();

		$this->assertSame( array( 'extrachill/ui/back-to-top' ), wp_script_modules()->get_queue() );
		$this->assertStringStartsWith( '<button class="back-to-top" type="button"', $this->rendered_back_to_top() );
	}

	public function test_ineligible_views_get_neither_the_module_nor_the_button(): void {
		$this->go_to( home_url( '/' ) );
		extrachill_enqueue_back_to_top();
		$this->assertSame( '', $this->rendered_back_to_top() );

		$this->go_to( get_permalink( self::factory()->post->create() ) );
		add_filter( 'extrachill_show_back_to_top', '__return_false' );
		extrachill_enqueue_back_to_top();
		$this->assertSame( '', $this->rendered_back_to_top() );

		$this->assertSame( array(), wp_script_modules()->get_queue() );
	}

	public function test_the_back_to_top_button_starts_hidden(): void {
		$button = $this->tag( extrachill_ui_back_to_top(), 'class="back-to-top"' );

		$this->assert_contains_all(
			array(
				'aria-label="Back to top"',
				'aria-hidden="true"',
				'tabindex="-1"',
				'data-wp-init="callbacks.updateBackToTop"',
				'data-wp-on-async-window--scroll="callbacks.updateBackToTop"',
				'data-wp-class--is-visible="context.backToTopVisible"',
				'data-wp-bind--aria-hidden="state.isBackToTopHidden"',
				'data-wp-bind--tabindex="state.backToTopTabIndex"',
				'data-wp-on--click="actions.scrollToTop"',
				'data-ec-track="back-to-top"',
				'data-ec-track-placement="floating"',
			),
			$button
		);
		$this->assertSame( array( 'backToTopVisible' => false ), $this->directive_context( $button ) );
	}

	public function test_derived_state_reveals_the_button_once_scrolled(): void {
		extrachill_ui_back_to_top();
		$element = '<p data-wp-bind--aria-hidden="state.isBackToTopHidden" data-wp-bind--tabindex="state.backToTopTabIndex"></p>';

		$this->assert_contains_all( array( ' aria-hidden="true"', ' tabindex="-1"' ), $this->process_in_context( array( 'backToTopVisible' => false ), $element ) );
		$this->assert_contains_all( array( ' aria-hidden="false"', ' tabindex="0"' ), $this->process_in_context( array( 'backToTopVisible' => true ), $element ) );
	}

	public function test_back_to_top_classes_are_styled(): void {
		$this->assert_theme_classes( extrachill_ui_back_to_top(), array( 'ec-icon' ) );
	}
}
