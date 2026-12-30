<?php
/**
 * The event submission block's buttons must use theme classes that render.
 *
 * The block renders inside the theme chrome. Use the semantic variants
 * defined in themes/extrachill/style.css rather than the admin-only
 * `.button` and `.button-link` or the deprecated numbered aliases.
 *
 * @package ExtraChillEvents
 */

use PHPUnit\Framework\TestCase;

class EventSubmissionDesignSystemTest extends TestCase {

	private const TEMPLATE = 'blocks/event-submission/render.php';

	/** Theme button vocabulary, pinned from themes/extrachill/style.css. */
	private const BUTTON_VARIANTS = array( 'button-primary', 'button-secondary', 'button-tertiary', 'button-danger' );
	private const BUTTON_SIZES    = array( 'button-small', 'button-medium', 'button-large' );

	private function source(): string {
		$root = dirname( __DIR__, 3 ) . '/';
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template reads.
		return file_get_contents( $root . self::TEMPLATE ) . file_get_contents( $root . 'blocks/event-submission/correction-form.php' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Class lists of every <button> and every <a> that carries a button class.
	 *
	 * @return string[]
	 */
	private function button_class_lists(): array {
		$source = $this->source();
		preg_match_all( '/<button\b[^>]*\bclass="([^"]*)"/s', $source, $buttons );
		preg_match_all( '/<a\b[^>]*\bclass="([^"]*\bbutton[^"]*)"/s', $source, $links );

		return array_merge( $buttons[1], $links[1] );
	}

	public function test_template_has_buttons(): void {
		$this->assertGreaterThanOrEqual( 4, count( $this->button_class_lists() ) );
	}

	public function test_every_button_has_a_theme_variant_and_size(): void {
		foreach ( $this->button_class_lists() as $list ) {
			$classes = preg_split( '/\s+/', trim( $list ) );
			$this->assertNotEmpty( array_intersect( $classes, self::BUTTON_VARIANTS ), "Button has no theme variant class: {$list}" );
			$this->assertNotEmpty( array_intersect( $classes, self::BUTTON_SIZES ), "Button has no theme size class: {$list}" );
		}
	}

	public function test_no_button_uses_admin_or_invented_button_classes(): void {
		foreach ( $this->button_class_lists() as $list ) {
			$classes = preg_split( '/\s+/', trim( $list ) );
			foreach ( $classes as $class ) {
				$this->assertFalse(
					in_array( $class, array( 'button', 'button-link', 'btn' ), true ) || 0 === strpos( $class, 'btn-' ) || 1 === preg_match( '/^button-[1-3]$/', $class ),
					"Button uses a noncanonical class .{$class}: {$list}"
				);
			}
		}
	}
}
