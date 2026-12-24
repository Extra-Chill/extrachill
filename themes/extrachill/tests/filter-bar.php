<?php
/**
 * Standalone check of the shared filter bar markup.
 *
 * Bars that use no new option must render exactly what they did before
 * type-to-find dropdowns, resets and the phone grid existed.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Standalone test doubles and failure reporting.

define( 'ABSPATH', __DIR__ );

$filter_bar_items   = array();
$filter_bar_action  = null;
$filter_bar_scripts = array();
$filter_bar_styles  = array();

function add_action() {}
function apply_filters( $hook, $value ) {
	if ( 'extrachill_filter_bar_items' === $hook ) {
		return $GLOBALS['filter_bar_items'];
	}
	if ( 'extrachill_filter_bar_form_action' === $hook ) {
		return $GLOBALS['filter_bar_action'] ?? $value;
	}
	return $value;
}
function do_action() {}
function is_search() {
	return false;
}
function __( $text ) {
	return $text;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $text ) {
	return esc_html( $text );
}
function esc_attr__( $text ) {
	return esc_html( $text );
}
function esc_url( $url ) {
	return esc_html( $url );
}
function ec_icon() {
	return '<svg></svg>';
}
function get_template_directory() {
	return dirname( __DIR__ );
}
function get_template_directory_uri() {
	return 'https://example.org/theme';
}
function wp_enqueue_style( $handle, $src ) {
	$GLOBALS['filter_bar_styles'][ $handle ] = $src;
}
function wp_enqueue_script( $handle, $src ) {
	$GLOBALS['filter_bar_scripts'][ $handle ] = $src;
}

function filter_bar_expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

function filter_bar_render( array $items ) {
	$GLOBALS['filter_bar_items'] = $items;
	ob_start();
	extrachill_filter_bar();
	return ob_get_clean();
}

require dirname( __DIR__ ) . '/inc/components/filter-bar.php';

$_SERVER['REQUEST_URI'] = '/shop/?sort=oldest';

$sort     = array(
	'type'    => 'dropdown',
	'id'      => 'filter-bar-sort',
	'name'    => 'sort',
	'options' => array(
		'recent' => 'Recent',
		'oldest' => 'Oldest',
	),
	'current' => 'oldest',
);
$category = array(
	'type'     => 'dropdown',
	'id'       => 'filter-bar-category',
	'name'     => 'category_redirect',
	'options'  => array(
		''        => 'Select Category',
		'/vinyl/' => 'Vinyl',
	),
	'current'  => '',
	'redirect' => true,
);
$search   = array(
	'type' => 'search',
	'id'   => 'filter-bar-search',
	'name' => 's',
);
$festival = array(
	'type'       => 'dropdown',
	'name'       => 'festival',
	'label'      => 'Festival',
	'options'    => array(
		''         => 'All Festivals',
		'bonnaroo' => 'Bonnaroo',
	),
	'current'    => 'bonnaroo',
	'searchable' => true,
);

// A shop-like consumer: two dropdowns and search, none of the new options.
$expected = '<form method="get" action="/shop/" class="extrachill-filter-bar"><div class="filter-bar-dropdowns"><select id="filter-bar-category" onchange="if(this.value)window.location.href=this.value;"><option value="" selected>Select Category</option><option value="/vinyl/">Vinyl</option></select><select id="filter-bar-sort" name="sort" onchange="this.form.submit();"><option value="recent">Recent</option><option value="oldest" selected>Oldest</option></select></div><div class="filter-bar-search"><input type="text" id="filter-bar-search" name="s" placeholder="Search..." value=""><button type="submit" aria-label="Search"><svg></svg></button></div></form>';
filter_bar_expect( filter_bar_render( array( $category, $sort, $search ) ) === $expected, 'A bar without the new options must keep its markup.' );
filter_bar_expect( array() === $filter_bar_scripts, 'A bar without searchable dropdowns must load no script.' );
filter_bar_expect( isset( $filter_bar_styles['extrachill-filter-bar'] ), 'The bar must load its stylesheet.' );

// Three usable dropdowns get the phone grid; an empty one does not count.
filter_bar_expect( str_contains( filter_bar_render( array( $sort, $category, $sort ) ), 'class="extrachill-filter-bar extrachill-filter-bar--grid"' ), 'Three dropdowns must use the grid.' );
filter_bar_expect( ! str_contains( filter_bar_render( array( $sort, $category, array( 'options' => array() ) + $sort ) ), '--grid' ), 'A dropdown that renders nothing must not count.' );

// Opting in keeps a native select that submits without JavaScript.
$html = filter_bar_render( array( $festival, $sort ) );
filter_bar_expect( 1 === substr_count( $html, 'class="filter-bar-picker"' ), 'Only the opted-in dropdown must be wrapped.' );
filter_bar_expect( str_contains( $html, '<div class="filter-bar-picker"><select id="filter-bar-festival" name="festival" aria-label="Festival" autocomplete="off" onchange="this.form.submit();">' ), 'The opted-in select must keep its name, label and native submit.' );
filter_bar_expect( str_contains( $html, '<option value="bonnaroo" selected>Bonnaroo</option>' ), 'The current option must be selected.' );
filter_bar_expect( isset( $filter_bar_scripts['extrachill-filter-bar-picker'] ), 'Opting in must load the script.' );
filter_bar_expect( file_exists( dirname( __DIR__ ) . '/assets/js/filter-bar-picker.js' ), 'The script must exist.' );
filter_bar_expect( ! str_contains( filter_bar_render( array( array( 'searchable' => true ) + $category ) ), 'filter-bar-picker' ), 'Redirect dropdowns cannot be searchable.' );

// Reset link and form action.
$filter_bar_action = '/news/';
$html              = filter_bar_render(
	array(
		$sort,
		array(
			'type' => 'reset',
			'url'  => '/news/',
		),
	)
);
filter_bar_expect( str_contains( $html, '<form method="get" action="/news/"' ), 'The form action must be filterable.' );
filter_bar_expect( str_contains( $html, '<a class="filter-bar-reset" href="/news/">Reset filters</a></form>' ), 'A reset item must render a link last.' );

echo "Filter bar tests passed.\n";
