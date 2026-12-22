<?php
/**
 * Every section link in the help articles matches a heading in its target file.
 *
 * Reads the articles of all plugins, so it runs on host PHP from the monorepo:
 * php tests/section-links-smoke.php
 * HeadingIdsTest.php covers rendering on real WordPress.
 *
 * @package ExtraChillDocs
 */

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/inc/core/heading-slug.php';

// Same-article and cross-article section links: [ link, file, fragment ].
$section_links = static function ( string $file ): array {
	preg_match_all( '/\]\((?![a-z][a-z0-9+.-]*:|\/)([^)#\s]*)#([^)\s]+)(?:\s[^)]*)?\)/i', (string) file_get_contents( $file ), $matches, PREG_SET_ORDER );
	return $matches;
};

// Ids an article's h2 to h4 headings get once rendered.
$heading_ids = static function ( string $file ): array {
	$markdown = (string) preg_replace( '/^ {0,3}(`{3,}|~{3,}).*?^ {0,3}\1[^\n]*$/ms', '', (string) file_get_contents( $file ) );
	preg_match_all( '/^ {0,3}#{2,4}[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/m', $markdown, $matches );
	$ids  = array();
	$used = array();
	foreach ( $matches[1] as $text ) {
		$text = (string) preg_replace( '/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text );
		$text = (string) preg_replace( '/(\*\*|__)(.+?)\1/', '$2', $text );
		$slug = extrachill_docs_heading_slug( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' !== $slug ) {
			$ids[] = extrachill_docs_unique_heading_id( $slug, $used );
		}
	}
	return $ids;
};

$broken_links = static function ( string $file ) use ( $section_links, $heading_ids ): array {
	$broken = array();
	foreach ( $section_links( $file ) as $link ) {
		$target = '' === $link[1] ? $file : dirname( $file ) . '/' . $link[1];
		if ( ! is_file( $target ) || ! in_array( rawurldecode( $link[2] ), $heading_ids( $target ), true ) ) {
			$broken[] = $link[1] . '#' . $link[2];
		}
	}
	return $broken;
};

$failures = array();

// The check itself reports a wrong section and a missing article.
$fixture = tempnam( sys_get_temp_dir(), 'ec-docs-' );
file_put_contents( $fixture, "## What's **New**?\n\n## What’s New\n\n```\n## Code\n```\n\n[a](#whats-new) [b](#whats-new-1) [c](#code) [d](missing-article.md#setup) [e](https://example.com/#x)\n" );
$found = $broken_links( $fixture );
unlink( $fixture );
if ( array( '#code', 'missing-article.md#setup' ) !== $found ) {
	$failures[] = 'the link check missed or invented broken links: ' . implode( ', ', $found );
}

$files = glob( dirname( __DIR__, 2 ) . '/*/docs/user/*.md' );
$links = 0;
foreach ( $files as $file ) {
	$links += count( $section_links( $file ) );
	foreach ( $broken_links( $file ) as $link ) {
		$failures[] = basename( dirname( $file, 3 ) ) . '/docs/user/' . basename( $file ) . ' links to ' . $link;
	}
}
if ( 0 === $links ) {
	$failures[] = 'no section links found in the help articles';
}

if ( $failures ) {
	fwrite( STDERR, "Section links smoke test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

printf( "Section links smoke test passed (%d section links in %d articles).\n", $links, count( $files ) );
