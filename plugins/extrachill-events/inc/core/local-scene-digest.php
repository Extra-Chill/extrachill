<?php
/**
 * Weekly Local Scene event digest.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interactivity-subscription-toggle.php';
require_once __DIR__ . '/event-date-only.php';

const EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER = 'extrachill-events-local-scene-digest';
const EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TYPE     = 'local_scene_weekly_digest';
const EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY   = 'local_scene_digest';
const EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY = 'location';
const EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_LIMIT    = 8;

/*
 * Venue show-updates scope (#1724): the same digest pipeline, scoped to one
 * venue term instead of one city. Its consent identity is separate from the
 * city digest so a fan can follow a venue without a Local Scene.
 */
const EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER = 'extrachill-events-venue-show-updates';
const EXTRACHILL_EVENTS_VENUE_UPDATES_TYPE     = 'venue_weekly_digest';
const EXTRACHILL_EVENTS_VENUE_UPDATES_ENTITY   = 'venue_show_updates';
const EXTRACHILL_EVENTS_VENUE_UPDATES_TAXONOMY = 'venue';

/**
 * Supported digest scopes.
 *
 * @return string[]
 */
function extrachill_events_digest_scopes(): array {
	return array( 'location', 'venue' );
}

/**
 * Normalize a digest scope, falling back to the city (location) scope.
 *
 * @param mixed $scope Requested scope.
 * @return string location|venue
 */
function extrachill_events_normalize_digest_scope( $scope ): string {
	$scope = is_string( $scope ) ? sanitize_key( $scope ) : '';
	return in_array( $scope, extrachill_events_digest_scopes(), true ) ? $scope : 'location';
}

/**
 * Describe one digest scope: its consent identity, producer and delivery labels.
 *
 * @param string $scope location|venue.
 * @return array{scope:string,entity:string,taxonomy:string,producer:string,type:string,utm_source:string,plural:string}
 */
function extrachill_events_digest_scope( string $scope ): array {
	if ( 'venue' === extrachill_events_normalize_digest_scope( $scope ) ) {
		return array(
			'scope'      => 'venue',
			'entity'     => EXTRACHILL_EVENTS_VENUE_UPDATES_ENTITY,
			'taxonomy'   => EXTRACHILL_EVENTS_VENUE_UPDATES_TAXONOMY,
			'producer'   => EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER,
			'type'       => EXTRACHILL_EVENTS_VENUE_UPDATES_TYPE,
			'utm_source' => 'venue_show_updates',
			'plural'     => 'venues',
		);
	}

	return array(
		'scope'      => 'location',
		'entity'     => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY,
		'taxonomy'   => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY,
		'producer'   => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER,
		'type'       => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TYPE,
		'utm_source' => 'local_scene_digest',
		'plural'     => 'locations',
	);
}

/**
 * Register recipient authorization.
 *
 * The signed unsubscribe route is an extrachill-api adapter over the
 * extrachill/unsubscribe-local-scene-digest ability.
 */
function extrachill_events_init_local_scene_digest(): void {
	add_filter( 'extrachill_users_entity_subscription_entities', 'extrachill_events_local_scene_digest_subscription_entities' );
	add_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer', 10, 4 );
}

/**
 * Register the digest-owned consent identities: city digest on the canonical
 * location taxonomy, venue show updates on the venue taxonomy.
 *
 * @param array $entities Registered entity-to-taxonomy mappings.
 * @return array
 */
function extrachill_events_local_scene_digest_subscription_entities( array $entities ): array {
	foreach ( extrachill_events_digest_scopes() as $scope ) {
		$definition                        = extrachill_events_digest_scope( $scope );
		$entities[ $definition['entity'] ] = $definition['taxonomy'];
	}
	return $entities;
}

/**
 * Authorize each digest producer for exactly its own scope's subscriptions.
 *
 * The city producer only resolves city digest consent; the venue producer
 * only resolves venue show-updates consent. Neither can read the other's
 * audience, and no other entity type is reachable through them.
 *
 * @param bool   $authorized Existing authorization decision.
 * @param string $producer   Requesting producer.
 * @param mixed  $entity     Normalized entity identity (expected array).
 * @param string $delivery   Delivery channel.
 * @return bool
 */
function extrachill_events_authorize_local_scene_digest_producer( $authorized, $producer, $entity, $delivery ): bool {
	foreach ( extrachill_events_digest_scopes() as $scope ) {
		$definition = extrachill_events_digest_scope( $scope );
		if ( $definition['producer'] !== $producer ) {
			continue;
		}

		return is_array( $entity )
			&& ( $entity['entity_type'] ?? '' ) === $definition['entity']
			&& ( $entity['taxonomy'] ?? '' ) === $definition['taxonomy']
			&& in_array( $delivery, array( 'notification', 'email' ), true );
	}

	return (bool) $authorized;
}

/**
 * Count confirmed subscribers per term for one digest scope.
 *
 * Reads the extrachill-users counts-only aggregate as the scope's own
 * producer, so no audience is ever resolved. Degrades to empty maps when
 * extrachill-users is absent or the read fails.
 *
 * @param string          $scope location|venue.
 * @param string|int|null $since Optional UTC datetime or timestamp; `new` counts rows created since.
 * @return array{total:array<string,int>,new:array<string,int>}
 */
function extrachill_events_digest_subscriber_counts( string $scope, $since = null ): array {
	$empty = array(
		'total' => array(),
		'new'   => array(),
	);
	if ( ! function_exists( 'extrachill_users_entity_subscription_counts' ) ) {
		return $empty;
	}

	$definition = extrachill_events_digest_scope( $scope );
	$counts     = extrachill_users_entity_subscription_counts( $definition['producer'], $definition['entity'], $definition['taxonomy'], $since );
	if ( is_wp_error( $counts ) ) {
		return $empty;
	}

	// Cross-plugin result: normalization fails closed on any unexpected shape.
	return array(
		'total' => extrachill_events_normalize_slug_counts( $counts['total'] ),
		'new'   => extrachill_events_normalize_slug_counts( $counts['new'] ),
	);
}

/**
 * Normalize a slug => count map, dropping empty slugs and non-positive counts.
 *
 * @param mixed $counts Candidate map.
 * @return array<string,int> Slug-sorted counts.
 */
function extrachill_events_normalize_slug_counts( $counts ): array {
	if ( ! is_array( $counts ) ) {
		return array();
	}

	$normalized = array();
	foreach ( $counts as $slug => $count ) {
		$slug  = sanitize_title( (string) $slug );
		$count = is_numeric( $count ) ? (int) $count : 0;
		if ( '' === $slug || $count <= 0 ) {
			continue;
		}
		$normalized[ $slug ] = ( $normalized[ $slug ] ?? 0 ) + $count;
	}
	ksort( $normalized, SORT_STRING );

	return $normalized;
}

/**
 * Run all canonical location digests and return privacy-safe task evidence.
 *
 * @param array $params Task parameters.
 * @return array Aggregate counts only.
 */
function extrachill_events_run_local_scene_digest( array $params = array() ): array {
	return extrachill_events_run_scoped_digest( 'location', $params );
}

/**
 * Run every venue's weekly "This week at {venue}" email (#1724).
 *
 * Only venues with at least one show-updates subscriber are walked, and a
 * venue with no qualified shows in the window sends nothing.
 *
 * @param array $params Task parameters.
 * @return array Aggregate counts only.
 */
function extrachill_events_run_venue_show_updates( array $params = array() ): array {
	return extrachill_events_run_scoped_digest( 'venue', $params );
}

/**
 * Resolve the terms one digest scope runs over.
 *
 * Cities are every city-depth location term. Venues are only the venue terms
 * someone subscribed to, so the weekly run never scans the whole taxonomy.
 *
 * @param string $scope location|venue.
 * @return WP_Term[]|WP_Error
 */
function extrachill_events_digest_scope_terms( string $scope ) {
	$definition = extrachill_events_digest_scope( $scope );
	if ( 'venue' === $definition['scope'] ) {
		$slugs = extrachill_users_entity_subscription_slugs( $definition['producer'], $definition['entity'], $definition['taxonomy'] );
		if ( is_wp_error( $slugs ) ) {
			return new WP_Error( 'venue_query_failed', 'Venue subscriptions could not be read.' );
		}
		$terms = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', (string) $slug, $definition['taxonomy'] );
			if ( $term instanceof WP_Term ) {
				$terms[] = $term;
			}
		}
		return $terms;
	}

	$terms = get_terms(
		array(
			'taxonomy'   => 'location',
			'hide_empty' => false,
		)
	);
	if ( is_wp_error( $terms ) ) {
		return new WP_Error( 'location_query_failed', 'Locations could not be read.' );
	}

	return array_values(
		array_filter(
			$terms,
			static function ( WP_Term $term ): bool {
				return count( get_ancestors( $term->term_id, 'location', 'taxonomy' ) ) >= 2;
			}
		)
	);
}

/**
 * Run one digest scope over all of its terms and return privacy-safe evidence.
 *
 * @param string $scope  location|venue.
 * @param array  $params Task parameters.
 * @return array Aggregate counts only.
 */
function extrachill_events_run_scoped_digest( string $scope, array $params = array() ): array {
	$definition = extrachill_events_digest_scope( $scope );
	$scope      = $definition['scope'];
	$plural     = $definition['plural'];
	$days       = min( 14, max( 1, absint( $params['days'] ?? 7 ) ) );
	$limit      = min( 20, max( 1, absint( $params['limit'] ?? EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_LIMIT ) ) );
	$dry_run    = ! empty( $params['dry_run'] );
	$counts     = array(
		$plural . '_scanned'          => 0,
		$plural . '_with_events'      => 0,
		'qualified_events'            => 0,
		'candidate_query_failures'    => 0,
		'candidate_queries_truncated' => 0,
		'recipients'                  => 0,
		'notifications_inserted'      => 0,
		'notifications_existing'      => 0,
		'notifications_released'      => 0,
		'notification_failures'       => 0,
		'emails_queued'               => 0,
		'email_failures'              => 0,
		'retryable_failures'          => 0,
	);

	$missing_scope_dependency = 'venue' === $scope && ! function_exists( 'extrachill_users_entity_subscription_slugs' );
	if ( $missing_scope_dependency || ! function_exists( 'data_machine_events_query_events' ) || ! function_exists( 'data_machine_events_parse_event_data' ) || ! function_exists( 'extrachill_users_entity_subscription_recipients' ) || ! absint( ec_get_blog_id( 'events' ) ) ) {
		$counts['retryable_failures'] = 1;
		return array(
			'dry_run'           => $dry_run,
			'counts'            => $counts,
			'failures'          => array( 'dependency_unavailable' => 1 ),
			'retryable_failure' => true,
		);
	}

	$terms = extrachill_events_digest_scope_terms( $scope );
	if ( is_wp_error( $terms ) ) {
		$counts['retryable_failures'] = 1;
		return array(
			'dry_run'           => $dry_run,
			'counts'            => $counts,
			'failures'          => array( $terms->get_error_code() => 1 ),
			'retryable_failure' => true,
		);
	}

	$failures = array();
	foreach ( $terms as $term ) {
		++$counts[ $plural . '_scanned' ];
		$query_evidence              = array();
		$candidates                  = extrachill_events_local_scene_digest_candidates( $term, $days, $query_evidence, $scope );
		$counts['qualified_events'] += count( $candidates );
		if ( ! empty( $query_evidence['failed'] ) ) {
			++$counts['candidate_query_failures'];
			++$counts['retryable_failures'];
			$failures['candidate_query_failed'] = ( $failures['candidate_query_failed'] ?? 0 ) + 1;
		}
		if ( ! empty( $query_evidence['truncated'] ) ) {
			++$counts['candidate_queries_truncated'];
			$failures['candidate_query_truncated'] = ( $failures['candidate_query_truncated'] ?? 0 ) + 1;
		}
		if ( empty( $candidates ) ) {
			continue;
		}
		++$counts[ $plural . '_with_events' ];

		// Cross-plugin results are a trust boundary: fail closed on any unexpected shape.
		/** @var mixed $recipient_ids */
		$recipient_ids = extrachill_users_entity_subscription_recipients( $definition['producer'], $definition['entity'], $definition['taxonomy'], $term->slug, 'notification' );
		/** @var mixed $email_ids */
		$email_ids = extrachill_users_entity_subscription_recipients( $definition['producer'], $definition['entity'], $definition['taxonomy'], $term->slug, 'email' );
		if ( is_wp_error( $recipient_ids ) || ! is_array( $recipient_ids ) || is_wp_error( $email_ids ) || ! is_array( $email_ids ) ) {
			++$counts['retryable_failures'];
			$failures['recipient_resolution_failed'] = ( $failures['recipient_resolution_failed'] ?? 0 ) + 1;
			continue;
		}

		/*
		 * The digest is keyed on the subscribed city (#1569). The subscription
		 * is the recipient's explicit consent for this city; their profile
		 * Local Scene is a separate field that email-only signup never
		 * overwrites and members can change at any time, so it must not
		 * silently veto delivery. Each subscribed city gets its own digest,
		 * claimed once per user, ISO week, and city by the receipt below.
		 */
		$email_ids = array_fill_keys( array_map( 'absint', $email_ids ), true );
		foreach ( array_values( array_unique( array_filter( array_map( 'absint', $recipient_ids ) ) ) ) as $user_id ) {
			++$counts['recipients'];
			$selected = extrachill_events_select_local_scene_digest_events( $candidates, $user_id, $limit );
			if ( empty( $selected ) || $dry_run ) {
				continue;
			}

			$result = extrachill_events_deliver_local_scene_digest( $user_id, $term, $selected, isset( $email_ids[ $user_id ] ), $scope );
			$status = $result['status'] ?? 'failed';
			if ( 'inserted' === $status ) {
				++$counts['notifications_inserted'];
			} elseif ( 'existing' === $status ) {
				++$counts['notifications_existing'];
			} else {
				++$counts['notification_failures'];
			}
			$reason = sanitize_key( $result['reason'] ?? '' );
			if ( '' !== $reason ) {
				$failures[ $reason ] = ( $failures[ $reason ] ?? 0 ) + 1;
			}
			if ( ! empty( $result['email_queued'] ) ) {
				++$counts['emails_queued'];
			} elseif ( ! empty( $result['email_failed'] ) ) {
				++$counts['email_failures'];
			}
			if ( ! empty( $result['receipt_released'] ) ) {
				++$counts['notifications_released'];
			}
			if ( ! empty( $result['retryable_failure'] ) ) {
				++$counts['retryable_failures'];
			}
		}
	}

	return array(
		'dry_run'           => $dry_run,
		'counts'            => $counts,
		'failures'          => $failures,
		'retryable_failure' => 0 < $counts['retryable_failures'],
	);
}

/**
 * Query, hydrate, and hard-gate one scope term's upcoming events.
 *
 * The city scope keeps only events whose single canonical location is the
 * city; the venue scope keeps only events whose single venue is the venue.
 * Every other gate (status, venue-local window, datetime validity) is shared.
 *
 * @param WP_Term    $location Canonical location term, or venue term for the venue scope.
 * @param int        $days     Upcoming window length.
 * @param array|null $evidence Aggregate query evidence populated by reference.
 * @param string     $scope    location|venue.
 * @param-out array{failed:bool,truncated:bool} $evidence
 * @return array Qualified event rows.
 */
function extrachill_events_local_scene_digest_candidates( WP_Term $location, int $days, ?array &$evidence = null, string $scope = 'location' ): array {
	global $wpdb;
	$scope         = extrachill_events_normalize_digest_scope( $scope );
	$taxonomy      = extrachill_events_digest_scope( $scope )['taxonomy'];
	$evidence      = array(
		'failed'    => false,
		'truncated' => false,
	);
	$now_timestamp = (int) apply_filters( 'extrachill_local_scene_digest_now', time() );
	$utc_now       = ( new DateTimeImmutable( '@' . $now_timestamp ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	$cap           = min( 1000, max( 20, absint( apply_filters( 'extrachill_local_scene_digest_candidate_cap', 250 ) ) ) );
	$query_error   = '';
	// WP_Query turns a database error into an empty list, and later queries clear the error, so read it right away.
	$read_error = static function ( $posts ) use ( &$query_error, $wpdb ) {
		$query_error = empty( $posts ) ? $wpdb->last_error : '';
		return $posts;
	};
	$wpdb->flush(); // An older error must not be blamed on this query.
	add_filter( 'posts_results', $read_error, PHP_INT_MIN );
	$query = data_machine_events_query_events(
		array(
			'status'      => 'publish',
			'date_start'  => $utc_now->modify( '-1 day' )->format( 'Y-m-d' ),
			'date_end'    => $utc_now->modify( '+' . ( $days + 1 ) . ' days' )->format( 'Y-m-d' ),
			'per_page'    => $cap + 1,
			'order'       => 'ASC',
			'tax_filters' => array( $taxonomy => array( (int) $location->term_id ) ),
		)
	);
	remove_filter( 'posts_results', $read_error, PHP_INT_MIN );
	if ( '' === $query_error && empty( $query['posts'] ) ) {
		// Date windows are read with direct SQL that never reaches posts_results.
		$query_error = (string) $wpdb->last_error;
	}
	if ( ! isset( $query['posts'] ) || ! is_array( $query['posts'] ) || '' !== $query_error ) {
		// The query contract always returns a posts list; anything else is a failed read.
		// WP_Query may have cached a failed read as an empty list; expire it so a retry reaches the database.
		wp_cache_set_posts_last_changed();
		$evidence['failed'] = true;
		return array();
	}
	$posts                 = $query['posts'];
	$evidence['truncated'] = count( $posts ) > $cap;
	$posts                 = array_slice( $posts, 0, $cap );
	$priority_events       = array_fill_keys( array_map( 'absint', function_exists( 'extrachill_get_priority_event_ids' ) ? extrachill_get_priority_event_ids() : array() ), true );
	$priority_venues       = array_fill_keys( array_map( 'absint', function_exists( 'ec_get_priority_venue_ids' ) ? ec_get_priority_venue_ids() : array() ), true );
	$candidates            = array();

	foreach ( $posts as $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			continue;
		}

		$venue_terms = wp_get_post_terms( $post->ID, 'venue' );
		if ( is_wp_error( $venue_terms ) || 1 !== count( $venue_terms ) ) {
			continue;
		}
		if ( 'venue' === $scope ) {
			$only_venue = reset( $venue_terms );
			if ( (int) $only_venue->term_id !== (int) $location->term_id ) {
				continue;
			}
		} else {
			$location_ids = wp_get_post_terms( $post->ID, 'location', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $location_ids ) || array( (int) $location->term_id ) !== array_values( array_unique( array_map( 'absint', $location_ids ) ) ) ) {
				continue;
			}
		}

		$data   = data_machine_events_parse_event_data( $post );
		$status = is_array( $data ) ? (string) ( $data['eventStatus'] ?? '' ) : '';
		if ( ! is_array( $data ) || ! in_array( $status, array( '', 'EventScheduled', 'EventRescheduled' ), true ) ) {
			continue;
		}

		$timezone_name = (string) ( $data['venueTimezone'] ?? '' );
		if ( ! in_array( $timezone_name, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) ) {
			continue;
		}
		$timezone = new DateTimeZone( $timezone_name );
		$start    = ( new DateTimeImmutable( '@' . $now_timestamp ) )->setTimezone( $timezone );
		$end      = $start->modify( '+' . $days . ' days' );
		// Date-only events (data-machine-events date-only flag) have no known
		// start time: anchor them at the start of their day and render the date
		// alone. An explicit 00:00 without the flag is a real midnight show.
		$date_only  = extrachill_events_is_date_only( $data, (int) $post->ID );
		$start_time = $date_only ? '00:00:00' : (string) ( $data['startTime'] ?? '' );
		if ( preg_match( '/^\d{2}:\d{2}$/', $start_time ) ) {
			$start_time .= ':00';
		}
		$source_datetime = (string) ( $data['startDate'] ?? '' ) . ' ' . $start_time;
		$date            = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $source_datetime, $timezone );
		$errors          = DateTimeImmutable::getLastErrors();
		if ( ! $date || ( false !== $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) || $date->format( 'Y-m-d H:i:s' ) !== $source_datetime || $date >= $end ) {
			continue;
		}
		// A date-only event stays in the window for its whole day.
		if ( $date_only ? $date->format( 'Y-m-d' ) < $start->format( 'Y-m-d' ) : $date < $start ) {
			continue;
		}

		$end_date     = (string) ( $data['endDate'] ?? '' );
		$end_time     = (string) ( $data['endTime'] ?? '' );
		$end_datetime = null;
		if ( '' !== $end_date || '' !== $end_time ) {
			if ( '' === $end_time ) {
				continue;
			}
			if ( preg_match( '/^\d{2}:\d{2}$/', $end_time ) ) {
				$end_time .= ':00';
			}
			if ( extrachill_events_local_scene_digest_is_placeholder_end( $end_date, $end_time, (string) ( $data['startDate'] ?? '' ) ) ) {
				$end_date = '';
				$end_time = '';
			}
		}
		if ( '' !== $end_time ) {
			$end_source   = ( '' !== $end_date ? $end_date : (string) ( $data['startDate'] ?? '' ) ) . ' ' . $end_time;
			$end_datetime = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $end_source, $timezone );
			$errors       = DateTimeImmutable::getLastErrors();
			if ( ! $end_datetime || ( false !== $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) || $end_datetime->format( 'Y-m-d H:i:s' ) !== $end_source || $end_datetime <= $date ) {
				continue;
			}
		}

		$url   = get_permalink( $post );
		$venue = reset( $venue_terms );
		if ( ! $url || ! wp_http_validate_url( $url ) ) {
			continue;
		}

		$artist_ids = wp_get_post_terms( $post->ID, 'artist', array( 'fields' => 'ids' ) );
		$performers = ! is_wp_error( $artist_ids ) ? array_map( static fn( $id ) => 'term:' . absint( $id ), $artist_ids ) : array();
		if ( empty( $performers ) && '' !== sanitize_title( $data['performer'] ?? '' ) ) {
			$performers[] = sanitize_title( $data['performer'] );
		}
		$price = trim( (string) ( $data['price'] ?? '' ) );
		$item  = array(
			'post_id'        => (int) $post->ID,
			'title'          => get_the_title( $post ),
			'url'            => $url,
			'datetime'       => $date,
			'end_datetime'   => $end_datetime,
			'date_only'      => $date_only,
			'venue_id'       => (int) $venue->term_id,
			'venue_name'     => $venue->name,
			'performer_keys' => array_values( array_unique( $performers ) ),
			'price'          => $price,
			'priority_event' => isset( $priority_events[ $post->ID ] ),
			'priority_venue' => isset( $priority_venues[ $venue->term_id ] ),
			'has_price'      => '' !== $price,
			'completeness'   => count( array_filter( array( $data['performer'] ?? '', $data['ticketUrl'] ?? '', $data['image'] ?? '', $price ) ) ),
		);
		$key   = sanitize_title( $item['title'] ) . '|' . $item['venue_id'] . '|' . $date->format( 'Y-m-d' );
		if ( ! isset( $candidates[ $key ] ) || extrachill_events_compare_local_scene_digest_events( $item, $candidates[ $key ] ) < 0 ) {
			$candidates[ $key ] = $item;
		}
	}

	$candidates = array_values( $candidates );
	usort( $candidates, 'extrachill_events_compare_local_scene_digest_events' );
	return $candidates;
}

/**
 * Deterministic priority comparator.
 *
 * @param array $a First event.
 * @param array $b Second event.
 * @return int Sort comparison.
 */
function extrachill_events_compare_local_scene_digest_events( array $a, array $b ): int {
	foreach ( array( 'priority_event', 'priority_venue', 'completeness', 'has_price' ) as $field ) {
		$comparison = (int) $b[ $field ] <=> (int) $a[ $field ];
		if ( 0 !== $comparison ) {
			return $comparison;
		}
	}
	$comparison = $a['datetime']->getTimestamp() <=> $b['datetime']->getTimestamp();
	return 0 !== $comparison ? $comparison : ( $a['post_id'] <=> $b['post_id'] );
}

/**
 * Select a bounded personalized list, with Going events in the first section.
 *
 * @param array $candidates Qualified location events.
 * @param int   $user_id    Recipient user ID.
 * @param int   $limit      Maximum selected events.
 * @return array Selected event rows.
 */
function extrachill_events_select_local_scene_digest_events( array $candidates, int $user_id, int $limit ): array {
	$going = array();
	$more  = array();
	$blog  = absint( ec_get_blog_id( 'events' ) );
	if ( ! $blog ) {
		return array();
	}
	foreach ( $candidates as $candidate ) {
		if ( function_exists( 'ec_users_is_event_marked' ) && ec_users_is_event_marked( $user_id, $candidate['post_id'], $blog ) ) {
			$going[] = $candidate;
		} else {
			$more[] = $candidate;
		}
	}

	$going_ids = array_fill_keys( array_column( $going, 'post_id' ), true );
	$ordered   = array_merge( $going, $more );
	if ( count( $ordered ) <= $limit ) {
		return extrachill_events_local_scene_digest_chronological( $ordered, $going_ids );
	}
	if ( count( $going ) >= $limit ) {
		return extrachill_events_local_scene_digest_chronological( array_slice( $going, 0, $limit ), $going_ids );
	}

	$selected = $going;
	$deferred = array();
	$venues   = array();
	$artists  = array();
	foreach ( $going as $event ) {
		$venues[ $event['venue_id'] ] = ( $venues[ $event['venue_id'] ] ?? 0 ) + 1;
		foreach ( $event['performer_keys'] as $performer_key ) {
			$artists[ $performer_key ] = ( $artists[ $performer_key ] ?? 0 ) + 1;
		}
	}
	foreach ( $more as $event ) {
		$venue_count = $venues[ $event['venue_id'] ] ?? 0;
		$artist_cap  = false;
		foreach ( $event['performer_keys'] as $performer_key ) {
			if ( ( $artists[ $performer_key ] ?? 0 ) >= 2 ) {
				$artist_cap = true;
				break;
			}
		}
		if ( $venue_count >= 2 || $artist_cap ) {
			$deferred[] = $event;
			continue;
		}
		$selected[]                   = $event;
		$venues[ $event['venue_id'] ] = $venue_count + 1;
		foreach ( $event['performer_keys'] as $performer_key ) {
			$artists[ $performer_key ] = ( $artists[ $performer_key ] ?? 0 ) + 1;
		}
		if ( count( $selected ) >= $limit ) {
			return extrachill_events_local_scene_digest_chronological( $selected, $going_ids );
		}
	}

	return extrachill_events_local_scene_digest_chronological( array_slice( array_merge( $selected, $deferred ), 0, $limit ), $going_ids );
}

/**
 * Present a selection in reading order: Going events first, each group by start time.
 *
 * Priority and diversity caps decide which events make the cut; they must not
 * decide the order a reader sees them in.
 *
 * @param array $events    Selected event rows.
 * @param array $going_ids Post IDs the recipient marked as attending, as keys.
 * @return array Chronologically ordered rows.
 */
function extrachill_events_local_scene_digest_chronological( array $events, array $going_ids ): array {
	usort(
		$events,
		static function ( array $a, array $b ) use ( $going_ids ): int {
			$group = (int) isset( $going_ids[ $b['post_id'] ] ) <=> (int) isset( $going_ids[ $a['post_id'] ] );
			if ( 0 !== $group ) {
				return $group;
			}
			$time = $a['datetime']->getTimestamp() <=> $b['datetime']->getTimestamp();
			return 0 !== $time ? $time : ( $a['post_id'] <=> $b['post_id'] );
		}
	);
	return $events;
}

/**
 * Whether an end time is the importer's end-of-day placeholder rather than a real end.
 *
 * Scrapers that lack an end time fill 23:59 on the start date; printing it would
 * tell readers every show runs until midnight.
 *
 * @param string $end_date   Raw end date, possibly empty.
 * @param string $end_time   Normalized H:i:s end time.
 * @param string $start_date Raw start date.
 * @return bool
 */
function extrachill_events_local_scene_digest_is_placeholder_end( string $end_date, string $end_time, string $start_date ): bool {
	return in_array( $end_time, array( '23:59:00', '23:59:59' ), true ) && ( '' === $end_date || $end_date === $start_date );
}

/**
 * Claim the weekly notification and enqueue email only for a new eligible claim.
 *
 * @param int     $user_id        Recipient user ID.
 * @param WP_Term $location       Canonical location term.
 * @param array   $events         Selected event rows.
 * @param bool    $email_eligible Whether email delivery is enabled.
 * @param string  $scope          location|venue.
 * @return array Delivery result.
 */
function extrachill_events_deliver_local_scene_digest( int $user_id, WP_Term $location, array $events, bool $email_eligible, string $scope = 'location' ): array {
	$definition = extrachill_events_digest_scope( $scope );
	$scope      = $definition['scope'];
	if ( ! function_exists( 'ec_users_notify_with_receipts' ) || ! function_exists( 'ec_users_release_notification_receipt' ) || ! function_exists( 'ec_get_network_bot_user_id' ) ) {
		return array(
			'status'            => 'failed',
			'reason'            => 'delivery_dependency_unavailable',
			'retryable_failure' => true,
		);
	}

	$actor_id = absint( ec_get_network_bot_user_id() );
	$link     = extrachill_events_local_scene_digest_tracked_url( get_term_link( $location ), $scope );
	if ( ! $actor_id || ! wp_http_validate_url( $link ) ) {
		return array(
			'status' => 'failed',
			'reason' => 'invalid_delivery_context',
		);
	}

	$week              = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'o-W' );
	$idempotency_key   = $week . ':' . $location->slug;
	$receipt           = ec_users_notify_with_receipts(
		array( $user_id ),
		array(
			'actor_id'            => $actor_id,
			'type'                => $definition['type'],
			/* translators: %s: venue name. */
			'title'               => 'venue' === $scope ? sprintf( __( 'This week at %s', 'extrachill-events' ), $location->name ) : __( 'Your Local Scene weekly picks are ready', 'extrachill-events' ),
			'link'                => $link,
			'item_id'             => $events[0]['post_id'],
			'producer'            => $definition['producer'],
			'idempotency_key'     => $idempotency_key,
			'producer_owns_email' => true,
		)
	);
	$recipient_receipt = is_array( $receipt['recipients'][ $user_id ] ?? null ) ? $receipt['recipients'][ $user_id ] : array();
	$status            = $recipient_receipt['status'] ?? 'failed';
	$notification_id   = absint( $recipient_receipt['notification_id'] ?? 0 );
	$result            = array(
		'status'            => $status,
		'email_queued'      => false,
		'email_failed'      => false,
		'receipt_released'  => false,
		'retryable_failure' => false,
	);
	if ( 'failed' === $status ) {
		$receipt_error    = sanitize_key( $recipient_receipt['error'] ?? '' );
		$stable_errors    = array( 'invalid_payload', 'invalid_actor', 'incomplete_idempotency', 'invalid_producer', 'invalid_idempotency_key', 'email_ownership_requires_idempotency', 'invalid_user', 'insert_failed', 'row_id_unavailable' );
		$result['reason'] = in_array( $receipt_error, $stable_errors, true ) ? 'notification_' . $receipt_error : 'notification_receipt_failed';
	}
	if ( 'inserted' === $status && ! $notification_id ) {
		$result['status'] = 'failed';
		$result['reason'] = 'invalid_delivery_receipt';
		return $result;
	}
	if ( 'inserted' !== $status || ! $email_eligible ) {
		return $result;
	}

	$user = get_userdata( $user_id );
	if ( ! $user instanceof WP_User || empty( $user->user_email ) || ! is_email( $user->user_email ) || ! function_exists( 'ec_send_email_queued' ) ) {
		return extrachill_events_release_local_scene_digest_receipt( $result, $notification_id, $user_id, $idempotency_key, false, $scope );
	}

	$email = extrachill_events_build_local_scene_digest_email( $user_id, $location, $events, $scope );
	if ( empty( $email['subject'] ) || empty( $email['body_html'] ) ) {
		return extrachill_events_release_local_scene_digest_receipt( $result, $notification_id, $user_id, $idempotency_key, false, $scope );
	}
	/** @var mixed $queue Cross-plugin result; fail closed on any unexpected shape. */
	$queue = ec_send_email_queued( // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- separated from the validated email assignment by a guard.
		array(
			'to'       => $user->user_email,
			'subject'  => $email['subject'],
			'template' => 'extrachill/branded',
			'context'  => array(
				'subject_html'   => esc_html( $email['subject'] ),
				'recipient_name' => $user->display_name,
				'body_html'      => $email['body_html'],
				'cta_url'        => $link,
				'cta_label'      => __( 'See Every Show', 'extrachill-events' ),
				'preheader'      => 'venue' === $scope
					/* translators: %s: subscribed venue name. */
					? sprintf( __( 'Upcoming shows at %s this week.', 'extrachill-events' ), $location->name )
					/* translators: %s: subscribed city name. */
					: sprintf( __( 'Upcoming shows picked for you in %s.', 'extrachill-events' ), $location->name ),
			),
		)
	);
	$result['email_queued'] = is_array( $queue ) && ! empty( $queue['success'] );
	if ( ! $result['email_queued'] ) {
		return extrachill_events_release_local_scene_digest_receipt( $result, $notification_id, $user_id, $idempotency_key, true, $scope );
	}
	return $result;
}

/**
 * Release a failed rich-email claim so a later task replay can retry.
 *
 * @param array  $result          Current delivery result.
 * @param int    $notification_id Claimed notification ID.
 * @param int    $user_id         Recipient user ID.
 * @param string $idempotency_key Producer replay key.
 * @param bool   $retryable       Whether successful release should retry the whole task.
 * @param string $scope           location|venue.
 * @return array Failed delivery result.
 */
function extrachill_events_release_local_scene_digest_receipt( array $result, int $notification_id, int $user_id, string $idempotency_key, bool $retryable = false, string $scope = 'location' ): array {
	$released = ec_users_release_notification_receipt(
		$notification_id,
		$user_id,
		extrachill_events_digest_scope( $scope )['producer'],
		$idempotency_key
	);

	$result['email_failed']      = true;
	$result['receipt_released']  = $released;
	$result['retryable_failure'] = $released && $retryable;
	$result['reason']            = $released ? 'email_enqueue_failed' : 'email_receipt_release_failed';
	return $result;
}

/**
 * Build the branded email's selected event list and scoped footer.
 *
 * @param int     $user_id  Recipient user ID.
 * @param WP_Term $location Canonical location term.
 * @param array   $events   Selected event rows.
 * @param string  $scope    location|venue.
 * @return array Email subject and body.
 */
function extrachill_events_build_local_scene_digest_email( int $user_id, WP_Term $location, array $events, string $scope = 'location' ): array {
	$scope   = extrachill_events_normalize_digest_scope( $scope );
	$subject = 'venue' === $scope
		/* translators: %s: venue name. */
		? sprintf( __( 'This week at %s', 'extrachill-events' ), $location->name )
		: __( "Your Local Scene: This Week's Shows", 'extrachill-events' );
	$going = array();
	$more  = array();
	$blog  = absint( ec_get_blog_id( 'events' ) );
	if ( ! $blog ) {
		return array(
			'subject'   => $subject,
			'body_html' => '',
		);
	}
	foreach ( $events as $event ) {
		$is_going = function_exists( 'ec_users_is_event_marked' ) && ec_users_is_event_marked( $user_id, $event['post_id'], $blog );
		if ( $is_going ) {
			$going[] = $event;
		} else {
			$more[] = $event;
		}
	}

	$intro = 'venue' === $scope
		/* translators: %s: venue name. */
		? sprintf( __( 'Here is what is on at %s this week.', 'extrachill-events' ), $location->name )
		/* translators: %s: Local Scene name. */
		: sprintf( __( 'Here is what is happening in %s this week.', 'extrachill-events' ), $location->name );
	$unsubscribe_label = 'venue' === $scope
		/* translators: %s: venue name. */
		? sprintf( __( 'Unsubscribe from %s show updates', 'extrachill-events' ), $location->name )
		: __( 'Unsubscribe from this Local Scene digest', 'extrachill-events' );
	$body  = '<p>' . esc_html( $intro ) . '</p>';
	$body .= extrachill_events_render_local_scene_digest_section( __( "You're Going", 'extrachill-events' ), $going, $scope );
	$body .= extrachill_events_render_local_scene_digest_section( __( 'More This Week', 'extrachill-events' ), $more, $scope );
	$body .= '<p style="font-size:13px"><a href="' . esc_url( extrachill_events_local_scene_digest_unsubscribe_url( $user_id, $location->slug, null, $scope ) ) . '">' . esc_html( $unsubscribe_label ) . '</a></p>';

	return array(
		'subject'   => $subject,
		'body_html' => $body,
	);
}

/**
 * Render one non-empty digest section.
 *
 * @param string $heading Section heading.
 * @param array  $events  Selected event rows.
 * @param string $scope   location|venue. Venue emails omit the repeated venue name.
 * @return string Section HTML.
 */
function extrachill_events_render_local_scene_digest_section( string $heading, array $events, string $scope = 'location' ): string {
	$scope = extrachill_events_normalize_digest_scope( $scope );
	if ( empty( $events ) ) {
		return '';
	}
	$html = '<h2>' . esc_html( $heading ) . '</h2><ul>';
	foreach ( $events as $event ) {
		$price = '';
		if ( $event['has_price'] ) {
			$price = in_array( strtolower( $event['price'] ), array( '0', '0.00', '$0', '$0.00', 'free' ), true ) ? __( 'Free', 'extrachill-events' ) : $event['price'];
		}
		$date_only = ! empty( $event['date_only'] );
		$details   = $event['datetime']->format( $date_only ? 'D, M j' : 'D, M j \a\t g:i A' );
		$event_end = $event['end_datetime'] ?? null;
		if ( $date_only ) {
			if ( $event_end instanceof DateTimeImmutable && $event['datetime']->format( 'Y-m-d' ) !== $event_end->format( 'Y-m-d' ) ) {
				$details .= ' - ' . $event_end->format( 'D, M j' );
			}
		} elseif ( $event_end instanceof DateTimeImmutable ) {
			$details .= $event['datetime']->format( 'Y-m-d' ) === $event_end->format( 'Y-m-d' )
				? ' - ' . $event_end->format( 'g:i A' )
				: ' - ' . $event_end->format( 'D, M j \a\t g:i A' );
		}
		if ( 'venue' !== $scope ) {
			$details .= ' · ' . $event['venue_name'];
		}
		if ( '' !== $price ) {
			$details .= ' · ' . $price;
		}
		$html .= '<li><a href="' . esc_url( extrachill_events_local_scene_digest_tracked_url( $event['url'], $scope ) ) . '"><strong>' . esc_html( $event['title'] ) . '</strong></a><br>' . esc_html( $details ) . '</li>';
	}
	return $html . '</ul>';
}

/**
 * Add generic campaign tags without embedding location identity.
 *
 * @param mixed  $url   Canonical URL or error.
 * @param string $scope location|venue.
 * @return string Tracked URL.
 */
function extrachill_events_local_scene_digest_tracked_url( $url, string $scope = 'location' ): string {
	if ( is_wp_error( $url ) || ! is_string( $url ) ) {
		return '';
	}
	return extrachill_events_local_scene_digest_add_query_args(
		$url,
		array(
			'utm_source'   => extrachill_events_digest_scope( $scope )['utm_source'],
			'utm_medium'   => 'email',
			'utm_campaign' => 'weekly_events',
		)
	);
}

/**
 * Mint a scope-specific signed unsubscribe URL valid for 30 days.
 *
 * City tokens keep their original claims; venue tokens add `scope: venue`
 * so one route and one ability serve both scopes.
 *
 * @param int      $user_id Recipient user ID.
 * @param string   $slug    Canonical location (or venue) slug.
 * @param int|null $expires Optional expiry timestamp.
 * @param string   $scope   location|venue.
 * @return string Signed URL.
 */
function extrachill_events_local_scene_digest_unsubscribe_url( int $user_id, string $slug, ?int $expires = null, string $scope = 'location' ): string {
	$slug    = sanitize_title( $slug );
	$expires = $expires ?? ( time() + 30 * DAY_IN_SECONDS );
	$claims  = compact( 'user_id', 'slug' );
	if ( 'venue' === extrachill_events_normalize_digest_scope( $scope ) ) {
		$claims['scope'] = 'venue';
	}
	$token = extrachill_sign( 'events.digest_unsubscribe', $claims, max( 1, min( 30 * DAY_IN_SECONDS, $expires - time() ) ) );
	return extrachill_events_local_scene_digest_add_query_args(
		rest_url( 'extrachill/v1/local-scene-digest/unsubscribe' ),
		array(
			'token' => $token,
		)
	);
}

/**
 * Add query values one at a time through WordPress' public API.
 *
 * @param string $url  Base URL.
 * @param array  $args Query arguments.
 * @return string URL with arguments.
 */
function extrachill_events_local_scene_digest_add_query_args( string $url, array $args ): string {
	foreach ( $args as $key => $value ) {
		$url = add_query_arg( $key, $value, $url );
	}
	return $url;
}

/**
 * Resolve one signed unsubscribe request into its standalone browser page.
 *
 * Backs the extrachill/unsubscribe-local-scene-digest ability. The public
 * `extrachill/v1/local-scene-digest/unsubscribe` route in extrachill-api is
 * the transport: GET asks for confirmation (scanner-safe, never mutates
 * consent) and POST performs the location-scoped unsubscribe.
 *
 * @param array $params  Signed request parameters (token, or legacy user/location/expires/signature).
 * @param bool  $is_post Whether the request is the confirming POST.
 * @return array{status: string, title: string, message: string, action_html: string, html: string}
 */
function extrachill_events_local_scene_digest_unsubscribe_page( array $params, bool $is_post ): array {
	$verified = extrachill_events_verify_local_scene_digest_unsubscribe( $params );
	if ( is_array( $verified ) && 'venue' === ( $verified['scope'] ?? '' ) ) {
		return extrachill_events_venue_updates_unsubscribe_page( $params, $is_post );
	}

	$action_html = '';
	if ( ! $is_post ) {
		$result = extrachill_events_local_scene_digest_unsubscribe_confirmation( $params );
		if ( is_wp_error( $result ) ) {
			$status  = 'invalid';
			$title   = __( 'Unsubscribe link invalid', 'extrachill-events' );
			$message = __( 'This unsubscribe link is invalid or has expired. You can manage this Local Scene subscription from its events page.', 'extrachill-events' );
		} else {
			$status      = 'confirm';
			$title       = __( 'Unsubscribe from weekly Local Scene picks?', 'extrachill-events' );
			$message     = __( 'This stops both the weekly email and its in-app update for this Local Scene only.', 'extrachill-events' );
			$action_html = $result['html'];
		}
	} else {
		$result = extrachill_events_local_scene_digest_unsubscribe( $params );
		if ( ! is_wp_error( $result ) ) {
			$status  = 'unsubscribed';
			$title   = __( "You're unsubscribed", 'extrachill-events' );
			$message = __( 'You will no longer receive the weekly email or its in-app update for this Local Scene. Your saved Local Scene and other notification preferences have not changed.', 'extrachill-events' );
		} elseif ( 'invalid_local_scene_digest_unsubscribe' === $result->get_error_code() ) {
			$status  = 'invalid';
			$title   = __( 'Unsubscribe link invalid', 'extrachill-events' );
			$message = __( 'This unsubscribe request is invalid or has expired. You can manage this Local Scene subscription from its events page.', 'extrachill-events' );
		} else {
			$status  = 'unavailable';
			$title   = __( 'Unsubscribe unavailable', 'extrachill-events' );
			$message = __( 'This subscription could not be updated right now. Please try again later or manage it from the Local Scene events page.', 'extrachill-events' );
		}
	}

	return array(
		'status'      => $status,
		'title'       => $title,
		'message'     => $message,
		'action_html' => $action_html,
		'html'        => extrachill_events_build_local_scene_digest_unsubscribe_page( $title, $message, $action_html ),
	);
}

/**
 * Venue show-updates copy for the shared signed unsubscribe page (#1724).
 *
 * Only reached once the token verified with `scope: venue`, so an invalid
 * link always falls through to the city copy above.
 *
 * @param array $params  Signed request parameters.
 * @param bool  $is_post Whether the request is the confirming POST.
 * @return array{status: string, title: string, message: string, action_html: string, html: string}
 */
function extrachill_events_venue_updates_unsubscribe_page( array $params, bool $is_post ): array {
	$action_html = '';
	if ( ! $is_post ) {
		$result      = extrachill_events_local_scene_digest_unsubscribe_confirmation( $params );
		$status      = is_wp_error( $result ) ? 'invalid' : 'confirm';
		$title       = is_wp_error( $result ) ? __( 'Unsubscribe link invalid', 'extrachill-events' ) : __( "Unsubscribe from this venue's show updates?", 'extrachill-events' );
		$message     = is_wp_error( $result ) ? __( 'This unsubscribe link is invalid or has expired. You can manage venue show updates from the venue page.', 'extrachill-events' ) : __( "This stops the weekly email and its in-app update for this venue only. Your tickets, RSVPs and other subscriptions don't change.", 'extrachill-events' );
		$action_html = is_wp_error( $result ) ? '' : $result['html'];
	} else {
		$result = extrachill_events_local_scene_digest_unsubscribe( $params );
		if ( ! is_wp_error( $result ) ) {
			$status  = 'unsubscribed';
			$title   = __( "You're unsubscribed", 'extrachill-events' );
			$message = __( 'You will no longer receive weekly show updates from this venue. Your other subscriptions have not changed.', 'extrachill-events' );
		} elseif ( 'invalid_local_scene_digest_unsubscribe' === $result->get_error_code() ) {
			$status  = 'invalid';
			$title   = __( 'Unsubscribe link invalid', 'extrachill-events' );
			$message = __( 'This unsubscribe request is invalid or has expired. You can manage venue show updates from the venue page.', 'extrachill-events' );
		} else {
			$status  = 'unavailable';
			$title   = __( 'Unsubscribe unavailable', 'extrachill-events' );
			$message = __( 'This subscription could not be updated right now. Please try again later.', 'extrachill-events' );
		}
	}

	return array(
		'status'      => $status,
		'title'       => $title,
		'message'     => $message,
		'action_html' => $action_html,
		'html'        => extrachill_events_build_local_scene_digest_unsubscribe_page( $title, $message, $action_html ),
	);
}

/**
 * Verify and normalize one signed unsubscribe request without mutating consent.
 *
 * @param array    $params Signed request parameters.
 * @param int|null $now    Verification time; defaults to now.
 * @return array|WP_Error
 */
function extrachill_events_verify_local_scene_digest_unsubscribe( array $params, ?int $now = null ) {
	$now    = $now ?? time();
	$token  = (string) ( $params['token'] ?? '' );
	$claims = extrachill_verify( 'events.digest_unsubscribe', $token, $now );
	if ( null !== $claims ) {
		$user_id   = (int) ( $claims['user_id'] ?? 0 );
		$slug      = sanitize_title( (string) ( $claims['slug'] ?? '' ) );
		$raw_scope = (string) ( $claims['scope'] ?? 'location' );
		$scope     = extrachill_events_normalize_digest_scope( $raw_scope );
		if ( $user_id > 0 && '' !== $slug && $scope === $raw_scope ) {
			return compact( 'user_id', 'slug', 'token', 'scope' );
		}
	} elseif ( $now < EXTRACHILL_SIGN_LEGACY_UNTIL ) {
		return extrachill_events_local_scene_digest_unsubscribe_legacy_verify( $params );
	}
	return new WP_Error( 'invalid_local_scene_digest_unsubscribe', __( 'This unsubscribe link is invalid or expired.', 'extrachill-events' ), array( 'status' => 403 ) );
}

/**
 * Temporary legacy verification; delete after the cutoff.
 *
 * @internal
 * @param array $params Signed request parameters.
 * @return array|WP_Error
 */
function extrachill_events_local_scene_digest_unsubscribe_legacy_verify( array $params ) {
	$user_id   = absint( $params['user'] ?? 0 );
	$slug      = sanitize_title( (string) ( $params['location'] ?? '' ) );
	$expires   = absint( $params['expires'] ?? 0 );
	$signature = (string) ( $params['signature'] ?? '' );
	$expected  = hash_hmac( 'sha256', $user_id . '|' . $slug . '|' . $expires, wp_salt( 'auth' ) );
	if ( ! $user_id || '' === $slug || $expires < time() || $expires > time() + 30 * DAY_IN_SECONDS || ! hash_equals( $expected, $signature ) ) {
		return new WP_Error( 'invalid_local_scene_digest_unsubscribe', __( 'This unsubscribe link is invalid or expired.', 'extrachill-events' ), array( 'status' => 403 ) );
	}

	$scope = 'location'; // Legacy links predate venue show updates.
	return compact( 'user_id', 'slug', 'expires', 'signature', 'scope' );
}

/**
 * Build a scanner-safe confirmation form without changing consent.
 *
 * @param array $params Signed request parameters.
 * @return array|WP_Error
 */
function extrachill_events_local_scene_digest_unsubscribe_confirmation( array $params ) {
	$verified = extrachill_events_verify_local_scene_digest_unsubscribe( $params );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}

	return array(
		'confirmed' => false,
		'html'      => extrachill_events_build_local_scene_digest_unsubscribe_form( $verified ),
	);
}

/**
 * Build the signed POST confirmation form.
 *
 * @param array $verified Verified signed payload.
 * @return string
 */
function extrachill_events_build_local_scene_digest_unsubscribe_form( array $verified ): string {
	$fields = '';
	$args   = isset( $verified['token'] ) ? array( 'token' => $verified['token'] ) : array(
		'user'      => $verified['user_id'],
		'location'  => $verified['slug'],
		'expires'   => $verified['expires'],
		'signature' => $verified['signature'],
	);
	foreach ( $args as $name => $value ) {
		$fields .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}
	$label = 'venue' === ( $verified['scope'] ?? 'location' ) ? __( 'Unsubscribe from this venue', 'extrachill-events' ) : __( 'Unsubscribe from this Local Scene', 'extrachill-events' );
	return '<form method="post" action="' . esc_url( rest_url( 'extrachill/v1/local-scene-digest/unsubscribe' ) ) . '">' . $fields . '<button type="submit">' . esc_html( $label ) . '</button></form>';
}

/**
 * Verify a signed POST and remove only its scope-specific consent (one city or one venue).
 *
 * @param array $params Signed request parameters.
 * @return array|WP_Error
 */
function extrachill_events_local_scene_digest_unsubscribe( array $params ) {
	$verified = extrachill_events_verify_local_scene_digest_unsubscribe( $params );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}
	if ( ! function_exists( 'extrachill_users_unsubscribe_from_entity' ) ) {
		return new WP_Error( 'local_scene_digest_unsubscribe_unavailable', __( 'Unsubscribe is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
	}

	$definition = extrachill_events_digest_scope( (string) ( $verified['scope'] ?? 'location' ) );
	$result     = extrachill_users_unsubscribe_from_entity( $verified['user_id'], $definition['entity'], $definition['taxonomy'], $verified['slug'] );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return array( 'unsubscribed' => true );
}

/**
 * Render the standalone browser confirmation used by the signed one-click route.
 *
 * The page is a bare document (no wp_head()/wp_footer()) so it stays light
 * for link scanners. Pages a person is expected to act on can opt in to
 * `$with_page_assets`, which lets site integrations enqueue scripts through
 * `extrachill_events_standalone_page_assets` and prints them before `</body>`.
 *
 * @param string $title            Page title.
 * @param string $message          Confirmation message.
 * @param string $action_html      Optional escaped action markup.
 * @param bool   $with_page_assets Whether to load integration scripts (e.g. analytics visitor identity).
 */
function extrachill_events_render_local_scene_digest_unsubscribe_page( string $title, string $message, string $action_html = '', bool $with_page_assets = false ): void {
	if ( ! headers_sent() ) {
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	$footer_html = $with_page_assets ? extrachill_events_standalone_page_scripts_html() : '';
	echo extrachill_events_build_local_scene_digest_unsubscribe_page( $title, $message, $action_html, $footer_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by dedicated builders.
	exit;
}

/**
 * Collect integration scripts for a standalone page that bypasses wp_head().
 *
 * Fires `extrachill_events_standalone_page_assets` so integrations enqueue
 * their own handles (Extra Chill Analytics hooks its view tracker here, which
 * mints the first-party `ec_vid` visitor cookie in the browser), then prints
 * the resulting script queue. Events never names another plugin's handle.
 *
 * @return string Script markup printed by WordPress, or '' when nothing was enqueued.
 */
function extrachill_events_standalone_page_scripts_html(): string {
	/**
	 * Fires while a standalone Events page (no wp_head()/wp_footer()) is built.
	 *
	 * Enqueue scripts here; they are printed before the closing body tag.
	 */
	do_action( 'extrachill_events_standalone_page_assets' );

	if ( ! function_exists( 'wp_print_scripts' ) ) {
		return '';
	}

	ob_start();
	wp_print_scripts();
	return (string) ob_get_clean();
}

/**
 * Build escaped standalone unsubscribe confirmation markup.
 *
 * @param string $title       Page title.
 * @param string $message     Confirmation message.
 * @param string $action_html Optional escaped action markup.
 * @param string $footer_html Optional script markup printed by WordPress.
 * @return string
 */
function extrachill_events_build_local_scene_digest_unsubscribe_page( string $title, string $message, string $action_html = '', string $footer_html = '' ): string {
	$html  = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $title ) . '</title>';
	$html .= '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f6f6f6;color:#222;margin:0;padding:0}.wrap{max-width:520px;margin:10vh auto;padding:2rem;background:#fff;border-radius:8px;box-shadow:0 1px 4px rgba(0,0,0,.08);text-align:center}h1{font-size:1.4rem;margin:0 0 1rem}p{line-height:1.5;margin:0 0 1.5rem}a,button{display:inline-block;color:#fff;background:#222;text-decoration:none;padding:.65rem 1.25rem;border:0;border-radius:6px;cursor:pointer}form{margin:0 0 1rem}</style>';
	$html .= '</head><body><div class="wrap"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p>' . $action_html . '<a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to Extra Chill Events', 'extrachill-events' ) . '</a></div>' . $footer_html . '</body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- action markup comes from the escaped form builder.
	return $html;
}

/**
 * Render the live digest subscription control fragment.
 *
 * Called by the merged archive scene prompt
 * (extrachill_events_render_archive_scene_cta, #847) when the current user
 * has the archived city saved — the old standalone opt-in panel stacked a
 * second sign-in ask above the calendar and no longer renders on its own.
 *
 * `extrachill/events` subscription-toggle piece: the caller owns the
 * interactive container (extrachill_events_subscription_toggle_attributes())
 * and the status element; this fragment supplies the toggle button, which
 * reads that container's context.
 *
 * @hook none (direct call from the merged scene prompt)
 */
function extrachill_events_render_local_scene_digest_control(): void {
	$term = extrachill_events_get_archive_scene_term();
	if ( null === $term ) {
		return;
	}
	echo extrachill_events_subscription_toggle_button( __( 'Subscribe to email + updates', 'extrachill-events' ), 'button-primary button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the toggle helper.
}
