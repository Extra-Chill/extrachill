<?php
/**
 * Venue Discovery Abilities
 *
 * Discovers music venues in a city using Google Places API (New), cross-references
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
					'description'         => __( 'Discover music venues in a city using Google Places API. Returns venues not already in the calendar, with website URLs for qualification.', 'extrachill-events' ),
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
							'include_known' => array(
								'type'        => 'boolean',
								'description' => 'Include venues that already exist in our taxonomy. Default: false.',
							),
							'max_requests'  => array(
								'type'        => 'integer',
								'description' => 'Places request budget across query variants and result pages. Default: 12, max: 30.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'city'         => array( 'type' => 'string' ),
							'query'        => array( 'type' => 'string' ),
							'queries'      => array( 'type' => 'array' ),
							'requests'     => array( 'type' => 'integer' ),
							'total_found'  => array( 'type' => 'integer' ),
							'new_venues'   => array( 'type' => 'integer' ),
							'known_venues' => array( 'type' => 'integer' ),
							'venues'       => array( 'type' => 'array' ),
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

		if ( empty( $city ) ) {
			return new \WP_Error( 'missing_city', 'City is required.', array( 'status' => 400 ) );
		}

		$queries      = $this->buildSearchQueries( $city, $custom_query );
		$max_requests = isset( $input['max_requests'] ) ? (int) $input['max_requests'] : self::DEFAULT_MAX_REQUESTS;
		$max_requests = max( 1, min( self::MAX_REQUESTS_CEILING, $max_requests ) );

		// Get access token.
		$token = $this->accessToken();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// Query Google Places across query variants and pages within the budget.
		$search = $this->collectPlaces( $token, $queries, $max_requests );
		if ( is_wp_error( $search ) ) {
			return $search;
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

			if ( empty( $name ) || ! $this->matchesRequestedLocation( $city, $address_components ) ) {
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
				'is_known'      => $is_known,
				'known_term_id' => $known_term_id,
			);
		}

		return array(
			'city'         => $city,
			'query'        => $queries[0],
			'queries'      => $search['queries'],
			'requests'     => $search['requests'],
			'total_found'  => $total_found,
			'new_venues'   => $new_count,
			'known_venues' => $known_count,
			'venues'       => $venues,
		);
	}

	/**
	 * Build a Places query that cannot discard the requested city.
	 *
	 * @param string $city         Requested city and optional state.
	 * @param string $custom_query Optional caller-provided search terms.
	 * @return string Location-aware Places query.
	 */
	private function buildSearchQuery( string $city, string $custom_query ): string {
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
	private function buildSearchQueries( string $city, string $custom_query ): array {
		if ( '' !== $custom_query ) {
			return array( $this->buildSearchQuery( $city, $custom_query ) );
		}

		$queries = array( $this->buildSearchQuery( $city, '' ) );
		foreach ( self::DEFAULT_QUERY_TERMS as $term ) {
			$queries[] = $this->buildSearchQuery( $city, $term );
		}

		return array_values( array_unique( $queries ) );
	}

	/**
	 * Run query variants with pagination, deduplicating by place ID.
	 *
	 * @param string   $token        Access token.
	 * @param string[] $queries      Places queries in priority order.
	 * @param int      $max_requests Places request budget.
	 * @return array|\WP_Error {places, queries, requests} or the first-request failure.
	 */
	private function collectPlaces( string $token, array $queries, int $max_requests ) {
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
