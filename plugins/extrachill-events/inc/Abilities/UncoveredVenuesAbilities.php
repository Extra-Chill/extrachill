<?php
/**
 * Uncovered venues: venues with upcoming events on the calendar but no
 * active automatic import, for any location (extrachill#2429).
 *
 * A venue is covered when an enabled, scheduled (non-manual, not paused)
 * Data Machine flow either produced a published event at the venue inside
 * the lookback window (or upcoming), or is bound to the venue and has not
 * yet been running long enough to be judged. Bound flows are event-source
 * submissions with a venue binding (`artist_url_submissions.flow_id` with
 * `entity_taxonomy = venue`) and venue flows created by
 * `extrachill/add-venue` (event_import handler config `venue` term ID, or an
 * `instagram_account` username matching the venue's `_venue_instagram`).
 *
 * Events whose `_datamachine_event_source` starts with `manual`, or that
 * carry no producing flow ID, never count toward coverage.
 *
 * Data access is a fixed number of aggregate queries regardless of venue
 * count: one grouped events query, one flows query, one submissions query,
 * one bounded jobs query, plus one term meta cache prime.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and executes the extrachill/uncovered-venues ability.
 */
class UncoveredVenuesAbilities {

	public const ABILITY = 'extrachill/uncovered-venues';

	public const STATUS_NO_FLOW         = 'no_flow';
	public const STATUS_FLOW_INACTIVE   = 'flow_inactive';
	public const STATUS_FLOW_ZERO_YIELD = 'flow_zero_yield';

	/** A bound, scheduled flow must have been running this many days with no yield before it stops covering its venue. */
	public const ZERO_YIELD_GRACE_DAYS = 7;

	public const DEFAULT_LOOKBACK_DAYS = 90;
	public const DEFAULT_LIMIT         = 50;
	public const MAX_LIMIT             = 500;

	/**
	 * Whether the registration hook has been added.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * wpdb-compatible database (prefix, base_prefix, prepare, get_results, get_var).
	 *
	 * @var object|null
	 */
	private $db;

	/**
	 * Fixed "now" (site-local Unix timestamp) for tests.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Constructor.
	 *
	 * @param object|null $db  wpdb override.
	 * @param int|null    $now Site-local "now" timestamp override.
	 */
	public function __construct( ?object $db = null, ?int $now = null ) {
		$this->db  = $db;
		$this->now = $now;
		if ( ! self::$registered && function_exists( 'add_action' ) ) {
			add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
			self::$registered = true;
		}
	}

	/** Register the ability. */
	public function registerAbilities(): void {
		// abilities-docs: extrachill/uncovered-venues.
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Uncovered Venues', 'extrachill-events' ),
				'description'         => __( 'List venues that have upcoming events but no active automatic import, for any location (or network-wide). Read-only.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => self::inputSchema(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Ability input schema.
	 *
	 * @return array
	 */
	public static function inputSchema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'location'      => array(
					'type'        => array( 'string', 'integer' ),
					'description' => 'Location term ID, slug or name. Descendant locations are included. Omit for network-wide.',
				),
				'state'         => array(
					'type'        => 'string',
					'description' => 'Venue state filter (_venue_state). US abbreviations and full names both match.',
				),
				'country'       => array(
					'type'        => 'string',
					'description' => 'Venue country filter (_venue_country). Common ISO codes and names both match.',
				),
				'lookback_days' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 730,
					'default' => self::DEFAULT_LOOKBACK_DAYS,
				),
				'min_upcoming'  => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'limit'         => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_LIMIT,
					'default' => self::DEFAULT_LIMIT,
				),
				'offset'        => array(
					'type'    => 'integer',
					'minimum' => 0,
					'default' => 0,
				),
			),
		);
	}

	/**
	 * Execute the report.
	 *
	 * @param mixed $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( $input = array() ) {
		$input         = is_array( $input ) ? $input : array();
		$lookback_days = max( 1, min( 730, (int) ( $input['lookback_days'] ?? self::DEFAULT_LOOKBACK_DAYS ) ) );
		$min_upcoming  = max( 1, (int) ( $input['min_upcoming'] ?? 1 ) );
		$limit         = max( 1, min( self::MAX_LIMIT, (int) ( $input['limit'] ?? self::DEFAULT_LIMIT ) ) );
		$offset        = max( 0, (int) ( $input['offset'] ?? 0 ) );
		$state         = trim( (string) ( $input['state'] ?? '' ) );
		$country       = trim( (string) ( $input['country'] ?? '' ) );

		$location     = null;
		$location_ids = array();
		$raw_location = $input['location'] ?? '';
		if ( '' !== trim( (string) $raw_location ) && '0' !== trim( (string) $raw_location ) ) {
			$location = self::resolveLocation( $raw_location );
			if ( ! $location ) {
				return new \WP_Error( 'location_not_found', sprintf( 'Location "%s" was not found.', (string) $raw_location ), array( 'status' => 404 ) );
			}
			$location_ids = self::locationWithDescendants( (int) $location->term_id );
		}

		$now      = $this->now ?? (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Event dates are stored in site-local time.
		$now_sql  = gmdate( 'Y-m-d H:i:s', $now );
		$from_sql = gmdate( 'Y-m-d H:i:s', $now - $lookback_days * DAY_IN_SECONDS );

		$event_rows = $this->fetchEventRows( $now_sql, $from_sql, $location_ids, self::stateVariants( $state ), self::countryVariants( $country ) );
		$venue_ids  = array_values( array_unique( array_map( static fn( $r ) => (int) $r['venue_id'], $event_rows ) ) );
		if ( $venue_ids && function_exists( 'update_termmeta_cache' ) ) {
			update_termmeta_cache( $venue_ids );
		}
		$meta = array();
		foreach ( $venue_ids as $venue_id ) {
			$meta[ $venue_id ] = array(
				'city'      => (string) get_term_meta( $venue_id, '_venue_city', true ),
				'state'     => (string) get_term_meta( $venue_id, '_venue_state', true ),
				'instagram' => (string) get_term_meta( $venue_id, '_venue_instagram', true ),
				'website'   => (string) get_term_meta( $venue_id, '_venue_website', true ),
			);
		}

		$flows    = $this->fetchFlows();
		$bindings = self::flowBindings( $flows, $meta );
		foreach ( $this->fetchSubmissionBindings() as $venue_id => $flow_ids ) {
			foreach ( $flow_ids as $flow_id ) {
				$bindings[ $venue_id ][ $flow_id ] = true;
			}
		}

		// Run history only matters for bound, scheduled flows with no yield.
		$candidates = array();
		foreach ( $bindings as $flow_ids ) {
			foreach ( array_keys( $flow_ids ) as $flow_id ) {
				if ( isset( $flows[ $flow_id ] ) && $flows[ $flow_id ]['active'] ) {
					$candidates[ $flow_id ] = true;
				}
			}
		}
		$first_runs = $this->fetchFirstRuns( array_map( 'intval', array_keys( $candidates ) ), $from_sql );

		$report = self::classify(
			$event_rows,
			$flows,
			$bindings,
			$first_runs,
			$meta,
			array(
				'min_upcoming' => $min_upcoming,
				'grace_cutoff' => gmdate( 'Y-m-d H:i:s', $now - min( $lookback_days, self::ZERO_YIELD_GRACE_DAYS ) * DAY_IN_SECONDS ),
			)
		);

		$total = count( $report['uncovered'] );
		return array(
			'location'      => $location ? array(
				'term_id'      => (int) $location->term_id,
				'name'         => html_entity_decode( (string) $location->name, ENT_QUOTES ),
				'location_ids' => $location_ids,
			) : null,
			'state'         => $state,
			'country'       => $country,
			'lookback_days' => $lookback_days,
			'min_upcoming'  => $min_upcoming,
			'totals'        => array(
				'venues_with_upcoming' => $report['venues_with_upcoming'],
				'uncovered'            => $total,
				'covered'              => $report['venues_with_upcoming'] - $total,
			),
			'venues'        => array_slice( $report['uncovered'], $offset, $limit ),
			'limit'         => $limit,
			'offset'        => $offset,
			'has_more'      => $offset + $limit < $total,
		);
	}

	/**
	 * Pure coverage classification over pre-aggregated rows.
	 *
	 * @param array[] $event_rows Rows: venue_id, venue_name, flow_id, manual_source, upcoming, latest_post_date.
	 * @param array   $flows      flow_id => {name, active, inactive}.
	 * @param array   $bindings   venue_id => [flow_id => true].
	 * @param array   $first_runs flow_id => earliest run datetime inside the lookback window.
	 * @param array   $meta       venue_id => {city, state, instagram, website}.
	 * @param array   $options    min_upcoming, grace_cutoff (datetime: runs older than this are past the grace period).
	 * @return array{venues_with_upcoming:int, uncovered:array[]}
	 */
	public static function classify( array $event_rows, array $flows, array $bindings, array $first_runs, array $meta, array $options ): array {
		$min_upcoming = max( 1, (int) ( $options['min_upcoming'] ?? 1 ) );
		$grace_cutoff = (string) ( $options['grace_cutoff'] ?? '' );

		$venues = array();
		foreach ( $event_rows as $row ) {
			$venue_id = (int) $row['venue_id'];
			if ( $venue_id <= 0 ) {
				continue;
			}
			$venues[ $venue_id ] ??= array(
				'name'            => html_entity_decode( (string) ( $row['venue_name'] ?? '' ), ENT_QUOTES ),
				'upcoming'        => 0,
				'manual_upcoming' => 0,
				'producing'       => array(),
				'latest_import'   => null,
			);
			$flow_id               = (int) ( $row['flow_id'] ?? 0 );
			$manual                = $flow_id <= 0 || ! empty( $row['manual_source'] );
			$upcoming              = (int) ( $row['upcoming'] ?? 0 );

			$venues[ $venue_id ]['upcoming'] += $upcoming;
			if ( $manual ) {
				$venues[ $venue_id ]['manual_upcoming'] += $upcoming;
				continue;
			}
			$venues[ $venue_id ]['producing'][ $flow_id ] = true;
			$latest                                       = (string) ( $row['latest_post_date'] ?? '' );
			if ( '' !== $latest && ( null === $venues[ $venue_id ]['latest_import'] || $latest > $venues[ $venue_id ]['latest_import'] ) ) {
				$venues[ $venue_id ]['latest_import'] = $latest;
			}
		}

		$with_upcoming = 0;
		$uncovered     = array();
		foreach ( $venues as $venue_id => $venue ) {
			if ( $venue['upcoming'] < $min_upcoming ) {
				continue;
			}
			++$with_upcoming;

			$bound   = array_keys( $bindings[ $venue_id ] ?? array() );
			$related = array_values( array_unique( array_merge( array_keys( $venue['producing'] ), $bound ) ) );
			sort( $related );

			$covered    = false;
			$zero_yield = array();
			$inactive   = array();
			foreach ( $related as $flow_id ) {
				$flow = $flows[ $flow_id ] ?? null;
				if ( ! $flow ) {
					continue;
				}
				if ( ! $flow['active'] ) {
					$inactive[] = $flow_id;
					continue;
				}
				if ( isset( $venue['producing'][ $flow_id ] ) ) {
					$covered = true;
					break;
				}
				// Bound, scheduled, no yield: covered until it has run past the grace period.
				$first_run = (string) ( $first_runs[ $flow_id ] ?? '' );
				if ( '' === $first_run || $first_run > $grace_cutoff ) {
					$covered = true;
					break;
				}
				$zero_yield[] = $flow_id;
			}
			if ( $covered ) {
				continue;
			}

			if ( $zero_yield ) {
				$status   = self::STATUS_FLOW_ZERO_YIELD;
				$flow_ids = $zero_yield;
			} elseif ( $inactive ) {
				$status   = self::STATUS_FLOW_INACTIVE;
				$flow_ids = $inactive;
			} else {
				$status   = self::STATUS_NO_FLOW;
				$flow_ids = array();
			}

			$m           = $meta[ $venue_id ] ?? array();
			$uncovered[] = array(
				'term_id'                 => (int) $venue_id,
				'name'                    => $venue['name'],
				'city'                    => (string) ( $m['city'] ?? '' ),
				'state'                   => (string) ( $m['state'] ?? '' ),
				'upcoming_count'          => $venue['upcoming'],
				'manual_upcoming_count'   => $venue['manual_upcoming'],
				'instagram'               => (string) ( $m['instagram'] ?? '' ),
				'website'                 => (string) ( $m['website'] ?? '' ),
				'latest_automated_import' => $venue['latest_import'],
				'status'                  => $status,
				'flow_ids'                => array_map( 'intval', $flow_ids ),
			);
		}

		usort(
			$uncovered,
			static function ( $a, $b ) {
				return array( $b['manual_upcoming_count'], $b['upcoming_count'], $a['name'] ) <=> array( $a['manual_upcoming_count'], $a['upcoming_count'], $b['name'] );
			}
		);

		return array(
			'venues_with_upcoming' => $with_upcoming,
			'uncovered'            => $uncovered,
		);
	}

	/**
	 * Whether a decoded scheduling_config is enabled and scheduled.
	 *
	 * @param mixed $scheduling Decoded scheduling_config.
	 */
	public static function isScheduledActive( $scheduling ): bool {
		if ( ! is_array( $scheduling ) ) {
			return false;
		}
		$interval = (string) ( $scheduling['interval'] ?? '' );
		if ( '' === $interval || 'manual' === $interval ) {
			return false;
		}
		if ( ! empty( $scheduling['paused'] ) ) {
			return false;
		}
		return ! ( isset( $scheduling['enabled'] ) && false === $scheduling['enabled'] );
	}

	/**
	 * Venue bindings carried by flow configs created by extrachill/add-venue.
	 *
	 * @param array $flows flow_id => {config: array}.
	 * @param array $meta  venue_id => {instagram}.
	 * @return array venue_id => [flow_id => true]
	 */
	public static function flowBindings( array $flows, array $meta ): array {
		$by_instagram = array();
		foreach ( $meta as $venue_id => $m ) {
			$handle = self::normalizeInstagram( (string) ( $m['instagram'] ?? '' ) );
			if ( '' !== $handle ) {
				$by_instagram[ $handle ][] = (int) $venue_id;
			}
		}

		$bindings = array();
		foreach ( $flows as $flow_id => $flow ) {
			foreach ( (array) ( $flow['config'] ?? array() ) as $step ) {
				if ( ! is_array( $step ) ) {
					continue;
				}
				foreach ( (array) ( $step['handler_configs'] ?? array() ) as $slug => $config ) {
					if ( ! is_array( $config ) ) {
						continue;
					}
					$venue = $config['venue'] ?? null;
					if ( is_numeric( $venue ) && (int) $venue > 0 ) {
						$bindings[ (int) $venue ][ (int) $flow_id ] = true;
					}
					if ( 'instagram_account' === $slug ) {
						$handle = self::normalizeInstagram( (string) ( $config['username'] ?? '' ) );
						foreach ( $by_instagram[ $handle ] ?? array() as $venue_id ) {
							$bindings[ $venue_id ][ (int) $flow_id ] = true;
						}
					}
				}
			}
		}
		return $bindings;
	}

	/**
	 * Normalize an Instagram handle or profile URL to a bare lowercase username.
	 *
	 * @param string $value Handle or URL.
	 * @return string
	 */
	public static function normalizeInstagram( string $value ): string {
		$value = strtolower( trim( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '#instagram\.com/([^/?\#]+)#', $value, $m ) ) {
			$value = $m[1];
		}
		return trim( ltrim( $value, '@' ), '/ ' );
	}

	/**
	 * Resolve a location term by ID, slug or name.
	 *
	 * @param mixed $value Term ID, slug or name.
	 * @return \WP_Term|null
	 */
	public static function resolveLocation( $value ) {
		$value = trim( (string) $value );
		if ( ctype_digit( $value ) ) {
			$term = get_term( (int) $value, 'location' );
			return ( $term instanceof \WP_Term ) ? $term : null;
		}
		foreach ( array( 'slug', 'name' ) as $field ) {
			$term = get_term_by( $field, $value, 'location' );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}
		$term = get_term_by( 'slug', strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', $value ) ), 'location' );
		return ( $term instanceof \WP_Term ) ? $term : null;
	}

	/**
	 * A location term plus all descendants.
	 *
	 * @param int $term_id Location term ID.
	 * @return int[]
	 */
	public static function locationWithDescendants( int $term_id ): array {
		$children = get_term_children( $term_id, 'location' );
		$ids      = array( $term_id );
		if ( is_array( $children ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $children ) );
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Lowercase state values that should match (abbreviation and full name).
	 *
	 * @param string $state State input.
	 * @return string[]
	 */
	public static function stateVariants( string $state ): array {
		$state = trim( $state );
		if ( '' === $state ) {
			return array();
		}
		$variants = array( strtolower( $state ) );
		$map      = function_exists( 'extrachill_events_get_state_abbreviation_map' ) ? extrachill_events_get_state_abbreviation_map() : array();
		$upper    = strtoupper( $state );
		if ( isset( $map[ $upper ] ) ) {
			$variants[] = strtolower( $map[ $upper ] );
		}
		foreach ( $map as $abbr => $name ) {
			if ( 0 === strcasecmp( $name, $state ) ) {
				$variants[] = strtolower( $abbr );
			}
		}
		return array_values( array_unique( $variants ) );
	}

	/**
	 * Lowercase country values that should match (codes and names).
	 *
	 * @param string $country Country input.
	 * @return string[]
	 */
	public static function countryVariants( string $country ): array {
		$country = strtolower( trim( $country ) );
		if ( '' === $country ) {
			return array();
		}
		$groups = array(
			array( 'us', 'usa', 'united states', 'united states of america' ),
			array( 'ca', 'can', 'canada' ),
			array( 'mx', 'mex', 'mexico' ),
			array( 'gb', 'gbr', 'uk', 'united kingdom' ),
		);
		foreach ( $groups as $group ) {
			if ( in_array( $country, $group, true ) ) {
				return $group;
			}
		}
		return array( $country );
	}

	/**
	 * Database handle.
	 *
	 * @return \wpdb wpdb or a wpdb-compatible test double.
	 */
	private function db() {
		if ( null === $this->db ) {
			global $wpdb;
			$this->db = $wpdb;
		}
		/** @var \wpdb $db */
		$db = $this->db;
		return $db;
	}

	/**
	 * One grouped query: venue x producing flow x manual flag, inside the window.
	 *
	 * @param string   $now_sql      Site-local now.
	 * @param string   $from_sql     Lookback window start.
	 * @param int[]    $location_ids Location filter (empty: none).
	 * @param string[] $states       Lowercase state variants.
	 * @param string[] $countries    Lowercase country variants.
	 * @return array[]
	 */
	private function fetchEventRows( string $now_sql, string $from_sql, array $location_ids, array $states, array $countries ): array {
		$db     = $this->db();
		$joins  = '';
		$where  = '';
		$params = array( $now_sql );

		if ( $states ) {
			$joins .= " JOIN {$db->termmeta} stm ON stm.term_id = vt.term_id AND stm.meta_key = '_venue_state'";
			$where .= ' AND LOWER(stm.meta_value) IN (' . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ')';
		}
		if ( $countries ) {
			$joins .= " JOIN {$db->termmeta} ctm ON ctm.term_id = vt.term_id AND ctm.meta_key = '_venue_country'";
			$where .= ' AND LOWER(ctm.meta_value) IN (' . implode( ',', array_fill( 0, count( $countries ), '%s' ) ) . ')';
		}
		$params[] = $from_sql;
		$params   = array_merge( $params, $states, $countries );
		if ( $location_ids ) {
			$where .= " AND EXISTS ( SELECT 1 FROM {$db->term_relationships} lr JOIN {$db->term_taxonomy} ltt ON ltt.term_taxonomy_id = lr.term_taxonomy_id AND ltt.taxonomy = 'location' WHERE lr.object_id = p.ID AND ltt.term_id IN (" . implode( ',', array_map( 'intval', $location_ids ) ) . ') )';
		}

		$sql = "SELECT vt.term_id AS venue_id, vt.name AS venue_name,
				CAST( COALESCE( fm.meta_value, '0' ) AS UNSIGNED ) AS flow_id,
				CASE WHEN sm.meta_value LIKE 'manual%%' THEN 1 ELSE 0 END AS manual_source,
				COUNT( DISTINCT CASE WHEN ed.start_datetime >= %s THEN p.ID END ) AS upcoming,
				MAX( p.post_date ) AS latest_post_date
			FROM {$db->posts} p
			JOIN {$db->prefix}datamachine_event_dates ed ON ed.post_id = p.ID
			JOIN {$db->term_relationships} vr ON vr.object_id = p.ID
			JOIN {$db->term_taxonomy} vtt ON vtt.term_taxonomy_id = vr.term_taxonomy_id AND vtt.taxonomy = 'venue'
			JOIN {$db->terms} vt ON vt.term_id = vtt.term_id
			{$joins}
			LEFT JOIN {$db->postmeta} fm ON fm.post_id = p.ID AND fm.meta_key = '_datamachine_post_flow_id'
			LEFT JOIN {$db->postmeta} sm ON sm.post_id = p.ID AND sm.meta_key = '_datamachine_event_source'
			WHERE p.post_type = 'data_machine_events' AND p.post_status = 'publish'
				AND ed.start_datetime >= %s{$where}
			GROUP BY vt.term_id, vt.name, flow_id, manual_source";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Table names are trusted; values are prepared.
		$rows = $db->get_results( $db->prepare( $sql, ...$params ), ARRAY_A ); // @phpstan-ignore argument.type (Dynamic SQL built from trusted table names and integer IDs; values are placeholders.)
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * All flows with schedule state and decoded config.
	 *
	 * @return array flow_id => {name, active, config}
	 */
	private function fetchFlows(): array {
		$db = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name, no user input.
		$rows  = $db->get_results( "SELECT flow_id, flow_name, scheduling_config, flow_config FROM {$db->prefix}datamachine_flows", ARRAY_A );
		$flows = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$config                         = json_decode( (string) ( $row['flow_config'] ?? '' ), true );
			$flows[ (int) $row['flow_id'] ] = array(
				'name'   => (string) ( $row['flow_name'] ?? '' ),
				'active' => self::isScheduledActive( json_decode( (string) ( $row['scheduling_config'] ?? '' ), true ) ),
				'config' => is_array( $config ) ? $config : array(),
			);
		}
		return $flows;
	}

	/**
	 * Approved venue-bound event-source submissions.
	 *
	 * @return array venue_id => int[] flow IDs
	 */
	private function fetchSubmissionBindings(): array {
		$db    = $this->db();
		$table = $db->base_prefix . 'artist_url_submissions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
		$rows = $db->get_results( "SELECT entity_term_id, flow_id FROM {$table} WHERE entity_taxonomy = 'venue' AND entity_term_id > 0 AND flow_id > 0 AND status = 'approved'", ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['entity_term_id'] ][] = (int) $row['flow_id'];
		}
		return $out;
	}

	/**
	 * Earliest run inside the lookback window for each candidate flow.
	 *
	 * @param int[]  $flow_ids Candidate flow IDs.
	 * @param string $from_sql Lookback window start.
	 * @return array flow_id => datetime
	 */
	private function fetchFirstRuns( array $flow_ids, string $from_sql ): array {
		if ( ! $flow_ids ) {
			return array();
		}
		$db  = $this->db();
		$ids = implode( ',', array_map( static fn( $id ) => "'" . (int) $id . "'", $flow_ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; IDs are integers.
		$rows = $db->get_results( $db->prepare( "SELECT flow_id, MIN(created_at) AS first_run FROM {$db->prefix}datamachine_jobs WHERE flow_id IN ({$ids}) AND created_at >= %s GROUP BY flow_id", $from_sql ), ARRAY_A ); // @phpstan-ignore argument.type (Dynamic SQL built from trusted table names and integer IDs; values are placeholders.)
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['flow_id'] ] = (string) $row['first_run'];
		}
		return $out;
	}
}
