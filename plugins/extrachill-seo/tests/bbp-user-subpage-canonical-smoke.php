<?php
/**
 * bbPress user subpages use the profile URL in both canonical paths.
 *
 * Runs real WordPress core and real bbPress without a database. The member is
 * served from core's own object cache, and bbPress parses the request itself.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

use function ExtraChill\SEO\Core\ec_seo_get_canonical_url;
use function ExtraChill\SEO\Core\ec_seo_get_default_canonical_url;

$bbpress = rtrim( (string) getenv( 'BBPRESS_PATH' ), '/' );
if ( ! is_file( $bbpress . '/bbpress.php' ) ) {
	fwrite( STDERR, "FAIL: BBPRESS_PATH must name a bbPress checkout (Homeboy sets it from validation_dependencies).\n" );
	exit( 1 );
}

require dirname( __DIR__, 2 ) . '/extrachill-community/tests/support/wordpress-core-bootstrap.php';

foreach ( array( 'class-wpdb', 'link-template', 'general-template', 'class-wp-roles', 'class-wp-role', 'class-wp-user', 'class-wp-user-query', 'capabilities', 'user', 'pluggable', 'post', 'class-wp-post-type', 'class-wp-taxonomy', 'taxonomy', 'class-wp-tax-query', 'class-wp-query', 'query', 'class-wp-rewrite', 'rewrite', 'l10n', 'http', 'kses', 'shortcodes', 'theme', 'class-wp-widget', 'widgets', 'cron', 'rest-api', 'rest-api/endpoints/class-wp-rest-controller', 'rest-api/endpoints/class-wp-rest-posts-controller', 'rest-api/endpoints/class-wp-rest-attachments-controller' ) as $core_file ) {
	require_once ABSPATH . WPINC . '/' . $core_file . '.php';
}

// A real wpdb that never connects: only its table names are read.
$GLOBALS['wpdb'] = ( new ReflectionClass( wpdb::class ) )->newInstanceWithoutConstructor();
$GLOBALS['wpdb']->set_prefix( 'wp_' );

$options = array(
	'home'                => 'https://community.example.com',
	'siteurl'             => 'https://community.example.com',
	'permalink_structure' => '/%postname%/',
	'wp_user_roles'       => array(),
);
wp_cache_set( 'alloptions', $options + wp_cache_get( 'alloptions', 'options' ), 'options' );
wp_cache_set( 'notoptions', array(), 'options' );
wp_plugin_directory_constants();
wp_cookie_constants();
$GLOBALS['wp_plugin_paths'] = array();
$GLOBALS['wp_rewrite']      = new WP_Rewrite();

$user_id = 7;
update_user_caches(
	(object) array(
		'ID'            => $user_id,
		'user_login'    => 'subpage-member',
		'user_nicename' => 'subpage-member',
		'user_email'    => 'subpage-member@example.com',
		'user_status'   => 0,
		'spam'          => 0,
		'deleted'       => 0,
	)
);
wp_cache_set( $user_id, array(), 'user_meta' );

require $bbpress . '/bbpress.php';
require dirname( __DIR__ ) . '/inc/core/canonical.php';
require dirname( __DIR__ ) . '/inc/core/open-graph.php';

$check = static function ( string $label, mixed $expected, mixed $actual ): void {
	if ( $expected !== $actual ) {
		fwrite( STDERR, "FAIL: {$label}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n" );
		exit( 1 );
	}
};

$profile = 'https://community.example.com/forums/users/subpage-member/';
foreach ( array( bbp_get_user_topics_rewrite_id(), bbp_get_user_replies_rewrite_id() ) as $subpage ) {
	$query = new WP_Query();
	$query->parse_query( array( bbp_get_user_rewrite_id() => 'subpage-member', $subpage => '1' ) );
	$GLOBALS['wp_query']     = $query;
	$GLOBALS['wp_the_query'] = $query;
	bbp_parse_query( $query );

	$check( "{$subpage} is a member subpage", true, bbp_is_single_user_topics() || bbp_is_single_user_replies() );
	$check( "{$subpage} open graph URL", $profile, ec_seo_get_canonical_url() );
	$check( "{$subpage} canonical URL", $profile, ec_seo_get_default_canonical_url() );
}

echo "bbPress user subpage canonical smoke passed.\n";
