<?php
/**
 * Heading ids and section links on rendered help articles.
 *
 * @package ExtraChillDocs
 */

/**
 * Verify GitHub-style ids, the content filter and cross-article links.
 */
class HeadingIdsTest extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	public static function headings(): array {
		return array(
			'straight apostrophe'  => array( "When Someone Isn't on the List", 'when-someone-isnt-on-the-list' ),
			'curly apostrophe'     => array( 'When Someone Isn’t on the List', 'when-someone-isnt-on-the-list' ),
			'numeric curly entity' => array( 'When Someone Isn&#8217;t on the List', 'when-someone-isnt-on-the-list' ),
			'named curly entity'   => array( 'When Someone Isn&rsquo;t on the List', 'when-someone-isnt-on-the-list' ),
			'straight entity'      => array( 'When Someone Isn&#039;t on the List', 'when-someone-isnt-on-the-list' ),
			'punctuation'          => array( 'Bookings, Booking Form, and Rules?', 'bookings-booking-form-and-rules' ),
			'hyphen'               => array( 'In-Person Sales', 'in-person-sales' ),
			'slash and ampersand'  => array( 'Guest / Attendee &amp; Check-In', 'guest--attendee--check-in' ),
			'inline tags'          => array( 'Use <strong>Find a name</strong> <em>now</em>', 'use-find-a-name-now' ),
			'accent, underscore'   => array( 'Entrée_2', 'entrée_2' ),
		);
	}

	/**
	 * @dataProvider headings
	 */
	public function test_heading_gets_github_id( string $heading, string $id ): void {
		$this->assertSame(
			'<h2 id="' . $id . '" class="wp-block-heading">' . $heading . '</h2>',
			extrachill_docs_add_heading_ids( '<h2 class="wp-block-heading">' . $heading . '</h2>' )
		);
	}

	public static function documents(): array {
		return array(
			'only h2 to h4'                => array( '<h1>A</h1><h2>B</h2><h3>C</h3><h4>D</h4><h5>E</h5>', '<h1>A</h1><h2 id="b">B</h2><h3 id="c">C</h3><h4 id="d">D</h4><h5>E</h5>' ),
			'empty slug and comment'       => array( '<h2>?!</h2><!-- <h2>Setup</h2> -->', '<h2>?!</h2><!-- <h2>Setup</h2> -->' ),
			'lookalike attributes'         => array( '<h2 data-id="x" title="1 > 0 id=y">A</h2>', '<h2 id="a" data-id="x" title="1 > 0 id=y">A</h2>' ),
			'duplicates across levels'     => array( '<h2>Setup</h2><h3>Setup</h3><h2>Setup</h2>', '<h2 id="setup">Setup</h2><h3 id="setup-1">Setup</h3><h2 id="setup-2">Setup</h2>' ),
			'duplicate of a suffixed id'   => array( '<h2>Setup</h2><h2>Setup</h2><h2>Setup 1</h2>', '<h2 id="setup">Setup</h2><h2 id="setup-1">Setup</h2><h2 id="setup-1-1">Setup 1</h2>' ),
			'existing id is kept'          => array( "<h2 class='x' id='custom'>Setup</h2>", "<h2 class='x' id='custom'>Setup</h2>" ),
			'existing id is never reused'  => array( '<h2>Setup</h2><h2 id="setup">Other</h2>', '<h2 id="setup-1">Setup</h2><h2 id="setup">Other</h2>' ),
		);
	}

	/**
	 * @dataProvider documents
	 */
	public function test_document_headings( string $html, string $expected ): void {
		$result = extrachill_docs_add_heading_ids( $html );

		$this->assertSame( $expected, $result );
		$this->assertSame( $expected, extrachill_docs_add_heading_ids( $result ), 'A second pass changes nothing.' );
	}

	private function create_page( int $parent_id = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_parent'  => $parent_id,
				'post_content' => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">When Someone Isn't on the List -- Now</h2>\n<!-- /wp:heading -->",
			)
		);
	}

	private function render( int $viewed_id, int $rendered_id ): string {
		$this->go_to( add_query_arg( 'page_id', $viewed_id, home_url( '/' ) ) );
		$GLOBALS['post'] = get_post( $rendered_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		return apply_filters( 'the_content', get_post( $rendered_id )->post_content );
	}

	public function test_viewed_article_gets_ids_through_the_content(): void {
		$article = $this->create_page( $this->create_page() );
		$html    = $this->render( $article, $article );

		// The id keeps the typed hyphens, while the visible text is texturized.
		$this->assertStringContainsString( ' id="when-someone-isnt-on-the-list----now"', $html );
		$this->assertStringContainsString( 'Isn&#8217;t', $html );
	}

	public function test_other_content_is_left_alone(): void {
		$section = $this->create_page();
		$article = $this->create_page( $section );
		$other   = $this->create_page( $section );

		$this->assertStringNotContainsString( ' id="', $this->render( $section, $section ), 'Section page.' );
		$this->assertStringNotContainsString( ' id="', $this->render( $article, $other ), 'Page rendered inside another article.' );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $article );
		$this->assertStringNotContainsString( ' id="', $this->render( $article, $article ), 'Homepage.' );
	}

	public function test_cross_article_link_keeps_its_fragment(): void {
		$this->assertSame(
			'[who can open a shop](' . home_url( '/shop/opening-your-shop/' ) . '#who-can-open-a-shop) and [Setup](#setup)',
			extrachill_docs_resolve_internal_markdown_links( '[who can open a shop](opening-your-shop.md#who-can-open-a-shop) and [Setup](#setup)', 'shop' )
		);
	}
}
