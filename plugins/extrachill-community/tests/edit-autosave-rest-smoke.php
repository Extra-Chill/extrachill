<?php
/** Standalone regression coverage for edit autosave registration and preloading. */

define( 'ABSPATH', __DIR__ );

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['edit_autosave_filters'][ $tag ] = $callback;
}
function is_user_logged_in() { return $GLOBALS['edit_autosave_logged_in']; }
function current_user_can( $cap, $id ) { return 'edit_post' === $cap && $GLOBALS['edit_autosave_editable_id'] === $id; }
function bbp_get_topic_post_type() { return 'topic'; }
function bbp_get_reply_post_type() { return 'reply'; }
function bbp_get_topic_slug() { return 't'; }
function bbp_get_reply_slug() { return 'reply'; }
function bbp_get_topic_id() { return 40; }
function bbp_get_reply_id() { return 50; }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function rest_url() { return 'https://example.com/community/wp-json/'; }
function wp_json_encode( $value, $flags ) { return json_encode( $value, $flags ); }
function __( $message, $domain ) { return $message; }

class WP_Error {}

class WP_REST_Request {
	private $method;
	private $route;
	private $query;

	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public function set_query_params( $query ) { $this->query = $query; }
	public function get_param( $name ) { return $this->query[ $name ] ?? null; }
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
}

class WP_REST_Post_Types_Controller {
	public function prepare_item_for_response( $type, $request ) {
		edit_autosave_assert( 'edit' === $request->get_param( 'context' ), 'Type details use edit context.' );
		return new class( $type ) {
			public $data;
			public function __construct( $type ) {
				$this->data = array( 'rest_base' => $type->name, 'supports' => array( 'autosave' => true ) );
			}
			public function get_headers() { return array(); }
		};
	}
}

function get_post_type_object( $type ) {
	return (object) array( 'name' => $type, 'show_in_rest' => $GLOBALS['edit_autosave_visibility'][ $type ] );
}
function rest_get_server() {
	return new class() {
		public function response_to_data( $response, $embed ) { return $response->data; }
	};
}
function rest_preload_api_request( $preload, $path ) {
	edit_autosave_assert( '/wp/v2/types?context=view' === $path, 'Preload the exact discovery request used by core-data.' );
	$types = array( 'post' => array( 'rest_base' => 'posts' ) );
	foreach ( array_filter( $GLOBALS['edit_autosave_visibility'] ) as $type => $visible ) {
		$types[ $type ] = array( 'rest_base' => $type );
	}
	$preload[ $path ] = array( 'body' => $types, 'headers' => array() );
	return $preload;
}
function wp_add_inline_script( $handle, $script, $position ) {
	edit_autosave_assert( 'wp-api-fetch' === $handle && 'after' === $position, 'Install preload after apiFetch and before its dependents.' );
	$prefix = 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ';
	$suffix = ' ) );';
	edit_autosave_assert( str_starts_with( $script, $prefix ) && str_ends_with( $script, $suffix ), 'Use core preload middleware.' );
	$GLOBALS['edit_autosave_preload'] = json_decode( substr( $script, strlen( $prefix ), -strlen( $suffix ) ), true, 512, JSON_THROW_ON_ERROR );
}

function edit_autosave_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

require dirname( __DIR__ ) . '/inc/content/editor/edit-autosave.php';

function edit_autosave_request( $uri, $logged_in = true, $editable_id = 0, $method = 'GET' ) {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = $method;
	parse_str( wp_parse_url( $uri, PHP_URL_QUERY ) ?? '', $_GET );
	$_POST = array();
	$GLOBALS['edit_autosave_logged_in']   = $logged_in;
	$GLOBALS['edit_autosave_editable_id'] = $editable_id;
	$GLOBALS['edit_autosave_preload']     = array();
	unset( $GLOBALS['edit_autosave_filters']['rest_request_before_callbacks'] );

	foreach ( array( 'topic', 'reply' ) as $type ) {
		$filter = $GLOBALS['edit_autosave_filters'][ 'bbp_register_' . $type . '_post_type' ];
		$args   = $filter( array( 'show_in_rest' => false ) );
		$GLOBALS['edit_autosave_visibility'][ $type ] = $args['show_in_rest'];
	}
}

foreach ( array( 'topic' => array( '/community/t/test-topic/edit/', 40 ), 'reply' => array( '/community/reply/50/edit/', 50 ) ) as $type => list( $uri, $id ) ) {
	edit_autosave_request( $uri, true, $id );
	$configure = $GLOBALS['edit_autosave_filters']['blocks_everywhere_editor_settings'];
	$settings  = $configure( array() );
	$preloaded = $GLOBALS['edit_autosave_preload'];
	edit_autosave_assert( array( $type ) === array_keys( array_filter( $GLOBALS['edit_autosave_visibility'] ) ), "$type edit page exposes only its own CPT." );
	edit_autosave_assert( array( 'type' => $type, 'id' => $id ) === ( $settings['postEntity'] ?? null ), "$type edit settings point to the canonical record." );
	edit_autosave_assert( array( 'post', $type ) === array_keys( $preloaded['/wp/v2/types?context=view']['body'] ?? array() ), "$type editor receives its CPT plus the default types." );
	edit_autosave_assert( true === ( $preloaded[ '/wp/v2/types/' . $type . '?context=edit' ]['body']['supports']['autosave'] ?? false ), "$type editor receives autosave feature metadata." );

	edit_autosave_request( $uri );
	edit_autosave_assert( array() === $configure( array() ) && array() === $GLOBALS['edit_autosave_preload'], 'No editor bootstrap without edit_post permission.' );
	edit_autosave_request( $uri, false );
	edit_autosave_assert( ! array_filter( $GLOBALS['edit_autosave_visibility'] ) && array() === $configure( array() ), 'Logged-out edit pages do not opt in.' );
}

foreach ( array(
	'/community/wp-json/wp/v2/types?context=view',
	'/community/wp-json/wp/v2/types/reply?context=edit',
	'/community/index.php?rest_route=%2Fwp%2Fv2%2Ftypes&context=view&edit=1&reply=50',
	'/community/wp-json/wp/v2/types?context=view&edit=1&topic=test-topic',
	'/community/wp-json/wp/v2/reply?context=edit',
	'/community/wp-json/wp/v2/reply/50?context=view',
	'/community/wp-json/wp/v2/reply/50/autosaves-other',
	'/community/t/test-topic/?next=/wp/v2/reply/50/autosaves',
) as $uri ) {
	foreach ( array( true, false ) as $logged_in ) {
		edit_autosave_request( $uri, $logged_in, 50 );
		edit_autosave_assert( ! array_filter( $GLOBALS['edit_autosave_visibility'] ), "$uri does not expose either type." );
		edit_autosave_assert( array() === $configure( array() ) && array() === $GLOBALS['edit_autosave_preload'], "$uri does not preload editor metadata." );
	}
}

edit_autosave_request( '/community/index.php?topic=test-topic&edit=1' );
edit_autosave_assert( $GLOBALS['edit_autosave_visibility']['topic'], 'Query-string edit pages still opt in.' );

edit_autosave_request( '/community/index.php?rest_route=%2Fwp%2Fv2%2Ftopic%2F40%2Fautosaves', true, 40, 'POST' );
edit_autosave_assert( array( 'topic' ) === array_keys( array_filter( $GLOBALS['edit_autosave_visibility'] ) ), 'Plain permalink autosave POST enables only topic.' );
edit_autosave_request( '/community/wp-json/wp/v2/reply/50/autosaves?context=edit' );
edit_autosave_assert( array( 'reply' ) === array_keys( array_filter( $GLOBALS['edit_autosave_visibility'] ) ), 'Pretty permalink autosave GET enables only reply.' );

edit_autosave_request( '/community/index.php?rest_route=%2Fwp%2Fv2%2Ftopic%2F40&context=edit' );
edit_autosave_assert( array( 'topic' ) === array_keys( array_filter( $GLOBALS['edit_autosave_visibility'] ) ), 'Plain permalink edit record GET enables only topic.' );

edit_autosave_request( '/community/wp-json/wp/v2/reply/50?context=edit' );
edit_autosave_assert( array( 'reply' ) === array_keys( array_filter( $GLOBALS['edit_autosave_visibility'] ) ), 'Edit record GET enables only reply.' );
$guard = $GLOBALS['edit_autosave_filters']['rest_request_before_callbacks'];
foreach ( array( array( 'GET', 'edit', false ), array( 'GET', 'view', true ), array( 'DELETE', 'edit', true ) ) as list( $method, $context, $blocked ) ) {
	$request = new WP_REST_Request( $method, '/wp/v2/reply/50' );
	$request->set_query_params( array( 'context' => $context ) );
	edit_autosave_assert( $blocked === ( $guard( null, array(), $request ) instanceof WP_Error ), "$method context=$context is scoped correctly." );
}

edit_autosave_request( '/community/wp-json/wp/v2/reply/50?context=edit', true, 50, 'POST' );
edit_autosave_assert( ! array_filter( $GLOBALS['edit_autosave_visibility'] ), 'Record POST does not enable the type.' );

echo "Edit autosave REST scoping and editor preload smoke passed.\n";
