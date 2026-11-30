<?php
/**
 * Feed section configuration and read-only platform source projection.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Source descriptors shared by the editor and ability schema. */
function ec_link_page_feed_sources() {
	return array_values( array_filter( ec_link_page_section_source_registry()->snapshot(), static fn( $source ) => is_callable( $source['feed_items'] ?? null ) ) );
}

/** Register the external source; it reads only items stored by background ingestion. */
function ec_register_link_page_feed_sources() {
	ec_register_link_page_section_source(
		'rss',
		array(
			'label'       => 'RSS / Atom',
			'feed_items'  => 'ec_link_page_rss_feed_items',
			'feed_schema' => array(
				'url'   => array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => 'Absolute HTTP(S) RSS or Atom URL. Polled hourly in the background; never fetched while a page renders.',
					'required'    => true,
				),
				'label' => array(
					'type'        => 'string',
					'description' => 'Optional source label shown when items span sources. Defaults to the feed host without www.',
					'maxLength'   => 100,
				),
			),
		)
	);
}
add_action( 'plugins_loaded', 'ec_register_link_page_feed_sources', 30 );

/** Validate the nested feed config at the persistence boundary. */
function ec_sanitize_link_page_feed_config( $config ) {
	$schema = ec_link_page_feed_config_schema();
	$valid  = rest_validate_value_from_schema( $config, $schema, 'source_config' );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$config = rest_sanitize_value_from_schema( $config, $schema, 'source_config' );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	$config += array(
		'limit'   => 10,
		'sources' => array(),
	);
	foreach ( $config['sources'] as &$source ) {
		if ( isset( $source['url'] ) ) {
			$source['url'] = ec_link_page_thumbnail_url( $source['url'] );
			if ( ! $source['url'] || ! wp_parse_url( $source['url'], PHP_URL_HOST ) ) {
				return new WP_Error( 'invalid_link_page_feed_url', 'The feed URL must be an absolute HTTP(S) URL.', array( 'status' => 400 ) );
			}
		}
	}
	unset( $source );
	return $config;
}

/** Merge only valid dated public items, with deterministic order for equal dates. */
function ec_merge_link_page_feed_items( array $groups, $limit = 10 ) {
	$items = array();
	foreach ( $groups as $source_index => $group ) {
		foreach ( $group['items'] as $item ) {
			$date = strtotime( $item['date'] ?? '' );
			$url  = ec_link_page_thumbnail_url( $item['url'] ?? '' );
			if ( false === $date || ! $url || empty( $item['title'] ) ) {
				continue;
			}
			$items[] = array(
				'title'        => $item['title'],
				'url'          => $url,
				'date'         => $date,
				'image'        => ec_link_page_thumbnail_url( $item['image'] ?? '' ),
				'excerpt'      => $item['excerpt'] ?? '',
				'source'       => $group['label'],
				'source_index' => $source_index,
			);
		}
	}
	usort( $items, static fn( $left, $right ) => $right['date'] <=> $left['date'] );
	return array_slice( $items, 0, max( 1, min( 25, (int) $limit ) ) );
}

/** Resolve visible feed sections only. RSS reads stored items; there is no render-time network path. */
function ec_render_link_page_feed( $section, $link_page_id ) {
	$config    = $section['source_config'] ?? array();
	$limit     = max( 1, min( 25, (int) ( $config['limit'] ?? 10 ) ) );
	$owner     = ec_get_link_page_owner( $link_page_id );
	$reference = is_array( $owner ) ? $owner['reference'] : '';
	$groups    = array();
	foreach ( $config['sources'] ?? array() as $source ) {
		$descriptor = ec_link_page_section_source_registry()->get( $source['type'] );
		if ( ! is_callable( $descriptor['feed_items'] ?? null ) ) {
			continue;
		}
		$context = array(
			'owner_reference' => $reference,
			'link_page_id'    => (int) $link_page_id,
		);
		$items   = ec_invoke_link_page_section_source_callback( $descriptor['feed_items'], array( $context, $source, $limit ) );
		if ( is_array( $items ) ) {
			$groups[] = array(
				'items' => $items,
				'label' => 'rss' === $source['type'] ? ec_link_page_rss_source_label( $link_page_id, $source ) : ( $descriptor['display_label'] ?? $descriptor['label'] ),
			);
		}
	}
	$items = ec_merge_link_page_feed_items( $groups, $limit );
	if ( ! $items ) {
		return '';
	}
	$show_sources = count( array_unique( array_column( $items, 'source_index' ) ) ) > 1;
	ob_start();
	require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/components/feed.php';
	return ob_get_clean();
}
