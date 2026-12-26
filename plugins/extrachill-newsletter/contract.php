<?php
/**
 * Newsletter-owned snapshot and delegated operation readers.
 *
 * @package ExtraChillNewsletter
 */

defined( 'ABSPATH' ) || exit;
if ( defined( 'EXTRACHILL_NEWSLETTER_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_NEWSLETTER_CONTRACT_FILE', __FILE__ );

/**
 * Network option key holding the recent newsletters snapshot.
 */
defined( 'EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_OPTION' ) || define( 'EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_OPTION', 'extrachill_newsletter_recent_snapshot' );

/**
 * Number of newsletters kept in the snapshot (matches the sidebar).
 */
defined( 'EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_LIMIT' ) || define( 'EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_LIMIT', 3 );


if ( ! function_exists( 'extrachill_newsletter_build_recent_snapshot' ) ) {
	/**
	 * Build the recent newsletters snapshot from the current blog.
	 *
	 * Must run while the newsletter blog is the current blog.
	 *
	 * @return array<int, array{title: string, permalink: string, date: string}> Snapshot items.
	 */
	function extrachill_newsletter_build_recent_snapshot() {
		$query = new WP_Query(
			array(
				'post_type'      => 'newsletter',
				'posts_per_page' => EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_LIMIT,
				'post_status'    => 'publish',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);

		$items = array();
		foreach ( $query->posts as $newsletter_post ) {
			$newsletter_id = is_object( $newsletter_post ) ? (int) $newsletter_post->ID : (int) $newsletter_post;

			$items[] = array(
				'title'     => (string) get_the_title( $newsletter_id ),
				'permalink' => (string) get_permalink( $newsletter_id ),
				'date'      => (string) get_the_date( '', $newsletter_id ),
			);
		}

		return $items;
	}
}

if ( ! function_exists( 'extrachill_newsletter_refresh_recent_snapshot' ) ) {
	/**
	 * Rebuild and store the snapshot. Must run on the newsletter blog.
	 *
	 * @return array Snapshot items.
	 */
	function extrachill_newsletter_refresh_recent_snapshot() {
		$items = extrachill_newsletter_build_recent_snapshot();
		update_site_option( EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_OPTION, $items );

		return $items;
	}
}

if ( ! function_exists( 'extrachill_newsletter_get_recent_snapshot' ) ) {
	/**
	 * Get the recent newsletters snapshot.
	 *
	 * Reads the network option. When it is missing, builds it once on the
	 * newsletter blog (switching only if needed) and stores it.
	 *
	 * @return array<int, array{title: string, permalink: string, date: string}> Snapshot items.
	 */
	function extrachill_newsletter_get_recent_snapshot() {
		$snapshot = get_site_option( EXTRACHILL_NEWSLETTER_RECENT_SNAPSHOT_OPTION, false );
		if ( is_array( $snapshot ) ) {
			return $snapshot;
		}

		$newsletter_blog_id = (int) ec_get_blog_id( 'newsletter' );
		if ( ! $newsletter_blog_id ) {
			return array();
		}

		return ec_with_blog( $newsletter_blog_id, 'extrachill_newsletter_refresh_recent_snapshot' );
	}
}

if ( ! function_exists( 'extrachill_newsletter_get_delegated_campaign_post_source' ) ) {
	/** Read the immutable source receipt attached to one Newsletter record. */
	function extrachill_newsletter_get_delegated_campaign_post_source( $post_id ) {
		if ( ! is_int( $post_id ) || $post_id <= 0 ) {
			return null;
		}
		$receipt = get_site_option( 'extrachill_newsletter_delegated_post_' . get_current_blog_id() . '_' . $post_id, null );
		return is_array( $receipt ) ? $receipt : null;
	}
}

if ( ! function_exists( 'extrachill_newsletter_get_delegated_campaign_effect' ) ) {
	/** Read one exact durable effect receipt. */
	function extrachill_newsletter_get_delegated_campaign_effect( $post_id ) {
		if ( ! is_int( $post_id ) || $post_id <= 0 ) {
			return null;
		}
		$receipt = get_site_option( 'extrachill_newsletter_delegated_effect_' . get_current_blog_id() . '_' . $post_id, null );
		return is_array( $receipt ) && ( $receipt['newsletter_post_id'] ?? null ) === $post_id ? $receipt : null;
	}
}

if ( ! function_exists( 'extrachill_newsletter_get_operation_campaign_record' ) ) {
	/** Read one operation-bound record after verifying its durable source identity. */
	function extrachill_newsletter_get_operation_campaign_record( $operation_ref, array $input ) {
		if ( ! is_string( $operation_ref ) || ! preg_match( '/^dop_[a-f0-9]{64}$/', $operation_ref ) ) {
			return null;
		}

		$receipt = get_site_option( 'extrachill_newsletter_delegated_record_' . substr( $operation_ref, 4 ), null );
		if ( ! is_array( $receipt ) || ( $receipt['operation_ref'] ?? null ) !== $operation_ref || ( $receipt['source'] ?? null ) !== ( $input['source'] ?? null ) || ( $receipt['policy'] ?? null ) !== ( $input['policy'] ?? null ) ) {
			return null;
		}

		$post_id            = $receipt['newsletter_post_id'] ?? 0;
		$newsletter_blog_id = absint( ec_get_blog_id( 'newsletter' ) );
		if ( ! is_int( $post_id ) || $post_id <= 0 || ! $newsletter_blog_id ) {
			return null;
		}

		return ec_with_blog(
			$newsletter_blog_id,
			static function () use ( $post_id, $operation_ref, $input ) {
				$post = get_post( $post_id );
				if ( ! $post || 'newsletter' !== $post->post_type ) {
					return null;
				}
				$post_source = extrachill_newsletter_get_delegated_campaign_post_source( $post_id );
				if ( ! is_array( $post_source ) || ( $post_source['newsletter_post_id'] ?? null ) !== $post_id || ( $post_source['source'] ?? null ) !== $input['source'] || ( $post_source['policy'] ?? null ) !== $input['policy'] ) {
					return null;
				}

				$campaign_id          = get_post_meta( $post_id, '_sendy_campaign_id', true );
				$effect               = extrachill_newsletter_get_delegated_campaign_effect( $post_id );
				$effect_operation_ref = is_array( $effect ) ? (string) ( $effect['operation_ref'] ?? '' ) : '';
				if ( $operation_ref !== $effect_operation_ref ) {
					$campaign_id = null;
				}
				$validated = extrachill_newsletter_sanitize_delegated_campaign_result(
					array(
						'schema'     => 'extrachill-newsletter.delegated-campaign-result.v1',
						'status'     => 'executed',
						'record'     => array(
							'newsletter_post_id' => $post_id,
							'campaign_id'        => $campaign_id,
						),
						'error_code' => null,
					)
				);
				return array(
					'newsletter_post_id' => $post_id,
					'campaign_id'        => $validated['record']['campaign_id'] ?? null,
					'state'              => is_array( $effect ) ? (string) ( $effect['state'] ?? '' ) : (string) get_post_meta( $post_id, '_extrachill_newsletter_delegated_campaign_state', true ),
					'owns_effect'        => $operation_ref === $effect_operation_ref,
				);
			}
		);
	}
}

if ( ! function_exists( 'extrachill_newsletter_sanitize_delegated_campaign_result' ) ) {
	/** Keep persisted and projected owner results to bounded identifiers and codes. */
	function extrachill_newsletter_sanitize_delegated_campaign_result( array $result ) {
		$status = isset( $result['status'] ) && is_string( $result['status'] ) ? $result['status'] : '';
		if ( 'extrachill-newsletter.delegated-campaign-result.v1' !== ( $result['schema'] ?? null ) || ! in_array( $status, array( 'executed', 'no-op', 'failed' ), true ) ) {
			return null;
		}

		$record = null;
		if ( is_array( $result['record'] ?? null ) ) {
			$post_id     = $result['record']['newsletter_post_id'] ?? 0;
			$campaign_id = $result['record']['campaign_id'] ?? null;
			if ( ! is_int( $post_id ) || $post_id <= 0 || ( null !== $campaign_id && ( ! is_scalar( $campaign_id ) || ! preg_match( '/^[A-Za-z0-9._:-]{1,191}$/', (string) $campaign_id ) ) ) ) {
				return null;
			}
			$record = array(
				'newsletter_post_id' => $post_id,
				'campaign_id'        => null === $campaign_id || '' === $campaign_id ? null : (string) $campaign_id,
			);
		}

		$error_code = $result['error_code'] ?? null;
		if ( null !== $error_code && ( ! is_string( $error_code ) || ! preg_match( '/^newsletter_campaign_[a-z0-9_]{1,96}$/', $error_code ) ) ) {
			$error_code = 'newsletter_campaign_failed';
		}

		return array(
			'schema'     => 'extrachill-newsletter.delegated-campaign-result.v1',
			'status'     => $status,
			'record'     => $record,
			'error_code' => $error_code,
		);
	}
}
// CI probe.
