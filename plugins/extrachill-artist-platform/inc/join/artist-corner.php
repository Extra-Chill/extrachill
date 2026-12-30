<?php
/**
 * Artist Corner handoff into the existing artist creator.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read the topic on Community, checking the current account before copying text.
 *
 * @param int $topic_id Community topic ID.
 * @return WP_Post|null
 */
function ec_artist_corner_topic( int $topic_id ): ?WP_Post {
	$blog_id = (int) ec_get_blog_id( 'community' );
	if ( ! $blog_id || ! $topic_id || ! function_exists( 'extrachill_community_artist_corner_source' ) ) {
		return null;
	}

	return ec_with_blog(
		$blog_id,
		static fn() => extrachill_community_artist_corner_source( $topic_id, get_current_user_id() )
	);
}

/**
 * Extract editable draft fields, never render topic markup in the creator.
 *
 * @param int $topic_id Community topic ID.
 * @return array Creator prefill, or an empty array for an invalid source.
 */
function ec_artist_corner_prefill( int $topic_id ): array {
	$topic = ec_artist_corner_topic( $topic_id );
	if ( ! $topic ) {
		return array();
	}

	// Copy prose and web links, not embeds, images, shortcodes, or block markup.
	$html = strip_shortcodes( $topic->post_content );
	$text = html_entity_decode( wp_strip_all_tags( preg_replace( '~</(?:p|div|li|blockquote)>|<br\s*/?>~i', "\n", $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$urls = wp_extract_urls( $text );
	$tags = new WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( array( 'tag_name' => 'A' ) ) ) {
		$href = $tags->get_attribute( 'href' );
		if ( is_string( $href ) ) {
			$urls[] = $href;
		}
	}

	$links = array();
	foreach ( $urls as $url ) {
		if ( preg_match( '~^https?://~i', $url ) && wp_parse_url( $url, PHP_URL_HOST ) ) {
			$safe_url = sanitize_url( $url, array( 'http', 'https' ) );
			if ( $safe_url ) {
				$links[] = $safe_url;
				$text    = str_replace( $url, '', $text );
			}
		}
	}

	// Topic titles usually name a song or release, so the member types the artist name.
	return array(
		'bio'   => sanitize_textarea_field( $text ),
		'links' => implode( "\n", array_unique( $links ) ),
	);
}
