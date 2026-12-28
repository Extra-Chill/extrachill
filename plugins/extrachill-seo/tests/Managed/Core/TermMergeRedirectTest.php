<?php
/**
 * Data Machine merge redirects with real taxonomy archives.
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\extrachill_seo_add_redirect;
use function ExtraChill\SEO\Core\extrachill_seo_get_redirect_by_url;
use function ExtraChill\SEO\Core\extrachill_seo_redirects_create_table;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class TermMergeRedirectTest extends SeoTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		extrachill_seo_redirects_create_table();
	}

	/** Set up the taxonomy rewrite after enabling pretty permalinks. */
	private function use_events_archives(): void {
		$this->use_site( 'events' );
		$this->use_pretty_permalinks();
		register_taxonomy( 'merge_artist', 'post', array( 'public' => true ) );
	}

	public function test_merge_creates_local_redirect_and_flattens_inbound_rules(): void {
		$this->use_events_archives();
		$source  = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist', 'slug' => 'merge-source' ) );
		$target  = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist', 'slug' => 'merge-target' ) );
		$old_url = get_term_link( $source );
		$new_url = get_term_link( $target );
		$path    = wp_parse_url( $old_url, PHP_URL_PATH );

		$this->assertGreaterThan( 0, extrachill_seo_add_redirect( '/absolute-inbound', $old_url ) );
		$this->assertGreaterThan( 0, extrachill_seo_add_redirect( '/relative-inbound', $path, 302 ) );
		$this->assertTrue( wp_delete_term( $source->term_id, $source->taxonomy ) );
		do_action( 'datamachine_term_merged', $source, $target, $old_url );

		$rule = extrachill_seo_get_redirect_by_url( $path );
		$this->assertSame( $new_url, $rule->to_url );
		$this->assertSame( 301, (int) $rule->status_code );
		$this->assertSame( $new_url, extrachill_seo_get_redirect_by_url( '/absolute-inbound' )->to_url );
		$this->assertSame( $new_url, extrachill_seo_get_redirect_by_url( '/relative-inbound' )->to_url );
		$this->assertSame( 302, (int) extrachill_seo_get_redirect_by_url( '/relative-inbound' )->status_code );

		$this->use_site( 'main' );
		$this->assertNull( extrachill_seo_get_redirect_by_url( $path ) );
		$this->assertSame( $path, extrachill_seo_get_redirect_by_url( '/relative-inbound' )->to_url );
		$this->assertFalse( extrachill_seo_url_has_active_redirect( $path ) );
		$this->assertTrue( extrachill_seo_url_has_active_redirect( $old_url ) );

		$this->use_events_archives();
		$final     = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist', 'slug' => 'merge-final' ) );
		$final_url = get_term_link( $final );
		$this->assertTrue( wp_delete_term( $target->term_id, $target->taxonomy ) );
		do_action( 'datamachine_term_merged', $target, $final, $new_url );
		$this->assertSame( $final_url, extrachill_seo_get_redirect_by_url( $path )->to_url );
		$this->assertSame( $final_url, extrachill_seo_get_redirect_by_url( '/absolute-inbound' )->to_url );
		$this->assertSame( $final_url, extrachill_seo_get_redirect_by_url( '/relative-inbound' )->to_url );
	}

	public function test_merge_overrides_legacy_rule_locally_and_updates_scoped_rule_in_place(): void {
		$this->use_events_archives();
		$source = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist' ) );
		$target = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist' ) );
		$final  = self::factory()->term->create_and_get( array( 'taxonomy' => 'merge_artist' ) );
		$url    = get_term_link( $source );
		$path   = wp_parse_url( $url, PHP_URL_PATH );

		$this->assertGreaterThan( 0, extrachill_seo_add_redirect( $path, '/legacy-destination', 302 ) );
		do_action( 'datamachine_term_merged', $source, $target, $url );
		$rule = extrachill_seo_get_redirect_by_url( $path );
		$this->assertSame( get_term_link( $target ), $rule->to_url );
		do_action( 'datamachine_term_merged', $source, $final, $url );
		$updated = extrachill_seo_get_redirect_by_url( $path );
		$this->assertSame( $rule->id, $updated->id );
		$this->assertSame( get_term_link( $final ), $updated->to_url );

		$this->use_site( 'main' );
		$this->assertSame( '/legacy-destination', extrachill_seo_get_redirect_by_url( $path )->to_url );
	}
}
