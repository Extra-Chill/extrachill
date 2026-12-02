<?php
/**
 * Tests for search result snippets with WordPress text helpers.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/** Search snippet regression tests. */
class SearchSnippetTest extends WP_UnitTestCase {

	/** Verify the text window uses visible, multibyte character offsets. */
	public function test_centers_on_the_first_visible_match_and_highlights_query_words() {
		$content = '<!-- wp:paragraph {"note":"Needle"} --><p>' . str_repeat( 'é', 100 )
			. ' Needle and THREAD. ' . str_repeat( 'x', 100 ) . '</p><!-- /wp:paragraph -->';
		$snippet = extrachill_search_snippet( $content, 'thread needle' );
		$plain   = wp_strip_all_tags( $snippet );

		$this->assertSame( 162, mb_strlen( $plain, 'UTF-8' ) );
		$this->assertSame( 78, mb_strpos( $plain, 'Needle', 0, 'UTF-8' ) );
		$this->assertStringContainsString( '<mark>Needle</mark> and <mark>THREAD</mark>', $snippet );
	}

	/** Verify only generated highlighting is emitted as markup. */
	public function test_strips_markup_and_shortcodes_and_escapes_decoded_text() {
		add_shortcode( 'snippet_test', static function () {
			throw new RuntimeException( 'Snippets must not render shortcodes.' );
		} );
		try {
			$content = '[snippet_test]hidden[/snippet_test][unavailable label="hidden"]'
				. '<p>Needle &amp; &lt;img src=x onerror=alert(1)&gt;</p><script>hidden</script>';
			$this->assertSame(
				'<mark>Needle</mark> &amp; &lt;img src=x onerror=alert(1)&gt;',
				extrachill_search_snippet( $content, 'needle' )
			);
		} finally {
			remove_shortcode( 'snippet_test' );
		}
	}

	/** Verify the fallback doesn't highlight a partial word. */
	public function test_falls_back_to_start_without_matching_fragments_inside_words() {
		$content = 'Beginning: musicology ' . str_repeat( 'x', 170 );
		$this->assertSame( mb_substr( $content, 0, 160, 'UTF-8' ) . '…', extrachill_search_snippet( $content, 'music' ) );
	}
}
