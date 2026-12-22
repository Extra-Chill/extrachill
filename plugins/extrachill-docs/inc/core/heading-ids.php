<?php
/**
 * GitHub-style heading ids on help articles.
 *
 * Help articles link to sections the way GitHub does ([Setup](#setup)). Ids are
 * added when a page renders, so pages published earlier work without a republish.
 *
 * @package ExtraChillDocs
 */

defined( 'ABSPATH' ) || exit;

/** Attribute list of an HTML tag, allowing ">" inside quoted values. */
const EXTRACHILL_DOCS_TAG_ATTRIBUTES = '(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*+)?';

/**
 * GitHub's anchor for a heading, before duplicate suffixes.
 *
 * @param string $heading_html Inner HTML of the heading.
 * @return string Anchor, or an empty string when nothing usable is left.
 */
function extrachill_docs_heading_slug( string $heading_html ): string {
	$text = html_entity_decode( wp_strip_all_tags( $heading_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = mb_strtolower( trim( $text ), 'UTF-8' );
	$text = (string) preg_replace( '/\s/u', ' ', $text );
	$text = (string) preg_replace( '/[^\p{L}\p{M}\p{Nd}\p{Pc}\- ]/u', '', $text );

	return str_replace( ' ', '-', $text );
}

/**
 * Read the id from a tag's attribute list.
 *
 * @param string $attributes Raw attributes.
 * @return string Decoded id, or an empty string.
 */
function extrachill_docs_tag_id( string $attributes ): string {
	preg_match_all( '/([^\s=>"\'\/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/', $attributes, $matches, PREG_SET_ORDER );
	foreach ( $matches as $match ) {
		if ( 'id' === strtolower( $match[1] ) ) {
			return html_entity_decode( ( $match[2] ?? '' ) . ( $match[3] ?? '' ) . ( $match[4] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
	}
	return '';
}

/**
 * Add an id to every h2 to h4 that has none.
 *
 * Ids already in the content are kept and never reused.
 *
 * @param string $html Rendered article HTML.
 * @return string
 */
function extrachill_docs_add_heading_ids( string $html ): string {
	$used = array();
	preg_match_all( '/<!--.*?-->(*SKIP)(*FAIL)|<[a-z][a-z0-9-]*(' . EXTRACHILL_DOCS_TAG_ATTRIBUTES . ')>/is', $html, $tags );
	foreach ( $tags[1] as $attributes ) {
		$id = extrachill_docs_tag_id( $attributes );
		if ( '' !== $id ) {
			$used[ $id ] = true;
		}
	}

	$result = preg_replace_callback(
		'/<!--.*?-->(*SKIP)(*FAIL)|<(h[2-4])(' . EXTRACHILL_DOCS_TAG_ATTRIBUTES . ')>(.*?)<\/\1\s*>/is',
		static function ( array $matches ) use ( &$used ): string {
			$slug = extrachill_docs_heading_slug( $matches[3] );
			if ( '' === $slug || '' !== extrachill_docs_tag_id( $matches[2] ) ) {
				return $matches[0];
			}

			$id = $slug;
			for ( $suffix = 1; isset( $used[ $id ] ); $suffix++ ) {
				$id = $slug . '-' . $suffix;
			}
			$used[ $id ] = true;

			// First attribute wins in HTML, so this also overrides an empty id.
			return '<' . $matches[1] . ' id="' . esc_attr( $id ) . '"' . substr( $matches[0], strlen( $matches[1] ) + 1 );
		},
		$html
	);

	return $result ?? $html;
}

/**
 * Add heading ids to the help article being viewed.
 *
 * Articles are child pages, including private team articles.
 *
 * @param string $content Page content.
 * @return string
 */
function extrachill_docs_filter_article_heading_ids( string $content ): string {
	if ( is_admin() || is_front_page() || ! is_singular( 'page' ) ) {
		return $content;
	}

	$page = get_queried_object();
	if ( ! $page instanceof WP_Post || (int) $page->post_parent <= 0 || get_the_ID() !== $page->ID ) {
		return $content;
	}

	return extrachill_docs_add_heading_ids( $content );
}
// Priority 9 runs after core's do_blocks (also 9, registered earlier) and before
// wptexturize (10), which turns typed hyphens into dashes GitHub would drop.
add_filter( 'the_content', 'extrachill_docs_filter_article_heading_ids', 9 );
