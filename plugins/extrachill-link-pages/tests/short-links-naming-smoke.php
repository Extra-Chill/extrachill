<?php // phpcs:disable -- Test doubles and WordPress stubs.
namespace ExtraChill\Users\Teams {
	class TeamMembershipRepository {
		const TYPES = array( 'artist', 'venue', 'promoter' );
		const STATUS_ACTIVE = 'active';
		public function select( $type, $criteria, $order ) {
			$rows = array();
			foreach ( $GLOBALS['members'] as $key => $row ) {
				list( $t, $id, $user ) = explode( ':', $key );
				if ( $type === $t && (int) $criteria['term'] === (int) $id && $criteria['status'] === $row['status'] ) { $rows[] = array( 'user_id' => (int) $user ); }
			}
			return $rows;
		}
		public function get( $type, $id, $user ) { return $GLOBALS['members'][ "$type:$id:$user" ] ?? null; }
		public function term_ids( $type, $criteria ) {
			$ids = array();
			foreach ( $GLOBALS['members'] as $key => $row ) {
				list( $t, $id, $user ) = explode( ':', $key );
				if ( $type === $t && $criteria['user_id'] === (int) $user && $criteria['status'] === $row['status'] ) { $ids[] = (int) $id; }
			}
			return $ids;
		}
	}
}
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public $code, public $message = '', public $data = array() ) {} }
	class WP_Post { public $ID; public $post_name; public $post_title; public $post_type; public $post_status; public $post_author; }
	$GLOBALS['posts'] = $GLOBALS['meta'] = $GLOBALS['members'] = $GLOBALS['scans'] = $GLOBALS['abilities'] = array();
	$GLOBALS['user'] = 1;
	$GLOBALS['blog'] = 1;
	$GLOBALS['stack'] = array();
	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function ec_is_supporter( $user_id ) { return in_array( (int) $user_id, $GLOBALS['supporters'] ?? array(), true ); }
	function get_current_user_id() { return $GLOBALS['user']; }
	function is_super_admin() { return 99 === get_current_user_id(); }
	function ec_get_blog_id( $name ) { return 42; }
	function ec_get_site_url( $name ) { return 'https://example.link/'; }
	function get_current_blog_id() { return $GLOBALS['blog']; }
	function switch_to_blog( $id ) { $GLOBALS['stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
	function restore_current_blog() { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
	function register_post_type( ...$args ) { check( 42 === get_current_blog_id(), 'CPT storage site' ); }
	function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
	function trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
	function sanitize_text_field( $value ) { return strip_tags( $value ); }
	function esc_url_raw( $url ) { return $url; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function wp_insert_post( $data, $error ) {
		check( 42 === get_current_blog_id(), 'write on link site only' );
		$id = count( $GLOBALS['posts'] ) + 1;
		$post = new WP_Post();
		$post->ID = $id;
		foreach ( $data as $key => $value ) { if ( 'meta_input' !== $key ) { $post->$key = $value; } }
		$GLOBALS['posts'][ $id ] = $post;
		$GLOBALS['meta'][ $id ] = $data['meta_input'];
		return $id;
	}
	function wp_update_post( $data, $error ) { $GLOBALS['posts'][ $data['ID'] ]->post_title = $data['post_title']; return $data['ID']; }
	function wp_trash_post( $id ) { $GLOBALS['posts'][ $id ]->post_status = 'trash'; return true; }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_posts( $args ) {
		check( 42 === get_current_blog_id(), 'read on link site only' );
		return array_values( array_filter( $GLOBALS['posts'], function ( $post ) use ( $args ) {
			if ( $args['post_type'] !== $post->post_type || $args['post_status'] !== $post->post_status ) { return false; }
			if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) { return false; }
			foreach ( $args['meta_query'] ?? array() as $condition ) { if ( (string) get_post_meta( $post->ID, $condition['key'], true ) !== (string) $condition['value'] ) { return false; } }
			return true;
		} ) );
	}
	function ec_with_link_page_lock_scope( $team, $callback ) { return $callback(); }
	function ec_with_link_page_storage_blog( $callback ) { switch_to_blog( 42 ); try { return $callback(); } finally { restore_current_blog(); } }
	function nocache_headers() { $GLOBALS['no_cache'] = true; }
	function extrachill_analytics_handle_link_click_db_write( $id, $url, $text ) { $GLOBALS['scans'][] = array( $id, $url, $text ); }
	function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; }
	function check( $ok, $message ) { if ( ! $ok ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); } }
	require dirname( __DIR__ ) . '/inc/managed-qr/codes.php';
	// Short Links naming (#2368): user/agent-facing copy says "short link"; identifiers stay put.
	ec_register_managed_qr_abilities();
	$expected = array(
		'extrachill/create-managed-qr-code'    => 'Create short link',
		'extrachill/list-managed-qr-code'      => 'List short links',
		'extrachill/update-managed-qr-code'    => 'Update short link',
		'extrachill/delete-managed-qr-code'    => 'Delete short link',
		'extrachill/get-stats-managed-qr-code' => 'Get short link stats',
	);
	check( array_keys( $expected ) === array_keys( $GLOBALS['abilities'] ), 'ability names unchanged' );
	foreach ( $expected as $name => $label ) {
		$ability = $GLOBALS['abilities'][ $name ];
		check( $label === $ability['label'], "label for $name" );
		check( ! str_contains( $ability['label'], 'QR' ), "label for $name drops QR" );
		$description = $ability['description'];
		check( str_contains( $description, 'short link' ) && str_contains( $description, 'extrachill.link' ), "description for $name is about short links" );
		check( str_contains( $description, 'qr_input' ) && str_contains( $description, 'extrachill/generate-qr-code' ), "description for $name keeps the QR version path" );
		check( str_contains( $description, '90 days' ), "description for $name states the hit window" );
	}

	$GLOBALS['members']['artist:7:1'] = array( 'status' => 'active' );
	$input = array( 'team_type' => 'artist', 'team_id' => 7, 'label' => 'Merch', 'destination' => 'https://band.example/' );
	for ( $i = 0; $i < EC_MANAGED_QR_FREE_QUOTA; ++$i ) { check( ! is_wp_error( ec_managed_qr_execute( 'create', $input ) ), 'create within quota' ); }
	$capped = ec_managed_qr_execute( 'create', $input );
	check( 'qr_quota' === $capped->code, 'quota error code unchanged' );
	check( "You've used 10/10 free short links. Supporters get unlimited short links and no ads." === $capped->message, 'quota message says short links' );
	$missing = ec_managed_qr_execute( 'update', array( 'id' => 9999 ) );
	check( 'qr_not_found' === $missing->code && 'Short link unavailable.' === $missing->message, 'not-found message says short link' );
	$GLOBALS['user'] = 0;
	$anon = ec_managed_qr_execute( 'list', array() );
	check( 'qr_forbidden' === $anon->code && str_contains( $anon->message, 'short links' ), 'sign-in message says short links' );
	$GLOBALS['user'] = 1;

	// Backward compatibility: the one live printed code must keep resolving identically.
	$live = new WP_Post();
	$live->ID = 13763;
	$live->post_name = '78fb35cdefdd';
	$live->post_title = 'Live code';
	$live->post_type = 'ec_qr_code';
	$live->post_status = 'publish';
	$live->post_author = 1;
	$GLOBALS['posts'][13763] = $live;
	$GLOBALS['meta'][13763] = array( 'team_type' => 'artist', 'team_id' => 12186, 'destination' => 'https://live.example/dest', 'logo' => '' );
	$GLOBALS['scans'] = array();
	$route = ec_managed_qr_public_route( null, 'q/78fb35cdefdd' );
	check( array( 'url' => 'https://live.example/dest', 'status' => 302 ) === $route, '78fb35cdefdd still 302s to its destination' );
	check( array( array( 13763, 'https://example.link/q/78fb35cdefdd', 'QR scan' ) ) === $GLOBALS['scans'], '78fb35cdefdd keeps its analytics label and short URL' );
	check( array( 'url' => 'https://example.link/q/78fb35cdefdd' ) === ec_managed_qr_present( $live )['qr_input'], '78fb35cdefdd keeps its qr_input' );
	check( 1 === get_current_blog_id() && array() === $GLOBALS['stack'], 'all context restored' );
	echo "Short Links naming smoke: passed\n";
}
