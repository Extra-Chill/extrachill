<?php
/**
 * The Venue Settings Door tab must use classes that actually render.
 *
 * Same failure mode RsvpPassDesignSystemTest and extrachill-users'
 * OAuthTemplateDesignSystemTest guard against: the tab renders inside the
 * theme chrome and ships no CSS of its own, so an invented class (.card,
 * .btn) renders unstyled and nothing else in the pipeline notices.
 * Layout comes from @extrachill/components (Panel, PanelHeader, Badge);
 * every raw className must be a theme class pinned here and present in
 * themes/extrachill/style.css.
 *
 * @package ExtraChillEvents
 */

use PHPUnit\Framework\TestCase;

/** Door tab class vocabulary (extrachill#2174). */
final class VenueDoorTabDesignSystemTest extends TestCase {

	private const SOURCE = 'blocks/venue-settings/src/door-tab.js';

	/**
	 * Theme classes the Door tab may use, pinned from
	 * themes/extrachill/style.css. `.button-1` is a deprecated alias and
	 * `.card` does not exist on this theme.
	 *
	 * @var string[]
	 */
	private const THEME_CLASSES = array(
		'button-primary',
		'button-success',
		'button-large',
		'button-block',
		'notice',
		'notice-info',
	);

	private function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . self::SOURCE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of a local block file.
	}

	/**
	 * Every class named in a className attribute: plain strings, template
	 * literals, and the string literals inside their ${ } expressions.
	 *
	 * @return string[]
	 */
	private function classes(): array {
		preg_match_all( '/className=(?:"([^"]*)"|\{\s*`([^`]*)`\s*\}|\{\s*\'([^\']*)\'\s*\})/s', $this->source(), $matches, PREG_SET_ORDER );

		$classes = array();
		foreach ( $matches as $match ) {
			$value = implode( ' ', array_slice( $match, 1 ) );
			$value = (string) preg_replace_callback(
				'/\$\{([^}]*)\}/s',
				static function ( array $expression ): string {
					preg_match_all( '/\'([^\']*)\'/', $expression[1], $literals );
					return ' ' . implode( ' ', $literals[1] ) . ' ';
				},
				$value
			);
			foreach ( preg_split( '/\s+/', trim( $value ) ) as $class ) {
				if ( '' !== $class ) {
					$classes[] = $class;
				}
			}
		}

		return array_values( array_unique( $classes ) );
	}

	public function test_tab_uses_class_names(): void {
		$this->assertContains( 'button-large', $this->classes() );
		$this->assertContains( 'notice-info', $this->classes() );
	}

	public function test_tab_uses_only_pinned_theme_classes(): void {
		$this->assertSame( array(), array_values( array_diff( $this->classes(), self::THEME_CLASSES ) ) );
	}

	public function test_tab_does_not_use_invented_classes(): void {
		foreach ( $this->classes() as $class ) {
			$this->assertDoesNotMatchRegularExpression( '/^(card|btn|btn-.*|btn--.*|notice--.*|button|button-[1-3])$/', $class );
		}
	}

	public function test_check_in_link_is_a_large_theme_button(): void {
		$this->assertMatchesRegularExpression( '/<a\s+className=\{\s*`[^`]*button-success[^`]*button-primary[^`]*button-large[^`]*`/s', $this->source() );
	}

	public function test_no_emojis_in_ui(): void {
		$this->assertDoesNotMatchRegularExpression( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $this->source() );
	}

	public function test_pinned_classes_exist_in_theme_stylesheet(): void {
		$theme_css = dirname( __DIR__, 5 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $theme_css ) ) {
			$this->markTestSkipped( 'Theme stylesheet not available in this checkout.' );
		}
		$css = (string) file_get_contents( $theme_css ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of a local theme file.

		foreach ( self::THEME_CLASSES as $class ) {
			$this->assertMatchesRegularExpression( '/\\.' . preg_quote( $class, '/' ) . '(?![a-z0-9_-])[^{]*\\{/', $css, "theme style.css has no rule for .{$class}" );
		}
	}
}
