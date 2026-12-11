<?php
/**
 * Assert the server template only uses existing Extra Chill theme classes.
 *
 * @package ExtraChillSocials
 */

use PHPUnit\Framework\TestCase;

final class SocialMediaDesignSystemTest extends TestCase {
	private const ALLOWED = array(
		'ec-surface-card', 'ec-card-padding', 'notice', 'notice-info', 'notice-error',
		'button-1', 'button-2', 'button-3', 'button-small', 'button-medium',
	);

	public function test_template_uses_only_theme_classes_and_styled_buttons(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/templates/social-media.php' );
		preg_match_all( '/\bclass\s*=\s*([\x22\x27])(.*?)\1/s', $source, $attributes );
		self::assertNotEmpty( $attributes[2] );
		$classes = preg_split( '/\s+/', trim( implode( ' ', $attributes[2] ) ) );
		self::assertSame( array(), array_diff( $classes, self::ALLOWED ) );
		$theme = dirname( __DIR__, 3 ) . '/themes/extrachill/style.css';
		if ( is_readable( $theme ) ) {
			$css = (string) file_get_contents( $theme );
			foreach ( array_unique( $classes ) as $class ) {
				self::assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css );
			}
		}
		preg_match_all( '/<button\b[^>]+>/s', $source, $buttons );
		self::assertNotEmpty( $buttons[0] );
		foreach ( $buttons[0] as $button ) {
			self::assertMatchesRegularExpression( '/class="button-[123] button-(small|medium|large)"/', $button );
		}
	}
}
