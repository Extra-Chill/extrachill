<?php
/**
 * "Claim this artist" CTA on Events artist pages (extrachill#2232).
 *
 * Guards the three properties the CTA depends on:
 * - the markup is byte-identical for logged-in and logged-out visitors,
 *   because logged-out artist pages are page-cached;
 * - auth is decided on click, on the server, and the click is a funnel event;
 * - every class is real extrachill theme design-system vocabulary.
 *
 * Pure PHP with file-level WordPress doubles; runs on the host.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone harness defines WordPress escaping doubles before the test class.

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/class-wpterm.php';

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['artist_claim_cta_user'] ?? 0 ); }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) { return 'https://events.example' . $path; }
}
if ( ! function_exists( 'user_trailingslashit' ) ) {
	function user_trailingslashit( $path ) { return rtrim( (string) $path, '/' ) . '/'; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { return 'https://events.example/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . rawurlencode( (string) $value ); }
}
if ( ! function_exists( 'wp_login_url' ) ) {
	function wp_login_url( $redirect = '' ) { return 'https://events.example/login/?redirect_to=' . rawurlencode( (string) $redirect ); }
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
	function wp_enqueue_script( $handle ) { $GLOBALS['artist_claim_cta_scripts'][] = $handle; }
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) { $GLOBALS['artist_claim_cta_localized'][ $name ] = $data; }
}
if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( $name ) { return isset( $GLOBALS['artist_claim_cta_abilities'][ $name ] ); }
}
if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
	function ec_artist_claim_term_state( $term_id ) {
		return array(
			'canonical_term_id' => 0,
			'artist_id'         => (int) ( $GLOBALS['artist_claim_cta_bound'][ $term_id ] ?? 0 ),
		);
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/artist-claim-cta.php';

/** @covers ::extrachill_events_artist_claim_cta_markup */
final class ArtistClaimCtaTest extends TestCase {

	/**
	 * Theme classes the CTA may use, pinned from themes/extrachill/style.css.
	 *
	 * Used when the theme is not checked out next to the plugin. Adding a class
	 * here should be a deliberate, reviewed decision. `.card` is deliberately
	 * absent: the extrachill theme does not define it.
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
		'button-danger',
		'button-success',
		'button-small',
		'button-medium',
		'button-large',
		'button-block',
		'notice',
		'notice-info',
		'notice-success',
		'notice-error',
	);

	protected function setUp(): void {
		$GLOBALS['artist_claim_cta_user']      = 0;
		$GLOBALS['artist_claim_cta_bound']     = array();
		$GLOBALS['artist_claim_cta_abilities'] = array();
		$GLOBALS['artist_claim_cta_scripts']   = array();
		$GLOBALS['artist_claim_cta_localized'] = array();
	}

	private function term( int $id = 314, string $name = 'Jabbawockeez' ): WP_Term {
		return new WP_Term(
			(object) array(
				'term_id'  => $id,
				'name'     => $name,
				'slug'     => strtolower( $name ),
				'taxonomy' => 'artist',
			)
		);
	}

	private function render_as( int $user_id, $term ): string {
		$GLOBALS['artist_claim_cta_user'] = $user_id;
		ob_start();
		extrachill_events_render_artist_claim_cta( $term );
		return (string) ob_get_clean();
	}

	public function test_markup_is_identical_for_logged_in_and_logged_out_visitors(): void {
		$term      = $this->term();
		$anonymous = $this->render_as( 0, $term );
		$member    = $this->render_as( 42, $term );

		$this->assertNotSame( '', $anonymous );
		$this->assertSame( $anonymous, $member, 'Cached artist pages must not vary by visitor.' );
		$this->assertStringNotContainsString( 'nonce=', $anonymous );
		$this->assertStringNotContainsString( '_wpnonce', $anonymous );
		$this->assertStringContainsString( 'Claim this artist', $anonymous );
		$this->assertStringContainsString( 'name="action" value="extrachill_artist_claim"', $anonymous );
		$this->assertStringContainsString( 'name="artist_term_id" value="314"', $anonymous );
		$this->assertStringContainsString( 'name="source" value="artist"', $anonymous );
		$this->assertStringContainsString( '<div id="artist-claim" ', $anonymous, 'The artist page keeps the #artist-claim return anchor.' );
		$this->assertStringContainsString( 'data-submit-url="https://events.example/wp-json/extrachill/v1/artist-claims"', $anonymous );
		$this->assertMatchesRegularExpression( '/<form hidden data-artist-claim-form>/', $anonymous, 'The claim form stays hidden until a logged-in return opens it.' );
		$this->assertSame( array( 'extrachill-events-artist-claim', 'extrachill-events-artist-claim' ), $GLOBALS['artist_claim_cta_scripts'] );
		$this->assertSame( 'artist_claim', $GLOBALS['artist_claim_cta_localized']['ecArtistClaim']['flag'] );
	}

	public function test_form_and_confirmation_offer_an_instagram_dm(): void {
		$html = html_entity_decode( $this->render_as( 0, $this->term() ), ENT_QUOTES );
		$text = "No website? Send @extrachill a DM on Instagram from your band's account and mention your claim.";

		$this->assertStringContainsString( '(optional, helps us verify you)', $html );
		$this->assertStringContainsString( 'aria-describedby="artist-claim-evidence-314-instagram"', $html );
		$this->assertStringContainsString( '<p id="artist-claim-evidence-314-instagram">' . $text . '</p>', $html );
		$this->assertSame(
			'Claim #%d is pending review by the Extra Chill team. ' . $text,
			$GLOBALS['artist_claim_cta_localized']['ecArtistClaim']['messages']['submitted']
		);
	}

	public function test_claimed_or_foreign_terms_render_nothing(): void {
		$GLOBALS['artist_claim_cta_bound'][314] = 77;
		$this->assertSame( '', $this->render_as( 0, $this->term() ), 'An artist bound to a profile is already claimed.' );

		$venue           = $this->term( 5, 'Some Venue' );
		$venue->taxonomy = 'venue';
		$this->assertSame( '', $this->render_as( 0, $venue ) );
		$this->assertSame( '', $this->render_as( 0, null ) );
	}

	public function test_click_routes_by_auth_state_on_the_server(): void {
		$term   = $this->term();
		$return = 'https://events.example/artist/jabbawockeez/?artist_claim=1#artist-claim';

		$this->assertSame( $return, extrachill_events_artist_claim_destination( $term, 42 ) );
		$this->assertSame(
			'https://events.example/login/?redirect_to=' . rawurlencode( $return ),
			extrachill_events_artist_claim_destination( $term, 0 ),
			'Logged-out visitors log in or register, then return to the claim.'
		);
	}

	public function test_click_is_recorded_as_a_funnel_event(): void {
		$recorder = new class() {
			public $calls = array();
			public function execute( $input ) {
				$this->calls[] = $input;
				return 1;
			}
		};
		$GLOBALS['artist_claim_cta_abilities']['extrachill/track-analytics-event'] = true;
		$GLOBALS['ec_test_ability_resolver']                                         = static function ( $name ) use ( $recorder ) {
			return 'extrachill/track-analytics-event' === $name ? $recorder : null;
		};
		try {
			extrachill_events_track_artist_claim_click( $this->term(), 0 );
			extrachill_events_track_artist_claim_click( $this->term(), 42, 'event' );
			extrachill_events_track_artist_claim_click( $this->term(), 7, 'bogus' );
		} finally {
			unset( $GLOBALS['ec_test_ability_resolver'] );
		}

		$this->assertCount( 3, $recorder->calls );
		$this->assertSame( 'artist_claim_cta_clicked', $recorder->calls[0]['event_type'] );
		$this->assertSame(
			array(
				'user_id'        => 0,
				'artist_term_id' => 314,
				'source'         => 'artist',
			),
			$recorder->calls[0]['event_data']
		);
		$this->assertSame( 42, $recorder->calls[1]['event_data']['user_id'] );
		$this->assertSame( 'event', $recorder->calls[1]['event_data']['source'] );
		$this->assertSame( 'artist', $recorder->calls[2]['event_data']['source'], 'Unknown sources fall back to the artist page.' );
	}

	public function test_event_page_roots_get_per_term_ids(): void {
		$html = extrachill_events_artist_claim_cta_markup( $this->term(), 'event' );

		$this->assertStringContainsString( '<div id="artist-claim-314" ', $html );
		$this->assertStringContainsString( 'name="source" value="event"', $html );
		$this->assertSame( 'artist-claim', extrachill_events_artist_claim_root_id( $this->term(), 'bogus' ) );
	}

	public function test_click_tracking_is_optional(): void {
		extrachill_events_track_artist_claim_click( $this->term(), 0 );
		$this->addToAssertionCount( 1 );
	}

	public function test_cta_uses_only_theme_design_system_classes(): void {
		$vocabulary = $this->theme_vocabulary();
		$used       = $this->classes_used();

		$this->assertNotEmpty( $used );
		$this->assertSame( array(), array_values( array_diff( $used, $vocabulary ) ), 'The CTA uses classes the extrachill theme does not define; they would render unstyled.' );
		$this->assertNotContains( 'card', $used, '.card does not exist in the extrachill theme.' );
	}

	public function test_every_cta_button_is_styled(): void {
		$source = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-claim-cta.php' );
		preg_match_all( '/<button\b[^>]*>/s', $source, $buttons );

		$this->assertCount( 2, $buttons[0] );
		foreach ( $buttons[0] as $button ) {
			$this->assertMatchesRegularExpression( '/class="[^"]*\bbutton-(primary|secondary|tertiary)\b/', $button );
		}
	}

	/**
	 * Every class the CTA markup and its script can put on the page.
	 *
	 * @return string[]
	 */
	private function classes_used(): array {
		$php = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-claim-cta.php' );
		$php = (string) preg_replace( '#/\*\*.*?\*/#s', '', $php );
		preg_match_all( '/class="([^"]+)"/', $php, $matches );
		$classes = array();
		foreach ( $matches[1] as $attr ) {
			$classes = array_merge( $classes, preg_split( '/\s+/', trim( $attr ) ) );
		}

		// The script toggles notice tones by name: 'notice-' + tone.
		$js = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'assets/js/artist-claim.js' );
		preg_match_all( "/'((?:notice|button)-[a-z0-9-]+)'/", $js, $named );
		preg_match_all( "/setStatus\\([^)]*'(info|success|error)'\\s*\\)/", $js, $tones );
		$classes = array_merge( $classes, $named[1] );
		foreach ( $tones[1] as $tone ) {
			$classes[] = 'notice-' . $tone;
		}
		$this->assertNotEmpty( $tones[1], 'The script status tones were found.' );

		return array_values( array_unique( array_filter( $classes ) ) );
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
		$this->assertNotContains( 'card', $defined, 'The theme now defines .card; revisit the pinned vocabulary.' );
		return $defined;
	}
}
