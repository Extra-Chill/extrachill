<?php // phpcs:disable -- Test doubles and WordPress stubs.
/**
 * Short Links: ?src=qr attribution, QR scan / link click split, legacy behaviour.
 */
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
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public $code, public $message = '', public $data = array() ) {} }
	class WP_Post { public $ID; public $post_name; public $post_title; public $post_type; public $post_status; public $post_author; }
	$GLOBALS['posts'] = $GLOBALS['meta'] = $GLOBALS['members'] = $GLOBALS['hits'] = array();
	$GLOBALS['user'] = 1;
	$GLOBALS['blog'] = 1;
	$GLOBALS['stack'] = array();
	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function ec_is_supporter( $user_id ) { return false; }
	function get_current_user_id() { return $GLOBALS['user']; }
	function is_super_admin() { return false; }
	function ec_get_blog_id( $name ) { return 42; }
	function ec_get_site_url( $name ) { return 'https://extrachill.link/'; }
	function get_current_blog_id() { return $GLOBALS['blog']; }
	function switch_to_blog( $id ) { $GLOBALS['stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
	function restore_current_blog() { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
	function register_post_type( ...$args ) {}
	function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
	function trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
	function sanitize_text_field( $value ) { return strip_tags( $value ); }
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function esc_url_raw( $url ) { return $url; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function wp_insert_post( $data, $error ) {
		$id = 100 + count( $GLOBALS['posts'] );
		$post = new WP_Post();
		$post->ID = $id;
		foreach ( $data as $key => $value ) { if ( 'meta_input' !== $key ) { $post->$key = $value; } }
		$GLOBALS['posts'][ $id ] = $post;
		$GLOBALS['meta'][ $id ] = $data['meta_input'];
		return $id;
	}
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_posts( $args ) {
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
	// Analytics doubles: a daily table keyed by (post, url, link_text), like the real unique key.
	function extrachill_analytics_handle_link_click_db_write( $id, $url, $text ) {
		$GLOBALS['hits'][] = array( $id, $url, $text );
		$key = "$id|$url|$text";
		$GLOBALS['table'][ $key ] = ( $GLOBALS['table'][ $key ] ?? 0 ) + 1;
	}
	function extrachill_analytics_link_page_storage_clicks_table() { return 'wp_42_ec_link_clicks'; }
	class Fake_WPDB {
		public function prepare( $query, ...$args ) { return array( $query, $args ); }
		public function get_results( $prepared, $output ) {
			$post_id = (int) $prepared[1][1];
			$totals = array();
			foreach ( $GLOBALS['table'] ?? array() as $key => $count ) {
				list( $id, , $text ) = explode( '|', $key );
				if ( (int) $id === $post_id ) { $totals[ $text ] = ( $totals[ $text ] ?? 0 ) + $count; }
			}
			$rows = array();
			foreach ( $totals as $text => $total ) { $rows[] = array( 'link_text' => $text, 'total' => (string) $total ); }
			return $rows;
		}
	}
	$GLOBALS['wpdb'] = new Fake_WPDB();
	function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; }
	function check( $ok, $message ) { if ( ! $ok ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); } }
	function hit( $code, $src = null ) {
		unset( $_GET['src'] );
		if ( null !== $src ) { $_GET['src'] = $src; }
		$GLOBALS['no_cache'] = false;
		$route = ec_managed_qr_public_route( null, 'q/' . $code );
		unset( $_GET['src'] );
		return $route;
	}
	require dirname( __DIR__ ) . '/inc/managed-qr/codes.php';

	$GLOBALS['members']['artist:7:1'] = array( 'status' => 'active' );
	$destination = 'https://band.example/tickets';
	$created = ec_managed_qr_execute( 'create', array( 'team_type' => 'artist', 'team_id' => 7, 'label' => 'Poster', 'destination' => $destination ) );
	check( ! is_wp_error( $created ), 'create' );
	$id = $created['id'];
	$short = 'https://extrachill.link/q/' . $created['code'];
	check( '1' === get_post_meta( $id, 'src_attribution', true ), 'new codes are marked for attribution' );
	check( $short === $created['short_url'], 'short_url stays clean' );
	check( $short . '?src=qr' === $created['qr_input']['url'], 'qr_input.url carries src=qr' );

	$route = hit( $created['code'], 'qr' );
	check( 302 === $route['status'] && $destination === $route['url'], '?src=qr redirects to the destination' );
	check( ! str_contains( $route['url'], 'src' ), 'src is not forwarded to the destination' );
	check( $GLOBALS['no_cache'], 'redirect stays non-cacheable' );
	check( array( $id, $short, 'QR scan' ) === end( $GLOBALS['hits'] ), '?src=qr logs QR scan against the clean short URL' );

	$route = hit( $created['code'] );
	check( 302 === $route['status'] && $destination === $route['url'], 'no src redirects unchanged' );
	check( array( $id, $short, 'Link click' ) === end( $GLOBALS['hits'] ), 'no src logs Link click' );

	$route = hit( $created['code'], 'other' );
	check( $destination === $route['url'] && ! str_contains( $route['url'], 'src' ), '?src=other redirect does not carry src' );
	check( array( $id, $short, 'Link click' ) === end( $GLOBALS['hits'] ), '?src=other logs Link click' );
	hit( $created['code'], 'QR' );
	check( 'QR scan' === end( $GLOBALS['hits'] )[2], 'src is sanitized with sanitize_key' );
	hit( $created['code'], array( 'qr' ) );
	check( 'Link click' === end( $GLOBALS['hits'] )[2], 'non-string src is ignored' );

	$stats = ec_managed_qr_execute( 'get-stats', array( 'id' => $id ) );
	check( 2 === $stats['qr_scans'] && 3 === $stats['link_clicks'], 'stats split QR scans and link clicks' );
	check( 5 === $stats['scans'] && $stats['scans'] === $stats['qr_scans'] + $stats['link_clicks'], 'scans stays the total' );
	check( $short === $stats['short_url'] && $short . '?src=qr' === $stats['qr_input']['url'], 'get-stats returns clean short_url and attributed qr_input' );

	// Legacy: live post 13763 / 78fb35cdefdd predates attribution and has no src_attribution meta.
	$legacy = new WP_Post();
	$legacy->ID = 13763;
	$legacy->post_name = '78fb35cdefdd';
	$legacy->post_title = 'Legacy';
	$legacy->post_type = 'ec_qr_code';
	$legacy->post_status = 'publish';
	$GLOBALS['posts'][13763] = $legacy;
	$GLOBALS['meta'][13763] = array( 'team_type' => 'artist', 'team_id' => 12186, 'destination' => 'https://artist.example/', 'logo' => '' );
	$legacy_short = 'https://extrachill.link/q/78fb35cdefdd';
	$route = hit( '78fb35cdefdd' );
	check( array( 'url' => 'https://artist.example/', 'status' => 302 ) === $route, 'legacy code still 302s to its destination' );
	check( array( 13763, $legacy_short, 'QR scan' ) === end( $GLOBALS['hits'] ), 'legacy hit without src logs QR scan' );
	hit( '78fb35cdefdd', 'other' );
	check( 'QR scan' === end( $GLOBALS['hits'] )[2], 'legacy code logs QR scan for any src' );
	$presented = ec_managed_qr_present( $legacy );
	check( array( 'url' => $legacy_short ) === $presented['qr_input'], 'legacy qr_input.url is the clean short URL' );
	check( $legacy_short === $presented['short_url'], 'legacy short_url unchanged' );
	check( 2 === $presented['scans'] && 2 === $presented['qr_scans'] && 0 === $presented['link_clicks'], 'legacy stats count every hit as a QR scan' );
	check( 1 === get_current_blog_id() && array() === $GLOBALS['stack'], 'context restored' );
	echo "Managed QR src attribution smoke: passed\n";
}
