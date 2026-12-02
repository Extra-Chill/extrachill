<?php
/**
 * Standalone regression for empty-search links and footer widget suppression.
 *
 * @package ExtraChill
 */

function is_home() {
	return false;
}

function is_search() {
	return true;
}

function esc_html__( $text, $domain ) {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html_e( $text, $domain ) {
	echo esc_html__( $text, $domain );
}

function esc_url( $url ) {
	return esc_html__( $url, '' );
}

function trailingslashit( $url ) {
	return rtrim( $url, '/' ) . '/';
}

function ec_get_site_url( $key ) {
	return 'https://' . $key . '.example.test';
}

function home_url( $path ) {
	return 'https://current.example.test' . $path;
}

function get_search_query( $escaped = true ) {
	return $escaped ? 'AI &amp; music' : 'AI & music';
}

function extrachill_resolve_search_scope() {
	return $GLOBALS['scope'];
}

function extrachill_search_scope_query_var() {
	return 'search_scope';
}

function add_query_arg( $args, $url ) {
	return $url . '?' . implode( '&', array_map( static fn( $key, $value ) => "$key=$value", array_keys( $args ), $args ) );
}

function extrachill_search_form() {
	echo '<form role="search"></form>';
}

function remove_action( $hook, $callback ) {
	unset( $GLOBALS['hooks'][ $hook ][ $callback ] );
}

function do_action( $hook ) {
	foreach ( $GLOBALS['hooks'][ $hook ] as $callback ) {
		$callback();
	}
}

function extrachill_users_display_online_stats() {
	echo '<div class="online-stats-card">0 ONLINE NOW</div>';
}

require dirname( __DIR__ ) . '/inc/core/templates/no-results.php';

foreach ( array( 'site' => 'network', 'network' => 'site' ) as $scope => $next_scope ) {
	$hooks = array(
		'extrachill_before_footer' => array(
			'extrachill_users_display_online_stats' => 'extrachill_users_display_online_stats',
			'other_footer_callback'                 => static function () {
				echo 'Other footer content';
			},
		),
	);

	ob_start();
	extrachill_no_results();
	do_action( 'extrachill_before_footer' );
	$html = ob_get_clean();

	foreach ( array( 'https://community.example.test/recent/', 'https://community.example.test/forums/', 's=AI%20%26%20music&amp;search_scope=' . $next_scope, 'Other footer content' ) as $expected ) {
		if ( ! str_contains( $html, $expected ) ) {
			throw new RuntimeException( "Missing empty-search markup: $expected" );
		}
	}

	if ( str_contains( $html, 'online-stats-card' ) || str_contains( $html, 'Check spelling' ) ) {
		throw new RuntimeException( 'Empty search still renders the old widget or message.' );
	}
}

fwrite( STDOUT, "Empty search markup passed in both scopes.\n" );
