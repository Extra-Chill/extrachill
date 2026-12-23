<?php
/**
 * GitHub's rules for heading anchors, on plain text and without WordPress.
 *
 * @package ExtraChillDocs
 */

defined( 'ABSPATH' ) || exit;

/**
 * GitHub's anchor for a heading, before duplicate suffixes.
 *
 * @param string $text Heading text, without tags or entities.
 * @return string Anchor, or an empty string when nothing usable is left.
 */
function extrachill_docs_heading_slug( string $text ): string {
	$text = mb_strtolower( trim( $text ), 'UTF-8' );
	$text = (string) preg_replace( '/\s/u', ' ', $text );
	$text = (string) preg_replace( '/[^\p{L}\p{M}\p{Nd}\p{Pc}\- ]/u', '', $text );

	return str_replace( ' ', '-', $text );
}

/**
 * Reserve an unused id for a slug, suffixing repeats with -1, -2 and so on.
 *
 * @param string              $slug Heading slug.
 * @param array<string, true> $used Ids already on the page. The new id is added.
 * @return string
 */
function extrachill_docs_unique_heading_id( string $slug, array &$used ): string {
	$id = $slug;
	for ( $suffix = 1; isset( $used[ $id ] ); $suffix++ ) {
		$id = $slug . '-' . $suffix;
	}
	$used[ $id ] = true;

	return $id;
}
