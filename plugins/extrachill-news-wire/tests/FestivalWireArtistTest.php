<?php
/**
 * Runtime coverage for artist terms on Festival Wire posts.
 *
 * @package ExtraChillNewsWire
 */

class FestivalWireArtistTest extends WP_UnitTestCase {

	public function test_artist_is_an_approved_wire_target_sourced_from_main(): void {
		$policy = extrachill_network_get_term_policy();

		$this->assertContains( 'artist', $policy['targets']['wire']['festival_wire'] );
		$this->assertSame( array( 'main' ), $policy['sources']['artist'] );
	}

	public function test_artist_archives_only_show_festival_wire_posts(): void {
		$this->assertContains( 'artist', get_object_taxonomies( 'festival_wire' ) );
		$artist  = self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) );
		$wire_id = self::factory()->post->create( array( 'post_type' => 'festival_wire' ) );
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $wire_id, array( $artist->term_id ), 'artist' );
		wp_set_object_terms( $post_id, array( $artist->term_id ), 'artist' );
		self::factory()->post->create( array( 'post_type' => 'festival_wire' ) );

		$this->go_to( get_term_link( $artist ) );

		$this->assertTrue( is_tax( 'artist' ) );
		$this->assertSame( array( $wire_id ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_single_wire_bridge_passes_artist_to_the_shared_renderer(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'festival_wire' ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular( 'festival_wire' ) );

		$taxonomies = array();
		$collect    = static function ( $terms, $term_post_id, $taxonomy ) use ( $post_id, &$taxonomies ) {
			if ( $post_id === $term_post_id ) {
				$taxonomies[] = $taxonomy;
				// Exercise the renderer's inputs without resolving any remote links.
				return array();
			}
			return $terms;
		};
		add_filter( 'get_the_terms', $collect, 10, 3 );
		try {
			ec_wire_network_bridge();
		} finally {
			remove_filter( 'get_the_terms', $collect, 10 );
		}

		$this->assertContains( 'artist', $taxonomies );
	}
}
