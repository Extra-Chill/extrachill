<?php
/**
 * The public Blog entity projection owner contract.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class PublicEntityProjectionsTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const ABILITY   = 'extrachill/blog-public-entity-projections';
	private const ITEM_KEYS = array( 'entity_type', 'slug', 'status', 'name', 'url' );

	protected static function network_site_keys(): array {
		return array( 'community' );
	}

	/** Build a request for festival slugs. */
	private function request( string ...$slugs ): array {
		return array(
			'schema_version' => '1',
			'items'          => array_map(
				static fn ( string $slug ): array => array(
					'entity_type' => 'festival',
					'slug'        => $slug,
				),
				$slugs
			),
		);
	}

	/** Create a festival with one post of the given status. */
	private function create_festival( string $slug, string $name, string $status = 'publish' ): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'slug'     => $slug,
				'name'     => $name,
			)
		);
		$post_id = self::factory()->post->create( array( 'post_status' => $status ) );
		wp_set_object_terms( $post_id, array( $term_id ), 'festival' );
	}

	public function test_ability_is_a_public_read_with_the_exact_versioned_schema(): void {
		$ability = wp_get_ability( self::ABILITY );
		$this->assertNotNull( $ability );
		$this->assertTrue( wp_has_ability_category( 'extrachill-blog' ) );
		$this->assertSame( 'extrachill-blog', $ability->get_category() );
		$this->assertTrue( $ability->check_permissions( $this->request( 'any' ) ), 'Publicly readable.' );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );

		$input = $ability->get_input_schema();
		$items = $input['properties']['items'];
		$slug  = $items['items']['properties']['slug'];
		$this->assertSame( array( 'schema_version', 'items' ), $input['required'] );
		$this->assertFalse( $input['additionalProperties'] );
		$this->assertSame( array( 1, 100 ), array( $items['minItems'], $items['maxItems'] ) );
		$this->assertSame( array( 'entity_type', 'slug' ), $items['items']['required'] );
		$this->assertFalse( $items['items']['additionalProperties'] );
		$this->assertSame( array( 'festival' ), $items['items']['properties']['entity_type']['enum'] );
		$this->assertSame( array( 1, 200 ), array( $slug['minLength'], $slug['maxLength'] ) );
		$this->assertSame( '^[a-z0-9]+(?:-[a-z0-9]+)*$', $slug['pattern'] );

		$output = $ability->get_output_schema();
		$items  = $output['properties']['items'];
		$this->assertSame( array( 'schema_version', 'items' ), $output['required'] );
		$this->assertFalse( $output['additionalProperties'] );
		$this->assertSame( array( 1, 100 ), array( $items['minItems'], $items['maxItems'] ) );
		list( $resolved, $missing ) = $items['items']['oneOf'];
		foreach ( array( $resolved, $missing ) as $variant ) {
			$this->assertSame( self::ITEM_KEYS, $variant['required'] );
			$this->assertSame( self::ITEM_KEYS, array_keys( $variant['properties'] ) );
			$this->assertFalse( $variant['additionalProperties'] );
		}
		$this->assertSame( array( 'resolved' ), $resolved['properties']['status']['enum'] );
		$this->assertSame( 1, $resolved['properties']['name']['minLength'] );
		$this->assertSame( 'uri', $resolved['properties']['url']['format'] );
		$this->assertSame( array( 'not_found' ), $missing['properties']['status']['enum'] );
		$this->assertSame( 0, $missing['properties']['name']['maxLength'] );
		$this->assertSame( 0, $missing['properties']['url']['maxLength'] );
	}

	public function test_core_refuses_requests_outside_the_schema(): void {
		$ability  = wp_get_ability( self::ABILITY );
		$extra    = $this->request( 'public-festival' ) + array( 'extra' => true );
		$requests = array( $this->request(), $this->request( 'Not Canonical' ), $this->request( ...array_fill( 0, 101, 'a' ) ), $extra );
		foreach ( $requests as $request ) {
			$result = $ability->execute( $request );
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		}
	}

	public function test_projection_keeps_input_order_and_hides_terms_that_are_not_public(): void {
		$this->create_festival( 'public-festival', 'Public & Loud' );
		$this->create_festival( 'private-festival', 'Private Festival', 'draft' );

		$result = wp_get_ability( self::ABILITY )->execute( $this->request( 'deleted-festival', 'public-festival', 'private-festival', 'public-festival' ) );

		$missing  = static fn ( string $slug ): array => array_combine( self::ITEM_KEYS, array( 'festival', $slug, 'not_found', '', '' ) );
		$resolved = array_combine( self::ITEM_KEYS, array( 'festival', 'public-festival', 'resolved', 'Public & Loud', get_term_link( 'public-festival', 'festival' ) ) );
		$this->assertStringStartsWith( 'https://extrachill.com/', $resolved['url'] );
		$this->assertSame( 'Public &amp; Loud', get_term_by( 'slug', 'public-festival', 'festival' )->name, 'The stored name is encoded.' );
		$this->assertSame(
			array(
				'schema_version' => '1',
				'items'          => array( $missing( 'deleted-festival' ), $resolved, $missing( 'private-festival' ), $resolved ),
			),
			$result
		);
	}

	public function test_a_non_public_taxonomy_leaks_nothing(): void {
		$this->create_festival( 'public-festival', 'Public & Loud' );
		$taxonomy         = get_taxonomy( 'festival' );
		$taxonomy->public = false;
		try {
			$item = extrachill_blog_get_public_entity_projections( $this->request( 'public-festival' ) )['items'][0];
		} finally {
			$taxonomy->public = true;
		}
		$this->assertSame( array( 'not_found', '', '' ), array( $item['status'], $item['name'], $item['url'] ) );
	}

	public function test_owner_failures_stay_errors(): void {
		$this->create_festival( 'public-festival', 'Public & Loud' );
		$request = $this->request( 'public-festival' );

		$fail = static fn () => new WP_Error( 'link_failed' );
		add_filter( 'term_link', $fail );
		$this->assert_error( 'link_failed', extrachill_blog_get_public_entity_projections( $request ) );
		remove_filter( 'term_link', $fail );

		$taxonomies = $GLOBALS['wp_taxonomies'];
		unset( $GLOBALS['wp_taxonomies']['festival'] );
		try {
			$result = extrachill_blog_get_public_entity_projections( $request );
		} finally {
			$GLOBALS['wp_taxonomies'] = $taxonomies;
		}
		$this->assert_error( 'extrachill_blog_projection_taxonomy_unavailable', $result );

		$this->assert_error(
			'extrachill_blog_projection_owner_unavailable',
			$this->on_site( 'community', static fn () => extrachill_blog_get_public_entity_projections( $request ) )
		);
	}

	private function assert_error( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}
}
