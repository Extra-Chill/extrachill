<?php
/**
 * "Claim this artist" on single event pages (extrachill#2497).
 *
 * Guards the event-page renderer: one CTA per claimable linked artist,
 * nothing for bound or unreadable terms or non-event posts, unique root ids
 * so several artists can share a page, identical markup for every visitor
 * (event pages are page-cached), and theme-only classes.
 *
 * Pure PHP with file-level WordPress doubles; runs on the host.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone harness defines WordPress doubles before the test class.

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Core/Stubs/class-wpterm.php';

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['event_artist_claim']['user'] ?? 0 ); }
}
if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post_id ) { return $GLOBALS['event_artist_claim']['post_types'][ $post_id ] ?? false; }
}
if ( ! function_exists( 'get_the_terms' ) ) {
	function get_the_terms( $post_id, $taxonomy ) { return $GLOBALS['event_artist_claim']['terms'][ $post_id ][ $taxonomy ] ?? false; }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) { return 'https://events.example' . $path; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { return 'https://events.example/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term ) { return 'https://events.example/artist/' . $term->slug . '/'; }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) { echo htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle ) { $GLOBALS['event_artist_claim']['scripts'][] = $handle; }
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) { $GLOBALS['event_artist_claim']['localized'][ $name ] = $data; }
}
if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
	function ec_artist_claim_term_state( $term_id ) {
		if ( in_array( $term_id, $GLOBALS['event_artist_claim']['unreadable'] ?? array(), true ) ) {
			return new WP_Error( 'artist_claim_state_unavailable', 'Artist site down.' );
		}
		return array(
			'canonical_term_id' => 0,
			'artist_id'         => (int) ( $GLOBALS['event_artist_claim']['bound'][ $term_id ] ?? 0 ),
		);
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/single-event/artist-claim.php';

/** @covers ::extrachill_events_render_event_artist_claims */
final class EventArtistClaimTest extends TestCase {

	/**
	 * Theme classes the CTA may use, pinned from themes/extrachill/style.css
	 * (mirrors ArtistClaimCtaTest).
	 *
	 * @var string[]
	 */
	private const PINNED_THEME_CLASSES = array(
		'button-1',
		'button-2',
		'button-3',
		'button-primary',
		'button-secondary',
		'button-tertiary',
		'button-small',
		'notice',
		'notice-info',
		'notice-success',
		'notice-error',
	);

	private const EVENT_ID = 713065;

	protected function setUp(): void {
		$GLOBALS['event_artist_claim'] = array(
			'user'       => 0,
			'post_types' => array(
				self::EVENT_ID => 'data_machine_events',
				99             => 'post',
			),
			'terms'      => array(),
			'bound'      => array(),
			'unreadable' => array(),
			'scripts'    => array(),
			'localized'  => array(),
		);
	}

	private function term( int $id, string $name, string $taxonomy = 'artist' ): WP_Term {
		return new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => strtolower( $name ),
				'taxonomy' => $taxonomy,
			)
		);
	}

	private function link_artists( int $post_id, array $terms ): void {
		$GLOBALS['event_artist_claim']['terms'][ $post_id ]['artist'] = $terms;
	}

	private function render( int $post_id = self::EVENT_ID, int $user_id = 0 ): string {
		$GLOBALS['event_artist_claim']['user'] = $user_id;
		ob_start();
		extrachill_events_render_event_artist_claims( $post_id, '', 'upcoming' );
		return (string) ob_get_clean();
	}

	public function test_renders_one_cta_per_claimable_artist_with_unique_ids(): void {
		$this->link_artists( self::EVENT_ID, array( $this->term( 116740, 'hiiiHarmony' ), $this->term( 200, 'Opener' ) ) );
		$html = $this->render();

		$this->assertSame( 2, substr_count( $html, 'data-artist-claim ' ) );
		$this->assertStringContainsString( 'Are you hiiiHarmony? Claim this artist', $html );
		$this->assertStringContainsString( 'Are you Opener? Claim this artist', $html );
		$this->assertStringContainsString( 'id="artist-claim-116740"', $html );
		$this->assertStringContainsString( 'id="artist-claim-200"', $html );
		$this->assertStringNotContainsString( 'id="artist-claim"', $html, 'The bare anchor id belongs to the artist page.' );

		preg_match_all( '/\bid="([^"]+)"/', $html, $ids );
		$this->assertSame( $ids[1], array_values( array_unique( $ids[1] ) ), 'Every id on the event page is unique.' );

		$this->assertSame( 2, substr_count( $html, 'name="source" value="event"' ) );
		$this->assertStringContainsString( 'name="artist_term_id" value="116740"', $html );
		$this->assertSame( array( 'extrachill-events-artist-claim' ), $GLOBALS['event_artist_claim']['scripts'], 'The claim script is enqueued once.' );
	}

	public function test_markup_is_identical_for_every_visitor(): void {
		$this->link_artists( self::EVENT_ID, array( $this->term( 116740, 'hiiiHarmony' ) ) );
		$anonymous = $this->render( self::EVENT_ID, 0 );
		$member    = $this->render( self::EVENT_ID, 42 );

		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $member, 'Cached event pages must not vary by visitor.' );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
	}

	public function test_skips_bound_unreadable_and_foreign_terms(): void {
		$GLOBALS['event_artist_claim']['bound'][300]  = 77;
		$GLOBALS['event_artist_claim']['unreadable'] = array( 400 );
		$this->link_artists(
			self::EVENT_ID,
			array(
				$this->term( 300, 'Claimed' ),
				$this->term( 400, 'Unreadable' ),
				$this->term( 116739, 'Carousel', 'venue' ),
				$this->term( 116740, 'hiiiHarmony' ),
			)
		);
		$html = $this->render();

		$this->assertSame( 1, substr_count( $html, 'data-artist-claim ' ) );
		$this->assertStringContainsString( 'id="artist-claim-116740"', $html );
		$this->assertStringNotContainsString( 'Claimed', $html );
		$this->assertStringNotContainsString( 'Unreadable', $html );
		$this->assertStringNotContainsString( 'Carousel', $html );
	}

	public function test_renders_nothing_when_no_artist_is_claimable(): void {
		$GLOBALS['event_artist_claim']['bound'][300] = 77;
		$this->link_artists( self::EVENT_ID, array( $this->term( 300, 'Claimed' ) ) );

		$this->assertSame( '', $this->render() );
		$this->assertSame( array(), $GLOBALS['event_artist_claim']['scripts'], 'No CTA, no script.' );
	}

	public function test_renders_nothing_for_non_event_posts_or_events_without_artists(): void {
		$this->link_artists( 99, array( $this->term( 116740, 'hiiiHarmony' ) ) );
		$this->assertSame( '', $this->render( 99 ), 'Only event posts get the CTA.' );
		$this->assertSame( '', $this->render( 0 ) );
		$this->assertSame( '', $this->render( self::EVENT_ID ), 'An event without artist terms renders nothing.' );
	}

	public function test_lineup_is_capped(): void {
		$terms = array();
		for ( $i = 1; $i <= EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT + 3; $i++ ) {
			$terms[] = $this->term( 1000 + $i, 'Act' . $i );
		}
		$this->link_artists( self::EVENT_ID, $terms );

		$this->assertSame( EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT, substr_count( $this->render(), 'data-artist-claim ' ) );
	}

	public function test_hooks_the_event_action_buttons_ahead_of_later_modules(): void {
		$registered = $GLOBALS['ec_test_filters']['data_machine_events_action_buttons'][20] ?? array();
		$callbacks  = array_column( $registered, 0 );

		$this->assertContains( 'extrachill_events_render_event_artist_claims', $callbacks );
	}

	public function test_cta_uses_only_theme_design_system_classes(): void {
		$this->link_artists( self::EVENT_ID, array( $this->term( 116740, 'hiiiHarmony' ) ) );
		$html = $this->render();
		preg_match_all( '/class="([^"]+)"/', $html, $matches );
		$used = array();
		foreach ( $matches[1] as $attr ) {
			$used = array_merge( $used, preg_split( '/\s+/', trim( $attr ) ) );
		}
		$used = array_values( array_unique( array_filter( $used ) ) );

		$this->assertNotEmpty( $used );
		$this->assertSame( array(), array_values( array_diff( $used, $this->theme_vocabulary() ) ), 'The event CTA uses classes the extrachill theme does not define.' );
	}

	/**
	 * Classes the theme stylesheet defines, or the pinned copy without the theme.
	 *
	 * @return string[]
	 */
	private function theme_vocabulary(): array {
		$stylesheet = dirname( EXTRACHILL_EVENTS_PLUGIN_DIR, 2 ) . '/themes/extrachill/style.css';
		if ( ! is_readable( $stylesheet ) ) {
			return self::PINNED_THEME_CLASSES;
		}
		preg_match_all( '/\.([a-z][a-z0-9_-]*)/i', (string) file_get_contents( $stylesheet ), $matches );
		$defined = array_values( array_unique( $matches[1] ) );
		foreach ( self::PINNED_THEME_CLASSES as $class ) {
			$this->assertContains( $class, $defined, "Pinned class .{$class} is no longer defined by the theme." );
		}
		return $defined;
	}
}
