<?php
/**
 * Keep deleted term archives reachable after a Data Machine merge.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Store site-scoped rules as origin + request path in the existing source column.
 * Legacy path-only rules continue to serve as network-wide fallbacks.
 *
 * @param \WP_Term $source Deleted term.
 * @param \WP_Term $target Surviving term.
 * @param string   $source_url Archive URL captured before deletion.
 */
function extrachill_seo_redirect_merged_term( \WP_Term $source, \WP_Term $target, string $source_url ): void {
	global $wpdb;

	$target_url = get_term_link( $target );
	if ( is_wp_error( $target_url ) ) {
		return;
	}

	$origin      = extrachill_seo_redirect_origin( home_url() );
	$source_path = extrachill_seo_normalize_redirect_url( $source_url );
	$target_path = extrachill_seo_normalize_redirect_url( $target_url );
	if ( '' === $origin || '' === $source_path || '' === $target_path || $source_path === $target_path || extrachill_seo_redirect_origin( $source_url ) !== $origin || extrachill_seo_redirect_origin( $target_url ) !== $origin ) {
		return;
	}

	extrachill_seo_redirects_create_table();
	$table = extrachill_seo_redirects_table();
	if ( ! extrachill_seo_save_term_merge_redirect( $origin . $source_path, $target_url, 301 ) ) {
		return;
	}

	// An absolute destination has the same meaning on every site. A relative
	// legacy destination can only be retargeted by shadowing it on this site.
	$absolute  = untrailingslashit( $source_url );
	$alternate = set_url_scheme( $absolute, str_starts_with( $absolute, 'https://' ) ? 'http' : 'https' );
	$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	$relative  = str_starts_with( $source_path, $home_path . '/' ) ? substr( $source_path, strlen( $home_path ) ) : $source_path;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the actual destinations before retargeting.
	$rules = $wpdb->get_results( $wpdb->prepare( 'SELECT id, from_url, to_url, status_code, active FROM %i WHERE to_url IN (%s, %s, %s, %s, %s, %s)', $table, $absolute, $absolute . '/', $alternate, $alternate . '/', $relative, $relative . '/' ) );
	foreach ( $rules as $rule ) {
		$from_path   = extrachill_seo_normalize_redirect_url( $rule->from_url );
		$from_origin = extrachill_seo_redirect_origin( $rule->from_url );
		if ( str_starts_with( $rule->to_url, '/' ) ) {
			// Resolve relative targets exactly as the matcher does (including a subdirectory home).
			if ( extrachill_seo_normalize_redirect_url( home_url( $rule->to_url ) ) !== $source_path || ( '' !== $from_origin && $origin !== $from_origin ) ) {
				continue;
			}
			if ( '' === $from_origin ) {
				$local_key = $origin . $from_path;
				if ( $rule->active && '' !== $from_path && $source_path !== $from_path && ! extrachill_seo_get_redirect_by_url( $from_path, true, false ) ) {
					extrachill_seo_save_term_merge_redirect( $local_key, $target_url, (int) $rule->status_code );
				}
				continue;
			}
		}

		// A rule starting on the surviving archive must not point to itself.
		// Leave a network-wide rule available on other sites; the matcher ignores
		// it on the destination site when it would redirect to the same path.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update the existing rule in place.
		$wpdb->update( $table, array( 'to_url' => $target_url ), array( 'id' => (int) $rule->id ), array( '%s' ), array( '%d' ) );
	}
}
add_action( 'datamachine_term_merged', __NAMESPACE__ . '\\extrachill_seo_redirect_merged_term', 10, 3 );

/**
 * Insert or update a scoped redirect without touching the legacy fallback.
 *
 * @param string $from Source origin and normalized request path.
 * @param string $to Destination URL.
 * @param int    $status HTTP redirect status.
 * @return bool Whether the scoped rule was saved.
 */
function extrachill_seo_save_term_merge_redirect( string $from, string $to, int $status ): bool {
	global $wpdb;

	$table = extrachill_seo_redirects_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Include inactive rules to respect the unique source key.
	$id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE from_url = %s', $table, $from ) );
	$data = array(
		'to_url'      => $to,
		'status_code' => $status,
		'active'      => 1,
	);
	if ( $id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve identity and hit history on updates.
		return false !== $wpdb->update( $table, $data, array( 'id' => (int) $id ), array( '%s', '%d', '%d' ), array( '%d' ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert a new scoped rule.
	return false !== $wpdb->insert( $table, $data + array(
		'from_url'   => $from,
		'created_by' => 'term_merge',
	), array( '%s', '%d', '%d', '%s', '%s' ) );
}
