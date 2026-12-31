<?php
/**
 * Event Submission Abilities
 *
 * Handles event submissions from the public form — validates input,
 * stores flyers, and executes via Data Machine ephemeral workflow.
 *
 * Captcha / human-verification (Cloudflare Turnstile) is enforced by the
 * dedicated public REST route in extrachill-api. This ability is deliberately
 * not exposed by the generic Abilities REST endpoint so that route remains
 * the canonical public write boundary.
 *
 * Because authorization for a submission happens upstream (Turnstile at the
 * REST boundary, `show_in_rest => false` on this ability), executeDirect()
 * runs the `datamachine/execute-workflow` call through
 * `\DataMachine\Abilities\PermissionHelper::run_as_authenticated()` so
 * anonymous and non-admin submitters aren't blocked by that ability's
 * `manage_options`-class permission_callback. See executeDirect() for detail.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueTimezoneResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SubmissionTrustPolicy.php';
require_once __DIR__ . '/EventSubmissionSource.php';
require_once __DIR__ . '/EventCorrectionRequest.php';

class EventSubmissionAbilities {

	private static bool $registered = false;

	/**
	 * Source type stamped on every public-form submission (#964).
	 *
	 * Data Machine Events' upsert hashes `source_type` + `item_identifier`
	 * from engine data into a stable source identity and resolves an
	 * existing event that claims it before falling back to fuzzy
	 * title/venue/date duplicate detection. Giving submissions a source
	 * identity lets a resubmission update the submitter's own pending event
	 * even when the AI step rewrote the title or the venue string changed.
	 */
	public const SUBMISSION_SOURCE_TYPE = 'event_submission';

	/** Upsert's source-identity meta key (DataMachineEvents EventUpsert). */
	private const SOURCE_IDENTITY_META_KEY = '_datamachine_event_source_identity';

	/**
	 * Statuses of events that have left the review queue. A resubmission
	 * never updates these; pending and draft events are updated in place.
	 */
	private const REVIEWED_STATUSES = array( 'publish', 'future', 'private', 'trash' );

	/** Currency defaults only for explicitly identified venue countries. */
	private const CURRENCY_BY_COUNTRY = array(
		'US' => 'USD',
		'GB' => 'GBP',
		'AU' => 'AUD',
		'NZ' => 'NZD',
		'CA' => 'CAD',
		'IE' => 'EUR',
		'DE' => 'EUR',
		'FR' => 'EUR',
		'NL' => 'EUR',
		'ES' => 'EUR',
		'IT' => 'EUR',
		'PT' => 'EUR',
		'BE' => 'EUR',
		'AT' => 'EUR',
		'FI' => 'EUR',
		'JP' => 'JPY',
		'MX' => 'MXN',
		'BR' => 'BRL',
		'SE' => 'SEK',
		'NO' => 'NOK',
		'DK' => 'DKK',
		'CH' => 'CHF',
		'CZ' => 'CZK',
		'HU' => 'HUF',
	);

	/**
	 * Country names submitters type that are not in DME's alias table.
	 *
	 * Georgia is left out on purpose: as a city suffix it names the US state.
	 */
	private const ADDITIONAL_COUNTRY_NAMES = array(
		'argentina'              => 'AR',
		'austria'                => 'AT',
		'bosnia and herzegovina' => 'BA',
		'bulgaria'               => 'BG',
		'chile'                  => 'CL',
		'china'                  => 'CN',
		'colombia'               => 'CO',
		'costa rica'             => 'CR',
		'croatia'                => 'HR',
		'cyprus'                 => 'CY',
		'czech republic'         => 'CZ',
		'czechia'                => 'CZ',
		'estonia'                => 'EE',
		'finland'                => 'FI',
		'greece'                 => 'GR',
		'hungary'                => 'HU',
		'iceland'                => 'IS',
		'india'                  => 'IN',
		'indonesia'              => 'ID',
		'israel'                 => 'IL',
		'latvia'                 => 'LV',
		'lithuania'              => 'LT',
		'luxembourg'             => 'LU',
		'malaysia'               => 'MY',
		'malta'                  => 'MT',
		'montenegro'             => 'ME',
		'north macedonia'        => 'MK',
		'peru'                   => 'PE',
		'philippines'            => 'PH',
		'poland'                 => 'PL',
		'romania'                => 'RO',
		'serbia'                 => 'RS',
		'singapore'              => 'SG',
		'slovakia'               => 'SK',
		'slovenia'               => 'SI',
		'south africa'           => 'ZA',
		'south korea'            => 'KR',
		'switzerland'            => 'CH',
		'taiwan'                 => 'TW',
		'thailand'               => 'TH',
		'turkey'                 => 'TR',
		'ukraine'                => 'UA',
		'uruguay'                => 'UY',
		'vietnam'                => 'VN',
	);

	public function __construct() {
		if ( ! self::$registered ) {
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'extrachill/submit-event',
				array(
					'label'               => __( 'Submit Event', 'extrachill-events' ),
					'description'         => __( 'Submit a new event or suggest a correction to an existing listing. New events use a Data Machine workflow; corrections go directly to team review.', 'extrachill-events' ),
					'category'            => 'extrachill-events',
					'input_schema'        => array(
						'type'       => 'object',
						// Title and date, or a flyer to read them from (#986). Enforced in executeSubmitEvent().
						'required'   => array(),
						'properties' => array(
							'correction_event_id' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'correction_problem'  => array( 'type' => 'string' ),
							'correction_detail'   => array( 'type' => 'string' ),
							'correction_source'   => array( 'type' => 'string' ),
							'event_title'         => array(
								'type'        => 'string',
								'description' => 'Event title.',
							),
							'event_date'          => array(
								'type'        => 'string',
								'description' => 'Event date (YYYY-MM-DD).',
							),
							'event_time'          => array(
								'type'        => 'string',
								'description' => 'Show start time (HH:MM), when the music starts, not doors. Optional.',
							),
							'venue_name'          => array(
								'type'        => 'string',
								'description' => 'Venue name. Optional.',
							),
							'venue_term_id'       => array(
								'type'        => 'integer',
								'description' => 'ID of an existing venue term the submitter picked. Optional; when valid it wins over venue_name.',
							),
							'event_city'          => array(
								'type'        => 'string',
								'description' => 'City or region. Optional.',
							),
							'venue_state'         => array(
								'type'        => 'string',
								'description' => 'Venue state or region. Optional.',
							),
							'event_lineup'        => array(
								'type'        => 'string',
								'description' => 'Lineup or headliners. Optional.',
							),
							'event_link'          => array(
								'type'        => 'string',
								'description' => 'Ticket or info URL. Optional.',
							),
							'notes'               => array(
								'type'        => 'string',
								'description' => 'Additional details. Optional.',
							),
							'contact_name'        => array(
								'type'        => 'string',
								'description' => 'Submitter name. Required for anonymous submissions.',
							),
							'contact_email'       => array(
								'type'        => 'string',
								'description' => 'Submitter email. Required for anonymous submissions.',
							),
							'flyer'               => array(
								'type'        => 'object',
								'description' => 'Uploaded flyer file data from $_FILES. Optional.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'message' => array( 'type' => 'string' ),
							'job_id'  => array( 'type' => 'integer' ),
						),
					),
					'execute_callback'    => array( $this, 'executeSubmitEvent' ),
					'permission_callback' => '__return_true',
					'meta'                => array(
						'show_in_rest' => false,
						'annotations'  => array(
							'readonly'     => false,
							'idempotent'   => false,
							'destructive'  => false,
							'instructions' => __( 'Use correction_event_id, correction_problem and correction_detail to report an existing listing without creating or editing an event. The event-submissions REST route is the public, Turnstile-protected entry point.', 'extrachill-events' ),
						),
					),
				)
			);
		};

		add_action( 'wp_abilities_api_init', $register_callback );
	}

	/**
	 * Execute event submission.
	 *
	 * The public adapters admit member sessions, verified Turnstile requests,
	 * or confirmed guest email links. The generic Abilities REST endpoint
	 * cannot invoke this ability.
	 *
	 * @param array $input Submission data.
	 * @return array Result with message and job_id, or error.
	 */
	public function executeSubmitEvent( array $input ): array|\WP_Error {
		if ( array_key_exists( 'correction_event_id', $input ) ) {
			return EventCorrectionRequest::submit( $input );
		}

		$authenticated = get_current_user_id() > 0;
		$result        = $this->submitEvent( $input, $authenticated );
		$failed        = is_wp_error( $result );

		extrachill_track_analytics_event(
			'event_submission_result',
			array(
				'outcome'       => $failed ? $result->get_error_code() : 'ok',
				'authenticated' => $authenticated,
				'has_flyer'     => self::hasFlyer( $input['flyer'] ?? null ),
				'published'     => ! $failed && $result['published'],
			)
		);

		if ( ! $failed ) {
			unset( $result['published'] );
		}
		return $result;
	}

	/** Run submission validation and queue the workflow. */
	private function submitEvent( array $input, bool $authenticated ): array|\WP_Error {
		// 1. Resolve contact info (logged-in user or form fields).
		$contact = $this->resolveContact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		// 2. Validate required event fields. A flyer alone is enough (#986):
		// the flyer step reads the title and date from it, so they are only
		// required when there is no flyer.
		$event_title = sanitize_text_field( $input['event_title'] ?? '' );
		$event_date  = sanitize_text_field( $input['event_date'] ?? '' );
		$flyer       = $input['flyer'] ?? null;

		$missing = self::validateEventFields( $event_title, $event_date, $flyer );
		if ( $missing ) {
			return $missing;
		}

		// 3. Build sanitized submission. The claim URL is kept OUT of the
		// submission payload (which flows into the workflow engine and may be
		// logged) and threaded to notifySubmitter() separately.
		$account_claim = (string) ( $contact['account_claim'] ?? '' );

		$submission = array(
			'user_id'       => $contact['user_id'],
			'authenticated' => $authenticated,
			'contact_name'  => $contact['contact_name'],
			'contact_email' => $contact['contact_email'],
			'event_title'   => $event_title,
			'event_date'    => $event_date,
			'event_time'    => sanitize_text_field( $input['event_time'] ?? '' ),
			'venue_name'    => sanitize_text_field( $input['venue_name'] ?? '' ),
			'event_city'    => sanitize_text_field( $input['event_city'] ?? '' ),
			'venue_state'   => sanitize_text_field( $input['venue_state'] ?? '' ),
			'event_lineup'  => sanitize_text_field( $input['event_lineup'] ?? '' ),
			'event_link'    => esc_url_raw( $input['event_link'] ?? '' ),
			'notes'         => sanitize_textarea_field( $input['notes'] ?? '' ),
		);

		// 3b. A venue picked from suggestions is authoritative (#965). Its
		// canonical name replaces whatever text came along with it, so the
		// AI step and the flyer handler see the real venue, and its ID is
		// handed to the upsert, which assigns that term directly.
		$submission = $this->applyChosenVenue( $submission, absint( $input['venue_term_id'] ?? 0 ) );

		// 3c. Normalize typed venue fields, then fill gaps using a matched
		// ticket listing before the upsert can create or match a venue.
		$submission = EventSubmissionSource::enrich( $this->splitTypedVenueLocation( $submission ) );

		// 4. Execute ephemeral workflow.
		return $this->executeDirect( $submission, $flyer, $account_claim );
	}

	/**
	 * Seed the submitter's typed venue fields as engine source evidence (#2044).
	 *
	 * Data Machine Events' upsert treats venue location fields as verified
	 * only when they equal the engine's canonical `venue` / `venueCity`
	 * keys. Without these, the city the submitter typed was dropped from
	 * geographic matching and a same-named venue in another city (Emmanuel
	 * Episcopal Church, Athens vs. Baltimore) matched by name alone. Only
	 * non-empty values are seeded; an explicit venue term needs none.
	 *
	 * @param array $submission Sanitized submission.
	 * @return array Engine keys to merge into initial_data.
	 */
	private function buildVenueSourceEvidence( array $submission ): array {
		$evidence = array();
		$fields   = array(
			'venue'        => 'venue_name',
			'venueAddress' => 'venue_address',
			'venueCity'    => 'event_city',
			'venueState'   => 'venue_state',
			'venueZip'     => 'venue_zip',
			'venueCountry' => 'venue_country',
		);
		foreach ( $fields as $engine_key => $submission_key ) {
			$value = trim( (string) ( $submission[ $submission_key ] ?? '' ) );
			if ( '' !== $value ) {
				$evidence[ $engine_key ] = $value;
			}
		}
		return $evidence;
	}

	/**
	 * Split typed venue and city strings into clean location fields (#2494).
	 *
	 * A submitter typed "Hyde Sunset, 8117 Sunset Blvd, Los Angeles, CA 90046"
	 * as the venue, and that whole string became the venue term name. The
	 * venue name is split with Data Machine Events'
	 * Venue_Taxonomy::extract_address_from_name(), the same parser the venue
	 * upsert uses, so there is no second parser here. The clean name replaces
	 * the typed one; address, state, and zip become submission fields, and an
	 * empty city is filled from the address. A city field containing a street
	 * address or "City, ST ZIP" is parsed using the same parser, with a
	 * placeholder venue name. An explicit country suffix is handled first.
	 *
	 * Values the submitter typed in their own field win over values parsed
	 * from another field. A chosen venue term is authoritative and skips the
	 * venue split. Without Data Machine Events the submission is unchanged.
	 *
	 * @param array $submission Sanitized submission.
	 * @return array Submission with venue_address, venue_state, venue_zip, venue_country set.
	 */
	private function splitTypedVenueLocation( array $submission ): array {
		$submission['venue_address'] = (string) ( $submission['venue_address'] ?? '' );
		$submission['venue_state']   = (string) ( $submission['venue_state'] ?? '' );
		$submission['venue_country'] = (string) ( $submission['venue_country'] ?? '' );
		$submission['venue_zip']     = (string) ( $submission['venue_zip'] ?? '' );

		if ( ! class_exists( Venue_Taxonomy::class ) ) {
			return $submission;
		}

		$city     = trim( (string) ( $submission['event_city'] ?? '' ) );
		$location = self::splitCountryQualifiedCity( $submission, $city ) ?? self::splitStandaloneState( $submission, $city );
		if ( null !== $location ) {
			$submission = $location;
		} elseif ( '' !== $city ) {
			// Fall back to the existing US city/state/ZIP or street address parser.
			$parsed = $this->parseVenueAddress( 'venue, ' . $city );
			if ( ! empty( $parsed['state'] ) && ! empty( $parsed['city'] )
				&& \DataMachineEvents\Core\Venue_Taxonomy::address_has_street_component( (string) $parsed['city'] ) ) {
				// "Street, ST ZIP" has no locality; the parser puts Street in city.
				$parsed['address'] = $parsed['city'];
				$parsed['city']    = '';
			} elseif ( ! $parsed && \DataMachineEvents\Core\Venue_Taxonomy::address_has_street_component( $city ) ) {
				// A street without a state is still address evidence, not a city.
				$parts  = array_map( 'trim', explode( ',', $city, 2 ) );
				$parsed = array(
					'address' => $parts[0],
					'city'    => $parts[1] ?? '',
				);
			} elseif ( ! $parsed ) {
				// The address parser accepts state codes; also handle "City, State Name".
				$parsed = Venue_Taxonomy::split_city_state( $city, '', $submission['venue_country'] );
			}
			if ( isset( $parsed['city'] ) && ( ! empty( $parsed['state'] ) || ! empty( $parsed['address'] ) ) ) {
				$submission['event_city'] = trim( (string) $parsed['city'] );
				if ( '' === $submission['venue_address'] && ! empty( $parsed['address'] ) ) {
					$submission['venue_address'] = trim( (string) $parsed['address'] );
				}
				if ( '' === $submission['venue_state'] && ! empty( $parsed['state'] ) ) {
					$submission['venue_state'] = (string) $parsed['state'];
				}
				if ( '' === $submission['venue_zip'] && ! empty( $parsed['zip'] ) ) {
					$submission['venue_zip'] = (string) $parsed['zip'];
				}
			}
		}

		// Address blob typed into the venue field.
		$venue = trim( (string) ( $submission['venue_name'] ?? '' ) );
		if ( ! empty( $submission['venue_term_id'] ) || '' === $venue ) {
			return $submission;
		}
		$parsed = $this->parseVenueAddress( $venue );
		if ( '' === trim( (string) ( $parsed['name'] ?? '' ) ) ) {
			return $submission;
		}

		$submission['venue_name'] = trim( (string) $parsed['name'] );
		$fill                     = array(
			'venue_address' => 'address',
			'event_city'    => 'city',
			'venue_state'   => 'state',
			'venue_zip'     => 'zip',
		);
		foreach ( $fill as $submission_key => $parsed_key ) {
			$value = trim( (string) ( $parsed[ $parsed_key ] ?? '' ) );
			if ( '' !== $value && '' === trim( (string) ( $submission[ $submission_key ] ?? '' ) ) ) {
				$submission[ $submission_key ] = $value;
			}
		}

		return $submission;
	}

	/**
	 * Parse a city that may carry a country or state suffix, for comparison.
	 *
	 * "Athens, Greece" gives the country GR; "Los Angeles, CA" gives the state
	 * CA. A state already in its own field wins over a state suffix.
	 *
	 * @return array{city:string,state:string,country:string} Country is an ISO code, or '' when unknown.
	 */
	public static function parseCityLocation( string $city, string $state = '', string $country = '' ): array {
		$city     = trim( $city );
		$location = array(
			'event_city'    => $city,
			'venue_state'   => trim( $state ),
			'venue_country' => trim( $country ),
		);
		$split    = self::splitCountryQualifiedCity( $location, $city ) ?? self::splitStandaloneState( $location, $city );
		$comma    = strrpos( $city, ',' );
		if ( null !== $split ) {
			$location = $split;
		} elseif ( false !== $comma ) {
			$location['event_city'] = trim( substr( $city, 0, $comma ) );
			if ( '' === $location['venue_state'] ) {
				$location['venue_state'] = trim( substr( $city, $comma + 1 ) );
			}
		}
		return array(
			'city'    => $location['event_city'],
			'state'   => $location['venue_state'],
			'country' => self::normalizeVenueCountry( $location['venue_country'] ),
		);
	}

	/** Move a full US state name out of the city field, except common city names. */
	private static function splitStandaloneState( array $location, string $city ): ?array {
		$country = trim( $location['venue_country'] );
		if ( strlen( $city ) <= 2 || in_array( strtolower( $city ), array( 'new york', 'washington' ), true )
			|| ( '' !== $country && 'US' !== self::normalizeVenueCountry( $country ) )
			|| ! class_exists( VenueTimezoneResolver::class ) ) {
			return null;
		}

		$state = VenueTimezoneResolver::normalizeUsState( $city );
		if ( '' === $state ) {
			return null;
		}
		$location['event_city'] = '';
		if ( '' === trim( $location['venue_state'] ) ) {
			$location['venue_state'] = $state;
		}
		return $location;
	}

	/**
	 * Split an explicitly country-qualified city without guessing its region.
	 *
	 * @return array|null Updated submission, or null when there is no country tail.
	 */
	private static function splitCountryQualifiedCity( array $submission, string $city ): ?array {
		$parts = array_map( 'trim', explode( ',', $city ) );
		if ( count( $parts ) < 2 ) {
			return null;
		}

		$tail = array_pop( $parts );
		// DME accepts any two-letter code. Only UK and US are unambiguous here:
		// a bare "CA" or "SC" could be a US state, not a country.
		if ( 2 === strlen( $tail ) && ! in_array( strtoupper( $tail ), array( 'UK', 'US' ), true ) ) {
			return null;
		}
		$country = self::normalizeVenueCountry( $tail );
		if ( '' === $country ) {
			return null;
		}

		$existing_country = trim( $submission['venue_country'] );
		if ( '' !== $existing_country && self::normalizeVenueCountry( $existing_country ) !== $country ) {
			return $submission;
		}
		if ( '' === $existing_country ) {
			$submission['venue_country'] = $country;
		}

		// Keep the original city when the remaining components are ambiguous.
		if ( count( $parts ) > 2 || in_array( '', $parts, true ) ) {
			return $submission;
		}
		if ( 2 === count( $parts ) ) {
			$region         = $parts[1];
			$existing_state = trim( $submission['venue_state'] );
			$region_key     = strtolower( remove_accents( $region ) );
			$state_key      = strtolower( remove_accents( $existing_state ) );
			if ( 'US' === $country ) {
				$region_key = VenueTimezoneResolver::normalizeUsState( $region_key );
				$state_key  = VenueTimezoneResolver::normalizeUsState( $state_key );
				if ( '' === $region_key ) {
					return $submission;
				}
			}
			if ( '' !== $existing_state && $state_key !== $region_key ) {
				return $submission;
			}
			if ( '' === $existing_state ) {
				$submission['venue_state'] = $region;
			}
		}
		$submission['event_city'] = $parts[0];

		return $submission;
	}

	private static function normalizeVenueCountry( string $country ): string {
		$country = trim( $country );
		if ( '' === $country || ! class_exists( VenueTimezoneResolver::class ) ) {
			return '';
		}

		return self::ADDITIONAL_COUNTRY_NAMES[ strtolower( $country ) ] ?? VenueTimezoneResolver::normalizeCountry( $country );
	}

	/**
	 * Parse a venue/address string via Data Machine Events' venue parser.
	 *
	 * @param string $value Raw venue or location text.
	 * @return array<string, mixed> Parsed parts (name, address, city, state, zip); empty when unparsed.
	 */
	private function parseVenueAddress( string $value ): array {
		return Venue_Taxonomy::extract_address_from_name( $value );
	}

	/**
	 * Apply the venue the submitter picked from suggestions (#965).
	 *
	 * The form's venue typeahead submits the chosen venue's term ID. A valid
	 * ID replaces the typed venue name with the term's canonical name, fills
	 * an empty city from the venue, and is recorded on the submission so
	 * executeDirect() can hand it to the upsert. An ID that is not an
	 * existing venue term is dropped and the typed name is used as before,
	 * so free text for a venue we don't know yet still works.
	 *
	 * @param array $submission    Sanitized submission.
	 * @param int   $venue_term_id Submitted venue term ID (0 when none).
	 * @return array Submission, with venue fields resolved.
	 */
	private function applyChosenVenue( array $submission, int $venue_term_id ): array {
		$submission['venue_term_id'] = 0;
		if ( $venue_term_id <= 0 ) {
			return $submission;
		}

		$term = get_term( $venue_term_id, 'venue' );
		if ( ! $term instanceof \WP_Term || 'venue' !== $term->taxonomy ) {
			return $submission;
		}

		$submission['venue_term_id'] = (int) $term->term_id;
		$submission['venue_name']    = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( '' === $submission['event_city'] ) {
			$submission['event_city'] = sanitize_text_field( (string) get_term_meta( $term->term_id, '_venue_city', true ) );
		}

		return $submission;
	}

	/** Pin a venue only when the name and state uniquely identify it without a city. */
	private function matchStateOnlyVenue( array $submission ): array {
		$name    = trim( $submission['venue_name'] );
		$country = trim( (string) ( $submission['venue_country'] ?? '' ) );
		if ( ! empty( $submission['venue_term_id'] ) || '' !== trim( $submission['event_city'] ) || '' === $name
			|| ( '' !== $country && 'US' !== self::normalizeVenueCountry( $country ) )
			|| ! class_exists( Venue_Taxonomy::class ) || ! class_exists( VenueTimezoneResolver::class ) ) {
			return $submission;
		}
		$state = VenueTimezoneResolver::normalizeUsState( (string) ( $submission['venue_state'] ?? '' ) );
		if ( '' === $state ) {
			return $submission;
		}

		// Reuse DME's name normalization, but not its tiered matcher: the
		// latter prefers exact names over variants and requires city evidence for suffix matches.
		$key    = static function ( string $name ) use ( $state ): string {
			preg_match( '/\s*[-–—,]\s*([a-z ]+)$/iu', $name, $tail, PREG_OFFSET_CAPTURE );
			$suffix_state = VenueTimezoneResolver::normalizeUsState( $tail[1][0] ?? '' );
			if ( isset( $tail[0][1] ) && $state === $suffix_state ) {
				$name = substr( $name, 0, $tail[0][1] );
			}
			return Venue_Taxonomy::normalize_venue_name_for_matching( trim( $name ) );
		};
		$wanted = $key( $name );
		if ( '' === $wanted ) {
			return $submission;
		}
		$venues = get_terms(
			array(
				'taxonomy'     => 'venue',
				'hide_empty'   => false,
				'meta_key'     => '_venue_state',
				'meta_value'   => Venue_Taxonomy::state_aliases_for_matching( $state ),
				'meta_compare' => 'IN',
			)
		);
		$match  = 0;
		foreach ( is_array( $venues ) ? $venues : array() as $venue ) {
			if ( $wanted === $key( $venue->name ) ) {
				if ( $match ) {
					return $submission;
				}
				$match = (int) $venue->term_id;
			}
		}
		return $match ? $this->applyChosenVenue( $submission, $match ) : $submission;
	}

	/**
	 * Resolve contact information from logged-in user or form input.
	 *
	 * For logged-in users, their account is the author. For anonymous submitters,
	 * this resolves (or creates) a real subscriber account keyed by email so the
	 * event is attributed honestly to the submitter rather than to the bot — see
	 * issue #207 Phase 1. Dedupe is strict on email; a brand-new account is
	 * flagged unclaimed and emailed a claim/set-password link in notifySubmitter().
	 *
	 * @param array $input Raw input.
	 * @return array|\WP_Error Contact data with user_id, contact_name, contact_email — or WP_Error.
	 */
	private function resolveContact( array $input ): array|\WP_Error {
		$user_id = get_current_user_id();

		if ( $user_id ) {
			$user = wp_get_current_user();
			return array(
				'user_id'       => $user_id,
				'contact_name'  => $user->display_name,
				'contact_email' => $user->user_email,
			);
		}

		$name  = sanitize_text_field( $input['contact_name'] ?? '' );
		$email = sanitize_email( $input['contact_email'] ?? '' );

		if ( empty( $name ) || empty( $email ) ) {
			return new \WP_Error( 'missing_contact', __( 'Name and email are required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		// Attribute the submission to the submitter's own account. Existing users
		// are reused (dedupe by email); new users get a locked subscriber account
		// flagged unclaimed until they set a password via the claim link. Falls
		// back to user_id=0 (the automation/bot default author) if the
		// account-creation primitive is unavailable, so submission still works.
		$resolved = $this->resolveAnonymousSubmitter( $email );

		return array(
			'user_id'       => $resolved['user_id'],
			'contact_name'  => $name,
			'contact_email' => $email,
			'account_claim' => $resolved['claim_url'],
		);
	}

	/**
	 * Resolve a real user account for an anonymous submitter, keyed by email.
	 *
	 * Dedupe: an existing user with this email is reused (no duplicate). If none
	 * exists, one is created via the `extrachill/create-user` ability — collision-
	 * safe username, random password, subscriber role, flagged ec_unclaimed=1,
	 * with registration_source='event_submission' provenance.
	 *
	 * A one-time claim/set-password URL is generated for BOTH the new- and
	 * existing-account cases so the email wording can be identical (no account-
	 * enumeration leak): a new user sets their password; an existing user can
	 * reset theirs or simply ignore the link.
	 *
	 * @param string $email Verified email address.
	 * @return array{user_id:int, claim_url:string} Resolved user id (0 if the
	 *              primitive is unavailable) and a claim URL (empty if none).
	 */
	private function resolveAnonymousSubmitter( string $email ): array {
		// Dedupe by email: reuse an existing account rather than creating a dup.
		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof \WP_User ) {
			return array(
				'user_id'   => (int) $existing->ID,
				'claim_url' => $this->buildClaimUrl( $existing ),
			);
		}

		// Create a locked subscriber account on the submitter's behalf.
		$create = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/create-user' ) : null;
		if ( ! $create ) {
			return array(
				'user_id'   => 0,
				'claim_url' => '',
			);
		}

		$result = $create->execute(
			array(
				'email'               => $email,
				'password'            => wp_generate_password( 24 ),
				'username'            => ec_generate_username_from_email( $email ),
				'role'                => 'subscriber',
				'unclaimed'           => true,
				'registration_source' => 'event_submission',
				'registration_method' => 'standard',
			)
		);

		if ( is_wp_error( $result ) || empty( $result ) ) {
			return array(
				'user_id'   => 0,
				'claim_url' => '',
			);
		}

		$user_id = (int) $result;
		$user    = get_userdata( $user_id );

		return array(
			'user_id'   => $user_id,
			'claim_url' => $user ? $this->buildClaimUrl( $user ) : '',
		);
	}

	/**
	 * Build a one-time claim/set-password URL for a user.
	 *
	 * Generates a fresh password-reset key (works for new and existing accounts)
	 * and points it at the community site's login. The link is safe to send to
	 * any account holder regardless of whether the account pre-existed.
	 *
	 * @param \WP_User $user User object.
	 * @return string Claim URL, or empty string on key-generation failure.
	 */
	private function buildClaimUrl( \WP_User $user ): string {
		// Claim-link format and key minting are owned by extrachill-users
		// (extrachill-users#451), shared with every guest/unclaimed flow.
		return (string) ec_users_build_account_claim_url( $user );
	}

	/**
	 * Execute submission via an ephemeral Data Machine workflow.
	 *
	 * `datamachine/execute-workflow`'s permission_callback is
	 * `PermissionHelper::can_manage()` (requires a `datamachine_manage_*`
	 * capability or `manage_options`), because that ability is normally
	 * invoked by logged-in operators through the generic Abilities REST
	 * endpoint. The public event-submission form is deliberately reachable
	 * by anonymous visitors, so calling `$execute->execute()` directly here
	 * always failed permission checks for anyone but an admin (issue #910).
	 *
	 * Authorization for this specific call has already happened one layer
	 * up: extrachill-api's `/extrachill/v1/event-submissions` REST route
	 * verifies Cloudflare Turnstile before it ever reaches this method, this
	 * ability (`extrachill/submit-event`) is registered with
	 * `show_in_rest => false` so it is not independently reachable, and the
	 * workflow executed below is fully server-built (fixed steps; post_status
	 * chosen server-side by SubmissionTrustPolicy) — none of it is
	 * attacker-controlled. Given
	 * that, we run the workflow execution inside
	 * `PermissionHelper::run_as_authenticated()`, Data Machine's canonical
	 * seam for callers that authorized the action at their own layer.
	 *
	 * Data Machine also requires every direct job to have an owner (an
	 * acting user or an agent; issue #914). The job is owned by the
	 * install's system agent, resolved through the same substrate helper
	 * ArtistUrlImportAbilities uses, and runs as that agent's owner. The
	 * submitter's own account is a bare subscriber and can own neither the
	 * permission nor the job; the event itself is still attributed to the
	 * submitter through the submission payload.
	 *
	 * @param array      $submission    Sanitized submission data.
	 * @param array|null $flyer         File data from $_FILES, or null.
	 * @param string     $account_claim One-time account claim URL, if applicable.
	 * @return array Result.
	 */
	private function executeDirect( array $submission, ?array $flyer, string $account_claim = '' ): array|\WP_Error {
		$execute = wp_get_ability( 'datamachine/execute-workflow' );
		if ( ! $execute ) {
			return new \WP_Error( 'dm_unavailable', __( 'Data Machine is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		if ( ! class_exists( '\\DataMachine\\Abilities\\PermissionHelper' ) ) {
			return new \WP_Error( 'dm_unavailable', __( 'Data Machine is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		$stored_flyer = $this->storeFlyer( $flyer, 'direct', 'direct' );
		if ( is_wp_error( $stored_flyer ) ) {
			return $stored_flyer;
		}

		if ( $stored_flyer && ! empty( $stored_flyer['stored_path'] ) && is_readable( $stored_flyer['stored_path'] ) ) {
			$submission['flyer_hash'] = (string) hash_file( 'sha256', $stored_flyer['stored_path'] );
		}

		$submission = $this->matchStateOnlyVenue( $submission );
		$workflow   = $this->buildWorkflow( $submission, $stored_flyer );

		$owner = $this->resolveWorkflowOwner();
		if ( $owner['agent_id'] <= 0 || $owner['user_id'] <= 0 ) {
			do_action( 'datamachine_log', 'error', 'EventSubmission: no system agent available to own the submission workflow', array( 'owner' => $owner ) );
			return new \WP_Error( 'workflow_owner_unavailable', __( 'Event submissions are temporarily unavailable. Please try again later.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		$initial_data = array(
			'submission' => $submission,
			'agent_id'   => $owner['agent_id'],
			'job_source' => 'event_submission',
			'job_label'  => 'Event Submission',
		);
		if ( ! empty( $submission['venue_term_id'] ) ) {
			// Data Machine Events' upsert assigns this term as-is (#965).
			$initial_data['venue_term_id'] = (int) $submission['venue_term_id'];
		} else {
			$initial_data = array_merge( $initial_data, $this->buildVenueSourceEvidence( $submission ) );
		}

		$country = self::normalizeVenueCountry( (string) ( $submission['venue_country'] ?? '' ) );
		if ( isset( self::CURRENCY_BY_COUNTRY[ $country ] ) ) {
			$initial_data['priceCurrency'] = self::CURRENCY_BY_COUNTRY[ $country ];
		}

		if ( ! empty( $submission['organizer_presented'] ) ) {
			$initial_data['organizer'] = $submission['organizer'];
			$initial_data['performer'] = '';
		}

		$item_identifier = $this->resolveSubmissionItemIdentifier( $submission );
		if ( '' !== $item_identifier ) {
			$initial_data['source_type']     = self::SUBMISSION_SOURCE_TYPE;
			$initial_data['item_identifier'] = $item_identifier;
		}
		if ( $stored_flyer && ! empty( $stored_flyer['stored_path'] ) ) {
			$initial_data['image_file_path'] = $stored_flyer['stored_path'];
		}

		// Elevate for this single call only — see method docblock for why
		// this is safe. run_as_authenticated() resets context in a finally
		// block, so the elevation never leaks past this closure.
		$result = \DataMachine\Abilities\PermissionHelper::run_as_authenticated(
			function () use ( $execute, $workflow, $initial_data ) {
				return $execute->execute(
					array(
						'workflow'     => $workflow,
						'initial_data' => $initial_data,
					)
				);
			},
			$owner['user_id']
		);

		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'error',
				'EventSubmission: workflow execution failed',
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'title'   => $submission['event_title'] ?? '',
				)
			);
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$job_id = $result['job_id'] ?? $result['data']['job_id'] ?? 0;

		$this->notifySubmitter( $submission, $account_claim );
		// Admin review mail is sent after EventUpsert persists the pending event.

		do_action(
			'extrachill_event_submission',
			$submission,
			array(
				'flow_id' => 'direct',
				'job_id'  => $job_id,
				'mode'    => 'ephemeral',
			)
		);

		// The upsert is the last step; this is the queued publication policy,
		// not a claim that the asynchronous workflow has finished.
		$steps = $workflow['steps'];
		return array(
			'message'   => __( 'Thanks! We queued your submission for review.', 'extrachill-events' ),
			'job_id'    => $job_id,
			'published' => 'publish' === $steps[ array_key_last( $steps ) ]['handler_configs']['upsert_event']['post_status'],
		);
	}

	/**
	 * Build the stable item identifier for a submission (#964).
	 *
	 * The identifier is keyed on what the submitter controls and repeats when
	 * they resubmit the same show: who they are (account, or email for a
	 * contact with no account), the event date, and the title they typed into
	 * the form (normalized, before any AI rewrite). Upsert turns it into a
	 * source identity, so a resubmission resolves to the event the first
	 * submission created and updates it instead of creating a second pending
	 * post. Venue and lineup are deliberately excluded: a corrected venue or
	 * a completed lineup is exactly what a resubmission changes.
	 *
	 * Only a pending or draft claimant is updated in place. When the identity
	 * is already held by an event that has left the review queue (published,
	 * scheduled, private, or trashed), no identity is returned and the
	 * submission takes the ordinary new-submission path, so a resubmission
	 * can never claim a reviewed event through its source identity. A
	 * submission with no submitter identity also gets none, so one anonymous
	 * submitter can never update another's pending event.
	 *
	 * @param array $submission Sanitized submission.
	 * @return string Item identifier, or '' when the submission gets no source identity.
	 */
	private function resolveSubmissionItemIdentifier( array $submission ): string {
		$user_id = (int) ( $submission['user_id'] ?? 0 );
		$email   = strtolower( trim( (string) ( $submission['contact_email'] ?? '' ) ) );

		if ( $user_id > 0 ) {
			$submitter = 'user:' . $user_id;
		} elseif ( '' !== $email ) {
			$submitter = 'email:' . substr( hash( 'sha256', $email ), 0, 16 );
		} else {
			return '';
		}

		$title = (string) ( $submission['event_title'] ?? '' );
		$date  = (string) ( $submission['event_date'] ?? '' );

		if ( ( '' === $title || '' === $date ) && '' !== (string) ( $submission['flyer_hash'] ?? '' ) ) {
			// Flyer-only submission (#986): the same flyer from the same
			// submitter is the same show until the flyer step reads it.
			$identifier = sprintf( 'submission:%s:flyer:%s', $submitter, substr( (string) $submission['flyer_hash'], 0, 16 ) );
		} else {
			$identifier = sprintf(
				'submission:%s:%s:%s',
				$submitter,
				$date,
				substr( hash( 'sha256', self::normalizeSubmissionTitle( $title ) ), 0, 16 )
			);
		}

		return $this->isSubmissionIdentityReviewed( $identifier ) ? '' : $identifier;
	}

	/** Title for emails; flyer-only submissions are named by their flyer (#986). */
	private static function displayTitle( array $submission ): string {
		$title = (string) ( $submission['event_title'] ?? '' );
		return '' !== $title ? $title : __( 'Your flyer submission', 'extrachill-events' );
	}

	/** Date for emails; flyer-only submissions get it from the flyer (#986). */
	private static function displayDate( array $submission ): string {
		$date = (string) ( $submission['event_date'] ?? '' );
		return '' !== $date ? $date : __( 'Reading it from the flyer', 'extrachill-events' );
	}

	/**
	 * Title and date are required unless a flyer is attached (#986).
	 *
	 * @param string $event_title Sanitized title.
	 * @param string $event_date  Sanitized date.
	 * @param mixed  $flyer       File data from $_FILES, or null.
	 * @return \WP_Error|null missing_fields error, or null when valid.
	 */
	public static function validateEventFields( string $event_title, string $event_date, $flyer ): ?\WP_Error {
		if ( ( '' !== $event_title && '' !== $event_date ) || self::hasFlyer( $flyer ) ) {
			return null;
		}

		return new \WP_Error( 'missing_fields', __( 'Add a flyer, or an event title and date.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	/**
	 * Whether the input carries an uploaded flyer file.
	 *
	 * @param mixed $flyer File data from $_FILES, or null.
	 */
	public static function hasFlyer( $flyer ): bool {
		return is_array( $flyer ) && ! empty( $flyer['tmp_name'] );
	}

	/**
	 * Normalize a submitted title for identity matching.
	 *
	 * Case, punctuation, and whitespace differences ("Nightmare On King St"
	 * vs "nightmare on king st.") are the same submission.
	 *
	 * @param string $title Raw sanitized title.
	 * @return string Normalized key.
	 */
	public static function normalizeSubmissionTitle( string $title ): string {
		$title = strtolower( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$title = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $title );

		return trim( (string) preg_replace( '/\s+/', ' ', $title ) );
	}

	/**
	 * Whether an event that has left the review queue claims this identifier.
	 *
	 * Mirrors the source identity Data Machine Events' upsert derives from
	 * `source_type` + `item_identifier`. Pending and draft claimants are not
	 * counted: those are the events a resubmission should update.
	 *
	 * @param string $item_identifier Submission item identifier.
	 * @return bool True when a reviewed (non-pending, non-draft) event holds it.
	 */
	private function isSubmissionIdentityReviewed( string $item_identifier ): bool {
		$query = new \WP_Query(
			array(
				'post_type'      => defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ? DATA_MACHINE_EVENTS_POST_TYPE : 'data_machine_events',
				'post_status'    => self::REVIEWED_STATUSES,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Same source-identity lookup EventUpsert performs.
					array(
						'key'   => self::SOURCE_IDENTITY_META_KEY,
						'value' => hash( 'sha256', self::SUBMISSION_SOURCE_TYPE . "\0" . $item_identifier ),
					),
				),
			)
		);

		return ! empty( $query->posts );
	}

	/**
	 * Resolve the system agent that owns submission workflows.
	 *
	 * Uses Data Machine's `datamachine_resolve_system_agent_context()`, falling
	 * back to the default agent user, the same resolution
	 * ArtistUrlImportAbilities::resolveSystemAgentContext() performs.
	 *
	 * @return array{agent_id:int,user_id:int}
	 */
	private function resolveWorkflowOwner(): array {
		$owner = array(
			'agent_id' => 0,
			'user_id'  => 0,
		);

		if ( function_exists( 'datamachine_resolve_system_agent_context' ) ) {
			$resolved          = datamachine_resolve_system_agent_context();
			$owner['agent_id'] = (int) $resolved['agent_id'];
			$owner['user_id']  = (int) $resolved['user_id'];
		}

		if ( ( $owner['agent_id'] <= 0 || $owner['user_id'] <= 0 ) && class_exists( '\\DataMachine\\Core\\FilesRepository\\DirectoryManager' ) ) {
			$default_user_id = (int) \DataMachine\Core\FilesRepository\DirectoryManager::get_default_agent_user_id();
			if ( $default_user_id > 0 && function_exists( 'datamachine_resolve_or_create_agent_id' ) ) {
				$owner['user_id']  = $default_user_id;
				$owner['agent_id'] = (int) datamachine_resolve_or_create_agent_id( $default_user_id );
			}
		}

		return $owner;
	}

	/**
	 * Store uploaded flyer to Data Machine file storage.
	 *
	 * @param array|null $flyer       File data from $_FILES.
	 * @param int|string $flow_id     Flow ID or 'direct'.
	 * @param int|string $pipeline_id Pipeline ID or 'direct'.
	 * @return array|\WP_Error|null Stored file data, null if no flyer, or WP_Error.
	 */
	private function storeFlyer( ?array $flyer, $flow_id, $pipeline_id ) {
		if ( empty( $flyer ) || empty( $flyer['tmp_name'] ) ) {
			return null;
		}

		$flyer_name = (string) ( $flyer['name'] ?? '' );
		if ( '' === $flyer_name ) {
			return new \WP_Error( 'upload_failed', __( 'The flyer upload is missing a file name.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$tmp_path = (string) $flyer['tmp_name'];
		$restored = class_exists( \Extrachill_Events_Held_Flyer::class ) && \Extrachill_Events_Held_Flyer::is_restored( $tmp_path );
		if ( $restored ) {
			// Already validated and restored from a consumed hold. Do not put it in public uploads.
			$upload = array( 'file' => $tmp_path );
		} else {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$upload = wp_handle_upload( $flyer, array( 'test_form' => false ) );
			if ( isset( $upload['error'] ) ) {
				return new \WP_Error( 'upload_failed', $upload['error'], array( 'status' => 400 ) );
			}
		}

		$storage = new \DataMachine\Core\FilesRepository\FileStorage();
		$stored  = $storage->store_file(
			$upload['file'],
			$flyer_name,
			array(
				'pipeline_id' => $pipeline_id,
				'flow_id'     => $flow_id,
			)
		);

		if ( ! $restored && file_exists( $upload['file'] ) ) {
			wp_delete_file( $upload['file'] );
		}

		if ( ! $stored ) {
			return new \WP_Error( 'storage_failed', __( 'Could not save the flyer.', 'extrachill-events' ), array( 'status' => 500 ) );
		}

		$file_info = wp_check_filetype( $flyer_name );

		return array(
			'filename'    => sanitize_file_name( $flyer_name ),
			'stored_path' => $stored,
			'mime_type'   => $file_info['type'] ? $file_info['type'] : 'application/octet-stream',
		);
	}

	/**
	 * Build an ephemeral workflow for event submission.
	 *
	 * Step shape follows Data Machine's `WorkflowSpecValidator` contract:
	 * `step_type` (not `type`), plural `handler_slugs`/`handler_configs`
	 * keyed by handler slug (not the singular `handler_slug`/`handler_config`
	 * legacy fields, which the validator rejects), and the `upsert` step
	 * type (renamed from `update` — see issue #211, which made the same fix
	 * for tour imports). See issue #912.
	 *
	 * @param array      $submission    Submission data.
	 * @param array|null $stored_flyer  Stored flyer data.
	 * @return array Workflow config for DM execute endpoint.
	 */
	private function buildWorkflow( array $submission, ?array $stored_flyer ): array {
		$steps = array();

		$handler_config = array(
			'title'      => $submission['event_title'],
			'startDate'  => $submission['event_date'],
			'startTime'  => $submission['event_time'],
			'venue_name' => $submission['venue_name'],
			'venue_city' => $submission['event_city'],
			'performer'  => $submission['event_lineup'],
			'ticketUrl'  => $submission['event_link'],
		);

		if ( $stored_flyer ) {
			$steps[] = array(
				'step_type'       => 'event_import',
				'handler_slugs'   => array( 'event_flyer' ),
				'handler_configs' => array( 'event_flyer' => $handler_config ),
			);
		}

		$default_prompt = 'You are processing an event submission. '
			. 'Use the upsert_event tool to create the event with the details provided. '
			. 'Do NOT ask for more information — use exactly what is given. '
			. 'Do not guess a state or coordinates from a city name alone. '
			. 'Put only the city name in venueCity; a country named with it goes in venueCountry. '
			. 'If the submission and any attached flyer do not provide a city, leave venueCity blank. Do not put a state in venueCity.';

		$user_message = "Create this event using the upsert_event tool:\n\n";
		if ( '' === (string) $submission['event_title'] || '' === (string) $submission['event_date'] ) {
			// Flyer-only (#986): the flyer packet carries what's missing.
			$user_message .= "The submitter attached a flyer. Read any detail not listed below (title, date, venue, lineup, times) from the flyer.\n\n";
		}
		if ( '' !== (string) $submission['event_title'] ) {
			$user_message .= "Title: {$submission['event_title']}\n";
		}
		if ( '' !== (string) $submission['event_date'] ) {
			$user_message .= "Date: {$submission['event_date']}\n";
		}

		if ( ! empty( $submission['event_time'] ) ) {
			$user_message .= "Show time (start): {$submission['event_time']}\n";
		}
		if ( ! empty( $submission['venue_name'] ) ) {
			$user_message .= "Venue: {$submission['venue_name']}\n";
		}
		if ( ! empty( $submission['venue_address'] ) ) {
			$user_message .= "Venue address: {$submission['venue_address']}\n";
		}
		if ( ! empty( $submission['event_city'] ) ) {
			$user_message .= "City: {$submission['event_city']}\n";
		}
		if ( ! empty( $submission['venue_state'] ) ) {
			$user_message .= "State: {$submission['venue_state']}\n";
		}
		$country = self::normalizeVenueCountry( (string) ( $submission['venue_country'] ?? '' ) );
		if ( '' !== $country ) {
			$user_message .= "Country: {$country}\n";
		}
		if ( ! empty( $submission['organizer'] ) ) {
			$user_message .= "Organizer: {$submission['organizer']}\n";
		}
		if ( ! empty( $submission['organizer_presented'] ) ) {
			$user_message .= "Organizer-presented event: leave performer and artist empty; do not infer a lineup.\n";
		} elseif ( ! empty( $submission['event_lineup'] ) ) {
			$user_message .= "Lineup: {$submission['event_lineup']}\n";
		}
		if ( ! empty( $submission['event_link'] ) ) {
			$user_message .= "Ticket/Info URL: {$submission['event_link']}\n";
		}
		if ( ! empty( $submission['notes'] ) ) {
			$user_message .= "Notes: {$submission['notes']}\n";
		}

		$steps[] = array(
			'step_type'     => 'ai',
			'system_prompt' => $default_prompt,
			'user_message'  => $user_message,
			'enabled_tools' => array( 'upsert_event' ),
		);

		$upsert_config = array(
			'post_status'    => $this->submissionPostStatus( (int) $submission['user_id'], ! empty( $submission['authenticated'] ) ),
			'include_images' => ! empty( $stored_flyer ),
		);
		if ( ! empty( $submission['organizer_presented'] ) ) {
			$upsert_config['taxonomy_artist_selection'] = 'skip';
		}
		$steps[] = array(
			'step_type'       => 'upsert',
			'handler_slugs'   => array( 'upsert_event' ),
			'handler_configs' => array( 'upsert_event' => $upsert_config ),
		);

		return array( 'steps' => $steps );
	}

	/** Choose publication status using authenticated account trust signals. */
	private function submissionPostStatus( int $user_id, bool $authenticated ): string {
		return SubmissionTrustPolicy::trusts( $user_id, $authenticated ) ? 'publish' : 'pending';
	}

	/**
	 * Send confirmation email to the person who submitted the event.
	 *
	 * Routes through `ec_send_email()` (the extrachill-multisite helper that
	 * wraps `datamachine/send-email`) when available, with a graceful
	 * fallback to `wp_get_ability('datamachine/send-email')` for load-order
	 * edge cases. Uses the `extrachill/branded` template — submitters get
	 * the full EC visual identity.
	 *
	 * @param array  $submission Submission data.
	 * @param string $account_claim Optional one-time claim/set-password URL for
	 *              anonymous submitters whose account was resolved or created.
	 *              Empty for logged-in submitters (no claim section rendered).
	 */
	private function notifySubmitter( array $submission, string $account_claim = '' ): void {
		$to = $submission['contact_email'] ?? '';
		if ( empty( $to ) || ! is_email( $to ) ) {
			return;
		}

		$site_name     = get_bloginfo( 'name' );
		$event_title   = self::displayTitle( $submission );
		$event_date    = self::displayDate( $submission );
		$venue_display = '' !== ( $submission['venue_name'] ?? '' )
			? (string) $submission['venue_name']
			: __( 'Not specified', 'extrachill-events' );

		$subject = sprintf(
			/* translators: 1: site name, 2: event title. */
			__( '[%1$s] Event Submission Received: %2$s', 'extrachill-events' ),
			$site_name,
			$event_title
		);

		$preheader = sprintf(
			/* translators: %s: event title. */
			__( 'We received your submission for %s. It is in the review queue now.', 'extrachill-events' ),
			$event_title
		);

		$body_html  = '<p>' . esc_html__( 'Thanks for submitting your event!', 'extrachill-events' ) . '</p>';
		$body_html .= '<p>' . sprintf(
			/* translators: 1: event title, 2: event date, 3: venue name. */
			esc_html__( 'Event: %1$s', 'extrachill-events' ),
			'<strong>' . esc_html( $event_title ) . '</strong>'
		) . '<br>';
		$body_html .= sprintf(
			/* translators: %s: event date. */
			esc_html__( 'Date: %s', 'extrachill-events' ),
			esc_html( $event_date )
		) . '<br>';
		$body_html .= sprintf(
			/* translators: %s: venue name or "Not specified". */
			esc_html__( 'Venue: %s', 'extrachill-events' ),
			esc_html( $venue_display )
		) . '</p>';
		$body_html .= '<p>' . esc_html__( "We're processing your submission now. You'll receive another email once it's been reviewed.", 'extrachill-events' ) . '</p>';

		// Claim-account section for anonymous submitters. Wording is identical
		// whether the account was just created or already existed — a new user
		// sets their password; an existing user can reset theirs or ignore the
		// link — so there is NO account-enumeration leak (issue #207 Phase 1).
		if ( ! empty( $account_claim ) ) {
			$community_url = ec_get_site_url( 'community' );
			$body_html    .= '<hr>';
			$body_html    .= '<p>' . esc_html__( 'Your submission is credited to your Extra Chill account, so you get the credit when it goes live.', 'extrachill-events' ) . '</p>';
			$body_html    .= '<p>' . sprintf(
				/* translators: %s: community site URL. */
				esc_html__( 'Set or reset your password to log in and manage your events: %s', 'extrachill-events' ),
				'<a href="' . esc_url( $account_claim ) . '">' . esc_html__( 'Set my password', 'extrachill-events' ) . '</a>'
			) . '</p>';
			if ( $community_url ) {
				$body_html .= '<p>' . sprintf(
					/* translators: %s: community site URL. */
					esc_html__( 'Once set up, you can join the community at %s.', 'extrachill-events' ),
					'<a href="' . esc_url( $community_url ) . '">' . esc_html( $community_url ) . '</a>'
				) . '</p>';
			}
		}

		$context = array(
			'subject_html'   => esc_html( $subject ),
			'preheader'      => $preheader,
			'recipient_name' => (string) ( $submission['contact_name'] ?? '' ),
			'body_html'      => $body_html,
		);

		$this->dispatchEmail(
			array(
				'to'       => $to,
				'subject'  => $subject,
				'template' => 'extrachill/branded',
				'context'  => $context,
			),
			'submitter'
		);
	}

	/**
	 * Dispatch an outgoing notification through the EC mail layer.
	 *
	 * Uses `ec_send_email()`, which sends as the system (extrachill-network#318),
	 * so the anonymous submitter's request context does not matter. Failures are
	 * logged (never thrown) so a transient send error does not break submission.
	 *
	 * @param array  $args  Arguments forwarded to the ability.
	 * @param string $audience Tag used in log context ("submitter" | "admin").
	 * @return bool Whether the email was sent.
	 */
	public static function dispatchEmail( array $args, string $audience ): bool {
		// The workflow job already exists when this runs. A notification
		// failure in any lower layer must never turn an accepted submission
		// into an error for the visitor (extrachill-network#316).
		try {
			$result = ec_send_email( $args );
		} catch ( \Throwable $e ) {
			$result = array(
				'success' => false,
				'error'   => get_class( $e ) . ': ' . $e->getMessage(),
			);
		}

		$sent = (bool) ( $result['success'] ?? false );

		if ( ! $sent ) {
			do_action(
				'datamachine_log',
				'warning',
				sprintf( 'EventSubmission: %s notification failed to send', $audience ),
				array(
					'audience' => $audience,
					'to'       => $args['to'] ?? '',
					'subject'  => $args['subject'] ?? '',
					'result'   => $result,
				)
			);
		}

		return $sent;
	}
}
