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
					unset( $item['image_source'] );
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
		if ( ! empty( $item['image'] ) || ! empty( $item['image_checked'] ) ) {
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
