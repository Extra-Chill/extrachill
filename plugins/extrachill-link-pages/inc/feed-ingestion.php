<?php
/**
 * Scheduled RSS/Atom ingestion for Link Page feed sections.
 *
 * External feeds are fetched only by a background job, never while a page
 * renders. Saving a feed section registers or unregisters each `rss` source
 * in a small storage-site registry. An hourly wp-cron event polls every
 * registered source through Data Machine's HttpClient when it is loaded and
 * stores normalized, deduplicated items in the link page's
 * `_link_page_feed_items` meta. The `rss` feed source reads only that meta.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Meta key holding ingested items, keyed by source key. */
const EC_LINK_PAGE_FEED_ITEMS_META = '_link_page_feed_items';

/** Storage-site option mapping link page IDs to their registered rss sources. */
const EC_LINK_PAGE_FEED_REGISTRY_OPTION = 'ec_link_page_feed_ingestion';

/** Recurring poll hook and the one-off hook used right after a source is added. */
const EC_LINK_PAGE_FEED_POLL_HOOK = 'ec_link_pages_ingest_feeds';
const EC_LINK_PAGE_FEED_PAGE_HOOK = 'ec_link_pages_ingest_page_feeds';

/** Items kept per source after dedupe (the display cap is 25). */
const EC_LINK_PAGE_FEED_RETENTION = 25;

/** Uploads subdirectory holding resized feed thumbnails, one folder per link page. */
const EC_LINK_PAGE_FEED_THUMB_DIR = 'link-page-feed-thumbs';

/** Square edge, in pixels, of a stored feed thumbnail (2x+ the 60px card). */
const EC_LINK_PAGE_FEED_THUMB_SIZE = 160;

/** Largest source image downloaded for a thumbnail. */
const EC_LINK_PAGE_FEED_THUMB_MAX_BYTES = 5242880;

/** Thumbnail download attempts per source image before it is left imageless. */
const EC_LINK_PAGE_FEED_THUMB_MAX_ATTEMPTS = 4;

/** Stable key for one feed URL. */
function ec_link_page_feed_source_key( $url ) {
	return 'rss-' . substr( md5( strtolower( trim( (string) $url ) ) ), 0, 12 );
}

/** Return the rss sources configured on one link page, keyed by source key. */
function ec_link_page_configured_rss_sources( $link_page_id ) {
	$stored  = get_post_meta( $link_page_id, '_link_page_links', true );
	$sources = array();
	foreach ( is_array( $stored ) ? $stored : array() as $section ) {
		if ( ! is_array( $section ) || 'feed' !== ( $section['type'] ?? '' ) ) {
			continue;
		}
		foreach ( (array) ( $section['source_config']['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && 'rss' === ( $source['type'] ?? '' ) && ! empty( $source['url'] ) ) {
				$sources[ ec_link_page_feed_source_key( $source['url'] ) ] = (string) $source['url'];
			}
		}
	}
	return $sources;
}

/** Read the ingestion registry. */
function ec_link_page_feed_registry() {
	$registry = get_option( EC_LINK_PAGE_FEED_REGISTRY_OPTION, array() );
	return is_array( $registry ) ? $registry : array();
}

/**
 * Register or unregister one page's rss sources after a layout save.
 *
 * New sources get an immediate one-off ingestion; removed sources lose
 * their stored items.
 *
 * @param int      $link_page_id Link page ID.
 * @param string[] $meta_keys    Meta keys written by the save.
 * @return array{added: string[], removed: string[]}
 */
function ec_sync_link_page_feed_ingestion( $link_page_id, $meta_keys = array( '_link_page_links' ) ) {
	$result       = array(
		'added'   => array(),
		'removed' => array(),
	);
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ! in_array( '_link_page_links', (array) $meta_keys, true ) ) {
		return $result;
	}
	$sources  = ec_link_page_configured_rss_sources( $link_page_id );
	$registry = ec_link_page_feed_registry();
	$previous = is_array( $registry[ $link_page_id ] ?? null ) ? $registry[ $link_page_id ] : array();

	$result['added']   = array_map( 'strval', array_values( array_diff( array_keys( $sources ), array_keys( $previous ) ) ) );
	$result['removed'] = array_map( 'strval', array_values( array_diff( array_keys( $previous ), array_keys( $sources ) ) ) );
	if ( $sources ) {
		$registry[ $link_page_id ] = $sources;
	} else {
		unset( $registry[ $link_page_id ] );
	}
	if ( $sources !== $previous ) {
		update_option( EC_LINK_PAGE_FEED_REGISTRY_OPTION, $registry, false );
	}

	$stored = get_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, true );
	if ( is_array( $stored ) && array_diff_key( $stored, $sources ) ) {
		$kept = array_intersect_key( $stored, $sources );
		if ( $kept ) {
			update_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, $kept );
		} else {
			delete_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META );
		}
		ec_prune_link_page_feed_thumbnails( $link_page_id );
	}

	if ( $result['added'] ) {
		ec_schedule_link_page_feed_event( time(), EC_LINK_PAGE_FEED_PAGE_HOOK, array( $link_page_id ) );
	}
	ec_schedule_link_page_feed_ingestion();
	return $result;
}
add_action( 'ec_link_page_persistence_saved', 'ec_sync_link_page_feed_ingestion', 20, 2 );

/** Schedule a one-off event, preferring Action Scheduler when available. */
function ec_schedule_link_page_feed_event( $timestamp, $hook, $args ) {
	if ( function_exists( 'as_schedule_single_action' ) ) {
		return as_schedule_single_action( $timestamp, $hook, $args, 'extrachill-link-pages' );
	}
	if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( $hook, $args ) ) {
		return wp_schedule_single_event( $timestamp, $hook, $args );
	}
	return false;
}

/** Keep the hourly poll scheduled only while at least one source is registered. */
function ec_schedule_link_page_feed_ingestion() {
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		return;
	}
	$scheduled = wp_next_scheduled( EC_LINK_PAGE_FEED_POLL_HOOK );
	if ( ec_link_page_feed_registry() ) {
		if ( ! $scheduled && function_exists( 'wp_schedule_event' ) ) {
			wp_schedule_event( time() + 300, 'hourly', EC_LINK_PAGE_FEED_POLL_HOOK );
		}
	} elseif ( $scheduled ) {
		ec_unschedule_link_page_feed_ingestion();
	}
}

/** Remove the poll event (deactivation or empty registry). */
function ec_unschedule_link_page_feed_ingestion() {
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( EC_LINK_PAGE_FEED_POLL_HOOK );
	}
}

/** Poll every registered page on the canonical storage site. */
function ec_run_link_page_feed_ingestion() {
	return ec_with_link_page_storage_blog(
		static function () {
			$summary = array();
			foreach ( array_keys( ec_link_page_feed_registry() ) as $link_page_id ) {
				$summary[ $link_page_id ] = ec_ingest_link_page_feeds( (int) $link_page_id );
			}
			return $summary;
		}
	);
}
add_action( EC_LINK_PAGE_FEED_POLL_HOOK, 'ec_run_link_page_feed_ingestion' );

/** One-off ingestion for one page, run on the storage site. */
function ec_run_link_page_feed_ingestion_for_page( $link_page_id ) {
	return ec_with_link_page_storage_blog( static fn() => ec_ingest_link_page_feeds( (int) $link_page_id ) );
}
add_action( EC_LINK_PAGE_FEED_PAGE_HOOK, 'ec_run_link_page_feed_ingestion_for_page' );

/**
 * Fetch, parse and store every rss source configured on one page.
 *
 * A failed fetch or parse keeps the previously stored items and records the
 * error on that source.
 *
 * @param int $link_page_id Link page ID on the current (storage) site.
 * @return array<array-key, true|string> Per-source result keyed by source key: true or an error code.
 */
function ec_ingest_link_page_feeds( $link_page_id ) {
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ec_link_page_post_type() !== get_post_type( $link_page_id ) ) {
		return array();
	}
	$sources = ec_link_page_configured_rss_sources( $link_page_id );
	$stored  = get_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, true );
	$stored  = is_array( $stored ) ? $stored : array();
	$fresh   = array();
	$results = array();
	$budget  = 10;
	foreach ( $sources as $key => $url ) {
		$previous = is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array();
		$body     = ec_fetch_link_page_feed_url( $url );
		$parsed   = is_wp_error( $body ) ? $body : ec_parse_link_page_feed( $body );
		if ( is_wp_error( $parsed ) ) {
			$fresh[ $key ]   = array_merge(
				array(
					'url'   => $url,
					'title' => '',
					'items' => array(),
				),
				$previous,
				array( 'error' => $parsed->get_error_code() )
			);
			$results[ $key ] = (string) $parsed->get_error_code();
			continue;
		}
		$items           = ec_merge_link_page_ingested_items( $previous['items'] ?? array(), $parsed['items'] );
		$items           = ec_resolve_link_page_feed_item_images( $items );
		$items           = ec_resolve_link_page_feed_image_redirects( $items );
		$items           = ec_localize_link_page_feed_item_images( $link_page_id, $items, $budget );
		$fresh[ $key ]   = array(
			'url'        => $url,
			'title'      => '' !== $parsed['title'] ? $parsed['title'] : ( $previous['title'] ?? '' ),
			'fetched_at' => gmdate( DATE_ATOM ),
			'items'      => $items,
		);
		$results[ $key ] = true;
	}
	$written = ec_with_link_page_lock_scope(
		$link_page_id,
		static function () use ( $link_page_id, $fresh ) {
			// Sources removed while fetching are dropped, not resurrected.
			$fresh = array_intersect_key( $fresh, ec_link_page_configured_rss_sources( $link_page_id ) );
			if ( get_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, true ) === $fresh ) {
				return false;
			}
			if ( $fresh ) {
				update_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, $fresh );
			} else {
				delete_post_meta( $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META );
			}
			return true;
		}
	);
	if ( true === $written ) {
		ec_purge_link_page_after_mutation( $link_page_id );
	}
	ec_prune_link_page_feed_thumbnails( $link_page_id );
	return $results;
}

/**
 * GET a remote document, retrying with a browser user agent on HTTP 403.
 *
 * Uses Data Machine's HttpClient when it is loaded; otherwise WordPress HTTP.
 *
 * @param string $url       Absolute HTTP(S) URL.
 * @param int    $max_bytes Response size cap.
 * @return string|WP_Error Response body.
 */
function ec_fetch_link_page_feed_url( $url, $max_bytes = 2097152 ) {
	// Feed and item URLs are owner- or remote-supplied: refuse local and private hosts.
	if ( function_exists( 'wp_http_validate_url' ) && ! wp_http_validate_url( $url ) ) {
		return new WP_Error( 'link_page_feed_url_rejected', 'The feed URL is not a public HTTP(S) address.' );
	}
	$status = 0;
	foreach ( array( false, true ) as $browser_mode ) {
		if ( class_exists( '\DataMachine\Core\HttpClient' ) ) {
			$response = \DataMachine\Core\HttpClient::get(
				$url,
				array(
					'timeout'                   => 15,
					'limit_response_size'       => $max_bytes,
					'browser_mode'              => $browser_mode,
					'context'                   => 'Link Page feed ingestion',
					'log_response_body_preview' => false,
				)
			);
			if ( ! empty( $response['success'] ) ) {
				return (string) $response['data'];
			}
			$status = (int) ( $response['status_code'] ?? 0 );
		} elseif ( function_exists( 'wp_remote_get' ) ) {
			$args = array(
				'timeout'             => 15,
				'limit_response_size' => $max_bytes,
			);
			if ( $browser_mode ) {
				$args['user-agent'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
			}
			$response = wp_remote_get( $url, $args );
			$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( $status >= 200 && $status < 300 ) {
				return (string) wp_remote_retrieve_body( $response );
			}
		} else {
			return new WP_Error( 'link_page_feed_http_unavailable', 'No HTTP client is available for feed ingestion.' );
		}
		if ( 403 !== $status ) {
			break;
		}
	}
	return new WP_Error( 'link_page_feed_fetch_failed', 'The feed could not be fetched.', array( 'status' => $status ) );
}

/**
 * Parse RSS 2.0, RSS 1.0 (RDF) or Atom into normalized items.
 *
 * @param mixed $xml Raw feed document.
 * @return array{title: string, items: array<int, array<string, string>>}|WP_Error
 */
function ec_parse_link_page_feed( $xml ) {
	if ( ! is_string( $xml ) || '' === trim( $xml ) || ! function_exists( 'simplexml_load_string' ) ) {
		return new WP_Error( 'link_page_feed_invalid', 'The feed document is empty or unreadable.' );
	}
	$previous = libxml_use_internal_errors( true );
	$document = simplexml_load_string( trim( $xml ), 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( false === $document ) {
		return new WP_Error( 'link_page_feed_invalid', 'The feed document is not valid XML.' );
	}
	$root = strtolower( $document->getName() );
	if ( 'feed' === $root ) {
		$atom    = $document->children( 'http://www.w3.org/2005/Atom' );
		$atom    = count( $atom ) ? $atom : $document;
		$title   = (string) $atom->title;
		$entries = $atom->entry;
	} elseif ( 'rss' === $root ) {
		$title   = (string) $document->channel->title;
		$entries = $document->channel->item;
	} elseif ( 'rdf' === $root ) {
		$rss     = $document->children( 'http://purl.org/rss/1.0/' );
		$title   = (string) $rss->channel->title;
		$entries = $rss->item;
	} else {
		return new WP_Error( 'link_page_feed_invalid', 'The document is not an RSS or Atom feed.' );
	}
	$items = array();
	foreach ( $entries ?? array() as $entry ) {
		$item = 'feed' === $root ? ec_parse_link_page_atom_entry( $entry ) : ec_parse_link_page_rss_item( $entry );
		if ( '' !== $item['title'] && '' !== $item['url'] ) {
			$items[] = $item;
		}
	}
	return array(
		'title' => ec_link_page_feed_text( $title, 200 ),
		'items' => $items,
	);
}

/** Normalize one RSS 2.0 or RSS 1.0 item. */
function ec_parse_link_page_rss_item( SimpleXMLElement $entry ) {
	$dc      = $entry->children( 'http://purl.org/dc/elements/1.1/' );
	$content = (string) $entry->children( 'http://purl.org/rss/1.0/modules/content/' )->encoded;
	$link    = trim( (string) $entry->link );
	$guid    = trim( (string) $entry->guid );
	if ( '' === $guid ) {
		$attributes = $entry->attributes( 'http://www.w3.org/1999/02/22-rdf-syntax-ns#' );
		$guid       = trim( (string) ( $attributes['about'] ?? '' ) );
	}
	$image = ec_link_page_feed_media_image( $entry );
	if ( '' === $image ) {
		foreach ( $entry->enclosure as $enclosure ) {
			$attributes = $enclosure->attributes();
			if ( 0 === strpos( strtolower( (string) ( $attributes['type'] ?? '' ) ), 'image/' ) ) {
				$image = (string) ( $attributes['url'] ?? '' );
				break;
			}
		}
	}
	if ( '' === $image ) {
		$image = ec_link_page_feed_first_img( '' !== $content ? $content : (string) $entry->description );
	}
	$date = (string) $entry->pubDate; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- RSS element name.
	return ec_normalize_link_page_feed_item(
		array(
			'guid'    => $guid,
			'title'   => (string) $entry->title,
			'url'     => '' !== $link ? $link : ( preg_match( '#^https?://#i', $guid ) ? $guid : '' ),
			'date'    => '' !== $date ? $date : (string) $dc->date,
			'excerpt' => '' !== (string) $entry->description ? (string) $entry->description : $content,
			'image'   => $image,
		)
	);
}

/** Normalize one Atom entry. */
function ec_parse_link_page_atom_entry( SimpleXMLElement $entry ) {
	$atom = $entry->children( 'http://www.w3.org/2005/Atom' );
	$atom = count( $atom ) ? $atom : $entry;
	$url  = '';
	foreach ( $atom->link as $link ) {
		$attributes = $link->attributes();
		$rel        = (string) ( $attributes['rel'] ?? '' );
		if ( '' === $rel || 'alternate' === $rel ) {
			$url = (string) ( $attributes['href'] ?? '' );
			break;
		}
	}
	$image = ec_link_page_feed_media_image( $entry );
	if ( '' === $image ) {
		foreach ( $atom->link as $link ) {
			$attributes = $link->attributes();
			if ( 'enclosure' === (string) ( $attributes['rel'] ?? '' ) && 0 === strpos( strtolower( (string) ( $attributes['type'] ?? '' ) ), 'image/' ) ) {
				$image = (string) ( $attributes['href'] ?? '' );
				break;
			}
		}
	}
	$content = (string) $atom->content;
	if ( '' === $image ) {
		$image = ec_link_page_feed_first_img( '' !== $content ? $content : (string) $atom->summary );
	}
	$date = (string) $atom->published;
	return ec_normalize_link_page_feed_item(
		array(
			'guid'    => (string) $atom->id,
			'title'   => (string) $atom->title,
			'url'     => $url,
			'date'    => '' !== $date ? $date : (string) $atom->updated,
			'excerpt' => '' !== (string) $atom->summary ? (string) $atom->summary : $content,
			'image'   => $image,
		)
	);
}

/** Return the first image from media:content, media:group or media:thumbnail. */
function ec_link_page_feed_media_image( SimpleXMLElement $entry ) {
	$media = $entry->children( 'http://search.yahoo.com/mrss/' );
	foreach ( array( $media, $media->group ) as $scope ) {
		foreach ( $scope->content ?? array() as $content ) {
			$attributes = $content->attributes();
			$type       = strtolower( (string) ( $attributes['type'] ?? '' ) );
			$medium     = strtolower( (string) ( $attributes['medium'] ?? '' ) );
			$url        = (string) ( $attributes['url'] ?? '' );
			if ( '' !== $url && ( 'image' === $medium || 0 === strpos( $type, 'image/' ) || ( '' === $type && '' === $medium && preg_match( '/\.(jpe?g|png|gif|webp|avif)(\?|$)/i', $url ) ) ) ) {
				return $url;
			}
		}
	}
	foreach ( array( $media, $media->group ) as $scope ) {
		foreach ( $scope->thumbnail ?? array() as $thumbnail ) {
			$url = (string) ( $thumbnail->attributes()['url'] ?? '' );
			if ( '' !== $url ) {
				return $url;
			}
		}
	}
	return '';
}

/** Return the first <img> src in an HTML fragment. */
function ec_link_page_feed_first_img( $html ) {
	return preg_match( '/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', (string) $html, $match ) ? html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ) : '';
}

/** Collapse markup and entities into bounded plain text. */
function ec_link_page_feed_text( $value, $max_length ) {
	$text = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max_length ) {
		$text = rtrim( mb_substr( $text, 0, $max_length - 1 ) ) . '…';
	}
	return $text;
}

/** Return an absolute HTTP(S) URL or an empty string. */
function ec_link_page_feed_url( $url ) {
	$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
	return preg_match( '#^https?://#i', $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
}

/** Normalize a parsed item into the stored shape. */
function ec_normalize_link_page_feed_item( array $raw ) {
	$timestamp = strtotime( trim( (string) $raw['date'] ) );
	return array(
		'guid'    => substr( trim( (string) $raw['guid'] ), 0, 500 ),
		'title'   => ec_link_page_feed_text( $raw['title'], 300 ),
		'url'     => ec_link_page_feed_url( $raw['url'] ),
		'date'    => false === $timestamp ? '' : gmdate( DATE_ATOM, $timestamp ),
		'excerpt' => ec_link_page_feed_text( $raw['excerpt'], 300 ),
		'image'   => ec_link_page_feed_url( $raw['image'] ),
	);
}

/**
 * Merge freshly parsed items into stored ones, deduping by GUID then URL.
 *
 * Fresh values win, except that a cached image and first-seen date survive
 * when the feed omits them. Newest items are kept up to the retention cap.
 *
 * @param array $existing Previously stored items.
 * @param array $incoming Freshly parsed items.
 * @return array
 */
function ec_merge_link_page_ingested_items( array $existing, array $incoming ) {
	$merged = array();
	$guids  = array();
	$urls   = array();
	foreach ( array_merge( $existing, $incoming ) as $item ) {
		if ( ! is_array( $item ) || empty( $item['url'] ) || empty( $item['title'] ) ) {
			continue;
		}
		$index = null;
		if ( ! empty( $item['guid'] ) && isset( $guids[ $item['guid'] ] ) ) {
			$index = $guids[ $item['guid'] ];
		} elseif ( isset( $urls[ $item['url'] ] ) ) {
			$index = $urls[ $item['url'] ];
		}
		if ( null === $index ) {
			$index = count( $merged );
			if ( empty( $item['date'] ) ) {
				$item['date'] = gmdate( DATE_ATOM );
			}
			$merged[] = $item;
		} else {
			$previous       = $merged[ $index ];
			$incoming_image = (string) ( $item['image'] ?? '' );
			$item           = array_merge( $previous, array_filter( $item, static fn( $value ) => '' !== $value && null !== $value ) );
			// Keep the redirect-resolved image while the feed still names the same source image.
			if ( '' !== $incoming_image && isset( $previous['image_source'] ) ) {
				if ( $incoming_image === $previous['image_source'] ) {
					$item['image'] = $previous['image'];
				} else {
					unset( $item['image_source'], $item['image_local'], $item['image_failed_at'], $item['image_attempts'] );
				}
			}
			$merged[ $index ] = $item;
		}
		if ( ! empty( $item['guid'] ) ) {
			$guids[ $item['guid'] ] = $index;
		}
		$urls[ $item['url'] ] = $index;
	}
	usort( $merged, static fn( $left, $right ) => strtotime( $right['date'] ) <=> strtotime( $left['date'] ) );
	return array_slice( $merged, 0, EC_LINK_PAGE_FEED_RETENTION );
}

/**
 * Resolve og:image for imageless items at ingestion time, once per item.
 *
 * Disable with the `ec_link_page_feed_resolve_og_image` filter.
 *
 * @param array $items Stored items.
 * @return array
 */
function ec_resolve_link_page_feed_item_images( array $items ) {
	if ( ! apply_filters( 'ec_link_page_feed_resolve_og_image', true ) ) {
		return $items;
	}
	$budget = 5;
	foreach ( $items as &$item ) {
		// Items with an `image_source` had a feed image whose thumbnail failed; that is retried, not replaced.
		if ( ! empty( $item['image'] ) || ! empty( $item['image_checked'] ) || ! empty( $item['image_source'] ) ) {
			continue;
		}
		if ( $budget-- <= 0 ) {
			break;
		}
		$html                  = ec_fetch_link_page_feed_url( $item['url'], 262144 );
		$item['image']         = is_wp_error( $html ) ? '' : ec_link_page_feed_og_image( $html );
		$item['image_checked'] = true;
	}
	unset( $item );
	return $items;
}

/**
 * Replace each item image with its redirect target, once per source image.
 *
 * Hosts such as `*.files.wordpress.com` answer with a 302 that some browsers
 * render as a broken image. The original feed URL is kept in `image_source`
 * so later polls skip items already resolved. Disable with the
 * `ec_link_page_feed_resolve_image_redirects` filter.
 *
 * @param array $items Stored items.
 * @return array
 */
function ec_resolve_link_page_feed_image_redirects( array $items ) {
	if ( ! apply_filters( 'ec_link_page_feed_resolve_image_redirects', true ) ) {
		return $items;
	}
	$budget = 10;
	foreach ( $items as &$item ) {
		if ( empty( $item['image'] ) || isset( $item['image_source'] ) ) {
			continue;
		}
		if ( $budget-- <= 0 ) {
			break;
		}
		$item['image_source'] = $item['image'];
		$item['image']        = ec_resolve_link_page_feed_image_url( $item['image'] );
	}
	unset( $item );
	return $items;
}

/**
 * Follow up to three HTTP redirects for an image URL with HEAD requests.
 *
 * Returns the last public HTTP(S) URL reached; on any failure the input URL
 * is returned unchanged.
 *
 * @param string $url Absolute image URL.
 * @return string
 */
function ec_resolve_link_page_feed_image_url( $url ) {
	if ( ! function_exists( 'wp_safe_remote_head' ) ) {
		return $url;
	}
	$current = $url;
	for ( $hop = 0; $hop < 3; $hop++ ) {
		$response = wp_safe_remote_head(
			$current,
			array(
				'timeout'     => 5,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			break;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
			break;
		}
		$location = wp_remote_retrieve_header( $response, 'location' );
		$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
		if ( '' !== $location && ! preg_match( '#^https?://#i', $location ) && class_exists( 'WP_Http' ) ) {
			$location = WP_Http::make_absolute_url( $location, $current );
		}
		$next = ec_link_page_feed_url( $location );
		if ( '' === $next || $next === $current ) {
			break;
		}
		$current = $next;
	}
	return $current;
}

/**
 * Replace remote item images with small local thumbnails, at ingestion only.
 *
 * Each source image is downloaded once (through the same URL validation and
 * HTTP client as feeds), cropped to EC_LINK_PAGE_FEED_THUMB_SIZE square with
 * core's image editor, and saved under the storage site's uploads as
 * `link-page-feed-thumbs/{link_page_id}/{md5(source url)}.{ext}`. An existing
 * file for the same source URL is reused without a download. On failure the
 * item keeps no image and records `image_failed_at` and `image_attempts`;
 * later polls retry with backoff (see ec_link_page_feed_thumb_retry_due()).
 * The original feed URL stays in `image_source` so later polls keep the local
 * image. Retries share the per-run download budget. Disable with the
 * `ec_link_page_feed_local_thumbnails` filter.
 *
 * @param int   $link_page_id Link page ID on the storage site.
 * @param array $items        Stored items.
 * @param int   $budget       Remaining downloads for this run; decremented per download.
 * @return array
 */
function ec_localize_link_page_feed_item_images( $link_page_id, array $items, &$budget = 10 ) {
	if ( ! apply_filters( 'ec_link_page_feed_local_thumbnails', true ) || ! function_exists( 'wp_get_image_editor' ) ) {
		return $items;
	}
	$location = ec_link_page_feed_thumb_location( $link_page_id );
	if ( ! $location ) {
		return $items;
	}
	$now = time();
	foreach ( $items as &$item ) {
		if ( ! empty( $item['image_local'] ) ) {
			continue;
		}
		$retry = empty( $item['image'] );
		if ( $retry && ! ec_link_page_feed_thumb_retry_due( $item, $now ) ) {
			continue;
		}
		$attempts = $retry ? ec_link_page_feed_thumb_attempts( $item ) : 0;
		$source   = (string) ( $retry ? $item['image_source'] : ( $item['image_source'] ?? $item['image'] ) );
		$hash     = md5( $source );
		$file     = ec_link_page_feed_existing_thumb( $location['dir'], $hash );
		if ( '' === $file ) {
			if ( $budget <= 0 ) {
				continue;
			}
			--$budget;
			$file = ec_create_link_page_feed_thumb( $retry ? $source : (string) $item['image'], $location['dir'], $hash );
		}
		$item['image_source'] = $source;
		if ( '' === $file ) {
			// The kept `image_source` stops og:image lookup from replacing the failed image.
			$item['image']           = '';
			$item['image_attempts']  = $attempts + 1;
			$item['image_failed_at'] = $now;
			unset( $item['image_local'] );
			continue;
		}
		$item['image']       = $location['url'] . '/' . $file;
		$item['image_local'] = $file;
		unset( $item['image_failed_at'], $item['image_attempts'] );
	}
	unset( $item );
	return $items;
}

/**
 * Failed thumbnail downloads recorded for one item.
 *
 * Items stored before failures were timestamped (no image, an `image_source`
 * and no `image_failed_at`) count as one failed attempt.
 *
 * @param array $item Stored item.
 * @return int
 */
function ec_link_page_feed_thumb_attempts( array $item ) {
	if ( isset( $item['image_attempts'] ) ) {
		return max( 0, (int) $item['image_attempts'] );
	}
	return empty( $item['image'] ) && ! empty( $item['image_source'] ) ? 1 : 0;
}

/**
 * Whether a failed thumbnail should be downloaded again on this poll.
 *
 * Backoff after the 1st, 2nd and later failures is 1 hour, 6 hours and
 * 24 hours; after EC_LINK_PAGE_FEED_THUMB_MAX_ATTEMPTS failures the item
 * stays imageless until its feed image changes. Legacy failures without
 * `image_failed_at` are due immediately.
 *
 * @param array $item Stored item.
 * @param int   $now  Current Unix time.
 * @return bool
 */
function ec_link_page_feed_thumb_retry_due( array $item, $now ) {
	if ( ! empty( $item['image'] ) || empty( $item['image_source'] ) ) {
		return false;
	}
	$attempts = ec_link_page_feed_thumb_attempts( $item );
	if ( $attempts >= EC_LINK_PAGE_FEED_THUMB_MAX_ATTEMPTS ) {
		return false;
	}
	if ( ! isset( $item['image_failed_at'] ) ) {
		return true;
	}
	$backoff = array(
		1 => 3600,
		2 => 21600,
	);
	$delay   = $backoff[ $attempts ] ?? 86400;
	return (int) $now >= (int) $item['image_failed_at'] + $delay;
}

/**
 * Thumbnail directory and URL for one link page on the current site.
 *
 * @param int $link_page_id Link page ID.
 * @return array{dir: string, url: string}|null
 */
function ec_link_page_feed_thumb_location( $link_page_id ) {
	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id || ! function_exists( 'wp_upload_dir' ) ) {
		return null;
	}
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) || empty( $uploads['baseurl'] ) ) {
		return null;
	}
	$path = '/' . EC_LINK_PAGE_FEED_THUMB_DIR . '/' . $link_page_id;
	return array(
		'dir' => untrailingslashit( $uploads['basedir'] ) . $path,
		'url' => untrailingslashit( $uploads['baseurl'] ) . $path,
	);
}

/** Return the stored thumbnail file name for one source hash, or an empty string. */
function ec_link_page_feed_existing_thumb( $dir, $hash ) {
	foreach ( array( 'jpg', 'png', 'gif', 'webp', 'avif' ) as $extension ) {
		if ( is_file( $dir . '/' . $hash . '.' . $extension ) ) {
			return $hash . '.' . $extension;
		}
	}
	return '';
}

/**
 * Download one image and save a square thumbnail; return its file name or ''.
 *
 * @param string $url  Image URL to download.
 * @param string $dir  Destination directory.
 * @param string $hash Source URL hash used as the file name.
 * @return string
 */
function ec_create_link_page_feed_thumb( $url, $dir, $hash ) {
	$body = ec_fetch_link_page_feed_url( $url, EC_LINK_PAGE_FEED_THUMB_MAX_BYTES );
	// A body at the cap was truncated by the HTTP client.
	if ( is_wp_error( $body ) || '' === $body || strlen( $body ) >= EC_LINK_PAGE_FEED_THUMB_MAX_BYTES ) {
		return '';
	}
	$info       = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $body ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- remote bytes may not be an image.
	$extensions = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	);
	$extension  = is_array( $info ) ? ( $extensions[ $info['mime'] ] ?? '' ) : '';
	if ( '' === $extension || ! wp_mkdir_p( $dir ) ) {
		return '';
	}
	$temp = $dir . '/' . $hash . '.download';
	if ( false === file_put_contents( $temp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes into the plugin's own uploads folder during cron.
		return '';
	}
	$file   = '';
	$editor = wp_get_image_editor( $temp );
	if ( ! is_wp_error( $editor ) ) {
		$size = $editor->get_size();
		// Core refuses to crop an image already within both bounds; keep it as is.
		$resized = ( ! empty( $size['width'] ) && $size['width'] <= EC_LINK_PAGE_FEED_THUMB_SIZE && $size['height'] <= EC_LINK_PAGE_FEED_THUMB_SIZE )
			? true
			: $editor->resize( EC_LINK_PAGE_FEED_THUMB_SIZE, EC_LINK_PAGE_FEED_THUMB_SIZE, true );
		$saved   = is_wp_error( $resized ) ? $resized : $editor->save( $dir . '/' . $hash . '.' . $extension, $info['mime'] );
		if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && is_file( $saved['path'] ) ) {
			$file = basename( $saved['path'] );
		}
	}
	wp_delete_file( $temp );
	return $file;
}

/**
 * Delete thumbnails no longer referenced by any stored item of one page.
 *
 * Runs on the storage site after each ingestion and source sync, so images of
 * items that drop out of the retained 25 (or removed sources) go away.
 *
 * @param int $link_page_id Link page ID.
 * @return string[] Deleted file names.
 */
function ec_prune_link_page_feed_thumbnails( $link_page_id ) {
	$location = ec_link_page_feed_thumb_location( $link_page_id );
	if ( ! $location || ! is_dir( $location['dir'] ) ) {
		return array();
	}
	$keep   = array();
	$stored = get_post_meta( absint( $link_page_id ), EC_LINK_PAGE_FEED_ITEMS_META, true );
	foreach ( is_array( $stored ) ? $stored : array() as $feed ) {
		foreach ( (array) ( $feed['items'] ?? array() ) as $item ) {
			if ( ! empty( $item['image_local'] ) ) {
				$keep[ (string) $item['image_local'] ] = true;
			}
		}
	}
	$deleted = array();
	$files   = scandir( $location['dir'] );
	foreach ( false === $files ? array() : $files as $file ) {
		$path = $location['dir'] . '/' . $file;
		if ( '.' === $file || '..' === $file || isset( $keep[ $file ] ) || ! is_file( $path ) ) {
			continue;
		}
		wp_delete_file( $path );
		$deleted[] = $file;
	}
	return $deleted;
}

/** Extract og:image (or twitter:image) from an HTML document. */
function ec_link_page_feed_og_image( $html ) {
	if ( ! preg_match_all( '/<meta\b[^>]*>/i', (string) $html, $tags ) ) {
		return '';
	}
	$found = array();
	foreach ( $tags[0] as $tag ) {
		if ( preg_match( '/\b(?:property|name)\s*=\s*["\'](og:image(?::secure_url|:url)?|twitter:image)["\']/i', $tag, $name ) && preg_match( '/\bcontent\s*=\s*["\']([^"\']+)["\']/i', $tag, $content ) ) {
			$found[ strtolower( $name[1] ) ] = $found[ strtolower( $name[1] ) ] ?? $content[1];
		}
	}
	foreach ( array( 'og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image' ) as $key ) {
		$url = ec_link_page_feed_url( $found[ $key ] ?? '' );
		if ( '' !== $url ) {
			return $url;
		}
	}
	return '';
}

/** Stored state for one configured rss source, or an empty array. */
function ec_link_page_ingested_feed( $link_page_id, $source ) {
	if ( ! $link_page_id || empty( $source['url'] ) ) {
		return array();
	}
	$stored = get_post_meta( (int) $link_page_id, EC_LINK_PAGE_FEED_ITEMS_META, true );
	$feed   = is_array( $stored ) ? ( $stored[ ec_link_page_feed_source_key( $source['url'] ) ] ?? null ) : null;
	return is_array( $feed ) ? $feed : array();
}

/** Feed items callback for the rss source: stored items only, never a fetch. */
function ec_link_page_rss_feed_items( $context, $source, $limit = 10 ) {
	$feed  = ec_link_page_ingested_feed( (int) ( $context['link_page_id'] ?? 0 ), $source );
	$items = is_array( $feed['items'] ?? null ) ? $feed['items'] : array();
	return array_slice( $items, 0, max( 1, (int) $limit ) );
}

/** Display label: configured label, then the feed host without `www.`. */
function ec_link_page_rss_source_label( $link_page_id, $source ) {
	unset( $link_page_id );
	$label = trim( (string) ( $source['label'] ?? '' ) );
	if ( '' !== $label ) {
		return $label;
	}
	$host = strtolower( (string) wp_parse_url( (string) ( $source['url'] ?? '' ), PHP_URL_HOST ) );
	return '' !== $host ? (string) preg_replace( '/^www\./', '', $host ) : 'RSS';
}

/**
 * Find the feed a site advertises with `<link rel="alternate">`.
 *
 * Returns the first RSS or Atom alternate in document order, resolved
 * against the page URL, or an empty string.
 *
 * @param string $html     HTML document.
 * @param string $base_url URL the document was fetched from.
 * @return string
 */
function ec_link_page_feed_discover_link( $html, $base_url ) {
	if ( ! preg_match_all( '/<link\b[^>]*>/i', (string) $html, $tags ) ) {
		return '';
	}
	foreach ( $tags[0] as $tag ) {
		$attributes = array();
		if ( preg_match_all( '/\b(rel|type|href)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $pairs, PREG_SET_ORDER ) ) {
			foreach ( $pairs as $pair ) {
				$attributes[ strtolower( $pair[1] ) ] = html_entity_decode( ( $pair[2] ?? '' ) . ( $pair[3] ?? '' ) . ( $pair[4] ?? '' ), ENT_QUOTES, 'UTF-8' );
			}
		}
		$rels = preg_split( '/\s+/', strtolower( trim( $attributes['rel'] ?? '' ) ) );
		$type = strtolower( trim( $attributes['type'] ?? '' ) );
		if ( ! in_array( 'alternate', (array) $rels, true ) || ! in_array( $type, array( 'application/rss+xml', 'application/atom+xml' ), true ) || '' === trim( $attributes['href'] ?? '' ) ) {
			continue;
		}
		$url = ec_link_page_feed_url( ec_link_page_feed_absolute_url( trim( $attributes['href'] ), $base_url ) );
		if ( '' !== $url ) {
			return $url;
		}
	}
	return '';
}

/** Resolve a possibly relative href against an absolute base URL. */
function ec_link_page_feed_absolute_url( $href, $base_url ) {
	if ( preg_match( '#^https?://#i', $href ) ) {
		return $href;
	}
	$base = wp_parse_url( (string) $base_url );
	if ( ! is_array( $base ) || empty( $base['host'] ) ) {
		return '';
	}
	$scheme = strtolower( $base['scheme'] ?? 'https' );
	if ( 0 === strpos( $href, '//' ) ) {
		return $scheme . ':' . $href;
	}
	$origin = $scheme . '://' . $base['host'] . ( isset( $base['port'] ) ? ':' . $base['port'] : '' );
	if ( 0 === strpos( $href, '/' ) ) {
		return $origin . $href;
	}
	$path = $base['path'] ?? '/';
	$dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
	return $origin . ( '' !== $dir ? $dir : '/' ) . $href;
}

/**
 * Resolve any pasted URL (site homepage or feed) to a feed URL and title.
 *
 * Runs only while a feed section is saved, never during render. A URL that
 * is already a feed is kept. A web page is searched for an advertised feed.
 * A transient fetch failure keeps the URL as entered so background
 * ingestion can retry and report the error.
 *
 * @param string $url Absolute HTTP(S) URL.
 * @return array{url: string, title: string}|WP_Error
 */
function ec_discover_link_page_feed( $url ) {
	$body = ec_fetch_link_page_feed_url( $url, 1048576 );
	if ( is_wp_error( $body ) ) {
		if ( 'link_page_feed_url_rejected' === $body->get_error_code() ) {
			return new WP_Error( 'link_page_feed_url_rejected', $body->get_error_message(), array( 'status' => 400 ) );
		}
		return array(
			'url'   => $url,
			'title' => '',
		);
	}
	$parsed = ec_parse_link_page_feed( $body );
	if ( ! is_wp_error( $parsed ) ) {
		return array(
			'url'   => $url,
			'title' => $parsed['title'],
		);
	}
	$feed_url = ec_link_page_feed_discover_link( $body, $url );
	if ( '' === $feed_url ) {
		// Many sites (static WordPress front pages among them) serve a feed but
		// never advertise it. Probe the conventional locations on that site.
		$probed = ec_probe_link_page_feed_paths( $url );
		if ( is_array( $probed ) ) {
			return $probed;
		}
		return new WP_Error( 'link_page_feed_not_found', 'We couldn\'t find a feed at that address. ' . ec_link_page_feed_services_hint(), array( 'status' => 400 ) );
	}
	$feed_body = ec_fetch_link_page_feed_url( $feed_url );
	if ( is_wp_error( $feed_body ) && 'link_page_feed_url_rejected' === $feed_body->get_error_code() ) {
		return new WP_Error( 'link_page_feed_url_rejected', $feed_body->get_error_message(), array( 'status' => 400 ) );
	}
	$feed = is_wp_error( $feed_body ) ? $feed_body : ec_parse_link_page_feed( $feed_body );
	return array(
		'url'   => $feed_url,
		'title' => is_wp_error( $feed ) ? '' : $feed['title'],
	);
}

/**
 * Try the conventional feed locations on a site that advertises none.
 *
 * Returns the first candidate that parses as RSS or Atom, or null.
 *
 * @param string $url Page address the owner pasted.
 * @return array{url: string, title: string}|null
 */
function ec_probe_link_page_feed_paths( $url ) {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return null;
	}
	$origin = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	$path   = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	$bases  = array_unique( array( $origin . $path, $origin ) );
	/** Filters the paths tried, in order, when a page advertises no feed. */
	$paths = (array) apply_filters( 'ec_link_page_feed_probe_paths', array( '/feed/', '/rss.xml', '/atom.xml', '/index.xml' ) );
	foreach ( $bases as $base ) {
		foreach ( $paths as $candidate ) {
			$candidate_url = $base . '/' . ltrim( (string) $candidate, '/' );
			$body          = ec_fetch_link_page_feed_url( $candidate_url );
			if ( is_wp_error( $body ) ) {
				continue;
			}
			$feed = ec_parse_link_page_feed( $body );
			if ( ! is_wp_error( $feed ) ) {
				return array(
					'url'   => $candidate_url,
					'title' => $feed['title'],
				);
			}
		}
	}
	return null;
}

/** Plain-words list of services whose addresses connect. */
function ec_link_page_feed_services_hint() {
	return 'Blogs, newsletters and channels on Substack, WordPress, Medium, Ghost and YouTube work: paste the address you share.';
}

/**
 * Name of a known service without feeds that owns this URL's host, or ''.
 *
 * @param string $url Absolute URL.
 * @return string
 */
function ec_link_page_feedless_host( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	/**
	 * Filters hosts known to publish no RSS or Atom feed, as domain => name.
	 * Subdomains match their domain.
	 *
	 * @param array<string, string> $hosts Feedless hosts.
	 */
	foreach ( (array) apply_filters( 'ec_link_page_feedless_hosts', array( 'bandcamp.com' => 'Bandcamp' ) ) as $domain => $name ) {
		$domain = strtolower( (string) $domain );
		if ( '' !== $domain && ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) ) {
			return (string) $name;
		}
	}
	return '';
}

/**
 * Connect callback for the rss source: discover the feed behind a pasted URL.
 *
 * The discovered feed URL replaces `url`, the pasted address is kept in
 * `site_url`. The label stays optional; rendering falls back to the feed host.
 *
 * @param array $source  Source configuration being saved.
 * @param array $context Save context (unused).
 * @return array|WP_Error
 */
function ec_connect_link_page_rss_source( $source, $context = array() ) {
	unset( $context );
	$url = trim( (string) ( $source['url'] ?? '' ) );
	if ( '' === $url ) {
		return $source;
	}
	if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) ) {
		$url = 'https://' . ltrim( $url, '/' );
	}
	if ( ! preg_match( '#^https?://#i', $url ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
		return new WP_Error( 'invalid_link_page_feed_url', 'The feed URL must be an absolute HTTP(S) URL.', array( 'status' => 400 ) );
	}
	$feedless = ec_link_page_feedless_host( $url );
	if ( '' !== $feedless ) {
		return new WP_Error( 'link_page_feed_host_unsupported', sprintf( '%1$s pages don\'t have a feed, so they can\'t be added here. Add your %1$s link on the Links tab instead. ', $feedless ) . ec_link_page_feed_services_hint(), array( 'status' => 400 ) );
	}
	$discovered = ec_discover_link_page_feed( $url );
	if ( is_wp_error( $discovered ) ) {
		return $discovered;
	}
	$source['url'] = $discovered['url'];
	if ( $discovered['url'] !== $url ) {
		$source['site_url'] = $url;
	} else {
		unset( $source['site_url'] );
	}
	// An empty label is dropped so rendering falls back to the short feed host.
	if ( '' === trim( (string) ( $source['label'] ?? '' ) ) ) {
		unset( $source['label'] );
	}
	return $source;
}

/**
 * Read-only ingestion status for one rss source, for the editor.
 *
 * @param int   $link_page_id Link page ID.
 * @param array $source       Configured source.
 * @return array{state: string, fetched_at: string, item_count: int, title: string, error: string}
 */
function ec_link_page_rss_source_status( $link_page_id, $source ) {
	$feed     = ec_link_page_ingested_feed( (int) $link_page_id, $source );
	$messages = array(
		'link_page_feed_fetch_failed'     => 'The feed could not be fetched.',
		'link_page_feed_invalid'          => 'The address did not return a readable RSS or Atom feed.',
		'link_page_feed_url_rejected'     => 'The feed URL is not a public HTTP(S) address.',
		'link_page_feed_http_unavailable' => 'Feeds cannot be fetched on this site right now.',
	);
	$error    = (string) ( $feed['error'] ?? '' );
	$state    = 'pending';
	if ( '' !== $error ) {
		$state = 'error';
	} elseif ( ! empty( $feed['fetched_at'] ) ) {
		$state = 'ok';
	}
	return array(
		'state'      => $state,
		'fetched_at' => (string) ( $feed['fetched_at'] ?? '' ),
		'item_count' => is_array( $feed['items'] ?? null ) ? count( $feed['items'] ) : 0,
		'title'      => (string) ( $feed['title'] ?? '' ),
		'error'      => '' === $error ? '' : ( $messages[ $error ] ?? 'The feed could not be updated.' ),
	);
}
