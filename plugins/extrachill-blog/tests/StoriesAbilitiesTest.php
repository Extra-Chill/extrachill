<?php
/**
 * The public Stories abilities (list-stories, get-story) for main-site posts.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class StoriesAbilitiesTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const ITEM_KEYS = array( 'id', 'title', 'excerpt', 'date', 'author', 'featured_image', 'url', 'site' );

	/** Run an ability, which also validates its input and output against its schemas. */
	private function run_ability( string $name, $input = null ) {
		$result = wp_get_ability( $name )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** Posts no reader may see, by reason. */
	private function create_hidden_posts(): array {
		$posts = array(
			'draft'     => array( 'post_status' => 'draft' ),
			'private'   => array( 'post_status' => 'private' ),
			'protected' => array( 'post_password' => 'secret' ),
			'page'      => array( 'post_type' => 'page' ),
			'future'    => array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ),
			),
		);
		return array_map( static fn ( array $post ): int => self::factory()->post->create( $post ), $posts );
	}

	public function test_abilities_are_public_reads_with_the_documented_schemas(): void {
		foreach ( array( 'extrachill/list-stories', 'extrachill/get-story' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertSame( 'extrachill-blog', $ability->get_category(), $name );
			$this->assertTrue( $ability->check_permissions( array( 'id' => 1 ) ), "$name is publicly readable." );
			$this->assertTrue( $ability->get_meta()['show_in_rest'], $name );
			$this->assertTrue( $ability->get_meta()['annotations']['readonly'], $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
		}

		$list  = wp_get_ability( 'extrachill/list-stories' );
		$input = $list->get_input_schema();
		$this->assertSame( array(), $input['default'], 'list-stories runs with no input.' );
		$this->assertSame( 50, $input['properties']['per_page']['maximum'] );
		$this->assertSame( 1, $input['properties']['per_page']['minimum'] );
		$this->assertSame( 1, $input['properties']['page']['minimum'] );
		foreach ( array( 'category', 'tag', 'festival', 'artist', 'venue', 'location' ) as $filter ) {
			$this->assertSame( array( 'integer', 'string' ), $input['properties'][ $filter ]['type'], $filter );
		}
		$this->assertSame( array( 'items', 'total', 'pages', 'page', 'per_page' ), $list->get_output_schema()['required'] );
		$this->assertSame( self::ITEM_KEYS, $list->get_output_schema()['properties']['items']['items']['required'] );

		$get = wp_get_ability( 'extrachill/get-story' );
		$this->assertSame( array( 'id' ), $get->get_input_schema()['required'] );
		$this->assertSame( array_merge( self::ITEM_KEYS, array( 'content_html', 'terms' ) ), $get->get_output_schema()['required'] );
	}

	public function test_query_selects_published_unprotected_posts_newest_first(): void {
		$args = extrachill_stories_query_args( array() );
		$this->assertSame( 'post', $args['post_type'] );
		$this->assertSame( 'publish', $args['post_status'] );
		$this->assertFalse( $args['has_password'] );
		$this->assertSame( array( 'date', 'DESC', true ), array( $args['orderby'], $args['order'], $args['ignore_sticky_posts'] ) );
		$this->assertArrayNotHasKey( 'tax_query', $args );
		$this->assertArrayNotHasKey( 'tax_query', extrachill_stories_query_args( array( 'festival' => '' ) ), 'Empty filters are ignored.' );
	}

	public function test_pagination_is_clamped(): void {
		$cases = array(
			array( array(), 1, 10 ),
			array( array( 0, 500 ), 1, 50 ),
			array( array( -3, -1 ), 1, 1 ),
			array( array( '4', 'lots' ), 4, 10 ),
		);
		foreach ( $cases as list( $input, $page, $per_page ) ) {
			$args = extrachill_stories_query_args( array() === $input ? array() : array_combine( array( 'page', 'per_page' ), $input ) );
			$this->assertSame( array( $page, $per_page ), array( $args['paged'], $args['posts_per_page'] ), (string) wp_json_encode( $input ) );
		}
	}

	public function test_filters_map_to_their_taxonomy_by_id_or_slug(): void {
		$args = extrachill_stories_query_args(
			array(
				'category' => 'Live Reviews',
				'tag'      => 12,
				'festival' => 'bonnaroo',
				'artist'   => '345',
				'venue'    => 'the-pour-house',
				'location' => 'charleston',
			)
		);
		$this->assertSame( 'AND', $args['tax_query']['relation'] );
		unset( $args['tax_query']['relation'] );
		$this->assertSame(
			array(
				array( 'category', 'slug', array( 'live-reviews' ) ),
				array( 'post_tag', 'term_id', array( 12 ) ),
				array( 'festival', 'slug', array( 'bonnaroo' ) ),
				array( 'artist', 'term_id', array( 345 ) ),
				array( 'venue', 'slug', array( 'the-pour-house' ) ),
				array( 'location', 'slug', array( 'charleston' ) ),
			),
			array_map( static fn ( array $clause ): array => array( $clause['taxonomy'], $clause['field'], $clause['terms'] ), array_values( $args['tax_query'] ) )
		);
	}

	public function test_every_filter_must_match(): void {
		$both     = self::factory()->post->create();
		$one      = self::factory()->post->create();
		$festival = self::factory()->term->create( array( 'taxonomy' => 'festival', 'slug' => 'bonnaroo' ) );
		$artist   = self::factory()->term->create( array( 'taxonomy' => 'artist', 'slug' => 'the-band' ) );
		wp_set_object_terms( $both, $festival, 'festival' );
		wp_set_object_terms( $one, $festival, 'festival' );
		wp_set_object_terms( $both, $artist, 'artist' );

		$list = $this->run_ability( 'extrachill/list-stories', array( 'festival' => 'bonnaroo' ) );
		$this->assertEqualSets( array( $both, $one ), array_column( $list['items'], 'id' ) );
		$list = $this->run_ability( 'extrachill/list-stories', array( 'festival' => $festival, 'artist' => 'the-band' ) );
		$this->assertSame( array( $both ), array_column( $list['items'], 'id' ) );
	}

	public function test_hidden_posts_are_never_listed(): void {
		$this->create_hidden_posts();
		$public = self::factory()->post->create();
		$list   = $this->run_ability( 'extrachill/list-stories' );
		$this->assertSame( array( $public ), array_column( $list['items'], 'id' ) );
		$this->assertSame( 1, $list['total'] );

		// Another plugin widening the query must not leak them either.
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ): void {
				$query->set( 'post_type', array( 'post', 'page' ) );
				$query->set( 'post_status', array( 'publish', 'draft', 'private', 'future' ) );
				$query->set( 'has_password', null );
			}
		);
		$list = $this->run_ability( 'extrachill/list-stories' );
		$this->assertSame( 6, $list['total'], 'The widened query found every post.' );
		$this->assertSame( array( $public ), array_column( $list['items'], 'id' ) );
	}

	public function test_list_reports_pagination_newest_first(): void {
		$ids = array();
		foreach ( range( 1, 5 ) as $day ) {
			$ids[] = self::factory()->post->create( array( 'post_date' => "2025-01-0{$day} 10:00:00" ) );
		}
		$list = $this->run_ability(
			'extrachill/list-stories',
			array(
				'page'     => 2,
				'per_page' => 2,
			)
		);
		$this->assertSame( array( $ids[2], $ids[1] ), array_column( $list['items'], 'id' ) );
		$this->assertSame( array( 5, 3, 2, 2 ), array( $list['total'], $list['pages'], $list['page'], $list['per_page'] ) );
	}

	public function test_an_empty_list_is_well_formed(): void {
		$this->assertSame(
			array(
				'items'    => array(),
				'total'    => 0,
				'pages'    => 0,
				'page'     => 1,
				'per_page' => 10,
			),
			$this->run_ability( 'extrachill/list-stories' )
		);
	}

	public function test_item_is_plain_decoded_presentation(): void {
		$author = self::factory()->user->create( array( 'display_name' => 'Chris &quot;Chubes&quot; Huber' ) );
		$post   = self::factory()->post->create(
			array(
				'post_title'    => 'Live at the Pour House &amp; More',
				'post_excerpt'  => '<strong>Hand-written</strong> &amp; short.',
				'post_author'   => $author,
				'post_date'     => '2025-01-02 03:04:05',
				'post_date_gmt' => '2025-01-02 03:04:05',
			)
		);
		$image  = self::factory()->attachment->create_object( 'cover.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata(
			$image,
			array(
				'width'  => 2048,
				'height' => 1366,
				'file'   => 'cover.jpg',
				'sizes'  => array(
					'large' => array(
						'file'      => 'cover-1024x683.jpg',
						'width'     => 1024,
						'height'    => 683,
						'mime-type' => 'image/jpeg',
					),
				),
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'Band &amp; crowd' );
		set_post_thumbnail( $post, $image );

		$this->assertSame(
			array(
				'id'             => $post,
				'title'          => 'Live at the Pour House & More',
				'excerpt'        => 'Hand-written & short.',
				'date'           => '2025-01-02T03:04:05Z',
				'author'         => array(
					'id'   => $author,
					'name' => 'Chris "Chubes" Huber',
				),
				'featured_image' => array(
					'url'    => wp_get_attachment_image_url( $image, 'large' ),
					'width'  => 1024,
					'height' => 683,
					'alt'    => 'Band & crowd',
				),
				'url'            => get_permalink( $post ),
				'site'           => array(
					'blog_id' => 1,
					'host'    => 'extrachill.com',
				),
			),
			$this->run_ability( 'extrachill/list-stories' )['items'][0]
		);
		$this->assertStringEndsWith( '/cover-1024x683.jpg', wp_get_attachment_image_url( $image, 'large' ) );
	}

	public function test_generated_excerpt_is_55_plain_words(): void {
		self::factory()->post->create(
			array(
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>' . str_repeat( 'word ', 60 ) . '[gallery]</p><!-- /wp:paragraph -->',
			)
		);
		$item = $this->run_ability( 'extrachill/list-stories' )['items'][0];
		$this->assertNull( $item['featured_image'] );
		$this->assertSame( rtrim( str_repeat( 'word ', 55 ) ) . '…', $item['excerpt'] );
	}

	public function test_get_story_refuses_everything_that_is_not_public(): void {
		$missing = $this->create_hidden_posts() + array(
			'unknown' => PHP_INT_MAX,
			'zero'    => 0,
		);
		foreach ( $missing as $reason => $id ) {
			$error = extrachill_get_story( array( 'id' => $id ) );
			$this->assertWPError( $error, $reason );
			$this->assertSame( 'extrachill_story_not_found', $error->get_error_code(), $reason );
			$this->assertSame( array( 'status' => 404 ), $error->get_error_data(), $reason );
		}
		$this->assertWPError( extrachill_get_story( null ) );
	}

	public function test_get_story_renders_content_and_public_terms(): void {
		$previous = self::factory()->post->create_and_get();
		$post     = self::factory()->post->create( array( 'post_content' => 'Body copy' ) );
		$category = self::factory()->category->create(
			array(
				'name' => 'Live Music & Reviews',
				'slug' => 'live-music',
			)
		);
		register_taxonomy( 'byline', 'post', array( 'public' => false ) );
		wp_set_object_terms( $post, $category, 'category' );
		wp_set_object_terms( $post, array( 'Bonnaroo', 'Moonrise' ), 'festival' );
		wp_set_object_terms( $post, 'post-format-gallery', 'post_format' );
		wp_set_object_terms( $post, 'Guest', 'byline' );
		$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seeds the global post to prove it is restored.
		setup_postdata( $previous );
		add_filter( 'the_content', static fn ( string $content ): string => trim( $content ) . '(post ' . get_the_ID() . ')]]>', PHP_INT_MAX );

		$story = $this->run_ability( 'extrachill/get-story', array( 'id' => $post ) );
		unregister_taxonomy( 'byline' );

		$this->assertSame( array_merge( self::ITEM_KEYS, array( 'content_html', 'terms' ) ), array_keys( $story ) );
		$this->assertStringContainsString( '<p>Body copy</p>', $story['content_html'] );
		$this->assertStringEndsWith( "(post $post)]]&gt;", $story['content_html'] );
		$this->assertSame( $previous, $GLOBALS['post'] );
		$this->assertSame( $previous->ID, $GLOBALS['id'], 'Post data is restored after rendering.' );
		$this->assertEqualSets( array( 'category', 'festival' ), array_keys( $story['terms'] ) );
		$this->assertSame(
			array(
				array(
					'id'   => $category,
					'name' => 'Live Music & Reviews',
					'slug' => 'live-music',
					'url'  => get_term_link( $category ),
				),
			),
			$story['terms']['category']
		);
		$this->assertSame( array( 'bonnaroo', 'moonrise' ), array_column( $story['terms']['festival'], 'slug' ) );
	}

	public function test_a_story_without_terms_serializes_an_object(): void {
		$post = self::factory()->post->create();
		wp_set_object_terms( $post, array(), 'category' );
		$this->assertSame( '{}', wp_json_encode( $this->run_ability( 'extrachill/get-story', array( 'id' => $post ) )['terms'] ) );
	}
}
