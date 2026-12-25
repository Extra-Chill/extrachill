<?php
/**
 * Badge term selection honors stored term order (extrachill#1685).
 *
 * The artist taxonomy is sort-enabled, so core stores each post's term_order and an event's
 * headliners lead its badges. Terms without a stored order are picked by post count, then name.
 *
 * @package ExtraChill
 */

final class TaxonomyBadgeOrderTest extends WP_UnitTestCase {

	/** Post counts, before the post under test adds one to each. */
	private const LINEUP = array(
		'Alpha'   => 1,
		'Bravo'   => 0,
		'Charlie' => 2,
		'Delta'   => 3,
		'Echo'    => 4,
	);

	/** Create a published post with the terms, in order, each already used by a number of other posts. */
	private function post_with_terms( string $taxonomy, array $counts ): int {
		$others = self::factory()->post->create_many( max( $counts ) );
		$terms  = array();
		foreach ( $counts as $name => $count ) {
			$term_id = self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
				)
			);
			foreach ( array_slice( $others, 0, $count ) as $other ) {
				wp_set_object_terms( $other, $term_id, $taxonomy, true );
			}
			$terms[] = $term_id;
		}
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, $terms, $taxonomy );
		foreach ( array_values( $counts ) as $index => $count ) {
			$this->assertSame( $count + 1, get_term( $terms[ $index ] )->count );
		}
		return $post_id;
	}

	/** Store term_order for one artist, or for all of the post's terms. */
	private function store_order( int $post_id, int $order, string $artist = '' ): void {
		global $wpdb;
		$where = array( 'object_id' => $post_id );
		if ( '' !== $artist ) {
			$where['term_taxonomy_id'] = get_term_by( 'name', $artist, 'artist' )->term_taxonomy_id;
		}
		$wpdb->update( $wpdb->term_relationships, array( 'term_order' => $order ), $where );
	}

	private function badges( int $post_id, string $taxonomy ): array {
		return array_values( wp_list_pluck( wp_list_filter( extrachill_collect_taxonomy_badges( $post_id ), array( 'taxonomy' => $taxonomy ) ), 'name' ) );
	}

	public function test_stored_order_leads_even_when_later_terms_have_higher_counts(): void {
		$this->assertTrue( get_taxonomy( 'artist' )->sort );
		$post_id = $this->post_with_terms( 'artist', self::LINEUP );

		$this->assertSame( array( 1, 2, 3, 4, 5 ), array_values( extrachill_get_object_term_orders( $post_id, 'artist' ) ) );
		$this->assertSame( array( 'Alpha', 'Bravo', 'Charlie' ), $this->badges( $post_id, 'artist' ) );
	}

	public function test_no_stored_order_selects_top_terms_by_count(): void {
		$this->assertEmpty( get_taxonomy( 'post_tag' )->sort );

		$this->assertSame( array( 'Echo', 'Delta', 'Charlie' ), $this->badges( $this->post_with_terms( 'post_tag', self::LINEUP ), 'post_tag' ) );
	}

	public function test_legacy_zero_term_order_falls_back_to_count(): void {
		$post_id = $this->post_with_terms( 'artist', self::LINEUP );
		$this->store_order( $post_id, 0 );

		$this->assertSame( array( 0, 0, 0, 0, 0 ), array_values( extrachill_get_object_term_orders( $post_id, 'artist' ) ) );
		$this->assertSame( array( 'Echo', 'Delta', 'Charlie' ), $this->badges( $post_id, 'artist' ) );
	}

	public function test_ordered_terms_lead_and_unordered_follow_by_count(): void {
		$post_id = $this->post_with_terms( 'artist', self::LINEUP );
		$this->store_order( $post_id, 0 );
		$this->store_order( $post_id, 1, 'Bravo' );

		$this->assertSame( array( 'Bravo', 'Echo', 'Delta' ), $this->badges( $post_id, 'artist' ) );
	}

	public function test_equal_counts_break_ties_by_name(): void {
		$post_id = $this->post_with_terms( 'post_tag', array_fill_keys( array( 'Zulu', 'Yankee', 'Xray', 'Whiskey' ), 2 ) );
		// Core returns terms by name; hand them over in the opposite order.
		add_filter( 'get_the_terms', 'array_reverse' );

		$this->assertSame( array( 'Whiskey', 'Xray', 'Yankee' ), $this->badges( $post_id, 'post_tag' ) );
	}
}
