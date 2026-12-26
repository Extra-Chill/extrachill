<?php
// phpcs:disable -- Purpose-built WordPress runtime stubs must share one isolated fixture.
/**
 * Regression fixture for #899: a Link Pages runtime contract mismatch (any
 * reason `LinkPagesProvider::validate_runtime()` fails) leaves
 * `\ExtraChillEvents\Core\VenueLinkPages` unloaded. Before the fix,
 * `blocks/venue-settings/render.php` referenced that class unconditionally
 * whenever `ec_link_page_editor_is_available()` was true, fataling
 * /venue-settings/ for every venue team member. This fixture reproduces that
 * exact precondition — the Link Pages editor is available, but
 * `\ExtraChillEvents\Core\VenueLinkPages` is deliberately never loaded — and
 * asserts render.php degrades the Link Page tab to 'unavailable' instead of
 * fataling. It also reports how LinkPagesProvider answers when Link Pages is
 * configured active but its code is not loaded.
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core {
	final class VenueMembershipRepository {
		public function list_active_venue_ids() {
			return array( 30 );
		}
	}
	final class TeamAuthorization {
		public static function is_site_admin( int $user_id ): bool {
			unset( $user_id );
			return true;
		}
	}
	final class PromoterWorkspace {
		public function __construct( $promoters = null, $grants = null, $venues = null, bool $use_execution_principal = true ) {
			unset( $promoters, $grants, $venues, $use_execution_principal );
		}
		public function resolve_for_user( int $user_id, string $reference ) {
			unset( $user_id, $reference );
			return new \WP_Error( 'venue_workspace_unavailable' );
		}
	}
	// Deliberately absent: \ExtraChillEvents\Core\VenueLinkPages. This is the
	// exact state LinkPagesProvider::initialize() leaves behind when
	// validate_runtime() fails (#899's root cause).
}

namespace {
	final class WP_Error {
		public $code;
		public function __construct( string $code ) {
			$this->code = $code;
		}
		public function get_error_code(): string {
			return $this->code;
		}
	}
	final class WP_Term {
		public $term_id;
		public $name;
		public $slug;
		public function __construct( int $term_id, string $name, string $slug ) {
			$this->term_id = $term_id;
			$this->name    = $name;
			$this->slug    = $slug;
		}
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	function get_block_wrapper_attributes(): string {
		return ''; }
	function user_can( $user_id, $capability, ...$args ): bool {
		return true;
	}
	// A signed-in venue owner need not hold a local WordPress role.
	function current_user_can( $capability ): bool {
		return false;
	}
	function wp_get_abilities(): array {
		return array(
			'extrachill/list-seller-ticket-sales' => new class() {
				public function get_meta_item( $key ) {
					return 'show_in_rest' === $key ? true : array( 'readonly' => true );
				}
			},
			'extrachill/cancel-show-ticket-sales' => new class() {
				public function get_meta_item( $key ) {
					return 'show_in_rest' === $key ? true : array(
						'destructive' => true,
						'idempotent'  => true,
					);
				}
			},
		);
	}
	function is_user_logged_in(): bool {
		return true; }
	function get_current_user_id(): int {
		return 10; }
	function wp_get_current_user() {
		return (object) array( 'display_name' => 'Venue Owner' ); }
	function get_userdata( $user_id ) {
		return (object) array(
			'ID'           => $user_id,
			'display_name' => 'Venue Owner',
		);
	}
	function get_terms() {
		return array( new WP_Term( 30, 'The Royal American', 'the-royal-american' ) ); }
	function get_term( $term_id, $taxonomy = '' ) {
		unset( $taxonomy );
		return 30 === (int) $term_id ? new WP_Term( 30, 'The Royal American', 'the-royal-american' ) : null;
	}
	function get_term_link( $term ) {
		return 'https://events.example/venue/' . $term->slug . '/'; }
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error; }
	function wp_unslash( $value ) {
		return $value; }
	function sanitize_text_field( $value ): string {
		return (string) $value; }
	function home_url( $path = '' ): string {
		return 'https://events.example' . $path; }
	function wp_unique_id( $prefix = '' ): string {
		return $prefix . '1'; }
	function wp_json_encode( $value, $flags = 0 ): string {
		return json_encode( $value, $flags ); }
	function esc_attr( $value ): string {
		return (string) $value; }
	function esc_html_e( $value ): void {
		echo $value; }
	function add_filter(): bool {
		return true; }
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value; }
	function __( $text ): string {
		return $text; }
	function get_option( $name, $default = false ) {
		unset( $name );
		return $default; }
	// Link Pages is network-active, but nothing here loads its code.
	function get_site_option( $name, $default = false ) {
		return 'active_sitewide_plugins' === $name ? array( 'extrachill-link-pages/extrachill-link-pages.php' => 1 ) : $default; }

	// Load the real network blog-id contract (ec_get_site_url()). Homeboy
	// exports EXTRACHILL_NETWORK_PATH when extrachill-network is a validation
	// dependency; otherwise fall back to the monorepo sibling checkout.
	$ec_network_path = getenv( 'EXTRACHILL_NETWORK_PATH' );
	if ( ! is_string( $ec_network_path ) || '' === $ec_network_path ) {
		$ec_network_path = dirname( __DIR__, 3 ) . '/extrachill-network';
	}
	require_once rtrim( $ec_network_path, '/' ) . '/inc/core/blog-ids.php';
	function untrailingslashit( $value ) {
		return rtrim( $value, '/' );
	}
	function sanitize_title( $value ) {
		return strtolower( preg_replace( '/[^a-z0-9]+/i', '-', trim( (string) $value ) ) );
	}

	// The exact production precondition from #899: the Link Pages editor is
	// available, independent of whether Events' own LinkPagesProvider loaded
	// VenueLinkPages against it. ec_get_link_page_id_for_owner() stays undefined:
	// nothing may reach it without VenueLinkPages.
	function ec_link_page_editor_is_available(): bool {
		return true; }
	function ec_enqueue_link_page_editor(): bool {
		return true; }
	function ec_users_can_review_team_claims(): bool {
		return false; }

	require_once dirname( __DIR__, 2 ) . '/inc/core/venue-settings.php';
	require_once dirname( __DIR__, 2 ) . '/inc/core/docs-links.php';
	require_once dirname( __DIR__, 2 ) . '/inc/Providers/LinkPagesProvider.php';

	$runtime    = \ExtraChillEvents\Providers\LinkPagesProvider::validate_runtime();
	$revocation = \ExtraChillEvents\Providers\LinkPagesProvider::promoter_authority_precommit( true, 1, 'organization_revoked' );

	ob_start();
	include dirname( __DIR__, 2 ) . '/blocks/venue-settings/render.php';
	$html = ob_get_clean();
	preg_match( '/<script[^>]*type="application\/json">(.*?)<\/script>/s', $html, $matches );
	$boot_data = json_decode( $matches[1] ?? '', true );

	echo json_encode(
		array(
			'link_page_status' => $context['venues'][0]['link_page']['status'] ?? null,
			'venue_count'      => count( $context['venues'] ?? array() ),
			'ability_methods'  => $boot_data['abilityMethods'] ?? null,
			'docs_urls'        => $boot_data['docs_urls'] ?? null,
			'runtime_error'    => is_wp_error( $runtime ) ? $runtime->get_error_code() : '',
			'revocation_error' => is_wp_error( $revocation ) ? $revocation->get_error_code() : '',
		)
	);
}
