<?php // phpcs:disable -- Test doubles and WordPress stubs.
/**
 * Short Links custom slug smoke: validation, uniqueness (trash included),
 * supporter gate, immutability, random default and legacy-code compatibility.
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
	class WP_Error { public function __construct( public $code, public $message = '', public $data = array() ) {} }
	class WP_Post { public $ID; public $post_name; public $post_title; public $post_type; public $post_status; public $post_author; }
	$GLOBALS['posts'] = $GLOBALS['meta'] = $GLOBALS['members'] = $GLOBALS['scans'] = $GLOBALS['filters'] = array();
	$GLOBALS['user'] = 1;
	$GLOBALS['blog'] = 1;
	$GLOBALS['stack'] = array();
	$GLOBALS['next_id'] = 20000;
	function add_action( ...$args ) {}
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ][] = $callback; }
	function apply_filters( $hook, $value, ...$args ) { foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $cb ) { $value = $cb( $value, ...$args ); } return $value; }
	function ec_is_supporter( $user_id ) { return in_array( (int) $user_id, $GLOBALS['supporters'] ?? array(), true ); }
	function get_current_user_id() { return $GLOBALS['user']; }
	function is_super_admin() { return false; }
	function ec_get_blog_id( $name ) { return 42; }
	function ec_get_site_url( $name ) { return 'https://example.link/'; }
	function get_current_blog_id() { return $GLOBALS['blog']; }
	function switch_to_blog( $id ) { $GLOBALS['stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
	function restore_current_blog() { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
	function register_post_type( ...$args ) {}
	function get_post_stati() { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private', 'trash' => 'trash' ); }
	function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
	function trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
	function sanitize_text_field( $value ) { return strip_tags( $value ); }
	function esc_url_raw( $url ) { return $url; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function wp_insert_post( $data, $error ) {
		check( 42 === get_current_blog_id(), 'write on link site only' );
		$id = ++$GLOBALS['next_id'];
		$post = new WP_Post();
		$post->ID = $id;
		foreach ( $data as $key => $value ) { if ( 'meta_input' !== $key ) { $post->$key = $value; } }
		// Mimic wp_unique_post_slug(): suffix on collision with any status.
		if ( ! empty( $GLOBALS['force_suffix'] ) ) { $post->post_name .= '-2'; }
		$GLOBALS['posts'][ $id ] = $post;
		$GLOBALS['meta'][ $id ] = $data['meta_input'];
		return $id;
	}
	function wp_update_post( $data, $error ) { $GLOBALS['posts'][ $data['ID'] ]->post_title = $data['post_title']; return $data['ID']; }
	function wp_trash_post( $id ) {
		// Mimic core: trashed slugs get "__trashed" and remember the original.
		$post = $GLOBALS['posts'][ $id ];
		$GLOBALS['meta'][ $id ]['_wp_desired_post_slug'] = $post->post_name;
		$post->post_name .= '__trashed';
		$post->post_status = 'trash';
		return true;
	}
	function wp_delete_post( $id, $force ) { unset( $GLOBALS['posts'][ $id ], $GLOBALS['meta'][ $id ] ); return true; }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_posts( $args ) {
		check( 42 === get_current_blog_id(), 'read on link site only' );
		return array_values( array_filter( $GLOBALS['posts'], function ( $post ) use ( $args ) {
			if ( $args['post_type'] !== $post->post_type || ! in_array( $post->post_status, (array) $args['post_status'], true ) ) { return false; }
			if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) { return false; }
			if ( isset( $args['post_name__in'] ) && ! in_array( $post->post_name, $args['post_name__in'], true ) ) { return false; }
			foreach ( $args['meta_query'] ?? array() as $condition ) { if ( (string) get_post_meta( $post->ID, $condition['key'], true ) !== (string) $condition['value'] ) { return false; } }
			return true;
		} ) );
	}
	function ec_with_link_page_lock_scope( $team, $callback ) { $GLOBALS['locked'] = true; try { return $callback(); } finally { $GLOBALS['locked'] = false; } }
	function ec_with_link_page_storage_blog( $callback ) { switch_to_blog( 42 ); try { return $callback(); } finally { restore_current_blog(); } }
	function nocache_headers() {}
	function extrachill_analytics_handle_link_click_db_write( $id, $url, $text ) { $GLOBALS['scans'][] = array( $id, $url, $text ); }
	function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; }
	function check( $ok, $message ) { if ( ! $ok ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); } }
	function err( $result ) { return $result instanceof WP_Error ? $result->code : 'ok'; }
	require dirname( __DIR__ ) . '/inc/managed-qr/codes.php';

	// Free artist team 7 (user 1), supporter venue team 8 (user 3, supporter), free promoter team 9 (user 1).
	$GLOBALS['members']['artist:7:1'] = array( 'status' => 'active' );
	$GLOBALS['members']['venue:8:3'] = array( 'status' => 'active' );
	$GLOBALS['members']['promoter:9:1'] = array( 'status' => 'active' );
	$GLOBALS['members']['artist:12186:1'] = array( 'status' => 'active' );
	$GLOBALS['supporters'] = array( 3 );
	$free = array( 'team_type' => 'artist', 'team_id' => 7, 'destination' => 'https://band.example/' );
	$paid = array( 'team_type' => 'venue', 'team_id' => 8, 'destination' => 'https://venue.example/' );

	// Validation helper.
	foreach ( array( 'abc', 'gardner2027', 'a-b', 'abc-123-xyz', str_repeat( 'a', 40 ), '  Gardner2027  ' ) as $ok ) {
		check( is_string( ec_managed_qr_normalize_slug( $ok ) ), "valid slug $ok" );
	}
	check( 'gardner2027' === ec_managed_qr_normalize_slug( '  Gardner2027 ' ), 'trim + lowercase normalization' );
	foreach ( array( 'ab', str_repeat( 'a', 41 ), '-abc', 'abc-', 'a--b', 'ab_c', 'ab c', 'café', 'ab/c', 'ab.c', '', 123, null, array( 'abc' ) ) as $bad ) {
		$result = ec_managed_qr_normalize_slug( $bad );
		check( 'qr_invalid_slug' === err( $result ) && 400 === $result->data['status'] && '' !== $result->message, 'invalid slug ' . var_export( $bad, true ) );
	}
	foreach ( array( 'q', 'admin', 'api', 'login', 'logout', 'join', 'edit', 'new', 'wp', 'wp-admin', 'wp-json', 'extrachill', 'extra-chill', 'support', 'help', 'settings', 'dashboard', 'qr', 'link', 'links' ) as $reserved ) {
		check( in_array( $reserved, ec_managed_qr_reserved_slugs(), true ), "reserved list has $reserved" );
	}
	foreach ( array( 'admin', 'WP-Admin', ' Dashboard ', 'links' ) as $reserved ) {
		check( 'qr_invalid_slug' === err( ec_managed_qr_normalize_slug( $reserved ) ), "reserved $reserved rejected" );
	}
	add_filter( 'ec_managed_qr_reserved_slugs', function ( $list ) { $list[] = 'Tickets'; return $list; } );
	check( 'qr_invalid_slug' === err( ec_managed_qr_normalize_slug( 'tickets' ) ), 'reserved list is filterable' );

	// Default stays 12-char hex, also for supporter teams that omit slug.
	$GLOBALS['user'] = 1;
	$random = ec_managed_qr_execute( 'create', $free );
	check( 'ok' === err( $random ) && 1 === preg_match( '/^[0-9a-f]{12}$/', $random['code'] ), 'default code is 12-char hex' );
	check( 'ok' === err( ec_managed_qr_execute( 'create', array_merge( $free, array( 'slug' => '' ) ) ) ), 'empty slug falls back to random' );
	check( false === ec_managed_qr_execute( 'list', array() )['teams'][0]['custom_slugs'], 'list: free team cannot use custom slugs' );

	// Supporter gate.
	$denied = ec_managed_qr_execute( 'create', array_merge( $free, array( 'slug' => 'freeband' ) ) );
	check( 'qr_custom_slug_supporters' === err( $denied ) && 403 === $denied->data['status'] && str_contains( $denied->message, 'supporter' ), 'free team denied custom slug' );
	check( 'qr_invalid_slug' === err( ec_managed_qr_execute( 'create', array_merge( $free, array( 'slug' => 'a--b' ) ) ) ), 'invalid slug is a 400 before the gate' );
	$GLOBALS['user'] = 3;
	$custom = ec_managed_qr_execute( 'create', array_merge( $paid, array( 'slug' => ' Gardner2027 ' ) ) );
	check( 'ok' === err( $custom ) && 'gardner2027' === $custom['code'] && 'https://example.link/q/gardner2027' === $custom['short_url'], 'supporter team gets normalized custom slug' );
	check( array( 'url' => 'https://example.link/q/gardner2027?src=qr' ) === $custom['qr_input'], 'qr_input uses the custom short URL with QR attribution' );
	check( true === ec_managed_qr_execute( 'list', array() )['teams'][0]['custom_slugs'], 'list: supporter team can use custom slugs' );
	check( 'qr_invalid_slug' === err( ec_managed_qr_execute( 'create', array_merge( $paid, array( 'slug' => 'admin' ) ) ) ), 'supporter still bound by reserved words' );
	$GLOBALS['user'] = 1;
	add_filter( 'ec_managed_qr_team_custom_slugs', function ( $allowed, $type, $team ) { return $allowed || ( 'promoter' === $type && 9 === $team ); } );
	$filtered = ec_managed_qr_execute( 'create', array( 'team_type' => 'promoter', 'team_id' => 9, 'destination' => 'https://promo.example/', 'slug' => 'promo-night' ) );
	check( 'ok' === err( $filtered ) && 'promo-night' === $filtered['code'], 'filter grants custom slugs' );
	check( 'qr_custom_slug_supporters' === err( ec_managed_qr_execute( 'create', array_merge( $free, array( 'slug' => 'still-free' ) ) ) ), 'filter is team-scoped' );

	// Uniqueness: published and trashed holders block reuse by any team.
	$taken = ec_managed_qr_execute( 'create', array( 'team_type' => 'promoter', 'team_id' => 9, 'destination' => 'https://x.example/', 'slug' => 'GARDNER2027' ) );
	check( 'qr_slug_taken' === err( $taken ) && 409 === $taken->data['status'], 'collision with published code' );
	check( 'ok' === err( ec_managed_qr_execute( 'delete', array( 'id' => $filtered['id'] ) ) ), 'trash promo-night' );
	$GLOBALS['user'] = 3;
	check( 'qr_slug_taken' === err( ec_managed_qr_execute( 'create', array_merge( $paid, array( 'slug' => 'promo-night' ) ) ) ), 'collision with trashed code' );
	$GLOBALS['posts'][ $filtered['id'] ]->post_name = 'promo-night';
	$GLOBALS['posts'][ $filtered['id'] ]->post_status = 'draft';
	check( 'qr_slug_taken' === err( ec_managed_qr_execute( 'create', array_merge( $paid, array( 'slug' => 'promo-night' ) ) ) ), 'collision with non-published code' );
	$before = count( $GLOBALS['posts'] );
	$GLOBALS['force_suffix'] = true;
	$suffixed = ec_managed_qr_execute( 'create', array_merge( $paid, array( 'slug' => 'fresh-slug' ) ) );
	check( 'qr_slug_taken' === err( $suffixed ) && $before === count( $GLOBALS['posts'] ), 'silently suffixed slug fails and is rolled back' );
	check( 'qr_create_failed' === err( ec_managed_qr_execute( 'create', $paid ) ) && $before === count( $GLOBALS['posts'] ), 'mismatched random code fails and is rolled back' );
	$GLOBALS['force_suffix'] = false;

	// Immutability.
	$immutable = ec_managed_qr_execute( 'update', array( 'id' => $custom['id'], 'slug' => 'other-slug' ) );
	check( 'qr_slug_immutable' === err( $immutable ) && 400 === $immutable->data['status'], 'update rejects a slug change' );
	check( 'qr_slug_immutable' === err( ec_managed_qr_execute( 'update', array( 'id' => $custom['id'], 'slug' => null ) ) ), 'update rejects clearing the slug' );
	check( 'gardner2027' === $GLOBALS['posts'][ $custom['id'] ]->post_name, 'slug unchanged after rejected update' );
	$same = ec_managed_qr_execute( 'update', array( 'id' => $custom['id'], 'slug' => 'gardner2027', 'label' => 'Poster' ) );
	check( 'ok' === err( $same ) && 'gardner2027' === $same['code'] && 'Poster' === $same['label'], 'echoing the current slug is a no-op' );

	// Public route resolves custom slugs case-insensitively.
	$route = ec_managed_qr_public_route( null, 'q/Gardner2027' );
	check( 302 === $route['status'] && 'https://venue.example/' === $route['url'], 'hand-typed mixed case resolves' );
	check( array( $custom['id'], 'https://example.link/q/gardner2027', 'Link click' ) === end( $GLOBALS['scans'] ), 'hand-typed hit logged as a link click against the canonical short URL' );

	// Backward compatibility: the live printed code (post 13763) keeps working unchanged.
	$legacy = new WP_Post();
	$legacy->ID = 13763; $legacy->post_name = '78fb35cdefdd'; $legacy->post_title = 'Live'; $legacy->post_type = 'ec_qr_code'; $legacy->post_status = 'publish'; $legacy->post_author = 1;
	$GLOBALS['posts'][13763] = $legacy;
	$GLOBALS['meta'][13763] = array( 'team_type' => 'artist', 'team_id' => 12186, 'destination' => 'https://artist.example/live', 'logo' => '' );
	$scan_count = count( $GLOBALS['scans'] );
	$route = ec_managed_qr_public_route( null, 'q/78fb35cdefdd' );
	check( array( 'url' => 'https://artist.example/live', 'status' => 302 ) === $route, 'legacy code 302s to its destination' );
	check( $scan_count + 1 === count( $GLOBALS['scans'] ) && array( 13763, 'https://example.link/q/78fb35cdefdd', 'QR scan' ) === end( $GLOBALS['scans'] ), 'legacy analytics label unchanged' );
	$GLOBALS['user'] = 1;
	$record = ec_managed_qr_execute( 'get-stats', array( 'id' => 13763 ) );
	check( array( 'url' => 'https://example.link/q/78fb35cdefdd' ) === $record['qr_input'] && '78fb35cdefdd' === $record['code'], 'legacy qr_input unchanged' );
	check( 'qr_slug_taken' === err( ec_managed_qr_execute( 'create', array( 'team_type' => 'promoter', 'team_id' => 9, 'destination' => 'https://x.example/', 'slug' => '78fb35cdefdd' ) ) ), 'legacy code cannot be claimed' );

	// Ability schema.
	ec_register_managed_qr_abilities();
	$schema = $GLOBALS['abilities']['extrachill/create-managed-qr-code']['input_schema']['properties']['slug'];
	check( 40 === $schema['maxLength'] && str_contains( $schema['description'], 'Immutable' ), 'slug in ability input_schema with description' );
	check( 1 === get_current_blog_id() && array() === $GLOBALS['stack'], 'all context restored' );
	echo "Managed QR custom slugs smoke: passed\n";
}
