<?php
/**
 * Helpers for tests that render `extrachill/ui` components on real WordPress.
 *
 * @package ExtraChill
 */

/**
 * Reads rendered markup, the script module queue and server-processed directives.
 */
trait RenderedUi {

	/** Start from an empty script module queue; earlier tests in this process may have filled it. */
	private function empty_module_queue(): void {
		foreach ( wp_script_modules()->get_queue() as $id ) {
			wp_dequeue_script_module( $id );
		}
	}

	/** Assert a module is served from the theme and depends only on core's Interactivity API. */
	private function assert_theme_module( string $id, string $path ): void {
		$module = wp_script_modules()->get_registered( $id );
		$this->assertNotNull( $module, "$id is registered." );
		$this->assertSame( get_template_directory_uri() . $path, $module['src'] );
		$this->assertSame( array( '@wordpress/interactivity' ), wp_list_pluck( $module['dependencies'], 'id' ) );
		$this->assertFileExists( get_template_directory() . $path );
	}

	/** Opening tag of the first element whose tag contains $needle. */
	private function tag( string $html, string $needle ): string {
		$this->assertSame( 1, preg_match( '/<[a-z0-9]+\b[^>]*' . preg_quote( $needle, '/' ) . '[^>]*>/', $html, $match ), "No element has $needle." );
		return $match[0];
	}

	/** Assert that $html contains every fragment. */
	private function assert_contains_all( array $fragments, string $html ): void {
		foreach ( $fragments as $fragment ) {
			$this->assertStringContainsString( $fragment, $html );
		}
	}

	/** Decoded data-wp-context of an opening tag. */
	private function directive_context( string $tag ): array {
		$processor = new WP_HTML_Tag_Processor( $tag );
		$this->assertTrue( $processor->next_tag() );
		return (array) json_decode( (string) $processor->get_attribute( 'data-wp-context' ), true );
	}

	/** Every class used in the markup. */
	private function classes( string $html ): array {
		preg_match_all( '/\bclass="([^"]+)"/', $html, $matches );
		return array_values( array_unique( preg_split( '/\s+/', implode( ' ', $matches[1] ), -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/** Assert that a stylesheet shipped with the theme defines each class. */
	private function assert_classes_styled( array $classes, string $stylesheet ): void {
		$css = (string) file_get_contents( get_template_directory() . $stylesheet );
		$this->assertNotEmpty( $classes );
		foreach ( $classes as $css_class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $css_class, '/' ) . '(?![\w-])/', $css, "$stylesheet must define .$css_class." );
		}
	}

	/** Process directives on an element inside an `extrachill/ui` region, as the first paint does. */
	private function process_in_context( array $context, string $element ): string {
		return wp_interactivity_process_directives(
			'<div data-wp-interactive="extrachill/ui" ' . wp_interactivity_data_wp_context( $context ) . '>' . $element . '</div>'
		);
	}
}
