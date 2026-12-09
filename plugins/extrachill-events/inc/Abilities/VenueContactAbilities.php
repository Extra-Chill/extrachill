<?php
/**
 * Venue booking-contact discovery abilities (Extra-Chill/extrachill#2420).
 *
 * - `extrachill/venue-booking-contact-discover`: check one venue's own
 *   website for a public booking email or booking page and store it.
 * - `extrachill/venue-booking-contact-backfill`: run that check over venues
 *   with a website, optionally limited to one city (location term and its
 *   children), skipping venues checked in the last 90 days unless forced.
 *
 * Also handles the Action Scheduler hook that where-to-play lookups queue
 * for venues that were never checked or are due a recheck. WP-CLI
 * (`wp extrachill venues booking-contact`) is a thin adapter.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\WhereToPlay\VenueContactDiscovery;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/core/WhereToPlay/VenueContactDiscovery.php';

/** Registers discovery abilities and the lazy discovery job. */
class VenueContactAbilities {

	public const DISCOVER_ABILITY = 'extrachill/venue-booking-contact-discover';
	public const BACKFILL_ABILITY = 'extrachill/venue-booking-contact-backfill';

	/** Backfill cap per call. */
	public const MAX_BACKFILL = 500;

	/**
	 * Whether hooks are attached.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/** Hook registration and the scheduled job once. */
	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			add_action( VenueContactDiscovery::HOOK, array( self::class, 'handle_scheduled' ), 10, 1 );
			self::$registered = true;
		}
	}

	/** Operators only; WP-CLI is trusted. */
	public static function can_manage(): bool {
		if ( defined( 'WP_CLI' ) ? wp_validate_boolean( constant( 'WP_CLI' ) ) : false ) {
			return true;
		}
		return current_user_can( 'manage_options' );
	}

	/** Register both abilities. */
	public function register(): void {
		$result_schema = array(
			'type'       => 'object',
			'properties' => array(
				'venue_id' => array( 'type' => 'integer' ),
				'name'     => array( 'type' => 'string' ),
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'found_email', 'found_url', 'none', 'no_website', 'error', 'skipped' ),
				),
				'email'    => array( 'type' => 'string' ),
				'url'      => array( 'type' => 'string' ),
				'requests' => array( 'type' => 'integer' ),
				'message'  => array( 'type' => 'string' ),
			),
		);

		// abilities-docs: extrachill/venue-booking-contact-discover.
		wp_register_ability(
			self::DISCOVER_ABILITY,
			array(
				'label'               => __( 'Discover venue booking contact', 'extrachill-events' ),
				'description'         => __( 'Check one venue website (home page plus up to two booking/contact links) for its public booking email or booking page, and store it on the venue.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'venue' ),
					'properties'           => array(
						'venue'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'Venue term ID or slug.', 'extrachill-events' ),
						),
						'force'   => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'dry_run' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => $result_schema,
				'execute_callback'    => array( $this, 'execute_discover' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'meta'                => array( 'show_in_rest' => false ),
			)
		);

		// abilities-docs: extrachill/venue-booking-contact-backfill.
		wp_register_ability(
			self::BACKFILL_ABILITY,
			array(
				'label'               => __( 'Backfill venue booking contacts', 'extrachill-events' ),
				'description'         => __( 'Discover public booking contacts for venues with a website, optionally in one city, skipping venues checked in the last 90 days unless forced.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'limit'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_BACKFILL,
							'default' => 25,
						),
						'city'    => array(
							'type'        => 'string',
							'description' => __( 'Location term slug; includes child locations.', 'extrachill-events' ),
						),
						'force'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'dry_run' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'results' => array(
							'type'  => 'array',
							'items' => $result_schema,
						),
						'summary' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_backfill' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'meta'                => array( 'show_in_rest' => false ),
			)
		);
	}

	/**
	 * Discover one venue.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_discover( array $input ) {
		$term = self::resolve_venue( (string) ( $input['venue'] ?? '' ) );
		if ( null === $term ) {
			return new \WP_Error( 'venue_not_found', __( 'Venue not found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}
		$result         = ( new VenueContactDiscovery() )->run( (int) $term->term_id, (bool) ( $input['force'] ?? true ), ! empty( $input['dry_run'] ) );
		$result['name'] = (string) $term->name;
		return $result;
	}

	/**
	 * Discover a bounded batch of venues.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_backfill( array $input ) {
		$limit   = max( 1, min( self::MAX_BACKFILL, (int) ( $input['limit'] ?? 25 ) ) );
		$force   = ! empty( $input['force'] );
		$dry_run = ! empty( $input['dry_run'] );
		$city    = sanitize_title( (string) ( $input['city'] ?? '' ) );

		$venue_ids = self::candidate_venue_ids( $city );
		if ( is_wp_error( $venue_ids ) ) {
			return $venue_ids;
		}

		$discovery = new VenueContactDiscovery();
		$now       = time();
		$results   = array();
		foreach ( $venue_ids as $venue_id ) {
			if ( count( $results ) >= $limit ) {
				break;
			}
			if ( '' === VenueContactDiscovery::normalize_website( VenueContactDiscovery::default_get_meta( $venue_id, VenueContactDiscovery::META_WEBSITE ) ) ) {
				continue;
			}
			if ( ! $force && ! VenueContactDiscovery::needs_check( $discovery->contact( $venue_id )['checked_at'], $now ) ) {
				continue;
			}
			$term           = get_term( $venue_id, 'venue' );
			$result         = $discovery->run( $venue_id, true, $dry_run );
			$result['name'] = $term instanceof \WP_Term ? (string) $term->name : '';
			$results[]      = $result;
		}

		return array(
			'results' => $results,
			'summary' => self::summarize( $results ),
		);
	}

	/**
	 * Count results by outcome.
	 *
	 * @param array[] $results Discovery results.
	 * @return array{checked:int,found_email:int,found_url:int,none:int,error:int}
	 */
	public static function summarize( array $results ): array {
		$summary = array(
			'checked'     => count( $results ),
			'found_email' => 0,
			'found_url'   => 0,
			'none'        => 0,
			'error'       => 0,
		);
		foreach ( $results as $result ) {
			$status = (string) ( $result['status'] ?? '' );
			if ( 'found_email' === $status || 'found_url' === $status || 'error' === $status ) {
				++$summary[ $status ];
			} elseif ( 'none' === $status || 'no_website' === $status ) {
				++$summary['none'];
			}
		}
		return $summary;
	}

	/**
	 * Action Scheduler job queued by where-to-play lookups.
	 *
	 * Rechecks the freshness rule, so a duplicate job is a no-op.
	 *
	 * @param mixed $venue_id Venue term ID.
	 */
	public static function handle_scheduled( $venue_id ): void {
		$venue_id = (int) $venue_id;
		if ( $venue_id > 0 ) {
			( new VenueContactDiscovery() )->run( $venue_id );
		}
	}

	/**
	 * Venue term by ID or slug.
	 *
	 * @param string $venue ID or slug.
	 * @return \WP_Term|null
	 */
	private static function resolve_venue( string $venue ) {
		$venue = trim( $venue );
		if ( '' === $venue ) {
			return null;
		}
		$term = ctype_digit( $venue ) ? get_term( (int) $venue, 'venue' ) : get_term_by( 'slug', sanitize_title( $venue ), 'venue' );
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Venue IDs with a website, oldest check first; scoped to a city when given.
	 *
	 * A city is a location term slug: venues are those used by events tagged
	 * with that location or any child location.
	 *
	 * @param string $city Location slug or ''.
	 * @return int[]|\WP_Error
	 */
	private static function candidate_venue_ids( string $city ) {
		global $wpdb;

		if ( '' === $city ) {
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator backfill.
				$wpdb->prepare(
					"SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt
					INNER JOIN {$wpdb->termmeta} w ON w.term_id = tt.term_id AND w.meta_key = %s AND w.meta_value <> ''
					LEFT JOIN {$wpdb->termmeta} c ON c.term_id = tt.term_id AND c.meta_key = %s
					WHERE tt.taxonomy = 'venue'
					ORDER BY CAST( COALESCE( c.meta_value, '0' ) AS UNSIGNED ) ASC, tt.term_id ASC",
					VenueContactDiscovery::META_WEBSITE,
					VenueContactDiscovery::META_CHECKED_AT
				)
			);
			return array_map( 'intval', (array) $ids );
		}

		$location = get_term_by( 'slug', $city, 'location' );
		if ( ! $location instanceof \WP_Term ) {
			return new \WP_Error( 'location_not_found', sprintf( 'No location term with slug "%s".', $city ), array( 'status' => 404 ) );
		}
		$children     = get_term_children( (int) $location->term_id, 'location' );
		$location_ids = array_merge( array( (int) $location->term_id ), is_array( $children ) ? array_map( 'intval', $children ) : array() );
		$placeholders = implode( ',', array_fill( 0, count( $location_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated for the ID list.
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Operator backfill.
			$wpdb->prepare(
				"SELECT DISTINCT vtt.term_id FROM {$wpdb->term_relationships} lr
				INNER JOIN {$wpdb->term_taxonomy} ltt ON ltt.term_taxonomy_id = lr.term_taxonomy_id AND ltt.taxonomy = 'location' AND ltt.term_id IN ( {$placeholders} )
				INNER JOIN {$wpdb->term_relationships} vr ON vr.object_id = lr.object_id
				INNER JOIN {$wpdb->term_taxonomy} vtt ON vtt.term_taxonomy_id = vr.term_taxonomy_id AND vtt.taxonomy = 'venue'
				INNER JOIN {$wpdb->termmeta} w ON w.term_id = vtt.term_id AND w.meta_key = %s AND w.meta_value <> ''
				ORDER BY vtt.term_id ASC",
				array_merge( $location_ids, array( VenueContactDiscovery::META_WEBSITE ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return array_map( 'intval', (array) $ids );
	}
}
