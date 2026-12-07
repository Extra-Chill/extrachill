<?php
/** Standalone MDI adapter smoke: no WordPress or MDI required. */
define( 'ABSPATH', __DIR__ );
define( 'OBJECT', 'OBJECT' );
define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ec-mdi-' . getmypid() );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function sanitize_title( $s ) { return strtolower( $s ); }
function home_url( $s ) { return 'https://docs.example' . $s; }
function is_wp_error( $v ) { return false; }
class WP_Post { public $ID = 7; public $post_status = 'publish'; }
function get_page_by_path( ...$args ) { return new WP_Post(); }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][$id][$key] = $value; }
function get_posts( $args = array() ) { return 'ids' === ( $args['fields'] ?? '' ) ? array( 42 ) : array( (object) array( 'ID' => 42 ) ); }
function wp_delete_post( $id, $force ) { $GLOBALS['deleted'][] = array( $id, $force ); return true; }
function extrachill_docs_load_platform_map() {
	return array(
		array( 'repo' => 'plugins/public', 'docs_subpath' => 'docs/user', 'parent_slug' => 'help', 'parent_title' => 'Help', 'post_status' => 'publish' ),
		array( 'repo' => 'plugins/team', 'docs_subpath' => 'docs/user', 'parent_slug' => 'team', 'parent_title' => 'Team', 'post_status' => 'private' ),
	);
}
function markdown_db_register_content_layout_profile( $id, $profile ) { $GLOBALS['profile'] = $profile; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
class WP_Query { public $posts = array(); }
class WP_Markdown_CLI {
	static function import( $options ) {
		check( $options['path'] === WP_PLUGIN_DIR && $options['profile'] === 'markdown-h1-title' && $options['layout_profile'] === EXTRACHILL_DOCS_MDI_LAYOUT, 'import options' );
		check( count( ($GLOBALS['profile']['enumerate'])( WP_PLUGIN_DIR ) ) === 1, 'repo filter' );
		return array( 'success' => true, 'skipped_count' => 0 );
	}
}
require dirname( __DIR__ ) . '/inc/core/doc-page-helpers.php';
require dirname( __DIR__ ) . '/inc/abilities/publish-plugin-docs.php';
require dirname( __DIR__ ) . '/inc/core/mdi-layout.php';
require dirname( __DIR__ ) . '/inc/core/stray-doc-posts-cleanup.php';
foreach ( array( 'public', 'team' ) as $component ) {
	mkdir( WP_PLUGIN_DIR . '/' . $component . '/docs/user', 0777, true );
	file_put_contents( WP_PLUGIN_DIR . '/' . $component . '/docs/user/start.md', "# Start\n\n[Other](other.md#part)\n" );
	file_put_contents( WP_PLUGIN_DIR . '/' . $component . '/docs/user/README.md', "# Account help\n" );
}
try {
	extrachill_docs_register_mdi_layout();
	$p = $GLOBALS['profile'];
	$paths = $p['enumerate']( WP_PLUGIN_DIR );
	check( count( $paths ) === 2, 'nested enumeration; README.md never enumerated' );
	foreach ( $paths as $path ) {
		check( ! str_ends_with( $path, 'README.md' ), 'README.md is not imported' );
	}
	$plan    = extrachill_docs_plan_plugin_docs( extrachill_docs_load_platform_map(), WP_PLUGIN_DIR );
	$readmes = array_values( array_filter( $plan, static fn( $row ) => str_ends_with( $row['path'] ?? '', 'README.md' ) ) );
	check( count( $readmes ) === 2 && 'skipped_invalid_filename' === $readmes[0]['action'], 'plan skips README.md' );
	check( array() === $p['map_source']( 'public/docs/user/README.md' ), 'layout does not map README.md' );
	check( extrachill_docs_mdi_source( 'plugins/public/docs/user/README.md' ) === null, 'same filename rule as plan' );
	check( extrachill_docs_is_stray_doc_source_path( 'public/docs/user/README.md' ), 'stray unprefixed README detected' );
	check( extrachill_docs_is_stray_doc_source_path( 'plugins/team/docs/user/README.md' ), 'stray identity README detected' );
	check( ! extrachill_docs_is_stray_doc_source_path( 'plugins/public/docs/user/start.md' ), 'real doc is not stray' );
	check( ! extrachill_docs_is_stray_doc_source_path( 'other/docs/user/README.md' ), 'unmapped repo untouched' );
	$GLOBALS['meta'][42]['_markdown_source_path'] = 'public/docs/user/README.md';
	check( array( 42 ) === extrachill_docs_delete_stray_doc_posts() && array( array( 42, true ) ) === $GLOBALS['deleted'], 'stray post force-deleted' );
	unset( $GLOBALS['meta'][42] );
	foreach ( $paths as $path ) {
		$m = $p['map_source']( $path );
		check( $m['post_parent'] === 7 && $m['post_type'] === 'page' && $m['post_name'] === 'start', 'parent and slug mapping' );
		check( $m['source_identity'] === 'plugins/' . $path, 'canonical identity' );
		$GLOBALS['meta'][42]['_markdown_source_identity'] = $m['source_identity'];
		check( $p['path_for_post']( (object) array( 'ID' => 42 ) ) === $path, 'inverse path' );
		$context = array( 'source_path' => $m['source_identity'] );
		check( extrachill_docs_mdi_post_data( array(), $context, new stdClass() ) === array(), 'unrelated imports unchanged' );
		$GLOBALS['extrachill_docs_mdi_importing'] = true;
		$data = extrachill_docs_mdi_post_data( array(), $context, new stdClass() );
		check( $data['post_status'] === ( str_starts_with( $path, 'team/' ) ? 'private' : 'publish' ), 'visibility' );
		$text = extrachill_docs_mdi_post_content( file_get_contents( WP_PLUGIN_DIR . '/' . $path ), $context, array(), new stdClass() );
		check( str_contains( $text, '/other/#part)' ) && str_starts_with( $text, '# Start' ), 'rewrite before conversion; H1 owned by MDI' );
		unset( $GLOBALS['extrachill_docs_mdi_importing'] );
	}
	// Existing child pages: the import filter forces the mapped status on updates too.
	$GLOBALS['extrachill_docs_mdi_importing'] = true;
	$update = extrachill_docs_mdi_post_data( array( 'ID' => 81, 'post_status' => 'private' ), array( 'source_path' => 'plugins/public/docs/user/start.md', 'operation' => 'update' ), new stdClass() );
	check( 'publish' === $update['post_status'] && 81 === $update['ID'], 'existing private child flips to publish on update' );
	unset( $GLOBALS['extrachill_docs_mdi_importing'] );

	// A visibility change in the platform map alone must change the fingerprint so the hourly publish runs.
	$team_plan   = extrachill_docs_plan_plugin_docs( extrachill_docs_load_platform_map(), WP_PLUGIN_DIR, 'plugins/team' );
	$before      = extrachill_docs_plugin_docs_fingerprints( $team_plan );
	$public_plan = array_map( static fn( $row ) => array_merge( $row, array( 'post_status' => 'publish' ) ), $team_plan );
	$after       = extrachill_docs_plugin_docs_fingerprints( $public_plan );
	check( isset( $before['plugins/team'], $after['plugins/team'] ) && $before['plugins/team'] !== $after['plugins/team'], 'status change alters fingerprint' );
	check( $after === extrachill_docs_plugin_docs_fingerprints( $public_plan ), 'fingerprint stable without changes' );

	check( extrachill_docs_execute_publish_plugin_docs( array( 'repo' => 'plugins/team', 'dry_run' => true ) )['success'], 'wrapper' );
	check( ! isset( $GLOBALS['extrachill_docs_mdi_importing'] ), 'import scope cleaned' );
	check( extrachill_docs_mdi_source( 'plugins/team/docs/user/../evil.md' ) === null, 'reject traversal' );
} finally {
	foreach ( array( 'public', 'team' ) as $c ) {
		unlink( WP_PLUGIN_DIR . '/' . $c . '/docs/user/start.md' );
		unlink( WP_PLUGIN_DIR . '/' . $c . '/docs/user/README.md' );
		rmdir( WP_PLUGIN_DIR . '/' . $c . '/docs/user' );
		rmdir( WP_PLUGIN_DIR . '/' . $c . '/docs' );
		rmdir( WP_PLUGIN_DIR . '/' . $c );
	}
	rmdir( WP_PLUGIN_DIR );
}
echo "MDI publishing smoke passed.\n";
