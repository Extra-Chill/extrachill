<?php
/**
 * The masthead and the secondary header pin together inside .site-header-sticky.
 *
 * A body overflow of hidden turns <body> into a scroll container and silently disables
 * position: sticky, so body must use clip.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class StickyHeaderTest extends WP_UnitTestCase {

	use RenderedUi;

	private function header(): string {
		add_filter(
			'extrachill_secondary_header_items',
			static fn() => array(
				array(
					'url'   => 'https://example.com/calendar',
					'label' => 'Calendar',
				),
			)
		);
		$this->go_to( home_url( '/' ) );

		ob_start();
		// get_header() loads the file only once per process.
		load_template( get_template_directory() . '/header.php', false );
		return (string) ob_get_clean();
	}

	/** Declarations for an exact selector, including grouped and nested rules. */
	private function declarations( string $selector ): string {
		$css          = (string) preg_replace( '~/\*.*?\*/~s', '', (string) file_get_contents( get_template_directory() . '/style.css' ) );
		$declarations = '';
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );
		foreach ( $rules as $rule ) {
			if ( in_array( $selector, array_map( 'trim', explode( ',', $rule[1] ) ), true ) ) {
				$declarations .= $rule[2] . ';';
			}
		}
		return $declarations;
	}

	private function declaration_pattern( string $property, string $value ): string {
		return '/(?:^|;)\s*' . preg_quote( $property, '/' ) . '\s*:\s*' . preg_quote( $value, '/' ) . '\s*(?:;|$)/i';
	}

	public function test_one_wrapper_holds_the_masthead_the_secondary_header_and_the_scroll_marker(): void {
		$html     = $this->header();
		$position = -1;

		foreach ( array( '<div class="site-header-sticky">', '<header id="masthead"', '<nav class="secondary-header"', 'data-wp-init="callbacks.updateHeader"', '</div><!-- .site-header-sticky -->', '<main' ) as $part ) {
			$this->assertSame( 1, substr_count( $html, $part ), $part );
			$this->assertGreaterThan( $position, strpos( $html, $part ), "$part is out of order." );
			$position = strpos( $html, $part );
		}
	}

	public function test_the_body_class_gates_the_sticky_header(): void {
		$this->assertMatchesRegularExpression( '/<body class="[^"]*\bsticky-header\b/', $this->header() );

		add_filter( 'extrachill_enable_sticky_header', '__return_false' );
		$html = $this->header();
		$this->assertDoesNotMatchRegularExpression( '/<body class="[^"]*\bsticky-header\b/', $html );
		$this->assertStringNotContainsString( 'callbacks.updateHeader', $html );
	}

	/** @dataProvider declared */
	public function test_the_stylesheet_declares( string $selector, string $property, string $value ): void {
		$this->assertMatchesRegularExpression( $this->declaration_pattern( $property, $value ), $this->declarations( $selector ) );
	}

	public static function declared(): array {
		return array(
			'the wrapper sticks'                          => array( 'body.sticky-header .site-header-sticky', 'position', 'sticky' ),
			'the wrapper pins at the top'                 => array( 'body.sticky-header .site-header-sticky', 'top', '0' ),
			'the wrapper sits below the admin bar'        => array( 'body.admin-bar.sticky-header .site-header-sticky', 'top', 'var(--wp-admin--admin-bar--height, 0px)' ),
			'body clips horizontal overflow'              => array( 'body', 'overflow-x', 'clip' ),
			'the search overlay locks the root element'   => array( 'html:has(> body.search-overlay-open)', 'overflow', 'hidden' ),
			'compact mobile title spacing'                => array( 'body.sticky-header p.site-title', 'margin', 'var(--spacing-xs) 0' ),
			'compact mobile secondary header padding'     => array( 'body.sticky-header .secondary-header', 'padding-top', 'var(--spacing-xs)' ),
			'the secondary header tucks behind'           => array( 'body.sticky-header .is-scrolled-away .secondary-header', 'transform', 'translateY(-100%)' ),
			'keyboard focus reveals the secondary header' => array( 'body.sticky-header .is-scrolled-away .secondary-header:has(:focus-visible)', 'transform', 'none' ),
			'the masthead stacks above it'                => array( 'body.sticky-header #masthead', 'position', 'relative' ),
			'the vacated space does not block taps'       => array( 'body.sticky-header .site-header-sticky.is-scrolled-away', 'pointer-events', 'none' ),
		);
	}

	public function test_the_masthead_alone_is_not_sticky(): void {
		$this->assertDoesNotMatchRegularExpression( $this->declaration_pattern( 'position', 'sticky' ), $this->declarations( 'body.sticky-header #masthead' ) );
	}

	/** @dataProvider body_selectors */
	public function test_body_never_becomes_a_scroll_container( string $selector ): void {
		$this->assertDoesNotMatchRegularExpression( '/overflow(?:-x|-y)?\s*:\s*(?:hidden|auto|scroll)/i', $this->declarations( $selector ) );
	}

	public static function body_selectors(): array {
		return array(
			'body'                => array( 'body' ),
			'search overlay open' => array( 'body.search-overlay-open' ),
		);
	}

	/**
	 * A transform would make these the containing block of the fixed search overlay.
	 *
	 * @dataProvider pinned_selectors
	 */
	public function test_pinned_elements_are_never_transformed( string $selector ): void {
		$this->assertDoesNotMatchRegularExpression( '/(?:^|;)\s*(?:transform|will-change|filter)\s*:/', $this->declarations( $selector ) );
	}

	public static function pinned_selectors(): array {
		return array(
			'masthead'                => array( '#masthead' ),
			'sticky masthead'         => array( 'body.sticky-header #masthead' ),
			'sticky wrapper'          => array( 'body.sticky-header .site-header-sticky' ),
			'scrolled sticky wrapper' => array( 'body.sticky-header .site-header-sticky.is-scrolled-away' ),
		);
	}
}
