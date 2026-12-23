<?php
/**
 * Sparse term rule shared by robots meta and the core taxonomy sitemaps.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;
use WP_Sitemaps_Taxonomies;
use WP_Term;

use function ExtraChill\SEO\Core\ec_seo_is_sparse_term;
use function ExtraChill\SEO\Core\ec_seo_sitemap_exclude_sparse_terms;
use function ExtraChill\SEO\Core\ec_seo_sitemap_min_count_clause;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class SparseTermsTest extends SeoTestCase {

	/** An events-site term with this many published events. */
	private function term( string $taxonomy, int $count ): WP_Term {
		if ( ec_get_blog_id( 'events' ) !== get_current_blog_id() ) {
			$this->use_site( 'events' );
		}
		register_taxonomy_for_object_type( $taxonomy, 'data_machine_events' );
		$term_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
		for ( $i = 0; $i < $count; ++$i ) {
			wp_set_object_terms( $this->create_event( self::relative( '+1 day' ) ), $term_id, $taxonomy );
		}
		$term = get_term( $term_id, $taxonomy );
		$this->assertSame( $count, $term->count );
		return $term;
	}

	public function test_terms_under_two_posts_are_sparse(): void {
		$this->assertTrue( ec_seo_is_sparse_term( $this->term( 'venue', 0 ) ) );
		$this->assertTrue( ec_seo_is_sparse_term( $this->term( 'artist', 1 ) ) );
		$this->assertFalse( ec_seo_is_sparse_term( $this->term( 'venue', 2 ) ) );
	}

	public function test_festival_hubs_are_never_sparse(): void {
		$this->assertFalse( ec_seo_is_sparse_term( $this->term( 'festival', 0 ) ) );
	}

	/**
	 * Count `terms_clauses` registrations of the sitemap minimum-count callback.
	 */
	private function clause_registrations(): int {
		$callbacks = array_merge( array(), ...array_values( $GLOBALS['wp_filter']['terms_clauses']->callbacks ?? array() ) );
		return count( array_keys( array_column( $callbacks, 'function' ), 'ExtraChill\\SEO\\Core\\ec_seo_sitemap_min_count_clause', true ) );
	}

	/**
	 * Loading the module must not hook `terms_clauses` request-wide.
	 *
	 * A global `terms_clauses` callback disables data-machine-events' grouped
	 * filter-count SQL and forced past-event archives onto an unbounded
	 * fallback that exhausted memory.
	 */
	public function test_terms_clauses_not_hooked_until_sitemap_query(): void {
		$this->assertSame( 0, $this->clause_registrations() );

		ec_seo_sitemap_exclude_sparse_terms( array( 'taxonomy' => 'festival' ), 'festival' );
		$this->assertSame( 0, $this->clause_registrations(), 'Exempt taxonomies need no clause.' );

		ec_seo_sitemap_exclude_sparse_terms( array( 'taxonomy' => 'venue' ), 'venue' );
		ec_seo_sitemap_exclude_sparse_terms( array( 'taxonomy' => 'artist' ), 'artist' );
		$this->assertSame( 1, $this->clause_registrations(), 'Clause registers once per request.' );
	}

	public function test_sitemap_args_carry_minimum_count(): void {
		$args = ec_seo_sitemap_exclude_sparse_terms( array( 'taxonomy' => 'venue' ), 'venue' );
		$this->assertSame( 2, $args['ec_seo_min_count'] );
	}

	public function test_festival_sitemap_args_untouched(): void {
		$args = array( 'taxonomy' => 'festival' );
		$this->assertSame( $args, ec_seo_sitemap_exclude_sparse_terms( $args, 'festival' ) );
	}

	public function test_clause_added_only_for_flagged_queries(): void {
		$clauses = array( 'where' => "tt.taxonomy IN ('venue')" );

		$this->assertSame( $clauses, ec_seo_sitemap_min_count_clause( $clauses, array( 'venue' ), array( 'taxonomy' => 'venue' ) ) );
		$this->assertSame(
			"tt.taxonomy IN ('venue') AND tt.count >= 2",
			ec_seo_sitemap_min_count_clause( $clauses, array( 'venue' ), array( 'ec_seo_min_count' => 2 ) )['where']
		);
		$this->assertSame(
			'tt.count >= 2',
			ec_seo_sitemap_min_count_clause( array( 'where' => '' ), array( 'venue' ), array( 'ec_seo_min_count' => 2 ) )['where']
		);
	}

	public function test_core_sitemap_lists_only_terms_above_the_minimum(): void {
		$sparse  = $this->term( 'venue', 1 );
		$indexed = $this->term( 'venue', 2 );

		$urls = array_column( ( new WP_Sitemaps_Taxonomies() )->get_url_list( 1, 'venue' ), 'loc' );

		$this->assertContains( get_term_link( $indexed ), $urls );
		$this->assertNotContains( get_term_link( $sparse ), $urls );
	}
}
