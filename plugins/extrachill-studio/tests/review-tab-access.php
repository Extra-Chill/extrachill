<?php
/** Standalone review access regression gate: php tests/review-tab-access.php. */
define( 'ABSPATH', __DIR__ );
$blog = 12;
$stack = array();
$caps = array();
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function get_site_option( $key, $default = false ) { return $default; }
require __DIR__ . '/../../extrachill-network/inc/core/blog-ids.php';
require __DIR__ . '/../../extrachill-network/inc/core/site-primitives.php';
function get_current_blog_id() { return $GLOBALS['blog']; }
function current_user_can_for_site( $id, $cap ) { return ! empty( $GLOBALS['caps'][$id][$cap] ); }
function switch_to_blog( $id ) { global $blog, $stack; $stack[] = $blog; $blog = $id; }
function restore_current_blog() { global $blog, $stack; $blog = array_pop( $stack ); }
function current_user_can( $cap ) { global $blog, $caps; return ! empty( $caps[$blog][$cap] ); }
class WP_Error { public function __construct( public $code, ...$args ) {} }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_Post {
	public $post_type = 'post';
	public $post_modified_gmt = '2026-11-15 12:00:00';
	public $post_content = 'Article body';
	public function __construct( public $ID, public $post_author, public $post_status ) {}
}
$posts = array( 1 => new WP_Post( 1, 10, 'pending' ), 2 => new WP_Post( 2, 10, 'publish' ), 3 => new WP_Post( 3, 20, 'pending' ) );
function get_users( $args ) { return array( 10 ); }
class WP_Query {
	public $posts;
	public function __construct( $args ) {
		global $posts;
		$this->posts = array_filter( $posts, fn( $p ) => $p->post_type === $args['post_type'] && $p->post_status === $args['post_status'] && in_array( $p->post_author, $args['author__in'], true ) );
	}
}
function get_post( $id ) { global $posts; return $posts[$id] ?? null; }
function get_post_meta( ...$args ) { return array( 'submitted_at' => '2026-11-15T12:00:00Z' ); }
function get_the_author_meta( ...$args ) { return 'Writer'; }
function get_userdata( $id ) { return (object) array( 'roles' => array( 10 === $id ? 'extra_chill_team' : 'author' ) ); }
class WP_REST_Request extends ArrayObject {}
function ec_cross_site_rest_request( $site, $method, $route, $args ) {
	if ( 'main' !== $site || 'GET' !== $method || empty( $args['target_runtime'] ) || ! str_starts_with( $route, '/extrachill/v1/blog/studio-review/' ) ) {
		throw new LogicException( 'Expected the main Blog runtime.' );
	}
	return ec_with_blog( 1, static function () use ( $route ) {
		return ec_blog_can_read_studio_review() ? ec_blog_read_studio_review( new WP_REST_Request( array( 'id' => basename( $route ) ) ) ) : new WP_Error( 'forbidden' );
	} );
}
function get_the_title( $post ) { return 'Submission ' . $post->ID; }
function get_edit_post_link( $id, $context ) { return 'https://main/wp-admin/post.php?post=' . $id; }
function get_preview_post_link( $post ) { return 'https://main/?p=' . $post->ID; }
function setup_postdata( $post ) {}
function wp_kses_post( $html ) { return $html; }
function apply_filters( $hook, $value ) { return $value; }
function get_the_post_thumbnail_url( ...$args ) { return 'https://main/image.jpg'; }
function wp_get_post_categories( ...$args ) { return array( 'Music' ); }
function wp_get_post_tags( ...$args ) { return array( 'Live' ); }
require __DIR__ . '/../../extrachill-users/inc/review-submissions-permissions.php';
require __DIR__ . '/../../extrachill-blog/contract.php';
require __DIR__ . '/../../extrachill-blog/inc/core/studio-review-rest.php';
require __DIR__ . '/../inc/review-submissions/queue.php';
require __DIR__ . '/../inc/abilities/review-submissions.php';
$failed = 0;
function check( $condition, $label ) { global $failed; echo ( $condition ? 'PASS' : 'FAIL' ) . ': ' . $label . PHP_EOL; $failed += $condition ? 0 : 1; }
$caps = array( 1 => array( 'review_submissions' => true ) );
check( count( ec_studio_list_review_submissions() ) === 1, 'granted non-editor can list' );
$article = ec_studio_read_review_submission( array( 'id' => 1 ) );
check( ! is_wp_error( $article ) && $article['content'] === 'Article body' && $article['categories'] === array( 'Music' ), 'granted non-editor can read rendered article metadata' );
check( ! isset( $article['edit_url'] ), 'non-editor receives no edit link' );
check( is_wp_error( ec_studio_read_review_submission( array( 'id' => 2 ) ) ), 'non-pending denied' );
check( is_wp_error( ec_studio_read_review_submission( array( 'id' => 3 ) ) ), 'non-team denied' );
check( is_wp_error( ec_cross_site_rest_request( 'main', 'GET', '/extrachill/v1/blog/studio-review/3', array( 'target_runtime' => true ) ) ), 'owner endpoint independently rejects non-team posts' );
$caps = array();
check( ! ec_studio_can_review_submissions() && is_wp_error( ec_studio_list_review_submissions() ) && is_wp_error( ec_studio_read_review_submission( array( 'id' => 1 ) ) ), 'ungranted team member denied list and read' );
check( is_wp_error( ec_cross_site_rest_request( 'main', 'GET', '/extrachill/v1/blog/studio-review/1', array( 'target_runtime' => true ) ) ), 'direct owner request requires review access' );
$caps = array( 12 => array( 'edit_others_posts' => true ) );
check( ! ec_studio_can_review_submissions(), 'Studio-only editor is denied' );
$caps = array( 1 => array( 'edit_others_posts' => true ) );
check( count( ec_studio_list_review_submissions() ) === 1 && ! empty( ec_studio_read_review_submission( array( 'id' => 1 ) )['edit_url'] ), 'main editor can list, read and edit' );
check( $blog === 12 && empty( $stack ), 'main context restored' );

// Render the real block with the minimum WordPress presentation stubs.
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
function get_block_wrapper_attributes( $args ) { return ''; }
function ec_is_team_member( $user_id = 0 ) { return false; }
function is_user_logged_in() { return true; }
function wp_get_current_user() { return (object) array( 'display_name' => 'Reviewer' ); }
function get_bloginfo( $key ) { return 'Studio'; }
function home_url( $path ) { return 'https://studio/'; }
function wp_create_nonce( $action ) { return 'nonce'; }
function rest_url( $path ) { return 'https://studio/wp-json/' . $path; }
function is_multisite() { return false; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_url( $value ) { return $value; }
$caps = array( 12 => array( 'access_studio' => true ) );
ob_start();
require __DIR__ . '/../src/blocks/studio/render.php';
$output = ob_get_clean();
check( str_contains( $output, 'data-can-review-submissions="false"' ) && ! str_contains( $output, 'data-can-review-submissions="true"' ), 'pending member can render Studio without gaining review access' );
$tabs = file_get_contents( __DIR__ . '/../src/blocks/studio/app/tabs.ts' );
check( str_contains( $tabs, 'canReviewSubmissions = false' ) && str_contains( $tabs, 'canReviewClaims = false' ) && str_contains( $tabs, 'if ( canReviewSubmissions || canReviewClaims )' ), 'tab registration defaults closed and is conditional' );
check( str_contains( $output, 'data-can-review-claims="false"' ), 'claims queue hidden without the claim review helper' );

// Claims queue flag: keyed on the shared review_team_claims authority.
$claim_reviewer = false;
function ec_users_can_review_team_claims() { global $claim_reviewer; return $claim_reviewer; }
$claim_reviewer = true;
ob_start();
require __DIR__ . '/../src/blocks/studio/render.php';
$output = ob_get_clean();
check( str_contains( $output, 'data-can-review-claims="true"' ), 'claims queue shown to review_team_claims holders' );
check( ! file_exists( __DIR__ . '/../inc/abilities/team-claims.php' ), 'claims REST bridge lives in extrachill-api, not Studio' );
// Exercise the explicit, network-wide grant/revoke helpers too.
function ec_users_get_network_site_ids() { return array( 1, 12 ); }
function is_super_admin( $id ) { return false; }
class WP_User {
	public $caps;
	public function __construct( $id ) { global $caps, $blog; $this->caps = $caps[$blog] ?? array(); }
	public function exists() { return true; }
	public function add_cap( $cap ) { global $caps, $blog; $caps[$blog][$cap] = true; }
	public function remove_cap( $cap ) { global $caps, $blog; unset( $caps[$blog][$cap] ); }
}
check( ec_grant_review_submissions( 7 ) === array( 1, 12 ) && ec_can_review_submissions(), 'grant writes explicit access network-wide' );
check( ec_grant_review_submissions( 7 ) === array(), 'grant is idempotent' );
check( ec_revoke_review_submissions( 7 ) === array( 1, 12 ) && ! ec_can_review_submissions(), 'revoke removes access network-wide' );
check( ec_revoke_review_submissions( 7 ) === array() && $blog === 12, 'revoke is idempotent and restores context' );
exit( $failed ? 1 : 0 );
