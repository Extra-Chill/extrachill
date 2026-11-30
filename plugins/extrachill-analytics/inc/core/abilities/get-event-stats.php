<?php
/**
 * Owner-scoped event analytics ability.
 *
 * @package ExtraChill\Analytics
 */

use ExtraChillEvents\Core\VenueMembershipRepository;

defined( 'ABSPATH' ) || exit;

/** Register the server-side read. */
function extrachill_analytics_register_get_event_stats_ability(): void {
	wp_register_ability(
		'extrachill/get-event-stats',
		array(
			'label'               => __( 'Get Event Stats', 'extrachill-analytics' ),
			'description'         => __( 'Returns human engagement for an authorized event, venue, or artist.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'event_id'        => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'venue_id'        => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'artist'          => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Canonical main-site artist term ID.', 'extrachill-analytics' ),
					),
					'date_range'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 90,
						'default' => 30,
					),
					'start_date'      => array( 'type' => 'string' ),
					'end_date'        => array( 'type' => 'string' ),
					'submitter_email' => array(
						'type'   => 'string',
						'format' => 'email',
					),
					'event_lifetime'  => array( 'type' => 'boolean' ),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_analytics_ability_get_event_stats',
			'permission_callback' => static fn() => is_user_logged_in() || extrachill_analytics_event_stats_is_system(),
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

/** Check the PHP-only scheduler context (never a request argument). */
function extrachill_analytics_event_stats_is_system(): bool {
	$is_system = 'DataMachine\Abilities\PermissionHelper::is_system_context';
	return is_callable( $is_system ) && true === $is_system();
}

/**
 * Resolve an authorized scope before reading the network analytics table.
 *
 * @param array $input Ability arguments.
 * @return array|WP_Error
 */
function extrachill_analytics_ability_get_event_stats( array $input ) {
	$scope = array_intersect_key( $input, array_flip( array( 'event_id', 'venue_id', 'artist', 'submitter_email' ) ) );
	$key   = array_key_first( $scope );
	$id    = filter_var( $scope[ $key ] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE ) ?? 0;
	$email = 'submitter_email' === $key ? strtolower( trim( (string) $scope[ $key ] ) ) : '';
	if ( 1 !== count( $scope ) || ( 'submitter_email' === $key ? ! is_email( $email ) : $id < 1 ) ) {
		return new WP_Error( 'invalid_event_stats_scope', __( 'Specify exactly one event_id, venue_id, or artist term ID.', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$window = extrachill_analytics_resolve_date_range( $input, 90 );
	if ( null === $window ) {
		$days   = max( 1, min( 90, (int) ( $input['date_range'] ?? 30 ) ) );
		$window = extrachill_analytics_resolve_date_range(
			array(
				'start_date' => gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ),
				'end_date'   => gmdate( 'Y-m-d' ),
			),
			90
		);
	}
	if ( is_wp_error( $window ) ) {
		return $window;
	}

	$denied  = new WP_Error( 'event_stats_forbidden', __( 'You do not have access to stats for this scope.', 'extrachill-analytics' ), array( 'status' => 403 ) );
	$user_id = get_current_user_id();
	$system  = extrachill_analytics_event_stats_is_system();
	if ( ! $system && ( ! $user_id || '' !== $email || ! empty( $input['event_lifetime'] ) ) ) {
		return $denied;
	}
	$staff = $system || is_super_admin( $user_id ) || ( function_exists( 'ec_is_team_member' ) && ec_is_team_member( $user_id ) );

	$events_blog = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'events' ) : 7;
	if ( ! is_multisite() || $events_blog < 1 || ! get_site( $events_blog ) ) {
		return new WP_Error( 'event_stats_unavailable', __( 'The Events site is unavailable.', 'extrachill-analytics' ), array( 'status' => 503 ) );
	}

	$term_id = $id;
	if ( 'artist' === $key ) {
		if ( ! $staff && ! extrachill_analytics_event_stats_owns_artist( $user_id, $id ) ) {
			return $denied;
		}
		if ( ! function_exists( 'extrachill_events_resolve_artist_term' ) ) {
			return $denied;
		}
		/** @var array{term_id:int,term_slug:string}|WP_Error $mapped */
		$mapped = extrachill_events_resolve_artist_term( $id, false );
		if ( is_wp_error( $mapped ) ) {
			return $mapped;
		}
		$term_id = (int) $mapped['term_id'];
		if ( $term_id < 1 ) {
			return $denied;
		}
	}

	switch_to_blog( $events_blog );
	try {
		if ( 'event_id' === $key ) {
			$post = get_post( $id );
			if ( ! $post || 'data_machine_events' !== $post->post_type || 'publish' !== $post->post_status
				|| ( ! $staff && ! extrachill_analytics_event_stats_owns_post( $user_id, $id ) ) ) {
				return $denied;
			}
			$posts = array( $post );
			if ( ! empty( $input['event_lifetime'] ) && strtotime( $post->post_date_gmt . ' UTC' ) ) {
				$window['start_at']   = $post->post_date_gmt;
				$window['start_date'] = substr( $post->post_date_gmt, 0, 10 );
			}
		} elseif ( 'submitter_email' === $key ) {
			$posts = get_posts(
				array(
					'post_type'      => 'data_machine_events',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'meta_key'       => '_datamachine_submitter_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Canonical submitter identity.
					'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact submitter scope, system only.
				)
			);
		} else {
			$taxonomy = 'artist' === $key ? 'artist' : 'venue';
			if ( 'venue' === $taxonomy && ! $staff && ! extrachill_analytics_event_stats_owns_venue( $user_id, $term_id ) ) {
				return $denied;
			}
			$term = get_term( $term_id, $taxonomy );
			if ( ! $term || is_wp_error( $term ) ) {
				return $denied;
			}
			$posts = get_posts(
				array(
					'post_type'              => 'data_machine_events',
					'post_status'            => 'publish',
					'posts_per_page'         => -1,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Exact indexed term relationship determines scope.
						array(
				'taxonomy'         => $taxonomy,
				'field'            => 'term_taxonomy_id',
				'terms'            => (int) $term->term_taxonomy_id,
				'include_children' => false,
					),
					),
				)
			);
		}
		$pages = array();
		foreach ( $posts as $post ) {
			$url     = extrachill_analytics_canonicalize_tracked_url( get_permalink( $post ) );
			$pages[] = array(
				'id'           => (int) $post->ID,
				'url'          => $url,
				'path'         => '' !== $url ? extrachill_analytics_normalize_route_path( $url ) : '',
				'published_at' => $post->post_date_gmt,
			);
		}
	} finally {
		restore_current_blog();
	}

	$result = extrachill_analytics_query_event_stats( $events_blog, $pages, $window, 'event_id' !== $key );
	unset( $scope['submitter_email'] );
	return is_wp_error( $result ) ? $result : array_merge( $scope, $window, $result );
}

/**
 * Test the active membership used by list-venue-memberships. The list ability
 * itself requires roster-management privileges, which regular members lack.
 *
 * @param int $user_id  Network user.
 * @param int $venue_id Events venue term.
 * @return bool
 */
function extrachill_analytics_event_stats_owns_venue( int $user_id, int $venue_id ): bool {
	return class_exists( VenueMembershipRepository::class ) && is_array( ( new VenueMembershipRepository() )->get_active( $venue_id, $user_id ) );
}

/**
 * Test membership in the profile bound to this canonical artist term.
 *
 * @param int $user_id Network user.
 * @param int $term_id Main-site artist term.
 * @return bool
 */
function extrachill_analytics_event_stats_owns_artist( int $user_id, int $term_id ): bool {
	$identity = function_exists( 'ec_get_artist_identity' ) ? ec_get_artist_identity( array( 'term_id' => $term_id ) ) : null;
	return ! empty( $identity['binding_valid'] ) && function_exists( 'ec_get_artists_for_user' )
		&& in_array( (int) $identity['profile_id'], ec_get_artists_for_user( $user_id ), true );
}

/**
 * Test event ownership in Events site context, without granting term-wide access.
 *
 * @param int $user_id  Network user.
 * @param int $event_id Events post ID.
 * @return bool
 */
function extrachill_analytics_event_stats_owns_post( int $user_id, int $event_id ): bool {
	$submitter = (int) get_post_meta( $event_id, '_datamachine_submitted_by', true );
	$email     = trim( (string) get_post_meta( $event_id, '_datamachine_submitter_email', true ) );
	if ( $user_id === $submitter || ( ! $submitter && '' !== $email && 0 === strcasecmp( $email, wp_get_current_user()->user_email ) ) ) {
		return true;
	}

	$venues = wp_get_post_terms( $event_id, 'venue', array( 'fields' => 'ids' ) );
	foreach ( is_array( $venues ) ? $venues : array() as $venue_id ) {
		if ( extrachill_analytics_event_stats_owns_venue( $user_id, (int) $venue_id ) ) {
			return true;
		}
	}

	if ( ! function_exists( 'ec_get_artists_for_user' ) || ! function_exists( 'ec_get_artist_identity' ) || ! function_exists( 'extrachill_events_resolve_artist_term' ) ) {
		return false;
	}
	$artists = wp_get_post_terms( $event_id, 'artist', array( 'fields' => 'ids' ) );
	if ( is_wp_error( $artists ) || ! $artists ) {
		return false;
	}
	foreach ( ec_get_artists_for_user( $user_id ) as $profile_id ) {
		$identity = ec_get_artist_identity( array( 'profile_id' => $profile_id ) );
		if ( empty( $identity['binding_valid'] ) ) {
			continue;
		}
		$mapped = extrachill_events_resolve_artist_term( (int) $identity['term_id'], false );
		if ( is_array( $mapped ) && in_array( (int) $mapped['term_id'], $artists, true ) ) {
			return true;
		}
	}
	return false;
}
