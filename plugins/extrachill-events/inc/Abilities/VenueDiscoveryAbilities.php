<?php
/**
 * Venue Discovery Abilities
 *
 * Discovers music venues using Google Places and optional web leads, checks them
 * against existing venue taxonomy to identify new venues, and provides structured
 * results for qualification and flow creation.
 *
 * Uses the same GCP service account as Data Machine analytics (GA/GSC).
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VenueDiscoveryAbilities {

	/**
	 * Google Places API endpoint.
	 */
	private const PLACES_API_URL = 'https://places.googleapis.com/v1/places:searchText';


	/**
	 * OAuth2 scope for Places API.
	 */
	private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

	/**
	 * Max results per Places API page (API maximum is 20).
	 */
	private const PAGE_SIZE = 20;

	/**
	 * Places only serves three pages (60 results) per Text Search query.
	 */
	private const MAX_PAGES_PER_QUERY = 3;

	/**
	 * Default number of Places requests one discovery run may spend.
	 */
	private const DEFAULT_MAX_REQUESTS = 12;

	/**
	 * Hard ceiling on Places requests one discovery run may spend.
	 */
	private const MAX_REQUESTS_CEILING = 30;

	/**
	 * Default query variants run when the caller does not supply a query.
	 */
	private const DEFAULT_QUERY_TERMS = array(
		'music venues',
		'live music venue',
		'live music bar',
		'jazz club',
		'concert venue',
	);

	/**
	 * Small-room discovery preset key.
	 */
	public const PRESET_SMALL_ROOM = 'small-room';

	/** Opt-in web discovery. The base Places queries and their budget stay intact. */
	public const PRESET_SMALL_TOWN = 'small-town';

	/** Maximum web-search calls per city (one per query). */
	public const WEB_SEARCH_REQUESTS = 3;

	/** Maximum named Places lookups in addition to one city-center lookup. */
	private const WEB_RESOLUTION_REQUESTS = 8;

	private const WEB_RESULTS_PER_QUERY = 5;
	private const DEFAULT_RADIUS_MILES  = 50;

	/**
	 * Extra query terms each preset adds on top of the base query set.
	 *
	 * Presets only widen discovery: the base queries always run first and
	 * results are merged by place ID, so nothing returned without a preset is
	 * lost (Extra-Chill/extrachill#2273).
	 */
	private const PRESET_QUERY_TERMS = array(
		self::PRESET_SMALL_ROOM => array(
			'live music bar',
			'dive bar live music',
			'small concert venue',
			'listening room',
		),
		self::PRESET_SMALL_TOWN => array(),
	);

	/**
	 * Places types that suggest a large room (informational only).
	 */
	private const LARGE_ROOM_TYPES = array( 'stadium', 'arena', 'amphitheatre', 'amphitheater', 'convention_center', 'sports_complex' );

	/**
	 * Places types that suggest a small room (informational only).
	 */
	private const SMALL_ROOM_TYPES = array( 'bar', 'night_club', 'pub', 'wine_bar', 'cocktail_bar', 'cafe', 'coffee_shop', 'brewery', 'bar_and_grill', 'karaoke' );

	/**
	 * Name tokens that suggest a large room (informational only).
	 */
	private const LARGE_ROOM_TOKENS = array( 'arena', 'amphitheater', 'amphitheatre', 'stadium', 'coliseum', 'colosseum', 'pavilion', 'auditorium' );

	/**
	 * Name tokens that suggest a small room (informational only).
	 */
	private const SMALL_ROOM_TOKENS = array( 'bar', 'pub', 'tavern', 'lounge', 'saloon', 'cafe', 'dive', 'taproom', 'brewery', 'listening', 'cellar', 'basement', 'speakeasy', 'inn' );

	/**
	 * Country aliases callers commonly type, keyed by normalized alias.
	 */
	private const COUNTRY_ALIASES = array(
		'uk'                    => 'gb',
		'unitedkingdom'         => 'gb',
		'greatbritain'          => 'gb',
		'britain'               => 'gb',
		'usa'                   => 'us',
		'unitedstates'          => 'us',
		'unitedstatesofamerica' => 'us',
	);

	/**
	 * DM config option that stores the Google service account JSON.
	 */
	private const CONFIG_OPTION = 'datamachine_ga_config';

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
				'extrachill/discover-venues',
				array(
					'label'               => __( 'Discover Venues', 'extrachill-events' ),
					'description'         => __( 'Discover music venues in a city using Google Places, optionally supplemented by web search. Returns venues not already in the calendar, with website URLs for qualification.', 'extrachill-events' ),
					'category'            => 'extrachill-events',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'city' ),
						'properties' => array(
							'city'          => array(
								'type'        => 'string',
								'description' => 'City with state, e.g. "Nashville, TN" or "Austin, Texas"',
							),
							'query'         => array(
								'type'        => 'string',
								'description' => 'Custom search query. Defaults to "music venues in {city}". Override for specific searches like "jazz clubs in {city}" or "dive bars with live music in {city}".',
							),
							'preset'        => array(
								'type'        => 'string',
								'enum'        => self::presetNames(),
								'description' => 'Discovery preset. "small-room" adds small-room Places queries; "small-town" adds Places-verified leads from Data Machine web search. Results merge by place ID.',
							),
							'location'      => array(
								'type'        => 'string',
								'description' => 'Location text used inside generated queries. Defaults to city. Result filtering always uses city.',
							),
							'include_known' => array(
								'type'        => 'boolean',
								'description' => 'Include venues that already exist in our taxonomy. Default: false.',
							),
							'max_requests'  => array(
								'type'        => 'integer',
								'description' => 'Total Places request budget (max: 30), including paging and any web lead lookups. Default: 12, or 3 per query for small-room. Small-town adds up to 9 Places requests to the default budget, separate from its 3 web searches.',
							),
							'radius'        => array(
								'type'        => 'integer',
								'description' => 'Maximum distance in miles from the city center for small-town web leads. Default: 50.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'city'                   => array( 'type' => 'string' ),
							'query'                  => array( 'type' => 'string' ),
							'queries'                => array( 'type' => 'array' ),
							'preset'                 => array( 'type' => 'string' ),
							'requests'               => array( 'type' => 'integer' ),
							'web_search_requests'    => array( 'type' => 'integer' ),
							'web_search_errors'      => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'required'   => array( 'code', 'message' ),
									'properties' => array(
										'code'            => array( 'type' => 'string' ),
										'message'         => array( 'type' => 'string' ),
										'upstream_status' => array( 'type' => 'integer' ),
									),
								),
							),
							'web_search_unavailable' => array( 'type' => 'boolean' ),
							'total_found'            => array( 'type' => 'integer' ),
							'new_venues'             => array( 'type' => 'integer' ),
							'known_venues'           => array( 'type' => 'integer' ),
							'venues'                 => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => array( $this, 'executeDiscoverVenues' ),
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
	 * Execute venue discovery.
	 *
	 * @param array $input Discovery parameters.
	 * @return array Results with venue list.
	 */
	public function executeDiscoverVenues( array $input ): array|\WP_Error {
		$city          = sanitize_text_field( $input['city'] ?? '' );
		$custom_query  = sanitize_text_field( $input['query'] ?? '' );
		$include_known = ! empty( $input['include_known'] );
		$preset        = sanitize_text_field( (string) ( $input['preset'] ?? '' ) );
		$location      = sanitize_text_field( (string) ( $input['location'] ?? '' ) );

		if ( empty( $city ) ) {
			return new \WP_Error( 'missing_city', 'City is required.', array( 'status' => 400 ) );
		}
		if ( '' !== $preset && ! self::isValidPreset( $preset ) ) {
			return new \WP_Error( 'invalid_preset', sprintf( 'Unknown discovery preset "%s".', $preset ), array( 'status' => 400 ) );
		}

		$location      = '' !== $location ? $location : $city;
		$queries       = self::discoveryQueries( $location, $custom_query, $preset );
		$base_budget   = self::PRESET_SMALL_ROOM === $preset ? self::requestBudgetForQueries( count( $queries ) ) : self::DEFAULT_MAX_REQUESTS;
		$web_discovery = self::PRESET_SMALL_TOWN === $preset;
		$max_requests  = (int) ( $input['max_requests'] ?? ( $web_discovery ? self::withWebResolutionBudget( $base_budget ) : $base_budget ) );
		$max_requests  = max( 1, min( self::MAX_REQUESTS_CEILING, $max_requests ) );

		// Get access token.
		$token = $this->accessToken();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// Query Google Places across query variants and pages within the budget.
		// Only small-room changes the ordering of the base search (breadth-first).
		$search = $this->collectPlaces( $token, $queries, $web_discovery && ! isset( $input['max_requests'] ) ? $base_budget : $max_requests, self::PRESET_SMALL_ROOM === $preset );
		if ( is_wp_error( $search ) ) {
			return $search;
		}
		if ( $web_discovery && $max_requests - $search['requests'] >= 2 ) {
			$this->mergeWebPlaces( $search, $token, $city, $location, max( 1, (int) ( $input['radius'] ?? self::DEFAULT_RADIUS_MILES ) ), $max_requests );
		}
		$places = $search['places'];

		// Get existing venue terms for cross-reference.
		$existing_venues = $this->getExistingVenueNames();

		// Classify results.
		$venues      = array();
		$new_count   = 0;
		$known_count = 0;
		$total_found = 0;

		foreach ( $places as $place ) {
			$name               = $place['displayName']['text'] ?? '';
			$address_components = $this->extractAddressComponents( $place );
			$address            = ! empty( $address_components['address'] ) ? $address_components['address'] : ( $place['formattedAddress'] ?? '' );
			$website            = $place['websiteUri'] ?? '';
			$lat                = $place['location']['latitude'] ?? null;
			$lng                = $place['location']['longitude'] ?? null;
			$types              = $place['types'] ?? array();
			$maps               = $place['googleMapsUri'] ?? '';

			if ( empty( $name ) || ( empty( $search['web_place_ids'][ $this->placeKey( $place ) ] ) && ! $this->matchesRequestedLocation( $city, $address_components ) ) ) {
				continue;
			}

			++$total_found;

			// Clean up Google's UTM-heavy website URLs.
			$website = $this->cleanWebsiteUrl( $website );

			// Check if venue already exists in taxonomy.
			$known_term_id = $this->findKnownVenueId( $name, $existing_venues );
			$is_known      = $known_term_id > 0;

			if ( $is_known ) {
				++$known_count;
				if ( ! $include_known ) {
					continue;
				}
			} else {
				++$new_count;
			}

			$venues[] = array(
				'name'          => $name,
				'address'       => $address,
				'city'          => $address_components['city'] ?? '',
				'state'         => $address_components['state'] ?? '',
				'zip'           => $address_components['zip'] ?? '',
				'country'       => $address_components['country'] ?? '',
				'sublocality'   => $address_components['sublocality'] ?? '',
				'website'       => $website,
				'latitude'      => $lat,
				'longitude'     => $lng,
				'types'         => $types,
				'maps_url'      => $maps,
				'room_size'     => self::roomSizeSignal( $name, (array) $types ),
				'is_known'      => $is_known,
				'known_term_id' => $known_term_id,
			);
		}

		return array(
			'city'                   => $city,
			'query'                  => $queries[0],
			'queries'                => $search['queries'],
			'preset'                 => $preset,
			'requests'               => $search['requests'],
			'web_search_requests'    => $search['web_search_requests'] ?? 0,
			'web_search_errors'      => array_values( $search['web_search_errors'] ?? array() ),
			'web_search_unavailable' => ! empty( $search['web_search_errors'] ) && empty( $search['web_search_successes'] ),
			'total_found'            => $total_found,
			'new_venues'             => $new_count,
			'known_venues'           => $known_count,
			'venues'                 => $venues,
		);
	}

	/**
	 * Build a Places query that cannot discard the requested city.
	 *
	 * @param string $city         Requested city and optional state.
	 * @param string $custom_query Optional caller-provided search terms.
	 * @return string Location-aware Places query.
	 */
	private static function buildSearchQuery( string $city, string $custom_query ): string {
		if ( '' === $custom_query ) {
			return "music venues in {$city}";
		}

		$requested_city = trim( explode( ',', $city, 2 )[0] );
		if ( '' !== $requested_city && false !== stripos( $custom_query, $requested_city ) ) {
			return $custom_query;
		}

		return "{$custom_query} in {$city}";
	}

	/**
	 * Build the Places query variants for one discovery run.
	 *
	 * A caller-supplied query runs alone (paginated); otherwise several
	 * small-venue phrasings run so dense metros surface more than one page.
	 *
	 * @param string $city         Requested city and optional region.
	 * @param string $custom_query Optional caller-provided search terms.
	 * @return string[] Unique location-aware Places queries.
	 */
	private static function buildSearchQueries( string $city, string $custom_query ): array {
		if ( '' !== $custom_query ) {
			return array( self::buildSearchQuery( $city, $custom_query ) );
		}

		$queries = array( self::buildSearchQuery( $city, '' ) );
		foreach ( self::DEFAULT_QUERY_TERMS as $term ) {
			$queries[] = self::buildSearchQuery( $city, $term );
		}

		return array_values( array_unique( $queries ) );
	}

	/**
	 * Known discovery preset keys.
	 *
	 * @return string[]
	 */
	public static function presetNames(): array {
		return array_keys( self::PRESET_QUERY_TERMS );
	}

	/**
	 * Whether a preset key is defined.
	 *
	 * @param string $preset Preset key.
	 * @return bool
	 */
	public static function isValidPreset( string $preset ): bool {
		return isset( self::PRESET_QUERY_TERMS[ $preset ] );
	}

	/**
	 * Build the full, ordered query list for one discovery run.
	 *
	 * The base set (the custom query, or the default variants) always comes
	 * first; a preset appends its terms. Duplicates collapse, so a preset can
	 * only add queries, never remove them.
	 *
	 * @param string $location     Location text used inside the queries.
	 * @param string $custom_query Optional caller-provided search terms.
	 * @param string $preset       Optional preset key.
	 * @return string[] Unique location-aware Places queries.
	 */
	public static function discoveryQueries( string $location, string $custom_query = '', string $preset = '' ): array {
		$queries = self::buildSearchQueries( $location, $custom_query );
		foreach ( self::PRESET_QUERY_TERMS[ $preset ] ?? array() as $term ) {
			$queries[] = self::buildSearchQuery( $location, $term );
		}

		return array_values( array_unique( $queries ) );
	}

	/**
	 * Places request ceiling that lets every query page fully.
	 *
	 * @param int $query_count Queries in the run.
	 * @return int Requests, clamped to the hard ceiling.
	 */
	public static function requestBudgetForQueries( int $query_count ): int {
		return max( 1, min( self::MAX_REQUESTS_CEILING, $query_count * self::MAX_PAGES_PER_QUERY ) );
	}

	/** Add the small-town resolution allowance without raising the Places ceiling. */
	public static function withWebResolutionBudget( int $base_requests ): int {
		return min( self::MAX_REQUESTS_CEILING, $base_requests + 1 + self::WEB_RESOLUTION_REQUESTS );
	}

	/**
	 * Informational room-size signal from Places types and name tokens.
	 *
	 * Never used to filter or skip: every room is wanted coverage.
	 *
	 * @param string   $name  Venue name.
	 * @param string[] $types Places types.
	 * @return string "large", "small", or "unknown".
	 */
	public static function roomSizeSignal( string $name, array $types ): string {
		$types  = array_map( 'strtolower', array_map( 'strval', $types ) );
		$split  = preg_split( '/[^a-z0-9]+/', strtolower( $name ) );
		$tokens = array_values( array_filter( false === $split ? array() : $split ) );

		if ( array_intersect( self::LARGE_ROOM_TYPES, $types ) || array_intersect( self::LARGE_ROOM_TOKENS, $tokens ) ) {
			return 'large';
		}
		if ( array_intersect( self::SMALL_ROOM_TYPES, $types ) || array_intersect( self::SMALL_ROOM_TOKENS, $tokens ) ) {
			return 'small';
		}

		return 'unknown';
	}

	/**
	 * Run query variants with pagination, deduplicating by place ID.
	 *
	 * @param string   $token        Access token.
	 * @param string[] $queries      Places queries in priority order.
	 * @param int      $max_requests Places request budget.
	 * @param bool     $breadth_first Give every query its first page before deeper pages.
	 * @return array|\WP_Error {places, queries, requests} or the first-request failure.
	 */
	private function collectPlaces( string $token, array $queries, int $max_requests, bool $breadth_first = false ) {
		if ( $breadth_first ) {
			return $this->collectPlacesBreadthFirst( $token, $queries, $max_requests );
		}

		$places   = array();
		$requests = 0;
		$ran      = array();

		foreach ( $queries as $query ) {
			$page_token = '';
			for ( $page = 0; $page < self::MAX_PAGES_PER_QUERY && $requests < $max_requests; $page++ ) {
				$result = $this->searchPlaces( $token, $query, $page_token );
				++$requests;

				if ( is_wp_error( $result ) ) {
					if ( 1 === $requests ) {
						return $result;
					}
					break;
				}

				$ran[ $query ] = true;
				foreach ( (array) ( $result['places'] ?? array() ) as $place ) {
					if ( ! is_array( $place ) ) {
						continue;
					}
					$key = $this->placeKey( $place );
					if ( '' !== $key && ! isset( $places[ $key ] ) ) {
						$places[ $key ] = $place;
					}
				}

				$page_token = (string) ( $result['nextPageToken'] ?? '' );
				if ( '' === $page_token ) {
					break;
				}
			}

			if ( $requests >= $max_requests ) {
				break;
			}
		}

		return array(
			'places'   => array_values( $places ),
			'queries'  => array_keys( $ran ),
			'requests' => $requests,
		);
	}

	/**
	 * Run query variants page-by-page across all queries, deduplicating by place ID.
	 *
	 * Pass one requests the first page of every query (in order); later passes
	 * follow nextPageToken for queries that still have pages, until the budget
	 * runs out.
	 *
	 * @param string   $token        Access token.
	 * @param string[] $queries      Places queries in priority order.
	 * @param int      $max_requests Places request budget.
	 * @return array|\WP_Error {places, queries, requests} or the first-request failure.
	 */
	private function collectPlacesBreadthFirst( string $token, array $queries, int $max_requests ) {
		$places   = array();
		$requests = 0;
		$ran      = array();
		$pending  = array_fill_keys( $queries, '' );

		for ( $page = 0; $page < self::MAX_PAGES_PER_QUERY && ! empty( $pending ) && $requests < $max_requests; $page++ ) {
			foreach ( $pending as $query => $page_token ) {
				if ( $requests >= $max_requests ) {
					break;
				}
				$query  = (string) $query;
				$result = $this->searchPlaces( $token, $query, $page_token );
				++$requests;

				if ( is_wp_error( $result ) ) {
					if ( 1 === $requests ) {
						return $result;
					}
					unset( $pending[ $query ] );
					continue;
				}

				$ran[ $query ] = true;
				foreach ( (array) ( $result['places'] ?? array() ) as $place ) {
					if ( ! is_array( $place ) ) {
						continue;
					}
					$key = $this->placeKey( $place );
					if ( '' !== $key && ! isset( $places[ $key ] ) ) {
						$places[ $key ] = $place;
					}
				}

				$next = (string) ( $result['nextPageToken'] ?? '' );
				if ( '' === $next ) {
					unset( $pending[ $query ] );
				} else {
					$pending[ $query ] = $next;
				}
			}
		}

		return array(
			'places'   => array_values( $places ),
			'queries'  => array_values( array_intersect( $queries, array_keys( $ran ) ) ),
			'requests' => $requests,
		);
	}

	/**
	 * Prioritize named, geographically verified web leads. Both the center
	 * lookup and name lookups spend the shared Places request budget.
	 *
	 * @param array  $search       Places results, request accounting, and web-search diagnostics.
	 * @param string $token        Places access token.
	 * @param string $city         Requested municipality and optional region.
	 * @param string $location     Location text including any country hint.
	 * @param int    $radius       Radius in miles around the city center.
	 * @param int    $max_requests Shared Places request ceiling.
	 */
	private function mergeWebPlaces( array &$search, string $token, string $city, string $location, int $radius, int $max_requests ): void {
		$ability = $this->getWebSearchAbility();
		if ( null === $ability || ! is_callable( array( $ability, 'execute' ) ) ) {
			$search['web_search_errors']['web_search_ability_unavailable'] = array(
				'code'    => 'web_search_ability_unavailable',
				'message' => __( 'The Data Machine web-search ability is unavailable.', 'extrachill-events' ),
			);
			return;
		}

		$search['web_search_requests']  = 0;
		$search['web_search_successes'] = 0;
		$title_names                    = array();
		$mention_names                  = array();
		$location_suffix                = $this->webLocationSuffix( $city, $location );
		foreach ( array_slice( array( "live music in {$location}", "{$location} bars with live music", "{$location} music venue" ), 0, self::WEB_SEARCH_REQUESTS ) as $query ) {
			++$search['web_search_requests'];
			$result = $ability->execute(
				array(
					'query'       => $query,
					'num_results' => self::WEB_RESULTS_PER_QUERY,
				)
			);
			if ( is_wp_error( $result ) ) {
				$code    = (string) $result->get_error_code();
				$message = $result->get_error_message();
				$data    = (array) $result->get_error_data();
				$error   = array(
					'code'    => $code,
					'message' => $message,
				);
				if ( isset( $data['upstream_status'] ) ) {
					$error['upstream_status'] = (int) $data['upstream_status'];
				}
				$search['web_search_errors'][ $code ] ??= $error;
				if ( self::isTerminalWebSearchError( $code, $message, $data ) ) {
					break;
				}
				continue;
			}
			++$search['web_search_successes'];
			foreach ( array_slice( (array) ( $result['results'] ?? array() ), 0, self::WEB_RESULTS_PER_QUERY ) as $row ) {
				$names          = $this->extractWebNames( (array) $row, $location_suffix );
				$title_names   += $names['titles'];
				$mention_names += $names['mentions'];
			}
		}
		// Keep title candidates first, even if the same name appeared earlier in prose.
		$names = $title_names + $mention_names;
		if ( empty( $names ) ) {
			return;
		}

		++$search['requests'];
		$center_result = $this->searchPlaces( $token, $location );
		if ( is_wp_error( $center_result ) ) {
			return;
		}
		$center = null;
		foreach ( $center_result['places'] as $place ) {
			if ( is_array( $place ) && $this->isCityCenter( $place, $city ) ) {
				$center = $this->coordinates( $place );
				if ( null !== $center ) {
					break;
				}
			}
		}
		if ( null === $center ) {
			return;
		}

		$web_places = array();
		$limit      = min( self::WEB_RESOLUTION_REQUESTS, $max_requests - $search['requests'] );
		foreach ( array_slice( $names, 0, $limit, true ) as $key => $name ) {
			$query  = "{$name}, {$location}";
			$result = $this->searchPlaces( $token, $query );
			++$search['requests'];
			if ( is_wp_error( $result ) ) {
				continue;
			}
			$search['queries'][] = $query;
			foreach ( $result['places'] as $place ) {
				if ( ! is_array( $place ) || empty( $place['id'] ) || ! in_array( 'establishment', (array) ( $place['types'] ?? array() ), true ) ) {
					continue;
				}
				if ( ! $this->webNamesMatch( (string) $key, $this->webNameKey( (string) ( $place['displayName']['text'] ?? '' ) ) ) ) {
					continue;
				}
				$point = $this->coordinates( $place );
				if ( null === $point || ! self::withinRadius( $center, $point, $radius ) ) {
					continue;
				}
				$id = $this->placeKey( $place );
				if ( ! isset( $search['web_place_ids'][ $id ] ) ) {
					$web_places[]                   = $place;
					$search['web_place_ids'][ $id ] = true;
				}
				break;
			}
		}

		if ( ! empty( $web_places ) ) {
			// Put the bounded web leads first so they fit under expansion's city cap.
			// Keep source order and drop any base copy replaced by a web resolution.
			foreach ( $search['places'] as $place ) {
				if ( empty( $search['web_place_ids'][ $this->placeKey( $place ) ] ) ) {
					$web_places[] = $place;
				}
			}
			$search['places'] = $web_places;
		}
	}

	/** Stop on terminal provider or ability errors instead of spending the remaining queries. */
	private static function isTerminalWebSearchError( string $code, string $message, array $data ): bool {
		if ( in_array( $code, array( 'web_search_quota_exceeded', 'web_search_not_configured', 'ability_invalid_permissions' ), true ) || false === ( $data['retryable'] ?? null ) ) {
			return true;
		}

		// Older Data Machine versions wrap quota failures in a generic 502 error.
		if ( false !== stripos( $message, 'credits limit' ) || false !== stripos( $message, 'status 402' ) ) {
			return true;
		}

		$status = (int) ( $data['upstream_status'] ?? $data['status'] ?? 0 );
		return $status >= 400 && $status < 500 && ! in_array( $status, array( 408, 429 ), true );
	}

	/** Resolve the optional Data Machine ability through WordPress (test seam). */
	protected function getWebSearchAbility(): ?object {
		$slug = 'datamachine/web-search';
		return function_exists( 'wp_has_ability' ) && wp_has_ability( $slug ) ? wp_get_ability( $slug ) : null;
	}

	/**
	 * Pull likely names from venue page headings, event titles and prose.
	 *
	 * @param array  $row             Provider-neutral search result.
	 * @param string $location_suffix Pattern for trailing locality/region text.
	 * @return array Cleaned title and mention candidates keyed by normalized name.
	 */
	private function extractWebNames( array $row, string $location_suffix ): array {
		$title   = $this->webResultText( (string) ( $row['title'] ?? '' ) );
		$snippet = $this->webResultText( (string) ( $row['snippet'] ?? '' ) );
		// Proper names may include lower-case connectors, apostrophes and ampersands.
		$word = '[\p{Lu}\d][\p{L}\d\'’./-]*';
		$name = "{$word}(?: (?:& |and |of |the |in |at )?{$word}){0,7}";

		$mention_pattern = '~\b(?:[Aa]t|[Vv]enue:|[Vv]isit)\s+(?:the )?(' . $name . ')~u';
		preg_match_all( $mention_pattern, $title . "\n" . $snippet, $mentions );
		preg_match_all( '~\b(' . $name . ')\s+(?:hosts?|features?|offers?|presents?|has)\b~u', $snippet, $subjects );
		$headings = preg_split( '/\s+[|–—-]\s+|\s*:\s+|,\s+/u', $title );
		$heading  = $headings[0] ?? '';
		// A heading containing an explicit venue mention is not itself a venue name.
		$groups = array(
			'titles'   => preg_match( $mention_pattern, $heading ) ? array() : array( $heading ),
			'mentions' => array_merge( $mentions[1], $subjects[1] ),
		);

		$candidates = array(
			'titles'   => array(),
			'mentions' => array(),
		);
		foreach ( $groups as $source => $names ) {
			foreach ( $names as $candidate ) {
				$candidate = trim( $candidate, " \t\n\r\0\x0B.!?" );
				$candidate = trim( preg_replace( $location_suffix, '', $candidate ) ?? '' );
				if (
					strlen( $candidate ) < 3 || strlen( $candidate ) > 100
					|| preg_match( '/\b(?:events?|calendars?|concerts?|nightlife|guides?|festivals?|fests?|things\s+to\s+do|best|top|updated|(?:19|20)\d{2})\b/iu', $candidate )
					|| preg_match( '/^(?:(?:home|live music|where to)\b|\d+\s)|\bcounty$/iu', $candidate )
				) {
					continue;
				}
				$key = $this->webNameKey( $candidate );
				if ( '' !== $key && ! isset( $candidates[ $source ][ $key ] ) ) {
					$candidates[ $source ][ $key ] = $candidate;
				}
			}
		}
		return $candidates;
	}

	/** Build a suffix pattern for the requested city and region (including state aliases). */
	private function webLocationSuffix( string $city, string $location ): string {
		$parts       = array_unique( array_filter( array_map( 'trim', explode( ',', $city . ',' . $location ) ) ) );
		$state_names = function_exists( 'extrachill_events_get_state_abbreviation_map' ) ? extrachill_events_get_state_abbreviation_map() : array();
		foreach ( array_slice( array_values( $parts ), 1 ) as $region ) {
			foreach ( $state_names as $code => $name ) {
				if ( 0 === strcasecmp( $region, $code ) || 0 === strcasecmp( $region, $name ) ) {
					$parts[] = $code;
					$parts[] = $name;
				}
			}
		}
		$parts  = array_map( static fn( string $part ): string => preg_quote( $part, '~' ), $parts );
		$suffix = '(?:in\s+)?(?:' . implode( '|', array_unique( $parts ) ) . ')';
		return '~(?:^|[\s,–—-]+)' . $suffix . '(?:[\s,–—-]+' . $suffix . ')*$~iu';
	}

	/** Bound and clean provider text before extracting candidates. */
	private function webResultText( string $text ): string {
		return sanitize_text_field( substr( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 0, 1600 ) );
	}

	/** Normalize punctuation and the leading article without losing word boundaries. */
	private function webNameKey( string $name ): string {
		$name = function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name;
		$name = str_replace( array( "'", '’', '&' ), array( '', '', ' and ' ), strtolower( $name ) );
		$name = trim( preg_replace( '/[^a-z0-9]+/', ' ', $name ) ?? '' );
		return preg_replace( '/^the(?:\s+|$)/', '', $name ) ?? '';
	}

	/** Accept a whole-word prefix or all tokens of the shorter name in any order. */
	private function webNamesMatch( string $lead, string $place ): bool {
		if ( '' === $lead || '' === $place ) {
			return false;
		}
		if ( $lead === $place || str_starts_with( $place, $lead . ' ' ) || str_starts_with( $lead, $place . ' ' ) ) {
			return true;
		}

		$shorter = explode( ' ', $lead );
		$longer  = explode( ' ', $place );
		if ( count( $shorter ) > count( $longer ) ) {
			list( $shorter, $longer ) = array( $longer, $shorter );
		}
		$meaningful = array_diff( array_unique( $shorter ), array( 'a', 'an', 'and', 'at', 'in', 'of', 'the' ) );
		return count( $meaningful ) >= 2 && ! array_diff( $shorter, $longer );
	}

	/** Require a matching locality, not a business or landmark returned for the city query. */
	private function isCityCenter( array $place, string $city ): bool {
		return array_intersect( array( 'locality', 'postal_town', 'sublocality', 'sublocality_level_1' ), (array) ( $place['types'] ?? array() ) )
			&& $this->matchesRequestedLocation( $city, $this->extractAddressComponents( $place ) );
	}

	/** Return valid coordinates, or null when distance cannot be verified. */
	private function coordinates( array $place ): ?array {
		$lat = $place['location']['latitude'] ?? null;
		$lng = $place['location']['longitude'] ?? null;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
			return null;
		}
		return array( (float) $lat, (float) $lng );
	}

	/** Great-circle distance in miles, including across the date line. */
	private static function withinRadius( array $center, array $point, int $radius ): bool {
		$lat  = deg2rad( $point[0] - $center[0] );
		$lng  = deg2rad( $point[1] - $center[1] );
		$half = sin( $lat / 2 ) ** 2 + cos( deg2rad( $center[0] ) ) * cos( deg2rad( $point[0] ) ) * sin( $lng / 2 ) ** 2;
		return 3958.76 * 2 * asin( sqrt( min( 1, $half ) ) ) <= $radius;
	}

	/**
	 * Stable dedupe key for a Places result.
	 *
	 * @param array $place Places result.
	 * @return string Place ID, or a name/address fallback.
	 */
	private function placeKey( array $place ): string {
		$id = (string) ( $place['id'] ?? '' );
		if ( '' !== $id ) {
			return 'id:' . $id;
		}

		$name = $this->normalizeLocationPart( (string) ( $place['displayName']['text'] ?? '' ) );
		if ( '' === $name ) {
			return '';
		}

		return 'na:' . $name . '|' . $this->normalizeLocationPart( (string) ( $place['formattedAddress'] ?? '' ) );
	}

	/**
	 * Check a Places result against the requested city and optional region.
	 *
	 * The city may match the locality, postal town (UK), or a borough-style
	 * sublocality (Brooklyn/Queens report locality "New York"). Each
	 * comma-separated qualifier after the city must match the result's
	 * state/region or country, so "London, United Kingdom" accepts results
	 * whose region is "England".
	 *
	 * @param string $requested_location Requested city and optional region/country.
	 * @param array  $address_components Canonical Places address fields.
	 * @return bool Whether the result belongs to the requested location.
	 */
	private function matchesRequestedLocation( string $requested_location, array $address_components ): bool {
		$requested_parts = array_values( array_filter( array_map( 'trim', explode( ',', $requested_location ) ), static fn( string $part ): bool => '' !== $part ) );
		$requested_city  = $this->normalizeLocationPart( $requested_parts[0] ?? '' );

		if ( '' === $requested_city ) {
			return false;
		}

		$city_candidates = array();
		foreach ( array( 'city', 'postal_town', 'sublocality' ) as $field ) {
			$value = $this->normalizeLocationPart( (string) ( $address_components[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$city_candidates[] = $value;
			}
		}

		if ( ! in_array( $requested_city, $city_candidates, true ) ) {
			return false;
		}

		$region_candidates = array();
		foreach ( array( 'state', 'state_name' ) as $field ) {
			$value = $this->normalizeState( (string) ( $address_components[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$region_candidates[] = $value;
			}
		}
		foreach ( array( 'country', 'country_name' ) as $field ) {
			$value = $this->normalizeCountry( (string) ( $address_components[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$region_candidates[] = $value;
			}
		}

		foreach ( array_slice( $requested_parts, 1 ) as $qualifier ) {
			$as_state   = $this->normalizeState( $qualifier );
			$as_country = $this->normalizeCountry( $qualifier );
			if ( ! in_array( $as_state, $region_candidates, true ) && ! in_array( $as_country, $region_candidates, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize a country name, code, or common alias.
	 *
	 * @param string $country Country name or code.
	 * @return string Normalized country identifier.
	 */
	private function normalizeCountry( string $country ): string {
		$normalized = $this->normalizeLocationPart( $country );

		return self::COUNTRY_ALIASES[ $normalized ] ?? $normalized;
	}

	/**
	 * Normalize state abbreviations and full names for comparison.
	 *
	 * @param string $state State abbreviation or full name.
	 * @return string Normalized state identifier.
	 */
	private function normalizeState( string $state ): string {
		$state = trim( $state );
		if ( function_exists( 'extrachill_events_get_state_abbreviation_map' ) ) {
			$state = extrachill_events_get_state_abbreviation_map()[ strtoupper( $state ) ] ?? $state;
		}

		return $this->normalizeLocationPart( $state );
	}

	/**
	 * Obtain a Places access token.
	 *
	 * Delegates to the shared service account provider, which owns JWT
	 * assembly, RS256 signing, the token exchange, and network-wide caching.
	 * The credential is read from the Analytics option this ability has always
	 * used, so existing installs keep working.
	 *
	 * @return string|\WP_Error Access token, or a failure.
	 */
	protected function accessToken() {
		if ( ! class_exists( '\DataMachineBusiness\OAuth\Providers\GoogleServiceAccountAuth' ) ) {
			return new \WP_Error(
				'venue_discovery_provider_unavailable',
				'Google service account authentication is unavailable. Activate Data Machine Business.'
			);
		}

		$provider = new \DataMachineBusiness\OAuth\Providers\GoogleServiceAccountAuth( self::CONFIG_OPTION );

		return $provider->get_access_token( self::SCOPE );
	}

	/**
	 * Normalize a location component without requiring WordPress formatting APIs.
	 *
	 * @param string $value Location component.
	 * @return string Lowercase alphanumeric identifier.
	 */
	private function normalizeLocationPart( string $value ): string {
		return preg_replace( '/[^a-z0-9]+/', '', strtolower( $value ) ) ?? '';
	}


	/**
	 * Search Google Places API for one page of venues.
	 *
	 * @param string $token      Access token.
	 * @param string $query      Search query.
	 * @param string $page_token Places nextPageToken from the previous page, if any.
	 * @return array|\WP_Error {places, nextPageToken} or error.
	 */
	private function searchPlaces( string $token, string $query, string $page_token = '' ) {
		$body = array(
			'textQuery' => $query,
			'pageSize'  => self::PAGE_SIZE,
		);
		if ( '' !== $page_token ) {
			$body['pageToken'] = $page_token;
		}

		$response = $this->postPlacesRequest(
			array(
				'headers' => array(
					'Authorization'    => 'Bearer ' . $token,
					'Content-Type'     => 'application/json',
					'X-Goog-FieldMask' => implode(
						',',
						array(
							'places.id',
							'places.displayName',
							'places.formattedAddress',
							'places.addressComponents',
							'places.websiteUri',
							'places.types',
							'places.location',
							'places.googleMapsUri',
							'nextPageToken',
						)
					),
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) ( $response['status'] ?? 0 );
		$body   = is_array( $response['body'] ?? null ) ? $response['body'] : array();

		if ( 200 !== $status ) {
			$msg = $body['error']['message'] ?? "Google Places API returned status {$status}";
			return new \WP_Error( 'places_api_error', $msg );
		}

		return array(
			'places'        => (array) ( $body['places'] ?? array() ),
			'nextPageToken' => (string) ( $body['nextPageToken'] ?? '' ),
		);
	}

	/**
	 * Send one Places Text Search request (overridable HTTP seam for tests).
	 *
	 * @param array $args wp_remote_post arguments.
	 * @return array|\WP_Error {status: int, body: array} or transport error.
	 */
	protected function postPlacesRequest( array $args ) {
		$response = wp_remote_post( self::PLACES_API_URL, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $body ) ? $body : array(),
		);
	}

	/**
	 * Get all existing venue taxonomy term names (lowercased for matching).
	 *
	 * @return array Map of lowercase name => term_id.
	 */
	protected function getExistingVenueNames(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'venue',
				'hide_empty' => false,
				'fields'     => 'id=>name',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$map = array();
		foreach ( $terms as $id => $name ) {
			$map[ strtolower( trim( $name ) ) ] = $id;
		}

		return $map;
	}

	/**
	 * Check if a venue name matches an existing taxonomy term.
	 *
	 * Uses normalized comparison with common prefix/suffix stripping
	 * (e.g. "The" prefix, "Nashville" suffix).
	 *
	 * @param string $name            Venue name from Places API.
	 * @param array  $existing_venues Map of lowercase name => term_id.
	 * @return int Matched venue term ID, or zero when unknown.
	 */
	private function findKnownVenueId( string $name, array $existing_venues ): int {
		$normalized = strtolower( trim( $name ) );

		// Exact match.
		if ( isset( $existing_venues[ $normalized ] ) ) {
			return (int) $existing_venues[ $normalized ];
		}

		// Without "The" prefix.
		$without_the = preg_replace( '/^the\s+/i', '', $normalized );
		if ( $without_the !== $normalized && isset( $existing_venues[ $without_the ] ) ) {
			return (int) $existing_venues[ $without_the ];
		}

		// Check if any existing venue starts with the same name (handle "Exit/In" vs "EXIT/IN Nashville").
		foreach ( $existing_venues as $existing_name => $term_id ) {
			$existing_without_the = preg_replace( '/^the\s+/', '', $existing_name );

			// One contains the other.
			if ( str_contains( $normalized, $existing_without_the ) || str_contains( $existing_without_the, $without_the ) ) {
				$shorter_name = strlen( $without_the ) <= strlen( $existing_without_the ) ? $without_the : $existing_without_the;
				if ( $this->isDistinctiveVenueName( $shorter_name ) ) {
					return (int) $term_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Reject generic contained names that commonly occur in unrelated venues.
	 *
	 * @param string $name Shorter normalized venue name.
	 * @return bool Whether the name is distinctive enough for containment matching.
	 */
	private function isDistinctiveVenueName( string $name ): bool {
		$split  = preg_split( '/[^a-z0-9]+/', $name );
		$tokens = array_values( array_filter( false === $split ? array() : $split ) );
		if ( count( $tokens ) > 1 ) {
			return true;
		}

		$token = $tokens[0] ?? '';
		return strlen( $token ) >= 4 && ! in_array( $token, array( 'bar', 'club', 'hall', 'live', 'music', 'rock', 'room', 'stage', 'theater', 'theatre', 'venue' ), true );
	}

	/** Extract canonical venue location fields from Places address components. */
	private function extractAddressComponents( array $place ): array {
		$parts = array();
		foreach ( (array) ( $place['addressComponents'] ?? array() ) as $component ) {
			foreach ( (array) ( $component['types'] ?? array() ) as $type ) {
				$parts[ $type ] = $component;
			}
		}

		$long        = static fn( string $type ): string => sanitize_text_field( (string) ( $parts[ $type ]['longText'] ?? '' ) );
		$short       = static fn( string $type ): string => sanitize_text_field( (string) ( $parts[ $type ]['shortText'] ?? $parts[ $type ]['longText'] ?? '' ) );
		$street      = trim( $long( 'street_number' ) . ' ' . $long( 'route' ) );
		$postal_town = $long( 'postal_town' );
		$city        = $long( 'locality' );
		if ( '' === $city ) {
			$city = $postal_town;
		}
		$sublocality = $long( 'sublocality_level_1' );
		if ( '' === $sublocality ) {
			$sublocality = $long( 'sublocality' );
		}

		return array(
			'address'      => $street,
			'city'         => $city,
			'postal_town'  => $postal_town,
			'sublocality'  => $sublocality,
			'state'        => $short( 'administrative_area_level_1' ),
			'state_name'   => $long( 'administrative_area_level_1' ),
			'zip'          => $long( 'postal_code' ),
			'country'      => $short( 'country' ),
			'country_name' => $long( 'country' ),
		);
	}

	/**
	 * Clean up Google's UTM-heavy website URLs.
	 *
	 * @param string $url Raw URL from Places API.
	 * @return string Cleaned URL.
	 */
	private function cleanWebsiteUrl( string $url ): string {
		if ( empty( $url ) ) {
			return '';
		}

		// Parse and rebuild without query params (Google often adds UTM tracking).
		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['host'] ) ) {
			return $url;
		}

		$clean = ( $parsed['scheme'] ?? 'https' ) . '://' . $parsed['host'];
		if ( ! empty( $parsed['path'] ) && '/' !== $parsed['path'] ) {
			$clean .= $parsed['path'];
		}

		return $clean;
	}
}
