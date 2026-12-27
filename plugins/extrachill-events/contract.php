<?php
/**
 * Extra Chill Events site contract (extrachill#2694, Phase 1 of #2690).
 *
 * Loaded on EVERY blog by extrachill-network's site contract loader
 * (inc/core/site-contracts.php, registry key `events`), and required by this
 * plugin itself on the Events blog. Both paths require_once the same real
 * file, so the second is a no-op.
 *
 * Contract rules (extrachill-network/docs/site-contracts.md):
 * - pure functions and registrations only: no render hooks, admin, assets or
 *   cron;
 * - depends only on core plus network-active plugins (extrachill-network);
 * - helpers that read Events data switch to the Events blog internally and
 *   return plain values, so callers on any blog get the real answer.
 *
 * Event timing: datamachine_get_event_timing() is owned by data-machine-events,
 * which is only active on the Events blog. extrachill_events_get_event_timing()
 * reads the same `datamachine_event_dates` table with the same rules instead
 * of editing data-machine-events. Its SQL fragments, clock and table names are
 * public so queries that join Events tables share the one definition.
 *
 * Every function is declared inside a function_exists() guard: conditional
 * declarations are not compile-time bound, so a second copy of this file (or
 * a test double declared first) can never cause a redeclare fatal. The
 * sentinel below makes a second copy at a different path a no-op too.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXTRACHILL_EVENTS_CONTRACT_FILE' ) ) {
	return;
}
define( 'EXTRACHILL_EVENTS_CONTRACT_FILE', __FILE__ );

if ( ! function_exists( 'extrachill_events_upcoming_published_count' ) ) {
	/**
	 * Count events starting today or later, or return null if storage is unavailable.
	 *
	 * The owner post type may not be registered in the origin process after
	 * switch_to_blog(). Query the dates table against Events local midnight.
	 */
	function extrachill_events_upcoming_published_count(): ?int {
		$blog_id = extrachill_events_contract_blog_id();
		if ( $blog_id < 1 ) {
			return null;
		}

		return extrachill_events_contract_run(
			static function () use ( $blog_id ): ?int {
				global $wpdb;

				$table = extrachill_events_table_names( $blog_id )['dates'];
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check whether the owner schema is installed.
				if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
					return null;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Landing-page metrics cache the result.
				return (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(DISTINCT post_id) FROM %i WHERE post_status = %s AND start_datetime >= %s',
						$table,
						'publish',
						current_time( 'Y-m-d' ) . ' 00:00:00'
					)
				);
			},
			$blog_id
		);
	}
}

if ( ! defined( 'EXTRACHILL_EVENTS_CONTRACT_ROUTES' ) ) {
	define(
		'EXTRACHILL_EVENTS_CONTRACT_ROUTES',
		array(
			'/extrachill/v1/events/',
			'/extrachill/v1/event-submissions',
			'/extrachill/v1/partner/',
			'/extrachill/v1/event-source/',
			'/extrachill/v1/where-to-play',
			'/extrachill/v1/local-scene-digest/unsubscribe',
			'/extrachill/v1/venues/',
		)
	);
}

/*
 * Query-string arg names that carry submit prefill, keyed by prefill field.
 *
 * Namespaced on purpose: `venue` (and `location`, `artist`, `festival`, …) are
 * public taxonomy query vars, so a bare `?venue=` makes WordPress resolve
 * /submit/ as a venue archive instead of the submission page (#963).
 */
if ( ! defined( 'EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS' ) ) {
	define(
		'EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS',
		array(
			'venue'  => 'submit_venue',
			'city'   => 'submit_city',
			'lineup' => 'submit_lineup',
		)
	);
}

// Transient prefix for an artist term's computed home city.
if ( ! defined( 'EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX' ) ) {
	define( 'EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX', 'ec_artist_home_city_' );
}

// How long a computed home city is reused.
if ( ! defined( 'EXTRACHILL_EVENTS_ARTIST_HOME_CITY_TTL' ) ) {
	define( 'EXTRACHILL_EVENTS_ARTIST_HOME_CITY_TTL', 12 * 3600 );
}

// ---- Owner-blog plumbing.
if ( ! function_exists( 'extrachill_events_contract_blog_id' ) ) {
	/**
	 * The Events blog a contract helper reads from.
	 *
	 * @param int $blog_id Explicit Events blog ID, or 0 for the canonical one.
	 * @return int 0 when no Events blog resolves.
	 */
	function extrachill_events_contract_blog_id( int $blog_id = 0 ): int {
		if ( $blog_id > 0 ) {
			return $blog_id;
		}

		return (int) ec_get_blog_id( 'events' );
	}
}

if ( ! function_exists( 'extrachill_events_contract_run' ) ) {
	/**
	 * Run a callback on the Events blog and return its result.
	 *
	 * Reuses extrachill-network's ec_with_blog(), which skips the switch when
	 * the Events blog is already current and restores the caller's blog in
	 * `finally`. When no Events blog resolves there is no other blog to switch
	 * to, so the callback runs in place.
	 *
	 * @template T
	 * @param callable(): T $callback Callback.
	 * @param int           $blog_id  Explicit Events blog ID, or 0 for the canonical one.
	 * @return T
	 */
	function extrachill_events_contract_run( callable $callback, int $blog_id = 0 ) {
		$blog_id = extrachill_events_contract_blog_id( $blog_id );
		if ( $blog_id < 1 ) {
			return $callback();
		}

		return ec_with_blog( $blog_id, $callback );
	}
}

if ( ! function_exists( 'extrachill_events_read_upcoming_term_counts' ) ) {
	/**
	 * Read the warm bulk term-count cache on Events, or null on a cold miss.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param int    $blog_id  Events blog ID.
	 * @return array|null
	 */
	function extrachill_events_read_upcoming_term_counts( string $taxonomy, int $blog_id ): ?array {
		if ( $blog_id < 1 || ! preg_match( '/\A[a-z0-9_-]+\z/', $taxonomy ) ) {
			return null;
		}

		return extrachill_events_contract_run(
			static function () use ( $taxonomy ): ?array {
				$terms = get_transient( 'ec_upcoming_counts_' . $taxonomy );
				return is_array( $terms ) ? $terms : null;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_cache_upcoming_term_counts' ) ) {
	/**
	 * Cache the term rows returned by the Events bulk counts route.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param array  $terms    Bulk count rows.
	 * @param int    $blog_id  Events blog ID.
	 */
	function extrachill_events_cache_upcoming_term_counts( string $taxonomy, array $terms, int $blog_id ): void {
		if ( $blog_id < 1 || ! preg_match( '/\A[a-z0-9_-]+\z/', $taxonomy ) ) {
			return;
		}

		extrachill_events_contract_run(
			static fn() => set_transient( 'ec_upcoming_counts_' . $taxonomy, $terms, 6 * HOUR_IN_SECONDS ),
			$blog_id
		);
	}
}

// ---- Plain-value readers for other blogs.
if ( ! function_exists( 'extrachill_events_attendance_target_state' ) ) {
	/** Read the event target state without passing a foreign post object to Users. */
	function extrachill_events_attendance_target_state( int $event_id, int $blog_id ): string {
		if ( $event_id < 1 ) {
			return 'event_not_found';
		}

		return extrachill_events_contract_run(
			static function () use ( $event_id ): string {
				$post = get_post( $event_id );
				if ( ! $post instanceof WP_Post ) {
					return 'event_not_found';
				}
				if ( 'data_machine_events' !== $post->post_type ) {
					return 'invalid_event_post_type';
				}
				return 'publish' === $post->post_status ? 'published' : 'event_not_published';
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_event_permalink' ) ) {
	/** Resolve an event's permalink in its own site context. */
	function extrachill_events_event_permalink( int $event_id, int $blog_id ): string {
		if ( $event_id < 1 ) {
			return '';
		}
		return extrachill_events_contract_run( static fn (): string => (string) get_permalink( $event_id ), $blog_id );
	}
}

if ( ! function_exists( 'extrachill_events_event_title' ) ) {
	/** Resolve the formatted title in its own site context. */
	function extrachill_events_event_title( int $event_id, int $blog_id ): string {
		if ( $event_id < 1 ) {
			return '';
		}
		return extrachill_events_contract_run( static fn (): string => get_the_title( $event_id ), $blog_id );
	}
}
if ( ! function_exists( 'extrachill_events_term_archive_url' ) ) {
	/** Resolve a supported Events taxonomy archive on the target site. */
	function extrachill_events_term_archive_url( string $slug, string $taxonomy, int $blog_id ): string {
		if ( '' === $slug || ! in_array( $taxonomy, array( 'artist', 'venue', 'location' ), true ) ) {
			return '';
		}
		return extrachill_events_contract_run(
			static function () use ( $slug, $taxonomy ): string {
				$term = get_term_by( 'slug', $slug, $taxonomy );
				if ( ! $term instanceof WP_Term ) {
					return '';
				}
				$link = get_term_link( $term, $taxonomy );
				return is_wp_error( $link ) ? '' : $link;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_event_scene_city' ) ) {
	/**
	 * An event's digest city (city-depth `location` term), from any blog.
	 *
	 * @param int $event_id Event post ID on the Events blog.
	 * @param int $blog_id  Explicit Events blog ID, or 0 for the canonical one.
	 * @return array{term_id:int,slug:string,name:string}|null
	 */
	function extrachill_events_event_scene_city( int $event_id, int $blog_id = 0 ): ?array {
		return extrachill_events_contract_run(
			static function () use ( $event_id ): ?array {
				$term = extrachill_events_get_event_scene_term( $event_id );
				if ( ! $term instanceof WP_Term ) {
					return null;
				}

				return array(
					'term_id' => (int) $term->term_id,
					'slug'    => (string) $term->slug,
					'name'    => (string) $term->name,
				);
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_table_names' ) ) {
	/**
	 * Names of the Events tables other plugins join against.
	 *
	 * For SQL that joins a network table (such as Users' attendance table) to
	 * Events data in one query. Use a reader below when a value is enough.
	 *
	 * @param int $blog_id Explicit Events blog ID, or 0 for the canonical one.
	 * @return array{dates:string,posts:string,term_relationships:string,term_taxonomy:string,terms:string}
	 */
	function extrachill_events_table_names( int $blog_id = 0 ): array {
		global $wpdb;

		$blog_id = extrachill_events_contract_blog_id( $blog_id );
		$prefix  = $wpdb->get_blog_prefix( $blog_id > 0 ? $blog_id : get_current_blog_id() );

		return array(
			'dates'              => $prefix . 'datamachine_event_dates',
			'posts'              => $prefix . 'posts',
			'term_relationships' => $prefix . 'term_relationships',
			'term_taxonomy'      => $prefix . 'term_taxonomy',
			'terms'              => $prefix . 'terms',
		);
	}
}

if ( ! function_exists( 'extrachill_events_now' ) ) {
	/**
	 * The current time in the Events site's timezone, for timing comparisons.
	 *
	 * Capture it once per operation so filters, totals and labels agree.
	 *
	 * @param int $blog_id Explicit Events blog ID, or 0 for the canonical one.
	 * @return string MySQL datetime.
	 */
	function extrachill_events_now( int $blog_id = 0 ): string {
		$blog_id = extrachill_events_contract_blog_id( $blog_id );
		$now     = ec_site_mysql_now( $blog_id );

		/**
		 * Filters the captured Events-site time used for timing comparisons.
		 *
		 * The name predates the move from extrachill-users and is kept for
		 * existing callbacks.
		 *
		 * @param string $now     MySQL datetime in the Events site's timezone.
		 * @param int    $blog_id Events site blog ID.
		 */
		return (string) apply_filters( 'extrachill_users_event_timing_now', $now, $blog_id );
	}
}

if ( ! function_exists( 'extrachill_events_timing_condition' ) ) {
	/**
	 * SQL condition for one event timing state.
	 *
	 * `active` is everything that is not past: `upcoming` plus `ongoing`.
	 * `past` leads with the indexed start range and uses COALESCE only for the
	 * residual end check, avoiding an OR that prevents index condition pushdown.
	 *
	 * @param string $timing `upcoming`, `ongoing`, `past`, or `active`.
	 * @param string $now    Value from extrachill_events_now().
	 * @param string $alias  Trusted alias of the event dates table.
	 * @return array{where:string,prepare:list<string>} Fragment and its placeholder values.
	 */
	function extrachill_events_timing_condition( string $timing, string $now, string $alias = 'ed' ): array {
		$start = $alias . '.start_datetime';
		$end   = $alias . '.end_datetime';

		switch ( $timing ) {
			case 'upcoming':
				return array(
					'where'   => "{$start} >= %s",
					'prepare' => array( $now ),
				);
			case 'ongoing':
				return array(
					'where'   => "({$start} < %s AND {$end} >= %s)",
					'prepare' => array( $now, $now ),
				);
			case 'past':
				return array(
					'where'   => "({$start} < %s AND COALESCE({$end}, {$start}) < %s)",
					'prepare' => array( $now, $now ),
				);
			case 'active':
			default:
				return array(
					'where'   => "({$start} >= %s OR {$end} >= %s)",
					'prepare' => array( $now, $now ),
				);
		}
	}
}

if ( ! function_exists( 'extrachill_events_timing_case' ) ) {
	/**
	 * SQL CASE expression that returns an event's timing state.
	 *
	 * @param string $now   Value from extrachill_events_now().
	 * @param string $alias Trusted alias of the event dates table.
	 * @return array{sql:string,prepare:list<string>} Expression and its placeholder values.
	 */
	function extrachill_events_timing_case( string $now, string $alias = 'ed' ): array {
		$upcoming = extrachill_events_timing_condition( 'upcoming', $now, $alias );
		$ongoing  = extrachill_events_timing_condition( 'ongoing', $now, $alias );

		return array(
			'sql'     => "CASE WHEN {$upcoming['where']} THEN 'upcoming' WHEN {$ongoing['where']} THEN 'ongoing' ELSE 'past' END",
			'prepare' => array_merge( $upcoming['prepare'], $ongoing['prepare'] ),
		);
	}
}

if ( ! function_exists( 'extrachill_events_get_event_timing' ) ) {
	/**
	 * An event's timing state, from any blog.
	 *
	 * Same data and rules as data-machine-events' datamachine_get_event_timing()
	 * (the `datamachine_event_dates` row, compared in the Events site's local
	 * time):
	 *   upcoming = start >= now
	 *   ongoing  = start < now AND end >= now
	 *   past     = start < now AND (end < now OR end IS NULL)
	 *
	 * @param int         $event_id Event post ID on the Events blog.
	 * @param int         $blog_id  Explicit Events blog ID, or 0 for the canonical one.
	 * @param string|null $unknown  State for an event with no dates row or a zero
	 *                              start date. By default a missing row is 'past'
	 *                              and a zero start follows the rules above, both
	 *                              matching datamachine_get_event_timing().
	 * @return string 'upcoming' | 'ongoing' | 'past' (or $unknown)
	 */
	function extrachill_events_get_event_timing( int $event_id, int $blog_id = 0, ?string $unknown = null ): string {
		global $wpdb;

		$table = extrachill_events_table_names( $blog_id )['dates'];
		$case  = extrachill_events_timing_case( extrachill_events_now( $blog_id ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted table name and prepared CASE fragment; one primary-key row.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT ed.start_datetime, {$case['sql']} AS timing FROM {$table} ed WHERE ed.post_id = %d",
				...array_merge( $case['prepare'], array( $event_id ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$row   = (array) $row;
		$start = (string) ( $row['start_datetime'] ?? '' );
		if ( '' === $start ) {
			return $unknown ?? 'past';
		}
		if ( null !== $unknown && '0000-00-00 00:00:00' === $start ) {
			return $unknown;
		}

		return (string) $row['timing'];
	}
}

if ( ! function_exists( 'extrachill_events_artist_home_city_for_term' ) ) {
	/**
	 * An Events artist term's home city for the where-to-play lookup, from any blog.
	 *
	 * Wraps extrachill_events_artist_home_city() on the Events blog, so the
	 * per-term cache is the Events site's.
	 *
	 * @param int $artist_term_id Events artist term ID.
	 * @param int $blog_id        Explicit Events blog ID, or 0 for the canonical one.
	 * @return string City label such as "Charleston, SC", or ''.
	 */
	function extrachill_events_artist_home_city_for_term( int $artist_term_id, int $blog_id = 0 ): string {
		if ( $artist_term_id < 1 ) {
			return '';
		}

		return extrachill_events_contract_run(
			static function () use ( $artist_term_id ): string {
				$term = get_term( $artist_term_id, 'artist' );
				return $term instanceof WP_Term ? extrachill_events_artist_home_city( $term ) : '';
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_artist_top_show_city' ) ) {
	/**
	 * The city an Events artist term plays most, from any blog.
	 *
	 * Unlike extrachill_events_artist_home_city_for_term(), this never falls
	 * back to the profile's hometown and is not cached.
	 *
	 * @param int $artist_term_id Events artist term ID.
	 * @return string City label such as "Charleston, SC", or '' when unknown.
	 */
	function extrachill_events_artist_top_show_city( int $artist_term_id ): string {
		if ( $artist_term_id < 1 ) {
			return '';
		}

		return extrachill_events_contract_run(
			static function () use ( $artist_term_id ): string {
				$city_id = extrachill_events_pick_home_city_term(
					extrachill_events_artist_location_counts( $artist_term_id ),
					'extrachill_events_location_is_city'
				);
				return $city_id > 0 ? extrachill_events_location_city_label( $city_id ) : '';
			}
		);
	}
}

if ( ! function_exists( 'extrachill_events_concert_stats' ) ) {
	/**
	 * Concert stats visible to the current viewer, or null when unavailable.
	 *
	 * Users is network-active and owns the privacy and aggregation logic. Use
	 * its authorized callback, not the unfiltered stats query, and never run
	 * it under the identity of the person whose profile is being viewed.
	 *
	 * @param int $user_id History owner ID.
	 * @return array|null
	 */
	function extrachill_events_concert_stats( int $user_id ): ?array {
		$blog_id = extrachill_events_contract_blog_id();
		// Users is absent when Community's profile renders without it (concert-history-dependency-absent-smoke.php).
		if ( $user_id < 1 || $blog_id < 1 || ! function_exists( 'extrachill_users_ability_get_user_concert_stats' ) ) {
			return null;
		}

		return extrachill_events_contract_run(
			static function () use ( $user_id ): ?array {
				$result = extrachill_users_ability_get_user_concert_stats( array( 'user_id' => $user_id ) );
				return is_array( $result ) ? $result : null;
			},
			$blog_id
		);
	}
}

if ( ! function_exists( 'extrachill_events_contract_venue_url' ) ) {
	/**
	 * A venue's archive URL, built on the Events blog.
	 *
	 * The venue permastruct uses the front of the Events permalink structure.
	 * After a blog switch the global rewrite object still belongs to the caller,
	 * so get_term_link() would answer for the wrong site.
	 *
	 * @param string $slug Venue term slug.
	 */
	function extrachill_events_contract_venue_url( string $slug ): string {
		$structure = (string) get_option( 'permalink_structure' );
		if ( '' === $structure ) {
			return home_url( '/?venue=' . $slug );
		}
		$front = substr( $structure, 0, (int) strpos( $structure, '%' ) );
		$path  = rtrim( $front, '/' ) . '/venue/' . $slug;
		return home_url( $path . ( str_ends_with( $structure, '/' ) ? '/' : '' ) );
	}
}

if ( ! function_exists( 'extrachill_events_public_venue' ) ) {
	/**
	 * Read the public identity fields Community consumed from wp/v2/venue.
	 *
	 * @param int $venue_id Events venue term ID.
	 * @return array{id:int,name:string,link:string,avatar_url:string}|null
	 */
	function extrachill_events_public_venue( int $venue_id ): ?array {
		$blog_id = extrachill_events_contract_blog_id();
		if ( $venue_id < 1 || $blog_id < 1 ) {
			return null;
		}

		return extrachill_events_contract_run(
			static function () use ( $venue_id ): ?array {
				$term = get_term( $venue_id, 'venue' );
				if ( ! $term instanceof WP_Term || 'venue' !== $term->taxonomy || $venue_id !== (int) $term->term_id ) {
					return null;
				}

				return array(
					'id'         => (int) $term->term_id,
					'name'       => (string) $term->name,
					'link'       => extrachill_events_contract_venue_url( (string) $term->slug ),
					// Core and the Events venue taxonomy expose no avatar_url field.
					'avatar_url' => '',
				);
			},
			$blog_id
		);
	}
}

// ---- Owner helpers (also used directly on the Events blog).
// ---- extrachill_events_get_state_abbreviation_map
if ( ! function_exists( 'extrachill_events_get_state_abbreviation_map' ) ) {
	/**
	 * US state abbreviation → full name map.
	 *
	 * @return array<string, string>
	 */
	function extrachill_events_get_state_abbreviation_map(): array {
		return array(
			'AL' => 'Alabama',
			'AK' => 'Alaska',
			'AZ' => 'Arizona',
			'AR' => 'Arkansas',
			'CA' => 'California',
			'CO' => 'Colorado',
			'CT' => 'Connecticut',
			'DE' => 'Delaware',
			'DC' => 'District of Columbia',
			'FL' => 'Florida',
			'GA' => 'Georgia',
			'HI' => 'Hawaii',
			'ID' => 'Idaho',
			'IL' => 'Illinois',
			'IN' => 'Indiana',
			'IA' => 'Iowa',
			'KS' => 'Kansas',
			'KY' => 'Kentucky',
			'LA' => 'Louisiana',
			'ME' => 'Maine',
			'MD' => 'Maryland',
			'MA' => 'Massachusetts',
			'MI' => 'Michigan',
			'MN' => 'Minnesota',
			'MS' => 'Mississippi',
			'MO' => 'Missouri',
			'MT' => 'Montana',
			'NE' => 'Nebraska',
			'NV' => 'Nevada',
			'NH' => 'New Hampshire',
			'NJ' => 'New Jersey',
			'NM' => 'New Mexico',
			'NY' => 'New York',
			'NC' => 'North Carolina',
			'ND' => 'North Dakota',
			'OH' => 'Ohio',
			'OK' => 'Oklahoma',
			'OR' => 'Oregon',
			'PA' => 'Pennsylvania',
			'RI' => 'Rhode Island',
			'SC' => 'South Carolina',
			'SD' => 'South Dakota',
			'TN' => 'Tennessee',
			'TX' => 'Texas',
			'UT' => 'Utah',
			'VT' => 'Vermont',
			'VA' => 'Virginia',
			'WA' => 'Washington',
			'WV' => 'West Virginia',
			'WI' => 'Wisconsin',
			'WY' => 'Wyoming',
			// Canadian provinces — venue _venue_state stores the province
			// abbreviation (e.g. "BC", "ON"); used to disambiguate same-named
			// cities (e.g. Richmond, BC vs Richmond, VA) against the term's
			// parent province term. See data-machine-events#379.
			'AB' => 'Alberta',
			'BC' => 'British Columbia',
			'MB' => 'Manitoba',
			'NB' => 'New Brunswick',
			'NL' => 'Newfoundland and Labrador',
			'NS' => 'Nova Scotia',
			'NT' => 'Northwest Territories',
			'NU' => 'Nunavut',
			'ON' => 'Ontario',
			'PE' => 'Prince Edward Island',
			'QC' => 'Quebec',
			'SK' => 'Saskatchewan',
			'YT' => 'Yukon',
		);
	}
}

// ---- extrachill_events_get_event_scene_term
if ( ! function_exists( 'extrachill_events_get_event_scene_term' ) ) {
	/**
	 * Resolve the selectable city for an event.
	 *
	 * Events carry one canonical `location` term. Only city-depth terms (two or
	 * more ancestors) are digest entities, matching the digest runner and the
	 * archive prompt.
	 *
	 * @param int $post_id Event post ID.
	 * @return WP_Term|null City term.
	 */
	function extrachill_events_get_event_scene_term( int $post_id ): ?WP_Term {
		$terms = $post_id > 0 ? get_the_terms( $post_id, 'location' ) : false;
		if ( ! is_array( $terms ) ) {
			return null;
		}

		foreach ( $terms as $term ) {
			if ( count( get_ancestors( $term->term_id, 'location', 'taxonomy' ) ) >= 2 ) {
				return $term;
			}
		}

		return null;
	}
}

// ---- extrachill_events_submit_url
if ( ! function_exists( 'extrachill_events_submit_url' ) ) {
	/**
	 * Build the /submit/ URL carrying optional venue, city and lineup context.
	 *
	 * @param string $venue  Venue name, or ''.
	 * @param string $city   City name, or ''.
	 * @param string $lineup Lineup / headliners, or ''.
	 * @return string
	 */
	function extrachill_events_submit_url( string $venue = '', string $city = '', string $lineup = '' ): string {
		$args = array();
		if ( '' !== $venue ) {
			$args[ EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS['venue'] ] = $venue;
		}
		if ( '' !== $city ) {
			$args[ EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS['city'] ] = $city;
		}

		if ( '' !== $lineup ) {
			$args[ EXTRACHILL_EVENTS_SUBMIT_PREFILL_ARGS['lineup'] ] = $lineup;
		}

		// Always the Events site's /submit, from whichever blog builds the link.
		$url = extrachill_events_contract_run( static fn() => home_url( '/submit' ) );
		return $args ? add_query_arg( array_map( 'rawurlencode', $args ), $url ) : $url;
	}
}

// ---- extrachill_events_artist_claim_term_state
if ( ! function_exists( 'extrachill_events_artist_claim_term_state' ) ) {
	/**
	 * Where an Events artist term stands: its canonical term and bound profile.
	 *
	 * @param int $term_id Events artist term ID.
	 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
	 */
	function extrachill_events_artist_claim_term_state( int $term_id ) {
		if ( $term_id < 1 ) {
			return new WP_Error( 'artist_claim_state_invalid_term', 'Invalid artist term.', array( 'status' => 400 ) );
		}
		$state = ec_artist_claim_term_state( $term_id );
		return is_wp_error( $state ) ? $state : extrachill_events_normalize_artist_claim_term_state( $state );
	}
}

// ---- extrachill_events_normalize_artist_claim_term_state
if ( ! function_exists( 'extrachill_events_normalize_artist_claim_term_state' ) ) {
	/**
	 * Normalize a claim state to `{canonical_term_id:int, artist_id:int}`.
	 *
	 * @param mixed $state Raw state.
	 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
	 */
	function extrachill_events_normalize_artist_claim_term_state( $state ) {
		if ( ! is_array( $state ) || ! isset( $state['artist_id'] ) || ! is_numeric( $state['artist_id'] ) ) {
			return new WP_Error( 'artist_claim_state_malformed', 'The artist claim state could not be read.', array( 'status' => 502 ) );
		}
		return array(
			'canonical_term_id' => max( 0, (int) ( $state['canonical_term_id'] ?? 0 ) ),
			'artist_id'         => max( 0, (int) $state['artist_id'] ),
		);
	}
}

// ---- extrachill_events_pick_home_city_term
if ( ! function_exists( 'extrachill_events_pick_home_city_term' ) ) {
	/**
	 * Pick the most frequent city-depth location from per-location show counts.
	 *
	 * Ties go to the lower term ID, so the pick is stable across renders.
	 *
	 * @param array<int,int> $counts  location term ID => show count.
	 * @param callable       $is_city Receives a term ID, returns whether it is a city.
	 * @return int Location term ID, or 0.
	 */
	function extrachill_events_pick_home_city_term( array $counts, callable $is_city ): int {
		$best_id    = 0;
		$best_count = 0;
		foreach ( $counts as $term_id => $count ) {
			$term_id = (int) $term_id;
			$count   = (int) $count;
			if ( $term_id < 1 || $count < 1 || ! $is_city( $term_id ) ) {
				continue;
			}
			if ( $count > $best_count || ( $count === $best_count && $term_id < $best_id ) ) {
				$best_id    = $term_id;
				$best_count = $count;
			}
		}
		return $best_id;
	}
}

// ---- extrachill_events_artist_location_counts
if ( ! function_exists( 'extrachill_events_artist_location_counts' ) ) {
	/**
	 * Published-show counts per location for one Events artist term.
	 *
	 * One grouped read over term relationships, capped.
	 *
	 * @param int $artist_term_id Events artist term ID.
	 * @return array<int,int> location term ID => show count.
	 */
	function extrachill_events_artist_location_counts( int $artist_term_id ): array {
		global $wpdb;
		/**
		 * WordPress database handle.
		 *
		 * @var \wpdb|null $wpdb
		 */
		if ( $artist_term_id < 1 || ! is_object( $wpdb ) ) {
			return array();
		}
		$post_type = defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ? DATA_MACHINE_EVENTS_POST_TYPE : 'data_machine_events';
		// Table names come from $wpdb; all values are bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached by the caller per term.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (Table names are trusted $wpdb core properties; every variable value is placeholder-bound.)
				"SELECT lt.term_id AS term_id, COUNT(DISTINCT p.ID) AS shows
				FROM {$wpdb->term_relationships} ar
				JOIN {$wpdb->term_taxonomy} att ON att.term_taxonomy_id = ar.term_taxonomy_id
				JOIN {$wpdb->posts} p ON p.ID = ar.object_id
				JOIN {$wpdb->term_relationships} lr ON lr.object_id = ar.object_id
				JOIN {$wpdb->term_taxonomy} lt ON lt.term_taxonomy_id = lr.term_taxonomy_id
				WHERE att.taxonomy = 'artist' AND att.term_id = %d
				AND lt.taxonomy = 'location'
				AND p.post_type = %s AND p.post_status = 'publish'
				GROUP BY lt.term_id
				ORDER BY shows DESC
				LIMIT 25",
				$artist_term_id,
				$post_type
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$row                             = (array) $row;
			$counts[ (int) $row['term_id'] ] = (int) $row['shows'];
		}
		return $counts;
	}
}

// ---- extrachill_events_location_is_city
if ( ! function_exists( 'extrachill_events_location_is_city' ) ) {
	/**
	 * Whether a location term is a city (country > state > city).
	 *
	 * @param int $term_id Location term ID.
	 */
	function extrachill_events_location_is_city( int $term_id ): bool {
		$ancestors = get_ancestors( $term_id, 'location', 'taxonomy' );
		return count( $ancestors ) >= 2;
	}
}

// ---- extrachill_events_location_city_label
if ( ! function_exists( 'extrachill_events_location_city_label' ) ) {
	/**
	 * The lookup's city label for a location term: "City, ST" when the parent is
	 * a US state, else the city name. Accepted by WhereToPlayGraph::resolve_city().
	 *
	 * @param int $term_id Location term ID.
	 * @return string
	 */
	function extrachill_events_location_city_label( int $term_id ): string {
		$term = get_term( $term_id, 'location' );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$name   = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
		$parent = (int) $term->parent > 0 ? get_term( (int) $term->parent, 'location' ) : null;
		if ( ! $parent instanceof WP_Term || ! function_exists( 'extrachill_events_get_state_abbreviation_map' ) ) {
			return $name;
		}
		$code = array_search( html_entity_decode( (string) $parent->name, ENT_QUOTES, 'UTF-8' ), extrachill_events_get_state_abbreviation_map(), true );
		return false === $code ? $name : $name . ', ' . $code;
	}
}

// ---- extrachill_events_artist_profile_city
if ( ! function_exists( 'extrachill_events_artist_profile_city' ) ) {
	/**
	 * The claimed artist profile's hometown, when the term is bound to one.
	 *
	 * Reads the profile's Local Scene (an Events location slug), else its
	 * legacy free-text city, from the artist blog.
	 *
	 * @param WP_Term $term Events artist term.
	 * @return string
	 */
	function extrachill_events_artist_profile_city( WP_Term $term ): string {
		$state      = extrachill_events_artist_claim_term_state( (int) $term->term_id );
		$profile_id = is_array( $state ) ? (int) $state['artist_id'] : 0;
		if ( $profile_id < 1 ) {
			return '';
		}
		$hometown = ec_artist_profile_hometown( $profile_id );
		$scene    = $hometown['scene'];
		$legacy   = $hometown['legacy'];
		if ( '' !== $scene ) {
			$location = get_term_by( 'slug', sanitize_title( $scene ), 'location' );
			if ( $location instanceof WP_Term ) {
				return extrachill_events_location_city_label( (int) $location->term_id );
			}
		}
		return trim( sanitize_text_field( $legacy ) );
	}
}

// ---- extrachill_events_artist_home_city
if ( ! function_exists( 'extrachill_events_artist_home_city' ) ) {
	/**
	 * An artist's home city for the lookup, cached per term.
	 *
	 * Most frequent event city first, then the claimed profile's hometown,
	 * else '' (the link then prefills the artist only).
	 *
	 * @param WP_Term $term Events artist term.
	 * @return string
	 */
	function extrachill_events_artist_home_city( WP_Term $term ): string {
		$key    = EXTRACHILL_EVENTS_ARTIST_HOME_CITY_CACHE_PREFIX . (int) $term->term_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['city'] ) ) {
			return (string) $cached['city'];
		}

		$city_id = extrachill_events_pick_home_city_term(
			extrachill_events_artist_location_counts( (int) $term->term_id ),
			'extrachill_events_location_is_city'
		);
		$city    = $city_id > 0 ? extrachill_events_location_city_label( $city_id ) : '';
		if ( '' === $city ) {
			$city = extrachill_events_artist_profile_city( $term );
		}

		set_transient( $key, array( 'city' => $city ), EXTRACHILL_EVENTS_ARTIST_HOME_CITY_TTL );
		return $city;
	}
}

if ( ! function_exists( 'extrachill_events_artist_term_url' ) ) {
	/** Return the Events artist archive, or the Events home URL on lookup failure. */
	function extrachill_events_artist_term_url( int $term_id ): string {
		if ( $term_id < 1 || ! ec_get_blog_id( 'events' ) ) {
			return home_url( '/' );
		}
		return extrachill_events_contract_run( static function () use ( $term_id ): string {
			$link = get_term_link( $term_id, 'artist' );
			return is_wp_error( $link ) ? home_url( '/' ) : (string) $link;
		} );
	}
}

if ( ! function_exists( 'extrachill_events_artist_instagram_url' ) ) {
	/**
	 * The Instagram profile stored on an Events artist term, from any blog.
	 *
	 * This is the link the artist archive shows. An approved Instagram event
	 * source also fills it, so pass a user to leave out an account that user
	 * submitted.
	 *
	 * @param int $term_id         Events artist term ID.
	 * @param int $exclude_user_id User whose own submissions do not count, or 0.
	 * @return string Profile URL, or '' when there is none.
	 */
	function extrachill_events_artist_instagram_url( int $term_id, int $exclude_user_id = 0 ): string {
		if ( $term_id < 1 ) {
			return '';
		}
		return extrachill_events_contract_run(
			static function () use ( $term_id, $exclude_user_id ): string {
				require_once __DIR__ . '/inc/core/contract-artist-instagram.php';
				return extrachill_events_read_artist_instagram_url( $term_id, $exclude_user_id );
			}
		);
	}
}

if ( ! function_exists( 'extrachill_events_invalidate_artist_claim_cache' ) ) {
	/** Purge the legacy Events transient and the public archive cache. */
	function extrachill_events_invalidate_artist_claim_cache( int $term_id, string $archive_url ): void {
		$blog_id = (int) ec_get_blog_id( 'events' );
		if ( $term_id < 1 || $blog_id < 1 ) {
			return;
		}
		extrachill_events_contract_run( static function () use ( $term_id ): void {
			delete_transient( 'extrachill_events_artist_claim_state_' . $term_id );
		} );
		if ( '' !== $archive_url ) {
			extrachill_cache_delete_url( $archive_url, $blog_id );
		}
	}
}

if ( ! function_exists( 'extrachill_events_claim_subject' ) ) {
	/**
	 * Resolve the public label and URL of a venue or promoter claim subject.
	 *
	 * @param string $taxonomy Venue or promoter taxonomy.
	 * @param int    $term_id  Events term ID.
	 * @return array{name:string,url:string}
	 */
	function extrachill_events_claim_subject( string $taxonomy, int $term_id ): array {
		$empty = array(
			'name' => '',
			'url'  => '',
		);
		if ( $term_id < 1 || ! in_array( $taxonomy, array( 'venue', 'promoter' ), true ) ) {
			return $empty;
		}
		return extrachill_events_contract_run(
			static function () use ( $taxonomy, $term_id, $empty ): array {
				$term = get_term( $term_id, $taxonomy );
				if ( ! $term || is_wp_error( $term ) ) {
					return $empty;
				}
				$link = get_term_link( $term );
				return array(
					'name' => (string) $term->name,
					'url'  => is_wp_error( $link ) ? '' : $link,
				);
			}
		);
	}
}

if ( ! function_exists( 'extrachill_events_canonical_locations' ) ) {
	/**
	 * Read canonical Events locations as plain projections.
	 *
	 * @param array $input Ability query fields.
	 * @param int   $blog_id Canonical Events site ID.
	 * @return array|WP_Error
	 */
	function extrachill_events_canonical_locations( array $input, int $blog_id ): array|WP_Error {
		if ( $blog_id < 1 ) {
			return new WP_Error( 'events_site_unavailable', __( 'The canonical Events site is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		foreach ( array( 'mode', 'search', 'slug' ) as $field ) {
			if ( isset( $input[ $field ] ) && ! is_string( $input[ $field ] ) ) {
				return new WP_Error( 'invalid_location_input', __( 'Location query fields must be strings.', 'extrachill-events' ), array( 'status' => 400 ) );
			}
		}
		require_once __DIR__ . '/inc/core/contract-public-entities.php';
		return extrachill_events_contract_run( static fn() => extrachill_events_read_locations( $input ), $blog_id );
	}
}

if ( ! function_exists( 'extrachill_events_canonical_public_entity_projections' ) ) {
	/**
	 * Read canonical Events public entity projections as plain projections.
	 *
	 * @param array $input Ability query fields.
	 * @param int   $blog_id Canonical Events site ID.
	 * @return array|WP_Error
	 */
	function extrachill_events_canonical_public_entity_projections( array $input, int $blog_id ): array|WP_Error {
		if ( $blog_id < 1 ) {
			return new WP_Error( 'events_site_unavailable', __( 'The canonical Events site is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		if ( ! isset( $input['items'] ) || ! is_array( $input['items'] ) ) {
			return new WP_Error( 'invalid_projection_items', __( 'Projection items are required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		foreach ( $input['items'] as $item ) {
			if ( ! is_array( $item ) || ! in_array( $item['entity_type'] ?? null, array( 'venue', 'location', 'local_scene_digest' ), true ) || ! is_string( $item['slug'] ?? null ) || '' === $item['slug'] ) {
				return new WP_Error( 'invalid_projection_items', __( 'Projection items require an entity type and slug.', 'extrachill-events' ), array( 'status' => 400 ) );
			}
		}
		require_once __DIR__ . '/inc/core/contract-public-entities.php';
		return extrachill_events_contract_run( static fn() => extrachill_events_read_public_entity_projections( $input ), $blog_id );
	}
}

if ( ! function_exists( 'extrachill_events_contract_load_artist_terms' ) ) {
	/**
	 * Load the artist term queries unless another release already declared them.
	 *
	 * A deploy can swap the plugin directory mid-request, so the same file may
	 * already be loaded from a different real path that require_once cannot match.
	 */
	function extrachill_events_contract_load_artist_terms(): void {
		if ( ! function_exists( 'extrachill_events_read_artist_term' ) ) {
			require_once __DIR__ . '/inc/core/contract-artist-terms.php';
		}
	}
}

if ( ! function_exists( 'extrachill_events_contract_load_artist_mapping_lock' ) ) {
	/** Load the artist mapping lock unless another release already declared it. */
	function extrachill_events_contract_load_artist_mapping_lock(): void {
		if ( ! class_exists( \ExtraChillEvents\Core\ArtistMappingLock::class, false ) ) {
			require_once __DIR__ . '/inc/core/ArtistMappingLock.php';
		}
	}
}

if ( ! function_exists( 'extrachill_events_contract_artist_term' ) ) {
	/** Read one Events artist without leaking a term object across sites. */
	function extrachill_events_contract_artist_term( int $id ) {
		return $id > 0 ? extrachill_events_contract_run( static function () use ( $id ) {
			extrachill_events_contract_load_artist_terms();
			return extrachill_events_read_artist_term( $id );
		} ) : null;
	}
}

if ( ! function_exists( 'extrachill_events_contract_artist_slug_matches' ) ) {
	/** Read at most two exact-slug Events artists. */
	function extrachill_events_contract_artist_slug_matches( string $slug ) {
		return '' !== $slug ? extrachill_events_contract_run( static function () use ( $slug ) {
			extrachill_events_contract_load_artist_terms();
			return extrachill_events_read_artist_slug_matches( $slug );
		} ) : array();
	}
}

if ( ! function_exists( 'extrachill_events_contract_site_artist_term' ) ) {
	/**
	 * Read one uncached artist term on an explicit site, such as the main site.
	 *
	 * @param int $id      Artist term ID on that site.
	 * @param int $blog_id Site to read. There is no Events default.
	 * @return array{term_id:int,slug:string,taxonomy:string}|null|WP_Error Term, absence, or read error.
	 */
	function extrachill_events_contract_site_artist_term( int $id, int $blog_id ) {
		return $id > 0 && $blog_id > 0 ? extrachill_events_contract_run( static function () use ( $id ) {
			extrachill_events_contract_load_artist_terms();
			return extrachill_events_read_artist_term( $id );
		}, $blog_id ) : null;
	}
}

if ( ! function_exists( 'extrachill_events_contract_site_artist_slug_matches' ) ) {
	/**
	 * Read at most two exact-slug artists on an explicit site, such as the main site.
	 *
	 * @param string $slug    Exact artist slug.
	 * @param int    $blog_id Site to read. There is no Events default.
	 * @return array<int,array{term_id:int,slug:string}>|WP_Error Matching terms or a read error.
	 */
	function extrachill_events_contract_site_artist_slug_matches( string $slug, int $blog_id ) {
		return '' !== $slug && $blog_id > 0 ? extrachill_events_contract_run( static function () use ( $slug ) {
			extrachill_events_contract_load_artist_terms();
			return extrachill_events_read_artist_slug_matches( $slug );
		}, $blog_id ) : array();
	}
}

if ( ! function_exists( 'extrachill_events_contract_acquire_artist_mapping_lock' ) ) {
	/**
	 * Serialize mapping changes for one Events artist term.
	 *
	 * The lock is network-wide, so it does not depend on the current blog.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return string|WP_Error Lock name to release, or a stable failure.
	 */
	function extrachill_events_contract_acquire_artist_mapping_lock( int $events_term_id ) {
		extrachill_events_contract_load_artist_mapping_lock();
		return \ExtraChillEvents\Core\ArtistMappingLock::acquire( $events_term_id );
	}
}

if ( ! function_exists( 'extrachill_events_contract_release_artist_mapping_lock' ) ) {
	/**
	 * Release a lock taken by extrachill_events_contract_acquire_artist_mapping_lock().
	 *
	 * @param string $lock_name Lock name returned by the acquire helper.
	 * @return true|WP_Error True on release, or a stable failure.
	 */
	function extrachill_events_contract_release_artist_mapping_lock( string $lock_name ) {
		extrachill_events_contract_load_artist_mapping_lock();
		return \ExtraChillEvents\Core\ArtistMappingLock::release( $lock_name );
	}
}

if ( ! function_exists( 'extrachill_events_event_exists' ) ) {
	/**
	 * Check for an Events record regardless of publication status.
	 *
	 * @param int $event_id Events post ID.
	 */
	function extrachill_events_event_exists( int $event_id ): bool {
		$blog_id = (int) ec_get_blog_id( 'events' );
		return $blog_id > 0 && $event_id > 0 && ec_with_blog(
			$blog_id,
			static fn(): bool => 'data_machine_events' === get_post_type( $event_id )
		);
	}
}

if ( ! function_exists( 'extrachill_events_can_manage_seller_finances' ) ) {
	/**
	 * Whether a user may manage a venue's or promoter's finances.
	 *
	 * Lets Shop answer read-only seller requests without booting an Events
	 * worker just to ask. Unknown sellers and failed reads are refused.
	 *
	 * @param string $type    Seller type: venue or promoter.
	 * @param int    $id      Events term ID.
	 * @param int    $user_id Network user ID.
	 */
	function extrachill_events_can_manage_seller_finances( string $type, int $id, int $user_id ): bool {
		if ( $id < 1 || $user_id < 1 || ! in_array( $type, array( 'venue', 'promoter' ), true ) ) {
			return false;
		}
		return extrachill_events_contract_run(
			static function () use ( $type, $id, $user_id ): bool {
				require_once __DIR__ . '/inc/core/contract-seller-finances.php';
				return extrachill_events_read_seller_finance_authority( $type, $id, $user_id );
			}
		);
	}
}

if ( ! function_exists( 'extrachill_events_managed_venue_voices' ) ) {
	/**
	 * Public identities of the venues a user actively represents.
	 *
	 * The caller must have authenticated the user: this answers for whichever
	 * user ID it is given. A failed read is an error, never an empty list, so
	 * callers do not mistake an outage for a revoked membership.
	 *
	 * @param int $user_id Authenticated network user ID.
	 * @return list<array{reference:string,term_id:int,name:string,slug:string,url:string,description:string}>|WP_Error
	 */
	function extrachill_events_managed_venue_voices( int $user_id ) {
		if ( $user_id < 1 ) {
			return new WP_Error( 'managed_venue_voice_authentication_required', __( 'Authentication is required.', 'extrachill-events' ), array( 'status' => 401 ) );
		}
		if ( extrachill_events_contract_blog_id() < 1 ) {
			return new WP_Error( 'events_site_unresolved', __( 'Could not resolve the Events site.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		return extrachill_events_contract_run(
			static function () use ( $user_id ) {
				require_once __DIR__ . '/inc/core/contract-managed-teams.php';
				return extrachill_events_read_managed_venue_voices( $user_id );
			}
		);
	}
}

if ( ! function_exists( 'extrachill_events_managed_sellers' ) ) {
	/**
	 * Venues and promoters whose finances a user may manage, sorted by name.
	 *
	 * Discovery only: anything that moves money still asks the Events site.
	 * The caller must have authenticated the user.
	 *
	 * @param int $user_id Authenticated network user ID.
	 * @return list<array{type:string,id:int,name:string,slug:string,manage_url:string,can_manage_finances:bool}>|WP_Error
	 */
	function extrachill_events_managed_sellers( int $user_id ) {
		if ( $user_id < 1 || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'commerce_seller_authentication_required', __( 'Authentication is required.', 'extrachill-events' ), array( 'status' => 401 ) );
		}
		return extrachill_events_contract_run(
			static function () use ( $user_id ) {
				require_once __DIR__ . '/inc/core/contract-managed-teams.php';
				return extrachill_events_read_managed_sellers( $user_id );
			}
		);
	}
}
