<?php
/**
 * City Abilities
 *
 * Provides the ability to add a city to the events calendar by geocoding
 * the location, creating a pipeline, and setting up Ticketmaster and Dice.fm
 * flows automatically. CLI commands, REST endpoints, and chat tools delegate
 * to this ability.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use DataMachineEvents\Api\Controllers\Geocoding;
use ExtraChillEvents\Core\FlowLocationGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CityAbilities {

	/**
	 * Default Ticketmaster search radius in miles.
	 */
	private const DEFAULT_RADIUS = '50';

	/**
	 * Default scheduling interval for city flows.
	 */
	private const DEFAULT_INTERVAL = 'daily';

	/**
	 * Default AI model for event processing.
	 */
	private const DEFAULT_AI_MODEL = 'gpt-5-mini';

	/**
	 * Default AI provider.
	 */
	private const DEFAULT_AI_PROVIDER = 'openai';

	/**
	 * Default post author for published events.
	 */
	private const DEFAULT_POST_AUTHOR = 32;

	/**
	 * Fields upsert_event is known to accept, used only when the handler's
	 * declared fields cannot be read from Data Machine. Category and post_tag
	 * selections are intentionally absent: the handler rejects them.
	 */
	private const UPSERT_EVENT_FALLBACK_FIELDS = array(
		'post_status',
		'include_images',
		'post_author',
		'taxonomy_location_selection',
		'taxonomy_festival_selection',
		'taxonomy_artist_selection',
		'taxonomy_genre_selection',
		'taxonomy_promoter_selection',
	);

	/**
	 * City labels that belong to an existing metro pipeline, keyed by
	 * lowercase "label|STATE" (or "label|" for no state). Each value lists
	 * the canonical city label first, then pipeline names to try in order.
	 */
	private const CITY_ALIASES = array(
		'manhattan|ny'     => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
		'manhattan|'       => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
		'new york|ny'      => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
		'new york city|ny' => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
		'nyc|ny'           => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
		'nyc|'             => array( 'New York City', 'New York City Events', 'New York Events', 'NYC Events' ),
	);

	/**
	 * Optional geocoder override (test seam). Receives the city name and
	 * returns the same shape as geocodeCity().
	 *
	 * @var callable|null
	 */
	private $geocoder = null;

	/**
	 * Replace geocoding (Nominatim) with a custom resolver.
	 *
	 * @param callable $geocoder Receives the city name and returns the geocodeCity() shape.
	 */
	public function setGeocoder( callable $geocoder ): void {
		$this->geocoder = $geocoder;
	}

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'extrachill/add-city',
				array(
					'label'               => __( 'Add City', 'extrachill-events' ),
					'description'         => __( 'Add a city to the events calendar. Geocodes the location, creates a pipeline, and sets up Ticketmaster and Dice.fm flows.', 'extrachill-events' ),
					'category'            => 'extrachill-events',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'city' ),
						'properties' => array(
							'city'      => array(
								'type'        => 'string',
								'description' => 'City name with state, e.g. "Nashville, TN" or "Portland, OR"',
							),
							'radius'    => array(
								'type'        => 'string',
								'description' => 'Ticketmaster search radius in miles. Defaults to 50.',
							),
							'interval'  => array(
								'type'        => 'string',
								'description' => 'Scheduling interval for flows. Defaults to every_6_hours.',
							),
							'skip_dice' => array(
								'type'        => 'boolean',
								'description' => 'Skip creating a Dice.fm flow. Defaults to false.',
							),
							'force'     => array(
								'type'        => 'boolean',
								'description' => 'Force creation even if a pipeline for this city already exists.',
							),
							'dry_run'   => array(
								'type'        => 'boolean',
								'description' => 'Preview what would be created without making changes.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'message'     => array( 'type' => 'string' ),
							'city'        => array( 'type' => 'string' ),
							'coordinates' => array( 'type' => 'string' ),
							'pipeline_id' => array( 'type' => 'integer' ),
							'flows'       => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => array( $this, 'executeAddCity' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute the add-city ability.
	 *
	 * @param array $input City configuration.
	 * @return array Result with pipeline_id, flow details, or error.
	 */
	public function executeAddCity( array $input ): array|\WP_Error {
		$city_name = trim( $input['city'] ?? '' );

		if ( empty( $city_name ) ) {
			return new \WP_Error( 'missing_city', 'City name is required. Example: "Nashville, TN"', array( 'status' => 400 ) );
		}

		$radius    = $input['radius'] ?? self::DEFAULT_RADIUS;
		$interval  = $input['interval'] ?? self::DEFAULT_INTERVAL;
		$skip_dice = ! empty( $input['skip_dice'] );
		$dry_run   = ! empty( $input['dry_run'] );

		// Step 1: Geocode the city.
		$geocode_result = $this->geocodeCity( $city_name );
		if ( is_wp_error( $geocode_result ) ) {
			return $geocode_result;
		}

		$coordinates  = $geocode_result['lat'] . ',' . $geocode_result['lon'];
		$display_name = $geocode_result['display_name'];
		$state_name   = $geocode_result['state'] ?? '';
		$country_name = $geocode_result['country'] ?? '';

		// Derive a short city label (e.g. "Nashville" from "Nashville, TN").
		$city_label = $this->deriveCityLabel( $city_name );
		$state_abbr = $this->deriveStateAbbreviation( $city_name );

		// Step 1b: Check for idempotency — does this city already have a pipeline?
		// Borough/city aliases (e.g. Manhattan) resolve to the metro pipeline.
		$alias = $this->resolveCityAlias( $city_label, $state_abbr );
		if ( $alias ) {
			$city_label        = $alias['city_label'];
			$pipeline_name     = $alias['pipeline_name'];
			$existing_pipeline = $alias['pipeline_id'];
		} else {
			$pipeline_name     = $city_label . ' Events';
			$existing_pipeline = $this->findExistingPipeline( $pipeline_name );
		}

		// Auto-disambiguate when a same-named city exists in a different state.
		// e.g. "Charleston Events" exists (SC) → auto-use "Charleston WV Events".
		// No --force required — different states are different cities, not duplicates.
		if ( ! $alias && $existing_pipeline && ! empty( $state_abbr ) ) {
			// Check if the existing pipeline is for a different state by comparing
			// the TM coordinates. If they differ significantly, it's a different city.
			$is_same_city = $this->pipelineMatchesCoordinates( $existing_pipeline, $coordinates );

			if ( ! $is_same_city ) {
				$disambiguated_name     = $city_label . ' ' . $state_abbr . ' Events';
				$existing_disambiguated = $this->findExistingPipeline( $disambiguated_name );

				if ( ! $existing_disambiguated ) {
					$pipeline_name     = $disambiguated_name;
					$existing_pipeline = null; // Different city — not a collision.
				} else {
					// Disambiguated name also exists — true duplicate.
					$existing_pipeline = $existing_disambiguated;
				}
			}
		}

		if ( $dry_run ) {
			$preview = array(
				'message'      => 'Dry run — no changes made.',
				'city'         => $city_name,
				'city_label'   => $city_label,
				'coordinates'  => $coordinates,
				'display_name' => $display_name,
				'pipeline'     => $pipeline_name,
				'flows'        => array(
					array(
						'name'    => 'Ticketmaster',
						'handler' => 'ticketmaster',
						'config'  => array(
							'classification_type' => 'music',
							'location'            => $coordinates,
							'radius'              => $radius,
						),
					),
				),
				'interval'     => $interval,
			);

			if ( $existing_pipeline ) {
				$preview['warning'] = sprintf(
					'Pipeline "%s" already exists (ID: %d). Use --force to recreate.',
					$pipeline_name,
					$existing_pipeline
				);
			}

			if ( ! $skip_dice ) {
				$preview['flows'][] = array(
					'name'    => 'Dice.fm',
					'handler' => 'dice_fm',
					'config'  => array(
						'city' => $city_label,
					),
				);
			}

			return $preview;
		}

		// Idempotency guard: reject if pipeline already exists (unless forced).
		if ( $existing_pipeline && empty( $input['force'] ) ) {
			return new \WP_Error(
				'city_exists',
				sprintf( 'City "%s" already exists (pipeline ID: %d). Pass force=true to recreate.', $city_label, $existing_pipeline ),
				array(
					'status'      => 409,
					'pipeline_id' => $existing_pipeline,
				)
			);
		}

		// Step 1c: Ensure the location taxonomy term exists (nested under state/country).
		$location_term_id = $this->ensureLocationTerm( $city_label, $state_name, $country_name );

		// Save geocoded coordinates to the location term for archive page maps.
		if ( $location_term_id ) {
			$existing_coords = get_term_meta( $location_term_id, '_location_coordinates', true );
			if ( empty( $existing_coords ) ) {
				update_term_meta( $location_term_id, '_location_coordinates', $coordinates );
			}
		}

		// Use term ID for flow configs to avoid ambiguity with duplicate city names
		// (e.g. Portland OR vs Portland ME, Charleston SC vs Charleston WV).
		$location_term = $location_term_id ? (string) $location_term_id : $city_label;

		// Step 2: Create the pipeline.
		$pipeline_ability = wp_get_ability( 'datamachine/create-pipeline' );
		if ( ! $pipeline_ability ) {
			return new \WP_Error( 'missing_ability', 'Data Machine create-pipeline ability not available. Is Data Machine active?', array( 'status' => 500 ) );
		}

		$pipeline_result = $pipeline_ability->execute(
			array(
				'pipeline_name' => $pipeline_name,
				'steps'         => array(
					array(
						'step_type' => 'event_import',
						'label'     => 'Event Import',
					),
					array(
						'step_type' => 'ai',
						'label'     => 'AI Agent',
					),
					array(
						'step_type' => 'upsert',
						'label'     => 'Upsert',
					),
				),
			)
		);

		if ( is_wp_error( $pipeline_result ) ) {
			return new \WP_Error( 'pipeline_creation_failed', 'Failed to create pipeline: ' . $pipeline_result->get_error_message(), array( 'status' => 500 ) );
		}

		$pipeline_id = $pipeline_result['pipeline_id'] ?? null;
		if ( ! $pipeline_id ) {
			return new \WP_Error( 'pipeline_no_id', 'Pipeline was created but no pipeline_id returned.', array( 'status' => 500 ) );
		}

		// Configure the AI step on the pipeline with city-specific system prompt.
		$this->configurePipelineAiStep( $pipeline_id, $city_label );

		// Step 3: Create Ticketmaster flow.
		$flows_created = array();
		$tm_result     = $this->createTicketmasterFlow( $pipeline_id, $city_label, $city_name, $coordinates, $radius, $interval, $location_term );
		if ( is_wp_error( $tm_result ) ) {
			$rollback = $this->rollbackPipeline( (int) $pipeline_id );

			return new \WP_Error(
				'flow_creation_failed',
				sprintf(
					'Ticketmaster flow failed: %s. Pipeline %d %s.',
					$tm_result->get_error_message(),
					$pipeline_id,
					true === $rollback ? 'was rolled back' : 'could not be rolled back: ' . $rollback
				),
				array(
					'status'      => 500,
					'pipeline_id' => $pipeline_id,
					'rolled_back' => true === $rollback,
				)
			);
		}
		$flows_created[] = $tm_result;

		// Step 4: Create Dice.fm flow (unless skipped).
		if ( ! $skip_dice ) {
			$dice_result = $this->createDiceFmFlow( $pipeline_id, $city_label, $city_name, $interval, $location_term );
			if ( is_wp_error( $dice_result ) ) {
				// Non-fatal — Ticketmaster flow is already created.
				$flows_created[] = array(
					'name'   => $city_label . ' Dice.fm',
					'status' => 'failed',
					'error'  => $dice_result->get_error_message(),
				);
			} else {
				$flows_created[] = $dice_result;
			}
		}

		return array(
			'message'     => 'City added successfully: ' . $city_name,
			'city'        => $city_name,
			'city_label'  => $city_label,
			'coordinates' => $coordinates,
			'pipeline_id' => $pipeline_id,
			'flows'       => $flows_created,
		);
	}

	/**
	 * Check if an existing pipeline's TM flow targets the same coordinates.
	 *
	 * Compares the Ticketmaster location coordinates from the pipeline's flows
	 * against the new city's coordinates. If they're within ~50km, it's the
	 * same city. If they differ significantly, it's a different city with the
	 * same name (e.g. Charleston SC vs Charleston WV).
	 *
	 * @param int    $pipeline_id Pipeline ID to check.
	 * @param string $coordinates New city coordinates ("lat,lon").
	 * @return bool True if the pipeline targets the same location.
	 */
	private function pipelineMatchesCoordinates( int $pipeline_id, string $coordinates ): bool {
		global $wpdb;
		$flows_table = $wpdb->prefix . 'datamachine_flows';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$flows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a trusted internal identifier built from $wpdb->prefix.
				"SELECT flow_config FROM {$flows_table} WHERE pipeline_id = %d",
				$pipeline_id
			)
		);

		$new_parts = explode( ',', $coordinates );
		$new_lat   = floatval( $new_parts[0] );
		$new_lon   = floatval( $new_parts[1] ?? 0 );

		foreach ( $flows as $flow ) {
			$config = json_decode( $flow->flow_config, true );
			if ( ! is_array( $config ) ) {
				continue;
			}

			foreach ( $config as $step ) {
				$handler_configs = $step['handler_configs'] ?? array();
				foreach ( $handler_configs as $hconfig ) {
					$location = $hconfig['location'] ?? '';
					if ( empty( $location ) || strpos( $location, ',' ) === false ) {
						continue;
					}

					$parts     = explode( ',', $location );
					$exist_lat = floatval( $parts[0] );
					$exist_lon = floatval( $parts[1] );

					// Haversine approximation: ~0.5 degrees ≈ 50km.
					$lat_diff = abs( $new_lat - $exist_lat );
					$lon_diff = abs( $new_lon - $exist_lon );

					return ( $lat_diff < 0.5 && $lon_diff < 0.5 );
				}
			}
		}

		// No TM flow found — can't determine, assume same city to be safe.
		return true;
	}

	/**
	 * Resolve a borough/city alias to its metro pipeline.
	 *
	 * @param string $city_label City label (e.g. "Manhattan").
	 * @param string $state_abbr State abbreviation (e.g. "NY"), may be empty.
	 * @return array{city_label:string,pipeline_name:string,pipeline_id:?int}|null
	 */
	private function resolveCityAlias( string $city_label, string $state_abbr ): ?array {
		$key = strtolower( trim( $city_label ) ) . '|' . strtolower( trim( $state_abbr ) );
		if ( ! isset( self::CITY_ALIASES[ $key ] ) ) {
			return null;
		}

		$names     = self::CITY_ALIASES[ $key ];
		$canonical = array_shift( $names );
		foreach ( $names as $name ) {
			$pipeline_id = $this->findExistingPipeline( $name );
			if ( $pipeline_id ) {
				return array(
					'city_label'    => $canonical,
					'pipeline_name' => $name,
					'pipeline_id'   => $pipeline_id,
				);
			}
		}

		return array(
			'city_label'    => $canonical,
			'pipeline_name' => $canonical . ' Events',
			'pipeline_id'   => null,
		);
	}

	/**
	 * Delete a pipeline this ability just created after a fatal flow failure.
	 *
	 * @param int $pipeline_id Pipeline ID.
	 * @return true|string True on success, failure reason otherwise.
	 */
	private function rollbackPipeline( int $pipeline_id ): bool|string {
		$ability = wp_get_ability( 'datamachine/delete-pipeline' );
		if ( ! $ability ) {
			return 'delete-pipeline ability not available';
		}

		$result = $ability->execute( array( 'pipeline_id' => $pipeline_id ) );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		if ( is_array( $result ) && array_key_exists( 'success', $result ) && ! $result['success'] ) {
			return (string) ( $result['error'] ?? 'delete-pipeline reported failure' );
		}

		return true;
	}

	/**
	 * Field names upsert_event declares, read from Data Machine.
	 *
	 * @return string[]
	 */
	private function upsertEventDeclaredFields(): array {
		$ability = wp_get_ability( 'datamachine/get-handler-config-fields' );
		if ( $ability ) {
			$result = $ability->execute( array( 'handler_slug' => 'upsert_event' ) );
			if ( is_array( $result ) && ! empty( $result['fields'] ) && is_array( $result['fields'] ) ) {
				return array_map( 'strval', array_keys( $result['fields'] ) );
			}
		}

		return self::UPSERT_EVENT_FALLBACK_FIELDS;
	}

	/**
	 * Build the upsert_event handler config, limited to declared fields.
	 *
	 * @param string $location_term Location term ID or name.
	 * @return array
	 */
	private function buildUpsertEventConfig( string $location_term ): array {
		$desired = array(
			'post_status'                 => 'publish',
			'include_images'              => false,
			'post_author'                 => self::DEFAULT_POST_AUTHOR,
			'taxonomy_location_selection' => $location_term,
			'taxonomy_festival_selection' => 'ai_decides',
			'taxonomy_artist_selection'   => 'ai_decides',
			'taxonomy_promoter_selection' => 'skip',
		);

		return array_intersect_key( $desired, array_flip( $this->upsertEventDeclaredFields() ) );
	}

	/**
	 * Find an existing pipeline by name.
	 *
	 * @param string $pipeline_name Pipeline name to search for.
	 * @return int|null Pipeline ID if found, null otherwise.
	 */
	private function findExistingPipeline( string $pipeline_name ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . 'datamachine_pipelines';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$pipeline_id = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a trusted internal identifier built from $wpdb->prefix.
				"SELECT pipeline_id FROM {$table} WHERE pipeline_name = %s LIMIT 1",
				$pipeline_name
			)
		);

		return $pipeline_id ? (int) $pipeline_id : null;
	}

	/**
	 * Ensure a location taxonomy term exists for the given city,
	 * properly nested under its state and country.
	 *
	 * Hierarchy: Country (e.g. "United States") → State (e.g. "Tennessee") → City (e.g. "Nashville").
	 *
	 * @param string $city_label   City name (e.g. "Nashville").
	 * @param string $state_name   Full state name from geocoding (e.g. "Tennessee").
	 * @param string $country_name Full country name from geocoding (e.g. "United States").
	 * @return int|null Term ID if created or found, null on failure.
	 */
	private function ensureLocationTerm( string $city_label, string $state_name = '', string $country_name = '' ): ?int {
		if ( ! taxonomy_exists( 'location' ) ) {
			return null;
		}

		// Resolve the parent chain: Country → State → City.
		$state_term_id = 0;

		if ( ! empty( $state_name ) && ! empty( $country_name ) ) {
			// Find or create the country term at root level.
			$country_term_id = $this->ensureTermWithParent( $country_name, 0 );

			if ( $country_term_id ) {
				// Find or create the state term under the country.
				$state_term_id = $this->ensureTermWithParent( $state_name, $country_term_id );
			}
		} elseif ( ! empty( $state_name ) ) {
			// No country — look for state at any level (fallback).
			$existing_state = term_exists( $state_name, 'location' );
			if ( $existing_state ) {
				$state_term_id = (int) $existing_state['term_id'];
			}
		}

		// Find existing city term under the resolved parent.
		$parent_id = $state_term_id ? $state_term_id : 0;

		if ( $parent_id ) {
			$existing = term_exists( $city_label, 'location', $parent_id );
			if ( $existing ) {
				return (int) $existing['term_id'];
			}
		}

		// Check for city at any level (may already exist from legacy creation).
		$existing = term_exists( $city_label, 'location' );
		if ( $existing ) {
			$term_id = (int) $existing['term_id'];

			if ( $parent_id ) {
				$term = get_term( $term_id, 'location' );
				if ( $term && ! is_wp_error( $term ) && (int) $term->parent !== $parent_id ) {
					// Term exists under a DIFFERENT parent (e.g. "Portland" under Oregon).
					// Do NOT re-parent — create a new term with a disambiguated slug.
					$parent_term = get_term( $parent_id, 'location' );
					$state_abbr  = $parent_term && ! is_wp_error( $parent_term )
						? sanitize_title( $parent_term->name )
						: (string) $parent_id;

					$disambiguated_slug = sanitize_title( $city_label ) . '-' . $state_abbr;

					$result = wp_insert_term(
						$city_label,
						'location',
						array(
							'parent' => $parent_id,
							'slug'   => $disambiguated_slug,
						)
					);

					if ( is_wp_error( $result ) ) {
						// Slug collision — term may already exist with this slug.
						$existing_disambiguated = get_term_by( 'slug', $disambiguated_slug, 'location' );
						if ( $existing_disambiguated ) {
							return (int) $existing_disambiguated->term_id;
						}
						return null;
					}

					return (int) $result['term_id'];
				}
			}

			// Term exists at root or under the correct parent — re-parent if orphaned.
			if ( $parent_id && $term instanceof \WP_Term && 0 === (int) $term->parent ) {
				wp_update_term( $term_id, 'location', array( 'parent' => $parent_id ) );
			}

			return $term_id;
		}

		// Create the city term under its state (or root if no state resolved).
		$args = array();
		if ( $parent_id ) {
			$args['parent'] = $parent_id;
		}

		$result = wp_insert_term( $city_label, 'location', $args );
		if ( is_wp_error( $result ) ) {
			return null;
		}

		return (int) $result['term_id'];
	}

	/**
	 * Find or create a location term under a specific parent.
	 *
	 * @param string $name      Term name (e.g. "Tennessee" or "United States").
	 * @param int    $parent_id Parent term ID (0 for root).
	 * @return int|null Term ID if found or created, null on failure.
	 */
	private function ensureTermWithParent( string $name, int $parent_id ): ?int {
		// Check for existing term under this specific parent.
		$existing = term_exists( $name, 'location', $parent_id );
		if ( $existing ) {
			return (int) $existing['term_id'];
		}

		// Also check without parent constraint (term may exist at wrong level).
		$existing = term_exists( $name, 'location' );
		if ( $existing ) {
			return (int) $existing['term_id'];
		}

		// Create the term under the specified parent.
		$args = array();
		if ( $parent_id > 0 ) {
			$args['parent'] = $parent_id;
		}

		$result = wp_insert_term( $name, 'location', $args );
		if ( is_wp_error( $result ) ) {
			return null;
		}

		return (int) $result['term_id'];
	}

	/**
	 * Geocode a city name to coordinates via Nominatim.
	 */
	private function geocodeCity( string $city_name ): array|\WP_Error {
		if ( is_callable( $this->geocoder ) ) {
			return ( $this->geocoder )( $city_name );
		}

		$geocoding = new Geocoding();
		$request   = new \WP_REST_Request( 'GET' );
		$request->set_param( 'query', $city_name );

		$response = $geocoding->search( $request );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'geocoding_failed', 'Geocoding failed: ' . $response->get_error_message(), array( 'status' => 500 ) );
		}

		$data = $response->get_data();

		if ( empty( $data['results'] ) ) {
			return new \WP_Error( 'geocoding_no_results', 'No geocoding results for: ' . $city_name, array( 'status' => 404 ) );
		}

		$result  = $data['results'][0];
		$address = $result['address'] ?? array();

		return array(
			'lat'          => $result['lat'],
			'lon'          => $result['lon'],
			'display_name' => $result['display_name'] ?? $city_name,
			'state'        => $address['state'] ?? '',
			'country'      => $address['country'] ?? '',
			'country_code' => $address['country_code'] ?? '',
		);
	}

	/**
	 * Derive a short city label from a "City, ST" input string.
	 */
	private function deriveCityLabel( string $city_name ): string {
		$parts = explode( ',', $city_name );
		return trim( $parts[0] );
	}

	/**
	 * Derive a state abbreviation from a "City, ST" input string.
	 *
	 * @param string $city_name Input like "Portland, ME" or "Charleston, WV".
	 * @return string State abbreviation (e.g. "ME", "WV"), or empty string.
	 */
	private function deriveStateAbbreviation( string $city_name ): string {
		$parts = explode( ',', $city_name );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		return strtoupper( trim( $parts[1] ) );
	}

	/**
	 * Configure the AI step on a pipeline with a city-specific system prompt.
	 */
	private function configurePipelineAiStep( int $pipeline_id, string $city_label ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'datamachine_pipelines';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$pipeline = $wpdb->get_row(
			$wpdb->prepare( "SELECT pipeline_config FROM {$table} WHERE pipeline_id = %d", $pipeline_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a trusted internal identifier built from $wpdb->prefix.
			ARRAY_A
		);

		if ( ! $pipeline ) {
			return;
		}

		$config = json_decode( $pipeline['pipeline_config'], true );
		if ( ! is_array( $config ) ) {
			return;
		}

		foreach ( $config as $step_id => &$step ) {
			if ( ( $step['step_type'] ?? '' ) === 'ai' ) {
				$step['provider']      = self::DEFAULT_AI_PROVIDER;
				$step['model']         = self::DEFAULT_AI_MODEL;
				$step['providers']     = array(
					self::DEFAULT_AI_PROVIDER => array( 'model' => self::DEFAULT_AI_MODEL ),
				);
				$step['system_prompt'] = sprintf(
					'You run the Extra Chill events feed for %s.',
					$city_label
				);
				$step['enabled_tools'] = array();
			}
		}
		unset( $step );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			$table,
			array( 'pipeline_config' => wp_json_encode( $config ) ),
			array( 'pipeline_id' => $pipeline_id )
		);
	}

	/**
	 * Create a Ticketmaster flow for a city.
	 */
	private function createTicketmasterFlow( int $pipeline_id, string $city_label, string $city_full, string $coordinates, string $radius, string $interval, string $location_term ): array|\WP_Error {
		$flow_ability = wp_get_ability( 'datamachine/create-flow' );
		if ( ! $flow_ability ) {
			return new \WP_Error( 'missing_ability', 'Data Machine create-flow ability not available.', array( 'status' => 500 ) );
		}

		$result = $flow_ability->execute(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => 'Ticketmaster',
				'scheduling_config' => array(
					'interval' => $interval,
				),
				'step_configs'      => array(
					'event_import' => array(
						'handler_slug'   => 'ticketmaster',
						'handler_config' => array(
							'classification_type' => 'music',
							'location'            => $coordinates,
							'radius'              => $radius,
							'genre'               => '',
							'venue_id'            => '',
							'search'              => '',
							'exclude_keywords'    => '',
						),
					),
					'upsert'       => array(
						'handler_slug'   => 'upsert_event',
						'handler_config' => $this->buildUpsertEventConfig( $location_term ),
					),
					'ai'           => array(
						'user_message' => '',
					),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$flow_id = $result['flow_id'] ?? null;

		// Patch flow steps directly — step_configs via create-flow may not apply
		// the upsert step due to ability registration timing in CLI context.
		if ( $flow_id ) {
			$this->patchFlowSteps(
				$flow_id,
				'ticketmaster',
				array(
					'classification_type' => 'music',
					'location'            => $coordinates,
					'radius'              => $radius,
					'genre'               => '',
					'venue_id'            => '',
					'search'              => '',
					'exclude_keywords'    => '',
				),
				$location_term,
				''
			);
		}

		return array(
			'name'    => 'Ticketmaster',
			'flow_id' => $flow_id,
			'handler' => 'ticketmaster',
			'status'  => 'created',
		);
	}

	/**
	 * Create a Dice.fm flow for a city.
	 */
	private function createDiceFmFlow( int $pipeline_id, string $city_label, string $city_full, string $interval, string $location_term ): array|\WP_Error {
		$flow_ability = wp_get_ability( 'datamachine/create-flow' );
		if ( ! $flow_ability ) {
			return new \WP_Error( 'missing_ability', 'Data Machine create-flow ability not available.', array( 'status' => 500 ) );
		}

		$result = $flow_ability->execute(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => 'Dice.fm',
				'scheduling_config' => array(
					'interval' => $interval,
				),
				'step_configs'      => array(
					'event_import' => array(
						'handler_slug'   => 'dice_fm',
						'handler_config' => array(
							'city'             => $city_label,
							'search'           => '',
							'exclude_keywords' => '',
						),
					),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$flow_id = $result['flow_id'] ?? null;

		// Patch flow steps directly.
		if ( $flow_id ) {
			$this->patchFlowSteps(
				$flow_id,
				'dice_fm',
				array(
					'city'             => $city_label,
					'search'           => '',
					'exclude_keywords' => '',
				),
				$location_term,
				''
			);
		}

		return array(
			'name'    => 'Dice.fm',
			'flow_id' => $flow_id,
			'handler' => 'dice_fm',
			'status'  => 'created',
		);
	}

	/**
	 * Directly patch flow step configs in the database.
	 *
	 * This bypasses the update-flow-step ability which may not be registered
	 * early enough in CLI context. Writes handler_slugs, handler_configs,
	 * user_message, and enabled flags directly to the flow_config JSON.
	 *
	 * @param int    $flow_id        Flow ID to patch.
	 * @param string $import_handler Handler slug for the event_import step.
	 * @param array  $import_config  Handler config for the event_import step.
	 * @param string $location_term  Location taxonomy term for the upsert step.
	 * @param string $ai_message     Source-delta prompt for the AI step. Empty for
	 *                               bulk sources whose identity is carried structurally
	 *                               (flow name + location taxonomy + handler config);
	 *                               universal processing policy lives in the agent SOUL.
	 */
	private function patchFlowSteps( int $flow_id, string $import_handler, array $import_config, string $location_term, string $ai_message ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'datamachine_flows';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$flow = $wpdb->get_row(
			$wpdb->prepare( "SELECT flow_config FROM {$table} WHERE flow_id = %d", $flow_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a trusted internal identifier built from $wpdb->prefix.
			ARRAY_A
		);

		if ( ! $flow ) {
			return;
		}

		$config = json_decode( $flow['flow_config'], true );
		if ( ! is_array( $config ) ) {
			return;
		}

		foreach ( $config as $step_id => &$step ) {
			$step_type = $step['step_type'] ?? '';

			if ( 'event_import' === $step_type ) {
				$step['handler_slugs']   = array( $import_handler );
				$step['handler_configs'] = array( $import_handler => $import_config );
				$step['enabled']         = true;
			}

			if ( 'upsert' === $step_type ) {
				$step['handler_slugs']   = array( 'upsert_event' );
				$step['handler_configs'] = array(
					'upsert_event' => $this->buildUpsertEventConfig( $location_term ),
				);
				$step['enabled']         = true;
			}

			if ( 'ai' === $step_type ) {
				$step['user_message'] = $ai_message;
			}
		}
		unset( $step );

		// Defensive guard against extrachill-events#98 — never let an
		// upsert_event step ship with ai_decides / empty / skip for
		// taxonomy_location_selection. The block above writes
		// $location_term directly, so this is belt-and-braces against
		// future refactors that might forget to set it.
		$guard = FlowLocationGuard::coerceUpsertEventLocation( $config, $location_term );
		if ( ! empty( $guard['coerced'] ) ) {
			$config = $guard['config'];
			foreach ( $guard['coerced'] as $row ) {
				do_action(
					'datamachine_log',
					'warning',
					'Coerced taxonomy_location_selection in CityAbilities flow (extrachill-events#98 guard)',
					array(
						'flow_id' => $flow_id,
						'step_id' => $row['step_id'],
						'old'     => $row['old'],
						'new'     => $row['new'],
					)
				);
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			$table,
			array( 'flow_config' => wp_json_encode( $config ) ),
			array( 'flow_id' => $flow_id )
		);
	}
}
