<?php
/**
 * WebPage Schema
 *
 * Outputs WebPage or CollectionPage schema based on page type.
 * Links to WebSite and BreadcrumbList schemas.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Schema;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add WebPage schema to graph
 *
 * @param array $graph Current schema graph.
 * @return array Graph with the WebPage entity appended.
 */
function ec_seo_emit_webpage_schema( $graph ) {
		$site_base_url = ec_seo_get_schema_site_base_url();
		$current_url   = ec_seo_get_current_url();
		$page_url      = $current_url; // Preserve current page URL for breadcrumb reference.

		// Use canonical authority URL for taxonomy archives with cross-site authority.
	if ( is_tax() && function_exists( 'ec_get_canonical_authority_url' ) ) {
		$term          = get_queried_object();
		$authority_url = $term instanceof \WP_Term ? ec_get_canonical_authority_url( $term, $term->taxonomy ) : '';
		if ( $authority_url ) {
			$page_url = $authority_url;
		}
	}

		// Determine page type
		$page_type = 'WebPage';

	if ( is_home() || is_archive() ) {
		$page_type = 'CollectionPage';
	}

	if ( is_search() ) {
		$page_type = 'SearchResultsPage';
	}

		$webpage = array(
			'@type'      => $page_type,
			'@id'        => $page_url . '#webpage',
			'url'        => $page_url,
			'name'       => wp_get_document_title(),
			'isPartOf'   => array(
				'@id' => $site_base_url . '/#website',
			),
			'inLanguage' => 'en-US',
		);

		// Add breadcrumb reference for non-homepage.
		// Uses current site URL (not canonical authority) since breadcrumbs are site-specific navigation.
		if ( ! is_front_page() ) {
			$webpage['breadcrumb'] = array(
				'@id' => $current_url . '#breadcrumb',
			);
		}

		// Add description if available
		$description = \ExtraChill\SEO\Core\ec_seo_get_meta_description();
		if ( ! empty( $description ) ) {
			$webpage['description'] = $description;
		}

		// Virtual singular views query no post; they describe the global one, if any.
		$post = is_singular() ? get_queried_object() : null;
		if ( is_singular() && ! $post instanceof \WP_Post ) {
			$post = get_post();
		}

		// Add date info for singular content
		if ( $post instanceof \WP_Post ) {
			$date_published = get_the_date( 'c', $post );
			if ( $date_published ) {
				$webpage['datePublished'] = $date_published;
			}
			$date_modified = get_the_modified_date( 'c', $post );
			if ( $date_modified ) {
				$webpage['dateModified'] = $date_modified;
			}
		}

		// Add featured image for singular content
		if ( $post instanceof \WP_Post && has_post_thumbnail() ) {
			$image_id = get_post_thumbnail_id( $post->ID );
			$image    = $image_id ? wp_get_attachment_image_src( $image_id, 'full' ) : false;

			if ( $image ) {
				$webpage['primaryImageOfPage'] = array(
					'@type'  => 'ImageObject',
					'@id'    => $current_url . '#primaryimage',
					'url'    => $image[0],
					'width'  => $image[1],
					'height' => $image[2],
				);
			}
		}

		$graph[] = $webpage;

		return $graph;
}
add_filter( 'extrachill_seo_schema_graph', __NAMESPACE__ . '\\ec_seo_emit_webpage_schema' );
