<?php
/**
 * Exercise a release swap using real WordPress template loading, without a database.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI test script.

$core = (string) getenv( 'HOMEBOY_WORDPRESS_CORE_ROOT' );
if ( '' === $core || ! is_file( $core . '/wp-includes/template.php' ) ) {
	fwrite( STDERR, "Set HOMEBOY_WORDPRESS_CORE_ROOT to a WordPress source directory.\n" );
	exit( 1 );
}

$check = static function ( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI failure message, not HTML.
		throw new RuntimeException( $message );
	}
};

// Match PHP's canonical __DIR__ even when the runner's temp directory is a symlink.
$temp_dir = realpath( sys_get_temp_dir() );
if ( false === $temp_dir ) {
	fwrite( STDERR, "Could not resolve the temporary directory.\n" );
	exit( 1 );
}

$fixture = $temp_dir . '/extrachill-pin-' . bin2hex( random_bytes( 8 ) );
$first   = $fixture . '/release-1';
$second  = $fixture . '/release-2';
$live    = $fixture . '/themes/extrachill';
$child   = $fixture . '/themes/extrachill-child';
$source  = dirname( __DIR__ );

try {
	$check( true, mkdir( $first, 0700, true ), 'Create the first release' );
	$check( true, mkdir( $second ), 'Create the second release' );
	$check( true, mkdir( $child, 0700, true ), 'Create the child theme' );
	$check( true, copy( $source . '/functions.php', $first . '/functions.php' ), 'Install the theme bootstrap' );
	$check( true, symlink( $source . '/inc', $first . '/inc' ), 'Expose theme includes in the first release' );
	$check( true, mkdir( $first . '/assets/css', 0700, true ), 'Create the stylesheet directory' );
	$check( true, touch( $first . '/assets/css/root.css' ), 'Install a stylesheet only in the first release' );
	$headers = array(
		$first  => 'first',
		$second => 'second',
		$child  => 'child',
	);
	foreach ( $headers as $dir => $marker ) {
		$check( true, false !== file_put_contents( $dir . '/header.php', $marker ), 'Write a distinctive header for ' . $marker );
	}
	$check( true, symlink( $first, $live ), 'Point the live theme at the first release' );

	define( 'ABSPATH', rtrim( $core, '/' ) . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'WP_CONTENT_DIR', $fixture );
	define( 'WP_CONTENT_URL', 'http://example.test/wp-content' );
	$modules = array(
		'plugin',
		'load',
		'functions',
		'formatting',
		'l10n',
		'theme',
		'template',
		'general-template',
		'link-template',
		'query',
		'class-wp-query',
		'class-wp-dependency',
		'class-wp-dependencies',
		'class-wp-styles',
		'functions.wp-styles',
		'functions.wp-scripts',
	);
	foreach ( $modules as $module ) {
		require_once ABSPATH . WPINC . '/' . $module . '.php';
	}

	// Supply theme options and query state without booting a site or connecting to a database.
	add_filter( 'pre_option_template', static fn() => 'extrachill' );
	add_filter( 'pre_option_stylesheet', static fn() => 'extrachill' );
	add_filter( 'pre_option_siteurl', static fn() => 'http://example.test' );
	add_filter( 'pre_option_show_on_front', static fn() => 'posts' );

	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stand in for the main query in this CLI test.
	$wp_query          = new WP_Query();
	$wp_query->is_home = true;
	$theme_url         = WP_CONTENT_URL . '/themes/extrachill';

	// Enable enqueue calls without running site-dependent init callbacks.
	do_action( 'init' );

	// Match wp-settings.php: core caches the live paths before loading functions.php.
	wp_set_template_globals();
	$check( $live . '/header.php', locate_template( 'header.php' ), 'Core initially resolves the live path' );
	require $live . '/functions.php';

	$check( true, symlink( $second, $live . '.next' ), 'Prepare the new symlink' );
	$check( true, rename( $live . '.next', $live ), 'Swap the live symlink mid-request' );
	clearstatcache( true );
	$check( 'second', file_get_contents( $live . '/header.php' ), 'The live path now serves the second release' );

	ob_start();
	try {
		get_header();
	} finally {
		$header = ob_get_clean();
	}
	$check( 'first', $header, 'get_header() still loads the first release' );
	$check( $first . '/header.php', locate_template( 'header.php' ), 'locate_template() is pinned to the first release' );
	$check( $first, get_template_directory(), 'The parent directory is pinned' );
	$check( $first, get_stylesheet_directory(), 'The stylesheet directory is pinned' );
	$check( $first, EXTRACHILL_PARENT_DIR, 'The parent constant is pinned' );
	$check( $first . '/inc/home/templates/front-page.php', apply_filters( 'template_include', '' ), 'The router is pinned' );
	$check( $theme_url, get_template_directory_uri(), 'The parent URL still uses the live slug' );
	$check( $theme_url, get_stylesheet_directory_uri(), 'The stylesheet URL still uses the live slug' );
	$root_css_url = $theme_url . '/assets/css/root.css';
	add_editor_style( 'assets/css/root.css' );
	$check( array( $root_css_url ), get_editor_stylesheets(), 'Editor styles use the live URL' );
	extrachill_enqueue_root_styles();
	$check( $root_css_url, wp_styles()->registered['extrachill-root']->src ?? null, 'Enqueued styles use the live URL' );

	// An active child still gets its own stylesheet directory and template overrides.
	add_filter( 'stylesheet', static fn() => 'extrachill-child' );
	wp_set_template_globals();
	$check( $child, get_stylesheet_directory(), 'The child stylesheet directory is not pinned to the parent' );
	$check( $child . '/header.php', locate_template( 'header.php' ), 'The child header takes precedence' );
	$check( $first . '/inc/home/templates/front-page.php', locate_template( 'inc/home/templates/front-page.php' ), 'Child lookup falls back to the pinned parent' );
} finally {
	$files = array( $live . '.next', $live, $first . '/assets/css/root.css', $first . '/inc', $first . '/functions.php', $first . '/header.php', $second . '/header.php', $child . '/header.php' );
	foreach ( $files as $file ) {
		if ( is_link( $file ) || is_file( $file ) ) {
			unlink( $file );
		}
	}
	foreach ( array( $child, dirname( $live ), $second, $first . '/assets/css', $first . '/assets', $first, $fixture ) as $dir ) {
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	}
}

echo "theme release pin ok\n";
