<?php
/**
 * Validation for activity projections published by other sites.
 *
 * @package ExtraChillBlog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validate the shared versioned envelope used by activity owners.
 *
 * @param mixed $result Owner response.
 * @phpstan-assert-if-true array{schema_version: string, items: array} $result
 * @return bool
 */
function extrachill_blog_is_activity_projection( $result ) {
	return ! is_wp_error( $result )
		&& is_array( $result )
		&& array( 'schema_version', 'items' ) === array_keys( $result )
		&& '1' === $result['schema_version']
		&& is_array( $result['items'] );
}
