<?php
/**
 * Render URL-labelled video links that bbPress autoembed misses.
 *
 * @package ExtraChillCommunity
 */

/**
 * Identify a supported video independently of URL form, tracking and start time.
 *
 * @param string $url    Shared URL or iframe source.
 * @param bool   $player Whether this is an existing iframe source.
 * @return string|null
 */
function extrachill_community_video_key( string $url, bool $player = false ): ?string {
	$parts = wp_parse_url( $url );
	if ( ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
		return null;
	}

	$host = strtolower( $parts['host'] ?? '' );
	$path = $parts['path'] ?? '';
	$id   = '';
	if ( $player && in_array( $host, array( 'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'youtube-nocookie.com' ), true ) ) {
		preg_match( '~^/embed/([\w-]+)/?$~D', $path, $match );
		$id = $match[1] ?? '';
	} elseif ( ! $player && 'youtu.be' === $host ) {
		$id = trim( $path, '/' );
	} elseif ( ! $player && in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com' ), true ) ) {
		if ( '/watch' === $path ) {
			wp_parse_str( $parts['query'] ?? '', $query );
			$id = $query['v'] ?? '';
		} elseif ( preg_match( '~^/shorts/([\w-]+)/?$~D', $path, $match ) ) {
			$id = $match[1];
		}
	}
	if ( is_string( $id ) && preg_match( '/^[a-zA-Z0-9_-]{11}$/D', $id ) ) {
		return 'youtube:' . $id;
	}

	if ( $player ) {
		return 'player.vimeo.com' === $host && preg_match( '~^/video/([0-9]+)/?$~D', $path, $match ) ? 'vimeo:' . $match[1] : null;
	}
	if ( in_array( $host, array( 'vimeo.com', 'www.vimeo.com' ), true ) && preg_match( '~^/(?:(?:channels/[^/]+|groups/[^/]+/videos|(?:album|showcase)/[0-9]+/video)/)?([0-9]+)(?:/[a-f0-9]+)?/?$~iD', $path, $match ) ) {
		return 'vimeo:' . $match[1];
	}
	return null;
}

/**
 * Replace standalone video links, or append a player after an inline link's paragraph.
 *
 * @param string $content Rendered bbPress content.
 * @param int    $post_id Topic or reply ID, independent of the loop's global post.
 * @return string
 */
function extrachill_community_embed_shared_videos( string $content, int $post_id = 0 ): string {
	global $wp_embed;

	if ( ! $post_id || false === stripos( $content, '<a' ) || ! $wp_embed instanceof WP_Embed ) {
		return $content;
	}
	// @phpstan-ignore function.alreadyNarrowedType (Older WordPress releases lack HTML token iteration.)
	if ( ! method_exists( 'WP_HTML_Tag_Processor', 'next_token' ) || ! bbp_use_autoembed() ) {
		return $content;
	}

	require_once __DIR__ . '/class-extrachill-community-video-html.php';

	list( $seen, $candidates ) = ( new Extrachill_Community_Video_HTML( $content ) )->scan_video_links( $content );
	if ( ! $candidates ) {
		return $content;
	}

	// Keep core's per-post cache without changing the global embed object's state.
	$embed          = clone $wp_embed;
	$embed->post_ID = $post_id;
	$edits          = array();
	$attempts       = 0;

	foreach ( $candidates as $link ) {
		if ( isset( $seen[ $link['key'] ] ) ) {
			continue;
		}
		// Bound both new players and cold-cache lookups, including failed ones.
		if ( 3 === $attempts ) {
			break;
		}
		++$attempts;
		$seen[ $link['key'] ] = true;
		$player               = $embed->shortcode( array(), $link['url'] );
		if ( false === $player ) {
			continue;
		}
		$tags = new WP_HTML_Tag_Processor( $player );
		if ( ! $tags->next_tag( array( 'tag_name' => 'IFRAME' ) ) ) {
			continue;
		}

		if ( $link['standalone'] ) {
			$edits[ $link['start'] ] = array( $link['end'] - $link['start'], $player );
		} else {
			$after               = $link['after_paragraph'];
			$edits[ $after ]   ??= array( 0, '' );
			$edits[ $after ][1] .= "\n" . $player;
		}
	}

	// Edit from the end so earlier token offsets remain valid.
	krsort( $edits, SORT_NUMERIC );
	foreach ( $edits as $start => list( $length, $replacement ) ) {
		$content = substr_replace( $content, $replacement, $start, $length );
	}
	return $content;
}

// Run after autoembed (2), Blocks Everywhere (8), display kses (10), and
// bbPress linkification/paragraph formatting (40/50). Revision logs are later (99).
add_filter( 'bbp_get_topic_content', 'extrachill_community_embed_shared_videos', 80, 2 );
add_filter( 'bbp_get_reply_content', 'extrachill_community_embed_shared_videos', 80, 2 );
