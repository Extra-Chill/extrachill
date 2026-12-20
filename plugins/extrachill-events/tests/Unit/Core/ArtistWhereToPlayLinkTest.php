<?php
/**
 * "Where should you play next?" links from artist surfaces (extrachill#2332).
 *
 * Guards:
 * - the URL builder (slug + city encoding, omitted city, network site URL);
 * - lookup param handling on /where-to-play/ (both run, one prefills) and
 *   the display name shown after a successful lookup;
 * - home-city resolution: most frequent event city, profile fallback, cache;
 * - archive markup for claimed and unclaimed artists, identical for every
 *   visitor, plus the hidden claim-confirmation next step;
 * - the CTA id / surface enum and theme design-system classes.
 *
 * Pure PHP with file-level WordPress doubles; runs on the host.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Security.EscapeOutput.OutputNotEscaped, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Standalone harness defines WordPress doubles before the test class and reads local sources.

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/class-wpterm.php';
require_once __DIR__ . '/Stubs/class-wpquery.php';

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['wtp_link_user'] ?? 0 ); }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://local.example' . $path; }
}
if ( ! function_exists( 'ec_get_site_url' ) ) {
	function ec_get_site_url( $key ) {
		return 'events' === $key ? ( $GLOBALS['wtp_link_events_url'] ?? null ) : null; }
}
if ( ! function_exists( 'ec_get_blog_id' ) ) {
	function ec_get_blog_id( $key ) {
		return 'artist' === $key ? 4 : 7; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://events.example/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value; }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle ) {
		$GLOBALS['wtp_link_scripts'][] = $handle; }
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) {
		$GLOBALS['wtp_link_localized'][ $name ] = $data; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['wtp_link_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['wtp_link_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_ancestors' ) ) {
	function get_ancestors( $term_id, $taxonomy = '', $type = '' ) {
		$ancestors = array();
		$terms     = $GLOBALS['wtp_link_locations'] ?? array();
		$parent    = (int) ( $terms[ $term_id ]['parent'] ?? 0 );
		while ( $parent > 0 ) {
			$ancestors[] = $parent;
			$parent      = (int) ( $terms[ $parent ]['parent'] ?? 0 );
		}
		return $ancestors;
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$row = $GLOBALS['wtp_link_locations'][ (int) $term_id ] ?? null;
		if ( null === $row ) {
			return null;
		}
		return new WP_Term(
			(object) array(
				'term_id'  => (int) $term_id,
				'name'     => $row['name'],
				'slug'     => strtolower( str_replace( ' ', '-', $row['name'] ) ),
				'parent'   => (int) $row['parent'],
				'taxonomy' => 'location',
			)
		);
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( $GLOBALS['wtp_link_locations'] ?? array() as $id => $row ) {
			if ( strtolower( str_replace( ' ', '-', $row['name'] ) ) === $value ) {
				return get_term( $id, $taxonomy );
			}
		}
		return false;
	}
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		$GLOBALS['wtp_link_blog'] = (int) $blog_id; }
}
if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['wtp_link_blog'] = 7; }
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		return 4 === ( $GLOBALS['wtp_link_blog'] ?? 7 ) ? ( $GLOBALS['wtp_link_profile_meta'][ $post_id ][ $key ] ?? '' ) : '';
	}
}
if ( ! function_exists( 'extrachill_events_get_state_abbreviation_map' ) ) {
	function extrachill_events_get_state_abbreviation_map() {
		return array(
			'SC' => 'South Carolina',
			'TX' => 'Texas',
		);
	}
}
if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
	function ec_artist_claim_term_state( $term_id ) {
		return array(
			'canonical_term_id' => 0,
			'artist_id'         => (int) ( $GLOBALS['wtp_link_bound'][ $term_id ] ?? 0 ),
		);
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'get_query_var' ) ) {
	/**
	 * Mirror WordPress's delegation to the global query.
	 *
	 * @param string $name Query variable name.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	function get_query_var( $name, $default = '' ) {
		global $wp_query;
		return $wp_query->get( $name, $default );
	}
}
if ( ! function_exists( 'ec_is_events_site' ) ) {
	function ec_is_events_site() {
		return $GLOBALS['wtp_link_events_site'] ?? true; }
}
// Artist platform manager URLs (inc/artist-manager/manager-links.php), loaded network-wide.
if ( ! function_exists( 'extrachill_artist_platform_manager_url' ) ) {
	function extrachill_artist_platform_manager_url( $artist_id = 0, $tab = '' ) {
		$args = array_filter(
			array(
				'artist_id' => $artist_id > 0 ? (int) $artist_id : null,
				'tab'       => '' !== $tab ? $tab : null,
			)
		);
		return 'https://artist.extrachill.com/manage-artist/' . ( $args ? '?' . http_build_query( $args ) : '' );
	}
}
if ( ! function_exists( 'extrachill_artist_platform_manager_url_for_events_term' ) ) {
	function extrachill_artist_platform_manager_url_for_events_term( $term_id, $tab = '' ) {
		$profile = (int) ( $GLOBALS['wtp_link_bound'][ $term_id ] ?? 0 );
		return $profile > 0 ? extrachill_artist_platform_manager_url( $profile, $tab ) : '';
	}
}

if ( ! function_exists( 'ec_with_blog' ) ) {
	function ec_with_blog( int $blog_id, callable $callback ) {
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
}
require_once dirname( __DIR__, 4 ) . '/extrachill-artist-platform/contract.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/artist-claim-cta.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/artist-where-to-play-link.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/artist-manage-link.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/router-pages.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/where-to-play-crawl-guard.php';

/** @covers ::extrachill_events_where_to_play_url */
final class ArtistWhereToPlayLinkTest extends TestCase {

	/**
	 * Theme classes the link may use, pinned from themes/extrachill/style.css.
	 *
	 * @var string[]
	 */
	private const THEME_CLASSES = array(
		'button-3',
		'button-small',
	);

	/** @var mixed */
	private $previous_wpdb;

	/** @var array Snapshot of the query global, if set. */
	private array $previous_query;

	/** @var object $wpdb double. */
	private $wpdb;

	protected function setUp(): void {
		$this->previous_wpdb              = $GLOBALS['wpdb'] ?? null;
		$this->wpdb                       = new class() {
			/** @var string */
			public $term_relationships = 'wp_term_relationships';
			/** @var string */
			public $term_taxonomy = 'wp_term_taxonomy';
			/** @var string */
			public $posts = 'wp_posts';
			/** @var array Seeded rows. */
			public $rows = array();
			/** @var array Recorded prepare() calls. */
			public $queries = array();

			/**
			 * Record a prepared read.
			 *
			 * @param string $sql  SQL.
			 * @param mixed  ...$args Bound values.
			 */
			public function prepare( $sql, ...$args ) {
				$this->queries[] = array( $sql, $args );
				return $sql;
			}

			/**
			 * Return the seeded rows.
			 *
			 * @param string $sql SQL.
			 */
			public function get_results( $sql ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors wpdb.
				return $this->rows;
			}
		};
		$GLOBALS['wpdb']                  = $this->wpdb;
		$GLOBALS['wtp_link_user']         = 0;
		$GLOBALS['wtp_link_events_url']   = 'https://events.extrachill.com';
		$GLOBALS['wtp_link_transients']   = array();
		$GLOBALS['wtp_link_bound']        = array();
		$GLOBALS['wtp_link_profile_meta'] = array();
		$GLOBALS['wtp_link_scripts']      = array();
		$GLOBALS['wtp_link_localized']    = array();
		$GLOBALS['wtp_link_blog']         = 7;
		$this->previous_query            = array_intersect_key( $GLOBALS, array( 'wp_query' => true ) );
		$GLOBALS['wp_query']             = new WP_Query();
		$GLOBALS['wtp_link_events_site']  = true;
		$GLOBALS['wtp_link_locations']    = array(
			1 => array(
				'name'   => 'United States',
				'parent' => 0,
			),
			2 => array(
				'name'   => 'South Carolina',
				'parent' => 1,
			),
			3 => array(
				'name'   => 'Charleston',
				'parent' => 2,
			),
			4 => array(
				'name'   => 'Texas',
				'parent' => 1,
			),
			5 => array(
				'name'   => 'Austin',
				'parent' => 4,
			),
			6 => array(
				'name'   => 'Ontario',
				'parent' => 9,
			),
			7 => array(
				'name'   => 'Toronto',
				'parent' => 6,
			),
			9 => array(
				'name'   => 'Canada',
				'parent' => 0,
			),
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		if ( array_key_exists( 'wp_query', $this->previous_query ) ) {
			$GLOBALS['wp_query'] = $this->previous_query['wp_query'];
		} else {
			unset( $GLOBALS['wp_query'] );
		}
	}

	private function term( int $id = 314, string $name = 'Jabbawockeez', string $slug = 'jabbawockeez' ): WP_Term {
		return new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => $slug,
				'taxonomy' => 'artist',
			)
		);
	}

	private function render_as( int $user_id, $term ): string {
		$GLOBALS['wtp_link_user'] = $user_id;
		ob_start();
		extrachill_events_render_artist_claim_cta( $term );
		extrachill_events_render_artist_where_to_play_link( $term );
		return (string) ob_get_clean();
	}

	public function test_url_encodes_slug_and_city(): void {
		$this->assertSame(
			'https://events.extrachill.com/where-to-play/?artist=the-band&city=Charleston%2C%20SC',
			extrachill_events_where_to_play_url( 'the-band', 'Charleston, SC' )
		);
		$this->assertSame(
			'https://events.extrachill.com/where-to-play/?artist=a-b&city=Winston-Salem%2C%20NC%20%26%20more',
			extrachill_events_where_to_play_url( 'a-b', 'Winston-Salem, NC & more' )
		);
	}

	public function test_url_omits_unknown_city(): void {
		$this->assertSame( 'https://events.extrachill.com/where-to-play/?artist=the-band', extrachill_events_where_to_play_url( 'the-band' ) );
		$this->assertSame( 'https://events.extrachill.com/where-to-play/?artist=the-band', extrachill_events_where_to_play_url( 'the-band', '   ' ) );
	}

	public function test_url_falls_back_to_current_site_without_network_map(): void {
		$GLOBALS['wtp_link_events_url'] = null;
		$this->assertSame( 'https://local.example/where-to-play/?artist=the-band', extrachill_events_where_to_play_url( 'the-band' ) );
	}

	public function test_params_run_only_with_both_values(): void {
		$both = extrachill_events_where_to_play_params(
			array(
				'artist' => 'the-band',
				'city'   => 'Charleston, SC',
			)
		);
		$this->assertSame(
			array(
				'artist' => 'the-band',
				'city'   => 'Charleston, SC',
				'run'    => true,
			),
			$both
		);

		$artist_only = extrachill_events_where_to_play_params( array( 'artist' => 'the-band' ) );
		$this->assertSame( 'the-band', $artist_only['artist'] );
		$this->assertSame( '', $artist_only['city'] );
		$this->assertFalse( $artist_only['run'], 'One param only prefills.' );

		$this->assertFalse( extrachill_events_where_to_play_params( array( 'city' => 'Austin' ) )['run'] );
		$this->assertFalse(
			extrachill_events_where_to_play_params(
				array(
					'artist' => array( 'x' ),
					'city'   => 'Austin',
				)
			)['run'],
			'Array params are ignored.'
		);
	}

	public function test_artist_field_shows_display_name_after_lookup(): void {
		$result = array( 'reference' => array( 'name' => 'The Band' ) );
		$this->assertSame( 'The Band', extrachill_events_where_to_play_artist_field( 'the-band', $result ) );
		$this->assertSame( 'the-band', extrachill_events_where_to_play_artist_field( 'the-band', null ) );
		$this->assertSame( 'the-band', extrachill_events_where_to_play_artist_field( 'the-band', new WP_Error( 'x', 'y' ) ) );
	}

	public function test_template_uses_param_helpers(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/templates/where-to-play.php' );
		$this->assertStringContainsString( 'extrachill_events_where_to_play_params( $_GET )', $source );
		$this->assertStringContainsString( "if ( \$ec_wtp_params['run'] )", $source );
		$this->assertStringContainsString( 'extrachill_events_where_to_play_artist_field(', $source );
	}

	public function test_home_city_is_most_frequent_event_city(): void {
		$this->wpdb->rows = array(
			(object) array(
				'term_id' => 2,
				'shows'   => 9,
			),
			(object) array(
				'term_id' => 5,
				'shows'   => 3,
			),
			(object) array(
				'term_id' => 3,
				'shows'   => 7,
			),
		);

		$this->assertSame( 'Charleston, SC', extrachill_events_artist_home_city( $this->term() ), 'The state term is not a city, so Charleston wins.' );
		$this->assertSame( 314, $this->wpdb->queries[0][1][0] );
	}

	public function test_pick_breaks_ties_by_lower_term_id(): void {
		$is_city = static fn( int $id ): bool => in_array( $id, array( 3, 5 ), true );
		$this->assertSame(
			3,
			extrachill_events_pick_home_city_term(
				array(
					5 => 4,
					3 => 4,
				),
				$is_city
			)
		);
		$this->assertSame( 0, extrachill_events_pick_home_city_term( array( 2 => 4 ), $is_city ) );
		$this->assertSame( 0, extrachill_events_pick_home_city_term( array(), $is_city ) );
	}

	public function test_non_us_city_uses_the_bare_name(): void {
		$this->assertSame( 'Toronto', extrachill_events_location_city_label( 7 ) );
	}

	public function test_home_city_is_cached_per_term(): void {
		$this->wpdb->rows = array(
			(object) array(
				'term_id' => 5,
				'shows'   => 2,
			),
		);
		$this->assertSame( 'Austin, TX', extrachill_events_artist_home_city( $this->term() ) );

		$this->wpdb->rows = array();
		$this->assertSame( 'Austin, TX', extrachill_events_artist_home_city( $this->term() ) );
		$this->assertCount( 1, $this->wpdb->queries, 'A cached city skips the read.' );
		$this->assertSame( array( 'city' => 'Austin, TX' ), $GLOBALS['wtp_link_transients']['ec_artist_home_city_314'] );
	}

	public function test_home_city_falls_back_to_profile_scene_then_omits(): void {
		$GLOBALS['wtp_link_bound'][314]       = 88;
		$GLOBALS['wtp_link_profile_meta'][88] = array( '_local_support_scene' => 'charleston' );
		$GLOBALS['wtp_link_bound'][315]       = 89;
		$GLOBALS['wtp_link_profile_meta'][89] = array( '_local_city' => 'Asheville, NC' );

		$this->assertSame( 'Charleston, SC', extrachill_events_artist_home_city( $this->term() ) );
		$this->assertSame( 'Asheville, NC', extrachill_events_artist_home_city( $this->term( 315, 'Other', 'other' ) ) );
		$this->assertSame( '', extrachill_events_artist_home_city( $this->term( 316, 'Nobody', 'nobody' ) ) );
		$this->assertSame( array( 'city' => '' ), $GLOBALS['wtp_link_transients']['ec_artist_home_city_316'], 'An unknown city is cached too.' );
	}

	public function test_archive_link_renders_for_unclaimed_and_claimed_artists(): void {
		$this->wpdb->rows = array(
			(object) array(
				'term_id' => 3,
				'shows'   => 4,
			),
		);
		$unclaimed        = extrachill_events_artist_where_to_play_markup( $this->term() );
		$this->assertSame(
			'<p><a class="button-3 button-small" href="https://events.extrachill.com/where-to-play/?artist=jabbawockeez&amp;city=Charleston%2C%20SC" rel="nofollow" data-ec-track="where_to_play_link" data-ec-track-placement="events_artist_archive">Where should you play next?</a></p>',
			$unclaimed
		);

		$GLOBALS['wtp_link_bound'][400] = 12;
		$claimed                        = extrachill_events_artist_where_to_play_markup( $this->term( 400, 'Claimed', 'claimed' ) );
		$this->assertStringContainsString( '?artist=claimed', $claimed );
		$this->assertStringContainsString( 'Where should you play next?', $claimed );

		$venue           = $this->term( 5, 'Some Venue', 'some-venue' );
		$venue->taxonomy = 'venue';
		$this->assertSame( '', extrachill_events_artist_where_to_play_markup( $venue ) );
	}

	public function test_archive_markup_is_identical_for_every_visitor(): void {
		$term      = $this->term();
		$anonymous = $this->render_as( 0, $term );
		$member    = $this->render_as( 42, $term );
		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $member );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
	}

	public function test_claim_container_carries_hidden_next_step(): void {
		$markup = extrachill_events_artist_claim_cta_markup( $this->term() );
		$this->assertMatchesRegularExpression( '#<p hidden data-artist-claim-next><a class="button-3 button-small" href="https://events.extrachill.com/where-to-play/\?artist=jabbawockeez" rel="nofollow" data-ec-track="where_to_play_link" data-ec-track-placement="artist_claim_confirmation">Next: find rooms that book acts like you</a></p>\s*</div>#', $markup );

		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-claim.js' );
		$this->assertStringContainsString( "root.querySelector( '[data-artist-claim-next]' )", $js );
		$this->assertMatchesRegularExpression( "/messages\\.submitted[^;]*;\\s*\\/\\/[^\\n]*\\n\\s*const next = root\\.querySelector\\( '\\[data-artist-claim-next\\]' \\);\\s*if \\( next \\) \\{\\s*next\\.hidden = false;/", $js, 'The link is revealed only after a submitted claim.' );
	}

	public function test_artist_surface_links_carry_nofollow(): void {
		$archive = extrachill_events_artist_where_to_play_markup( $this->term() );
		$this->assertMatchesRegularExpression( '#<a [^>]*href="https://events\.extrachill\.com/where-to-play/\?[^"]*"[^>]* rel="nofollow"#', $archive );

		$claim = extrachill_events_artist_claim_next_step_markup( $this->term() );
		$this->assertStringContainsString( ' rel="nofollow" ', $claim );

		foreach ( EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES as $surface ) {
			$this->assertStringContainsString( ' rel="nofollow" ', extrachill_events_where_to_play_link( 'https://events.example/where-to-play/?artist=a&city=b', $surface, 'x' ), $surface );
		}
	}

	public function test_robots_txt_disallows_the_lookup_on_the_events_site(): void {
		$paths = apply_filters( 'extrachill_seo_robots_extra_disallow_paths', array( '/example/' ) );
		$this->assertSame( array( '/example/', '/where-to-play', '/where-to-play/', '/where-to-play?', '/where-to-play/?' ), $paths );

		$GLOBALS['wtp_link_events_site'] = false;
		$this->assertSame( array(), extrachill_events_where_to_play_robots_disallow( array() ), 'Other network sites are untouched.' );
	}

	public function test_robots_txt_output_contains_the_disallow_lines(): void {
		$seo = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR ) . '/extrachill-seo/inc/core/robots-txt.php';
		$this->assertFileExists( $seo );
		$source = (string) file_get_contents( $seo );
		$this->assertStringContainsString( "apply_filters( 'extrachill_seo_robots_extra_disallow_paths', array() )", $source );
		$this->assertStringContainsString( '$extra_rules .= "Disallow: {$path}\n";', $source );

		$lines = '';
		foreach ( extrachill_events_where_to_play_robots_disallow( array() ) as $path ) {
			$lines .= "Disallow: {$path}\n";
		}
		$this->assertStringContainsString( "Disallow: /where-to-play\nDisallow: /where-to-play/\n", $lines );
	}

	public function test_lookup_page_sends_noindex_nofollow(): void {
		$GLOBALS['wp_query']->query_vars['ec_events_router'] = 'where-to-play';

		$robots = apply_filters(
			'wp_robots',
			array(
				'index'             => true,
				'follow'            => true,
				'max-image-preview' => 'large',
			)
		);
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertArrayNotHasKey( 'index', $robots );
		$this->assertArrayNotHasKey( 'follow', $robots );

		$this->assertTrue( extrachill_events_where_to_play_wp_robots( array() )['noindex'], 'Noindex does not depend on the query args.' );

		$GLOBALS['wp_query']->query_vars['ec_events_router'] = 'all';
		$this->assertSame( array( 'max-image-preview' => 'large' ), extrachill_events_where_to_play_wp_robots( array( 'max-image-preview' => 'large' ) ), 'Other pages are untouched.' );
	}

	public function test_robots_are_unchanged_before_main_query_exists(): void {
		unset( $GLOBALS['wp_query'] );
		$robots = array( 'max-image-preview' => 'large' );

		$this->assertSame( $robots, extrachill_events_where_to_play_wp_robots( $robots ) );
		$this->assertFalse( extrachill_events_is_all_events_page() );
		$this->assertFalse( extrachill_events_is_venue_settings_page() );
		$this->assertFalse( extrachill_events_is_router_page() );
	}

	public function test_crawl_guard_is_loaded_and_sends_a_robots_header(): void {
		$provider = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Providers/PublicExperienceProvider.php' );
		$this->assertStringContainsString( "inc/core/where-to-play-crawl-guard.php'", $provider );
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/where-to-play-crawl-guard.php' );
		$this->assertStringContainsString( "header( 'X-Robots-Tag: noindex, nofollow', true );", $source );
		$this->assertStringContainsString( "add_action( 'template_redirect', 'extrachill_events_where_to_play_robots_header' );", $source );
	}

	public function test_surface_enum_and_cta_id_are_fixed(): void {
		$this->assertSame( 'where_to_play_link', EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_CTA );
		$this->assertSame( array( 'events_artist_archive', 'artist_claim_confirmation', 'artist_platform_manage' ), EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES );
		$this->assertSame( '', extrachill_events_where_to_play_link( 'https://events.example/where-to-play/', 'homepage', 'x' ) );

		// The analytics registry documents the same id and enum.
		$registry = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR ) . '/extrachill-analytics/inc/core/event-types.php';
		if ( is_readable( $registry ) ) {
			$source = (string) file_get_contents( $registry );
			$this->assertStringContainsString( "EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK      = 'where_to_play_link';", $source );
			foreach ( EXTRACHILL_EVENTS_WHERE_TO_PLAY_LINK_SURFACES as $surface ) {
				$this->assertStringContainsString( "\t'" . $surface . "',", $source );
			}
		}
	}

	public function test_link_is_hooked_after_the_claim_cta(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php' );
		$this->assertStringContainsString( "add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_where_to_play_link', 20 );", $source );
		$provider = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Providers/PublicExperienceProvider.php' );
		$this->assertStringContainsString( "inc/core/artist-where-to-play-link.php'", $provider );
	}

	public function test_copy_has_no_popularity_numbers(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php' );
		$this->assertDoesNotMatchRegularExpression( '/follower|popularity|\bAI\b/i', (string) preg_replace( '#/\*\*.*?\*/#s', '', $source ) );
	}

	public function test_link_uses_only_pinned_theme_classes(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php' );
		preg_match_all( '/\bclass="([^"]*)"/', $source, $matches );
		$classes = array();
		foreach ( $matches[1] as $value ) {
			$classes = array_merge( $classes, preg_split( '/\s+/', trim( $value ) ) );
		}
		$classes = array_values( array_unique( array_filter( $classes ) ) );

		$this->assertNotEmpty( $classes );
		$this->assertSame( array(), array_values( array_diff( $classes, self::THEME_CLASSES ) ) );
		$this->assertNotContains( 'btn', $classes );

		$stylesheet = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR, 2 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $stylesheet ) ) {
			return;
		}
		$css = (string) file_get_contents( $stylesheet );
		foreach ( self::THEME_CLASSES as $class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css, $class . ' is not defined in themes/extrachill/style.css.' );
		}
	}

	/**
	 * Theme classes the owner and claim manager links may use.
	 *
	 * @var string[]
	 */
	private const MANAGE_THEME_CLASSES = array( 'button-2', 'button-small' );

	public function test_owner_link_is_hidden_and_points_at_the_manager_for_the_bound_profile(): void {
		$GLOBALS['wtp_link_bound'][400] = 12;
		$markup                         = extrachill_events_artist_manage_link_markup( $this->term( 400, 'Claimed', 'claimed' ) );

		$this->assertSame(
			'<p hidden data-artist-manage data-permissions-url="https://events.example/wp-json/extrachill/v1/artists/12/permissions" data-nonce-url="https://events.example/wp-admin/admin-ajax.php?action=rest-nonce"><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/?artist_id=12">Manage your profile</a></p>',
			$markup
		);
		$this->assertSame( '', extrachill_events_artist_manage_link_markup( $this->term() ), 'An unclaimed artist has no manager.' );

		$venue           = $this->term( 5, 'Some Venue', 'some-venue' );
		$venue->taxonomy = 'venue';
		$this->assertSame( '', extrachill_events_artist_manage_link_markup( $venue ) );
	}

	public function test_owner_link_markup_is_identical_for_every_visitor(): void {
		$GLOBALS['wtp_link_bound'][400] = 12;
		$term                           = $this->term( 400, 'Claimed', 'claimed' );
		$render                         = static function ( int $user_id ) use ( $term ): string {
			$GLOBALS['wtp_link_user'] = $user_id;
			ob_start();
			extrachill_events_render_artist_manage_link( $term );
			return (string) ob_get_clean();
		};
		$anonymous                      = $render( 0 );
		$manager                        = $render( 42 );

		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $manager, 'Cached artist pages must not vary by visitor.' );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertContains( 'extrachill-events-artist-manage-link', $GLOBALS['wtp_link_scripts'] );
	}

	public function test_owner_link_is_decided_client_side_for_logged_in_managers_only(): void {
		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-manage-link.js' );
		$this->assertStringContainsString( "document.body.classList.contains( 'logged-in' )", $js );
		$this->assertStringContainsString( "'X-WP-Nonce': nonce", $js );
		$this->assertStringContainsString( 'true === body.can_edit', $js );
		$this->assertStringContainsString( 'a[data-ec-track="where_to_play_link"][data-ec-track-placement="events_artist_archive"]', $js, 'Managers swap the public lookup link for the manager link.' );

		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-manage-link.php' );
		$this->assertStringContainsString( "add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_manage_link', 15 );", $source );
		$code = (string) preg_replace( '#/\*\*.*?\*/#s', '', $source );
		$this->assertDoesNotMatchRegularExpression( '/get_current_user_id|is_user_logged_in|wp_create_nonce/', $code, 'The server never reads the visitor.' );
		$provider = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Providers/PublicExperienceProvider.php' );
		$this->assertStringContainsString( "inc/core/artist-manage-link.php'", $provider );
	}

	public function test_claim_confirmation_offers_the_manager_for_approved_claims(): void {
		$markup = extrachill_events_artist_claim_cta_markup( $this->term() );
		$this->assertStringContainsString( '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="https://artist.extrachill.com/manage-artist/">Manage your profile</a></p>', $markup, 'Unbound term: the bare manager.' );

		$GLOBALS['wtp_link_bound'][401] = 13;
		$this->assertStringContainsString( 'href="https://artist.extrachill.com/manage-artist/?artist_id=13"', extrachill_events_artist_claim_manage_step_markup( $this->term( 401, 'Bound', 'bound' ) ) );

		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-claim.js' );
		$this->assertMatchesRegularExpression( "/'approved' === body\\.status \\) \\{\\s*revealManage\\( root, status \\);/", $js );
		$this->assertStringContainsString( "root.querySelector( '[data-artist-claim-manage]' )", $js );
	}

	public function test_manager_links_use_only_pinned_theme_classes(): void {
		$GLOBALS['wtp_link_bound'][400] = 12;
		$html                           = extrachill_events_artist_manage_link_markup( $this->term( 400, 'Claimed', 'claimed' ) )
			. extrachill_events_artist_claim_manage_step_markup( $this->term() );
		preg_match_all( '/\bclass="([^"]*)"/', $html, $matches );
		$classes = array();
		foreach ( $matches[1] as $value ) {
			$classes = array_merge( $classes, preg_split( '/\s+/', trim( $value ) ) );
		}
		$classes = array_values( array_unique( array_filter( $classes ) ) );

		$this->assertSame( self::MANAGE_THEME_CLASSES, $classes );
		$this->assertNotContains( 'btn', $classes );
		$stylesheet = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR, 2 ) . '/themes/extrachill/style.css';
		if ( is_readable( $stylesheet ) ) {
			$css = (string) file_get_contents( $stylesheet );
			foreach ( self::MANAGE_THEME_CLASSES as $class ) {
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css );
			}
		}
	}
}
