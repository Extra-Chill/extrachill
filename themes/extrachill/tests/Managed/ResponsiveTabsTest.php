<?php
/**
 * The extrachill_ui_tabs() markup and the `extrachill/ui` store wiring.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class ResponsiveTabsTest extends WP_UnitTestCase {

	use RenderedUi;

	private const DERIVED = '<p data-wp-bind--data-active="state.isTabActive" data-wp-bind--data-open="state.isPanelOpen" data-wp-bind--data-index="state.tabIndex" data-wp-text="state.accordionArrow"></p>';

	public function set_up(): void {
		parent::set_up();
		$this->empty_module_queue();
	}

	private function tabs(): array {
		return array(
			array(
				'id'      => 'description',
				'label'   => 'Description',
				'content' => '<p>Pressed on <em>green</em> vinyl.</p>',
			),
			array(
				'id'       => 'reviews',
				'label'    => 'Reviews & "Ratings"',
				'callback' => static function ( $key, $tab ) {
					echo '<p data-wp-text="state.untouched">Callback ' . esc_html( $key ) . ' ' . esc_html( $tab['title'] ) . '</p>';
				},
				'args'     => array( 'reviews', array( 'title' => 'Reviews' ) ),
			),
			array( 'label' => 'No id is skipped' ),
		);
	}

	private function product_tabs(): string {
		return extrachill_ui_tabs( $this->tabs(), array( 'label' => 'Product information' ) );
	}

	private function artist_tabs(): string {
		return extrachill_ui_tabs(
			$this->tabs(),
			array(
				'active'    => 'reviews',
				'id_prefix' => 'artist-section-',
				'deep_link' => false,
				'class'     => 'ec-responsive-tabs--inner-narrow',
			)
		);
	}

	public function test_rendering_enqueues_the_store(): void {
		$this->product_tabs();

		$this->assertSame( 'extrachill/ui', EXTRACHILL_UI_STORE );
		$this->assertSame( array( 'extrachill/ui' ), wp_script_modules()->get_queue() );
		$this->assert_theme_module( 'extrachill/ui', '/assets/js/ui.js' );
	}

	public function test_server_state_mirrors_the_client_getters(): void {
		$this->product_tabs();
		$getters = array( 'isTabActive', 'isPanelOpen', 'tabIndex', 'accordionArrow' );
		$state   = wp_interactivity_state( 'extrachill/ui' );

		$this->assertSame( $getters, array_keys( extrachill_ui_derived_state() ) );
		foreach ( $getters as $getter ) {
			$this->assertInstanceOf( Closure::class, $state[ $getter ] );
		}
	}

	public function test_root_directives_and_context(): void {
		$html = $this->product_tabs();
		$root = $this->tag( $html, 'data-wp-interactive="extrachill/ui"' );

		$this->assertStringStartsWith( $root, $html );
		$this->assert_contains_all(
			array(
				'class="ec-responsive-tabs"',
				'data-wp-init="callbacks.syncFromHash"',
				'data-wp-on-window--hashchange="callbacks.syncFromHash"',
				'"activeTab":"description"',
				'"expanded":true',
				'"tabs":["description","reviews"]',
				'"idPrefix":"tab-"',
				'"deepLink":true',
			),
			$root
		);
		$this->assertStringContainsString( '<div class="ec-tabs__tabs" role="tablist" aria-label="Product information">', $html );
	}

	public function test_desktop_tabs(): void {
		$html   = $this->product_tabs();
		$first  = $this->tag( $html, 'id="tab-description-tab"' );
		$second = $this->tag( $html, 'id="tab-reviews-tab"' );

		foreach ( array( $first, $second ) as $tab ) {
			$this->assert_contains_all(
				array(
					'role="tab"',
					'data-wp-on--click="actions.selectTab"',
					'data-wp-on--keydown="actions.handleTabKeydown"',
					'data-wp-class--is-active="state.isTabActive"',
					'data-wp-bind--aria-selected="state.isTabActive"',
					'data-wp-bind--tabindex="state.tabIndex"',
				),
				$tab
			);
		}
		$this->assert_contains_all( array( 'class="ec-tabs__tab is-active"', 'aria-selected="true"', 'tabindex="0"', 'aria-controls="tab-description"' ), $first );
		$this->assert_contains_all( array( 'class="ec-tabs__tab"', 'aria-selected="false"', 'tabindex="-1"' ), $second );
		$this->assertStringContainsString( '>Reviews &amp; &quot;Ratings&quot;</button>', $html );
	}

	public function test_accordion_items_and_panels(): void {
		$html = $this->product_tabs();

		$this->assert_contains_all(
			array( 'class="ec-responsive-tabs__trigger is-active"', 'aria-expanded="true"' ),
			$this->tag( $html, 'id="tab-description-trigger"' )
		);
		$this->assert_contains_all(
			array( 'aria-expanded="false"', 'data-wp-on--click="actions.toggleAccordion"', 'data-wp-bind--aria-expanded="state.isPanelOpen"' ),
			$this->tag( $html, 'id="tab-reviews-trigger"' )
		);
		$this->assert_contains_all(
			array(
				'<div class="ec-responsive-tabs__item is-active" data-wp-context=\'{"tabId":"description"}\' data-wp-class--is-active="state.isTabActive">',
				'data-wp-text="state.accordionArrow">▲</span>',
				'data-wp-text="state.accordionArrow">▼</span>',
				'<div class="ec-responsive-tabs__panel" id="tab-description" role="tabpanel" aria-labelledby="tab-description-tab" tabindex="0"><p>Pressed on <em>green</em> vinyl.</p></div>',
				'id="tab-reviews" role="tabpanel"',
			),
			$html
		);
		$this->assertSame( 1, substr_count( $html, 'Pressed on' ), 'Panel content is not duplicated between layouts.' );
	}

	public function test_panel_html_is_kept_out_of_directive_processing(): void {
		$panel = '<p data-wp-text="state.untouched">Callback reviews Reviews</p>';
		$html  = $this->product_tabs();

		// Core would empty this element if it processed it.
		$this->assertStringNotContainsString( 'Callback', $this->process_in_context( array(), $panel ) );
		$this->assertStringContainsString( $panel, $html );
		$this->assertStringNotContainsString( '<!--extrachill-ui-tab-panel:', $html );
	}

	public function test_requested_tab_and_options(): void {
		$html = $this->artist_tabs();

		$this->assertStringContainsString( 'aria-selected="true"', $this->tag( $html, 'id="artist-section-reviews-tab"' ) );
		$this->assertStringContainsString( 'aria-selected="false"', $this->tag( $html, 'id="artist-section-description-tab"' ) );
		$this->assert_contains_all( array( '"activeTab":"reviews"', '"deepLink":false', 'class="ec-responsive-tabs ec-responsive-tabs--inner-narrow"' ), $html );
	}

	public function test_an_unknown_active_tab_falls_back_to_the_first(): void {
		$this->assertStringContainsString( '"activeTab":"description"', extrachill_ui_tabs( $this->tabs(), array( 'active' => 'missing' ) ) );
	}

	public function test_no_renderable_tabs_render_nothing(): void {
		$this->assertSame( '', extrachill_ui_tabs( array() ) );
		$this->assertSame( '', extrachill_ui_tabs( array( array( 'id' => '' ) ) ) );
	}

	/** @dataProvider derived_states */
	public function test_derived_state( string $tab, bool $expanded, string $expected ): void {
		$this->product_tabs();
		$context = array(
			'activeTab' => 'reviews',
			'expanded'  => $expanded,
			'tabId'     => $tab,
		);

		$tag       = $this->process_in_context( $context, self::DERIVED );
		$processor = new WP_HTML_Tag_Processor( $tag );
		$processor->next_tag( 'p' );
		$actual = array(
			$processor->get_attribute( 'data-active' ),
			$processor->get_attribute( 'data-open' ),
			$processor->get_attribute( 'data-index' ),
			wp_strip_all_tags( $tag ),
		);
		$this->assertSame( $expected, implode( ' ', $actual ) );
	}

	public static function derived_states(): array {
		return array(
			'active tab is open'                => array( 'reviews', true, 'true true 0 ▲' ),
			'collapsed accordion keeps the tab' => array( 'reviews', false, 'true false 0 ▼' ),
			'other tabs are inactive'           => array( 'description', false, 'false false -1 ▼' ),
		);
	}

	public function test_every_class_is_published_by_the_shared_styles(): void {
		$classes = array_diff( $this->classes( $this->artist_tabs() ), array( 'is-active' ) );
		$this->assert_classes_styled( $classes, '/assets/css/components.css' );
	}
}
