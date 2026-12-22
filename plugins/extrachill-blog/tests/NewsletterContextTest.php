<?php
/**
 * The newsletter form after a post names the post's primary entity.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class NewsletterContextTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const DESCRIPTION = 'Get independent music stories, news, and events from Extra Chill.';

	/** Visit a new post that has the given terms, by taxonomy. */
	private function visit_post( array $names, string $post_type = 'post' ): void {
		$post_id = self::factory()->post->create( array( 'post_type' => $post_type ) );
		foreach ( $names as $taxonomy => $terms ) {
			$ids = array();
			foreach ( (array) $terms as $name ) {
				$ids[] = self::factory()->term->create(
					array(
						'taxonomy' => $taxonomy,
						'name'     => $name,
					)
				);
			}
			wp_set_object_terms( $post_id, $ids, $taxonomy );
		}
		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( $post_id, get_the_ID() );
	}

	/** The Newsletter plugin's own arguments for a form. */
	private function preset( string $context = 'content' ): array {
		return extrachill_get_newsletter_context_presets()[ $context ];
	}

	/** A form's arguments as Newsletter resolves them. */
	private function form_args( string $context = 'content' ): array {
		return apply_filters( 'extrachill_newsletter_form_args', $this->preset( $context ), $context );
	}

	/** Render the form that follows post content. */
	private function render_form(): string {
		return $this->render( static fn () => do_action( 'extrachill_render_newsletter_form', 'content' ) );
	}

	public static function entity_copy(): array {
		return array(
			'artist'         => array( array( 'artist' => 'Kid Lake' ), 'Into Kid Lake?' ),
			'festival'       => array( array( 'festival' => 'High Water' ), 'Following High Water?' ),
			'location'       => array( array( 'location' => 'Charleston' ), 'Into the Charleston music scene?' ),
			'artist first'   => array(
				array(
					'location' => 'Charleston',
					'festival' => 'High Water',
					'artist'   => 'Kid Lake',
				),
				'Into Kid Lake?',
			),
			'ordered by name' => array( array( 'artist' => array( 'Zed', 'Adrian', 'Mike' ) ), 'Into Adrian?' ),
		);
	}

	/** @dataProvider entity_copy */
	public function test_the_primary_entity_sets_only_the_copy( array $terms, string $heading ): void {
		$this->visit_post( $terms );

		$this->assertSame(
			array_replace(
				$this->preset(),
				array(
					'heading'     => $heading,
					'description' => self::DESCRIPTION,
				)
			),
			$this->form_args()
		);
		$html = $this->render_form();
		$this->assertStringContainsString( $heading, $html );
		$this->assertStringContainsString( self::DESCRIPTION, $html );
	}

	public function test_posts_without_entities_keep_the_generic_copy(): void {
		$this->visit_post( array() );
		$this->assertSame( $this->preset(), $this->form_args() );
		$this->assertStringContainsString( $this->preset()['heading'], $this->render_form() );
	}

	public function test_other_forms_and_views_are_unchanged(): void {
		$this->visit_post( array( 'artist' => 'Kid Lake' ) );
		$this->assertSame( $this->preset( 'archive' ), $this->form_args( 'archive' ) );

		$this->visit_post( array( 'artist' => 'High Water' ), 'page' );
		$this->assertTrue( has_term( 'High Water', 'artist' ) );
		$this->assertSame( $this->preset(), $this->form_args(), 'A page.' );
	}

	public function test_missing_taxonomies_keep_the_generic_copy(): void {
		global $wp_taxonomies;

		$this->visit_post( array( 'artist' => 'Kid Lake' ) );
		$registered = $wp_taxonomies;
		unset( $wp_taxonomies['artist'], $wp_taxonomies['festival'], $wp_taxonomies['location'] );
		try {
			$args = $this->form_args();
		} finally {
			$wp_taxonomies = $registered; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the registry.
		}
		$this->assertSame( $this->preset(), $args );
	}

	public function test_a_term_lookup_error_keeps_the_generic_copy(): void {
		$this->visit_post( array( 'artist' => 'Kid Lake' ) );
		$errors = 0;
		add_filter(
			'wp_get_object_terms',
			static function () use ( &$errors ): WP_Error {
				++$errors;
				return new WP_Error( 'db_error' );
			}
		);
		$this->assertSame( $this->preset(), $this->form_args() );
		$this->assertSame( 3, $errors, 'Each entity taxonomy was tried.' );
	}

	public function test_the_form_escapes_term_names(): void {
		$this->visit_post( array( 'artist' => 'Kid Lake' ) );
		$term = get_the_terms( get_the_ID(), 'artist' )[0];
		// WordPress strips markup when it saves a term, so store it directly.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->terms, array( 'name' => '<script>alert("x")</script> & Friends' ), array( 'term_id' => $term->term_id ) );
		clean_term_cache( $term->term_id, 'artist' );

		$html = $this->render_form();
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( 'Into &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; Friends?', $html );
	}
}
