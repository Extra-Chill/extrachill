<?php
/**
 * Heading ids and section links smoke test. Run with: php tests/heading-ids-smoke.php
 *
 * @package ExtraChillDocs
 */

define( 'ABSPATH', __DIR__ . '/' );

class WP_Post {
	public function __construct( public int $ID, public int $post_parent ) {}
}

function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['filters'][ $hook ][ $priority ][] = $callback; }
function is_admin() { return false; }
function is_front_page() { return $GLOBALS['front'] ?? false; }
function is_singular( $type ) { return 'page' === $type; }
function get_queried_object() { return $GLOBALS['page']; }
function get_the_ID() { return $GLOBALS['loop_id']; }
function esc_attr( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function wp_strip_all_tags( $text ) { return trim( strip_tags( $text ) ); }
function sanitize_title( $title ) { return strtolower( $title ); }
function home_url( $path ) { return 'https://docs.example' . $path; }

require dirname( __DIR__ ) . '/inc/core/doc-page-helpers.php';
require dirname( __DIR__ ) . '/inc/core/heading-ids.php';

$failures = array();
function check_same( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		$GLOBALS['failures'][] = $message . "\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true );
	}
}

/** Ids of the h2 to h4 headings in rendered HTML. */
function heading_ids( string $html ): array {
	preg_match_all( '/<h[2-4][^>]*? id="([^"]*)"/', extrachill_docs_add_heading_ids( $html ), $matches );
	return array_map( 'html_entity_decode', $matches[1] );
}

/** Heading ids a Markdown article gets once rendered. */
function markdown_heading_ids( string $markdown ): array {
	$markdown = (string) preg_replace( '/^ {0,3}(`{3,}|~{3,}).*?^ {0,3}\1[^\n]*$/ms', '', $markdown );
	preg_match_all( '/^ {0,3}(#{2,4})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/m', $markdown, $matches, PREG_SET_ORDER );
	$html = '';
	foreach ( $matches as $match ) {
		$text  = (string) preg_replace( '/!?\[([^\]]*)\]\([^)]*\)/', '$1', $match[2] );
		$text  = (string) preg_replace( '/(\*\*|__)(.+?)\1/', '$2', $text );
		$level = strlen( $match[1] );
		$html .= "<h{$level}>" . htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ) . "</h{$level}>\n";
	}
	return heading_ids( $html );
}

/** Section links in an article that match no heading in their target file. */
function broken_section_links( string $file ): array {
	$broken = array();
	foreach ( section_links( $file ) as $link ) {
		$target = '' === $link[1] ? $file : dirname( $file ) . '/' . $link[1];
		if ( ! is_file( $target ) || ! in_array( rawurldecode( $link[2] ), markdown_heading_ids( (string) file_get_contents( $target ) ), true ) ) {
			$broken[] = $link[1] . '#' . $link[2];
		}
	}
	return $broken;
}

/** Same-article and cross-article section links: [ link, file, fragment ]. */
function section_links( string $file ): array {
	preg_match_all( '/\]\((?![a-z][a-z0-9+.-]*:|\/)([^)#\s]*)#([^)\s]+)(?:\s[^)]*)?\)/i', (string) file_get_contents( $file ), $matches, PREG_SET_ORDER );
	return $matches;
}

// Punctuation, apostrophes and entities.
foreach ( array(
	"When Someone Isn't on the List"              => 'when-someone-isnt-on-the-list',
	'When Someone Isn’t on the List'              => 'when-someone-isnt-on-the-list',
	'When Someone Isn&#8217;t on the List'        => 'when-someone-isnt-on-the-list',
	'When Someone Isn&rsquo;t on the List'        => 'when-someone-isnt-on-the-list',
	'When Someone Isn&#039;t on the List'         => 'when-someone-isnt-on-the-list',
	'Bookings, Booking Form, and Rules?'          => 'bookings-booking-form-and-rules',
	'In-Person Sales'                             => 'in-person-sales',
	'Guest / Attendee &amp; Check-In'             => 'guest--attendee--check-in',
	'Use <strong>Find a name</strong> <em>now</em>' => 'use-find-a-name-now',
	'Entrée_2'                                    => 'entrée_2',
) as $heading => $id ) {
	check_same( array( $id ), heading_ids( '<h2 class="wp-block-heading">' . $heading . '</h2>' ), "slug for: $heading" );
}

// Levels, other attributes and untouched markup.
check_same(
	'<h1>A</h1><h2 id="b" class="wp-block-heading">B</h2><h3 id="c">C</h3><h4 id="d">D</h4><h5>E</h5>',
	extrachill_docs_add_heading_ids( '<h1>A</h1><h2 class="wp-block-heading">B</h2><h3>C</h3><h4>D</h4><h5>E</h5>' ),
	'only h2 to h4 get ids'
);
check_same( '<h2>?!</h2><!-- <h2>Setup</h2> -->', extrachill_docs_add_heading_ids( '<h2>?!</h2><!-- <h2>Setup</h2> -->' ), 'empty slugs and comments are left alone' );
check_same( '<h2 id="a" data-id="x" title="1 > 0 id=y">A</h2>', extrachill_docs_add_heading_ids( '<h2 data-id="x" title="1 > 0 id=y">A</h2>' ), 'lookalike attributes are not ids' );

// Duplicates, including across levels and against a literal suffix.
check_same( array( 'setup', 'setup-1', 'setup-2' ), heading_ids( '<h2>Setup</h2><h3>Setup</h3><h2>Setup</h2>' ), 'repeated headings' );
check_same( array( 'setup', 'setup-1', 'setup-1-1' ), heading_ids( '<h2>Setup</h2><h2>Setup</h2><h2>Setup 1</h2>' ), 'suffixed ids stay unique' );

// Existing ids.
$existing = "<h2 class='x' id='custom'>Setup</h2>";
check_same( $existing, extrachill_docs_add_heading_ids( $existing ), 'existing id is kept' );
check_same( '<h2 id="setup-1">Setup</h2><h2 id="setup">Other</h2>', extrachill_docs_add_heading_ids( '<h2>Setup</h2><h2 id="setup">Other</h2>' ), 'existing id is not reused' );
$once = extrachill_docs_add_heading_ids( '<h2>Setup</h2><h2>Setup</h2>' );
check_same( $once, extrachill_docs_add_heading_ids( $once ), 'second pass changes nothing' );

// The content filter runs on the viewed article only.
$filter = $GLOBALS['filters']['the_content'][9][0] ?? null;
check_same( 'extrachill_docs_filter_article_heading_ids', $filter, 'hooked between do_blocks and wptexturize' );
foreach ( array(
	'article'       => array( new WP_Post( 5, 2 ), 5, false, true ),
	'section page'  => array( new WP_Post( 2, 0 ), 2, false, false ),
	'other post'    => array( new WP_Post( 5, 2 ), 6, false, false ),
	'homepage'      => array( new WP_Post( 5, 2 ), 5, true, false ),
	'no page found' => array( null, 5, false, false ),
) as $label => $case ) {
	list( $GLOBALS['page'], $GLOBALS['loop_id'], $GLOBALS['front'], $applies ) = $case;
	check_same( $applies ? '<h2 id="setup">Setup</h2>' : '<h2>Setup</h2>', $filter( '<h2>Setup</h2>' ), "filter on: $label" );
}
check_same( 1, preg_match( "#^require_once EXTRACHILL_DOCS_PLUGIN_DIR \. 'inc/core/heading-ids\.php';#m", (string) file_get_contents( dirname( __DIR__ ) . '/extrachill-docs.php' ) ), 'plugin loads heading ids' );

// Links to another article's section.
check_same(
	'[who can open a shop](https://docs.example/shop/opening-your-shop/#who-can-open-a-shop) and [Setup](#setup)',
	extrachill_docs_resolve_internal_markdown_links( '[who can open a shop](opening-your-shop.md#who-can-open-a-shop) and [Setup](#setup)', 'shop' ),
	'cross-article fragment is kept'
);

// The link check itself reports a wrong section and a missing article.
$fixture = tempnam( sys_get_temp_dir(), 'ec-docs-' );
file_put_contents( $fixture, "## What's **New**?\n\n```\n## Code\n```\n\n[a](#whats-new) [b](#code) [c](missing-article.md#setup) [d](https://example.com/#x)\n" );
check_same( array( '#code', 'missing-article.md#setup' ), broken_section_links( $fixture ), 'link check finds broken links' );
unlink( $fixture );

// Every section link in the published help articles.
$files = glob( dirname( __DIR__, 2 ) . '/*/docs/user/*.md' );
check_same( true, array() !== $files, 'help articles found' );
$links = 0;
foreach ( $files as $file ) {
	$links += count( section_links( $file ) );
	check_same( array(), broken_section_links( $file ), 'broken section links in ' . basename( dirname( $file, 3 ) ) . '/docs/user/' . basename( $file ) );
}

if ( $failures ) {
	fwrite( STDERR, "Heading ids smoke test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

printf( "Heading ids smoke test passed (%d section links in %d articles).\n", $links, count( $files ) );
