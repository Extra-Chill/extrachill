<?php
/**
 * The /where-to-play/ page must use classes that actually render.
 *
 * Same failure mode extrachill-users' OAuthTemplateDesignSystemTest and
 * VenueDoorTabDesignSystemTest guard against: the page renders inside the
 * theme chrome and ships no CSS of its own, so an invented class (.card,
 * .btn) renders unstyled and nothing else notices. Every class attribute in
 * the template must be pinned here and present in themes/extrachill/style.css.
 *
 * @package ExtraChillEvents
 */

use PHPUnit\Framework\TestCase;

/** Where-to-play class vocabulary (extrachill#2251). */
final class WhereToPlayDesignSystemTest extends TestCase {

	private const SOURCES = array(
		'inc/templates/where-to-play.php',
		'inc/templates/partials/where-to-play-venue-action.php',
	);

	/**
	 * Theme classes the page may use, pinned from themes/extrachill/style.css.
	 *
	 * @var string[]
	 */
	private const THEME_CLASSES = array(
		'ec-narrow-column',
		'ec-form-stack',
		'ec-surface-card',
		'ec-card-padding',
		'ec-button-row',
		'button-primary',
		'button-secondary',
		'button-medium',
		'button-small',
		'notice',
		'notice-error',
		'notice-info',
	);

	private function source(): string {
		$source = '';
		foreach ( self::SOURCES as $file ) {
			$source .= (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of a local template.
		}
		return $source;
	}

	/**
	 * Every class named in a class attribute.
	 *
	 * @return string[]
	 */
	private function classes(): array {
		preg_match_all( '/\bclass="([^"]*)"/', $this->source(), $matches );

		$classes = array();
		foreach ( $matches[1] as $value ) {
			$this->assertStringNotContainsString( '<?php', $value, 'Class attributes must be literal so this test can read them.' );
			foreach ( preg_split( '/\s+/', trim( $value ) ) as $class ) {
				if ( '' !== $class ) {
					$classes[] = $class;
				}
			}
		}

		return array_values( array_unique( $classes ) );
	}

	public function test_template_uses_class_names(): void {
		$this->assertContains( 'button-primary', $this->classes() );
		$this->assertContains( 'ec-surface-card', $this->classes() );
	}

	public function test_template_uses_only_pinned_theme_classes(): void {
		$this->assertSame( array(), array_values( array_diff( $this->classes(), self::THEME_CLASSES ) ) );
	}

	public function test_pinned_classes_exist_in_the_theme_stylesheet(): void {
		$stylesheet = dirname( __DIR__, 5 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $stylesheet ) ) {
			$this->markTestSkipped( 'Theme stylesheet is not available outside the monorepo.' );
		}
		$css = (string) file_get_contents( $stylesheet ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of the theme stylesheet.

		foreach ( self::THEME_CLASSES as $class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css, $class . ' is not defined in themes/extrachill/style.css.' );
		}
	}

	public function test_template_never_shows_follower_counts(): void {
		$this->assertDoesNotMatchRegularExpression( '/follower|popularity/i', $this->source() );
	}
}
