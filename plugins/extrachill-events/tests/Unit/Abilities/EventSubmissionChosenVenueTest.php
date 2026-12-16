<?php
/**
 * Tests for the submission form's chosen venue (issue #965).
 *
 * A submitter typed "Recoery Room Tavern" into the free-text venue field,
 * and the upsert created a new venue term for the typo. The form now
 * suggests existing venues and submits the chosen term's ID. The ability
 * validates it, uses the venue's canonical name, and hands the ID to Data
 * Machine Events' upsert, which assigns that term directly.
 *
 * Runs in its own host suite (phpunit-submission-venue-unit.xml.dist):
 * the get_term()/get_term_meta() doubles here would collide with the
 * file-level doubles other Abilities tests declare in the shared suite.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- Isolated unit fixture intentionally mixes namespaced test doubles.

namespace DataMachine\Abilities {

	if ( ! class_exists( __NAMESPACE__ . '\\PermissionHelper' ) ) {
		class PermissionHelper {
			public static function run_as_authenticated( callable $callback, int $acting_user_id = 0 ) {
				unset( $acting_user_id );
				return $callback();
			}
		}
	}
}

namespace DataMachineEvents\Core {

	if ( ! class_exists( VenueTimezoneResolver::class ) ) {
		class VenueTimezoneResolver {
			public static function normalizeCountry( string $country ): string {
				$country = strtolower( trim( $country ) );
				$aliases = array(
					'australia'      => 'AU',
					'france'         => 'FR',
					'united kingdom' => 'GB',
					'uk'             => 'GB',
					'united states'  => 'US',
					'usa'            => 'US',
					'u.s.'           => 'US',
				);
				return $aliases[ $country ] ?? ( 2 === strlen( $country ) && ctype_alpha( $country ) ? strtoupper( $country ) : '' );
			}

			public static function normalizeUsState( string $state ): string {
				return match ( strtolower( trim( $state ) ) ) {
					'texas', 'tx' => 'TX',
					'south carolina', 'sc' => 'SC',
					default => '',
				};
			}
		}
	}

	// Mirrors Data Machine Events' Venue_Taxonomy::extract_address_from_name()
	// (the public parser the submission ability delegates to, #2494).
	if ( ! class_exists( __NAMESPACE__ . '\\Venue_Taxonomy' ) ) {
		class Venue_Taxonomy {
			private const STATES = array( 'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY' );

			public static function address_has_street_component( string $address ): bool {
				return 1 === preg_match( '/^\d+\s.*\b(?:st|blvd|ave|rd)\b/i', $address );
			}

			public static function extract_address_from_name( string $venue_name ): array {
				if ( false === strpos( $venue_name, ',' ) ) {
					return array();
				}
				$segments = array_values( array_filter( array_map( 'trim', explode( ',', $venue_name ) ), static fn( $segment ) => '' !== $segment ) );
				if ( count( $segments ) < 2 ) {
					return array();
				}
				$last = end( $segments );
				if ( ! preg_match( '/^(?<city>.*?)\s*\b(?<state>[A-Z]{2})\s*(?<zip>\d{5}(?:-\d{4})?)?$/', strtoupper( $last ), $tail ) ) {
					return array();
				}
				if ( ! in_array( $tail['state'], self::STATES, true ) ) {
					return array();
				}
				$name         = array_shift( $segments );
				$address_tail = $segments;
				array_pop( $address_tail );
				$city_in_last = trim( mb_substr( $last, 0, mb_strlen( trim( $tail['city'] ) ) ) );
				if ( '' !== $city_in_last ) {
					$city = $city_in_last;
				} else {
					$city = ! empty( $address_tail ) ? array_pop( $address_tail ) : '';
				}
				return array(
					'name'    => $name,
					'address' => implode( ', ', $address_tail ),
					'city'    => $city,
					'state'   => $tail['state'],
					'zip'     => $tail['zip'] ?? '',
				);
			}
		}
	}
}

namespace {

	if ( ! function_exists( 'remove_accents' ) ) {
		function remove_accents( string $text ): string {
			return strtr( $text, array( 'Î' => 'I' ) );
		}
	}

	if ( ! class_exists( 'WP_Term' ) ) {
		class WP_Term {
			public int $term_id;
			public string $name;
			public string $taxonomy;

			public function __construct( int $term_id, string $name, string $taxonomy ) {
				$this->term_id  = $term_id;
				$this->name     = $name;
				$this->taxonomy = $taxonomy;
			}
		}
	}

	if ( ! function_exists( 'get_term' ) ) {
		function get_term( $term_id, $taxonomy = '' ) {
			$term = $GLOBALS['ec_test_terms'][ (int) $term_id ] ?? null;
			if ( ! $term instanceof WP_Term || ( '' !== $taxonomy && $term->taxonomy !== $taxonomy ) ) {
				return null;
			}
			return $term;
		}
	}

	if ( ! function_exists( 'get_term_meta' ) ) {
		function get_term_meta( $term_id, $key, $single = false ) {
			unset( $single );
			return $GLOBALS['ec_test_term_meta'][ (int) $term_id ][ $key ] ?? '';
		}
	}

	// Data Machine's system agent resolver, which owns the workflow.
	if ( ! function_exists( 'datamachine_resolve_system_agent_context' ) ) {
		function datamachine_resolve_system_agent_context() {
			return $GLOBALS['ec_test_system_agent'] ?? array(
				'agent_id' => 0,
				'user_id'  => 0,
			);
		}
	}

	// '' sends notifyAdmin() down its early-return branch.
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $option, $default_value = false ) {
			unset( $option, $default_value );
			return '';
		}
	}
}

namespace ExtraChillEvents\Tests\Unit\Abilities {

	use ExtraChillEvents\Abilities\EventSubmissionAbilities;
	use ExtraChillEvents\Abilities\EventSubmissionSource;
	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use WP_Term;

	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionAbilities.php';

	final class StubExecuteWorkflowAbilityForChosenVenueTest {
		/** @var array[] Every execute() call's args, in order. */
		public array $calls = array();

		public function execute( array $args ) {
			$this->calls[] = $args;
			return array( 'job_id' => 965 );
		}
	}

	final class EventSubmissionChosenVenueTest extends TestCase {

		private const VENUE_ID = 104506;

		private StubExecuteWorkflowAbilityForChosenVenueTest $stub_ability;

		protected function setUp(): void {
			parent::setUp();

			$this->stub_ability = new StubExecuteWorkflowAbilityForChosenVenueTest();

			$GLOBALS['ec_test_ability_resolver'] = function ( $name ) {
				return 'datamachine/execute-workflow' === $name ? $this->stub_ability : null;
			};
			$GLOBALS['ec_test_filters']          = array();
			$GLOBALS['ec_test_system_agent']     = array(
				'agent_id' => 6,
				'user_id'  => 1,
			);
			$GLOBALS['ec_test_terms']            = array(
				self::VENUE_ID => new WP_Term( self::VENUE_ID, 'Recovery Room Tavern', 'venue' ),
				777            => new WP_Term( 777, 'Some Promoter', 'promoter' ),
			);
			$GLOBALS['ec_test_term_meta']        = array(
				self::VENUE_ID => array( '_venue_city' => 'Charleston' ),
			);
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['ec_test_system_agent'],
				$GLOBALS['ec_test_ability_resolver'],
				$GLOBALS['ec_test_filters'],
				$GLOBALS['ec_test_terms'],
				$GLOBALS['ec_test_term_meta']
			);
			parent::tearDown();
		}

		private function submission( array $overrides = array() ): array {
			return array_merge(
				array(
					'user_id'       => 0,
					'contact_name'  => 'Anonymous Submitter',
					'contact_email' => '',
					'event_title'   => 'Nightmare On King St',
					'event_date'    => '2026-10-18',
					'event_time'    => '21:00',
					'venue_name'    => 'Recoery Room Tavern',
					'event_city'    => '',
					'event_lineup'  => 'Wolfgang Zimmerman',
					'event_link'    => '',
					'notes'         => '',
				),
				$overrides
			);
		}

		private function invoke( string $method, ...$args ) {
			$reflection = new ReflectionClass( EventSubmissionAbilities::class );
			$instance   = $reflection->newInstanceWithoutConstructor();
			$callable   = $reflection->getMethod( $method );
			$callable->setAccessible( true );

			return $callable->invoke( $instance, ...$args );
		}

		/** Apply a venue pick, then run the workflow; returns the execute() args. */
		private function submit_with_venue( array $submission, int $venue_term_id ): array {
			$submission = $this->invoke( 'applyChosenVenue', $submission, $venue_term_id );
			$result     = $this->invoke( 'executeDirect', $submission, null, '' );

			$this->assertIsArray( $result );
			$this->assertSame( 965, $result['job_id'] );

			return end( $this->stub_ability->calls );
		}

		private static function ai_message( array $call ): string {
			foreach ( $call['workflow']['steps'] as $step ) {
				if ( 'ai' === $step['step_type'] ) {
					return $step['user_message'];
				}
			}
			return '';
		}

		/** The #965 scenario: a picked venue reaches the upsert as a term ID. */
		public function test_chosen_venue_is_handed_to_upsert_by_term_id(): void {
			$call = $this->submit_with_venue( $this->submission(), self::VENUE_ID );

			$this->assertSame( self::VENUE_ID, $call['initial_data']['venue_term_id'] );
			$this->assertSame( self::VENUE_ID, $call['initial_data']['submission']['venue_term_id'] );
		}

		public function test_chosen_venue_replaces_typed_name_and_fills_empty_city(): void {
			$call = $this->submit_with_venue( $this->submission(), self::VENUE_ID );

			$submission = $call['initial_data']['submission'];
			$this->assertSame( 'Recovery Room Tavern', $submission['venue_name'] );
			$this->assertSame( 'Charleston', $submission['event_city'] );

			$message = self::ai_message( $call );
			$this->assertStringContainsString( 'Venue: Recovery Room Tavern', $message );
			$this->assertStringNotContainsString( 'Recoery', $message );
		}

		public function test_chosen_venue_keeps_a_city_the_submitter_typed(): void {
			$call = $this->submit_with_venue( $this->submission( array( 'event_city' => 'Charleston, SC' ) ), self::VENUE_ID );

			$this->assertSame( 'Charleston, SC', $call['initial_data']['submission']['event_city'] );
		}

		/** A brand-new venue typed as free text still submits, by name. */
		public function test_free_text_venue_submits_by_name_without_term_id(): void {
			$call = $this->submit_with_venue( $this->submission( array( 'venue_name' => 'Brand New Room' ) ), 0 );

			$this->assertArrayNotHasKey( 'venue_term_id', $call['initial_data'] );
			$this->assertSame( 0, $call['initial_data']['submission']['venue_term_id'] );
			$this->assertSame( 'Brand New Room', $call['initial_data']['submission']['venue_name'] );
			$this->assertStringContainsString( 'Venue: Brand New Room', self::ai_message( $call ) );
		}

		public function test_unknown_venue_term_id_falls_back_to_typed_name(): void {
			$call = $this->submit_with_venue( $this->submission(), 999999 );

			$this->assertArrayNotHasKey( 'venue_term_id', $call['initial_data'] );
			$this->assertSame( 'Recoery Room Tavern', $call['initial_data']['submission']['venue_name'] );
		}

		public function test_term_from_another_taxonomy_is_not_accepted_as_a_venue(): void {
			$call = $this->submit_with_venue( $this->submission(), 777 );

			$this->assertArrayNotHasKey( 'venue_term_id', $call['initial_data'] );
			$this->assertSame( 'Recoery Room Tavern', $call['initial_data']['submission']['venue_name'] );
		}

		/** The form time is the show start, not doors (data-machine-events#922). */
		public function test_ai_message_labels_form_time_as_show_start(): void {
			$call = $this->submit_with_venue( $this->submission(), 0 );

			$this->assertStringContainsString( 'Show time (start): 21:00', self::ai_message( $call ) );
		}

		/**
		 * Mirror of Data Machine Events' EventTaxonomyAssigner::withUnverifiedLocationFields():
		 * a venue location value is source-verified only when it equals the
		 * engine's canonical key. Unverified fields are dropped from venue
		 * geography, which let a same-named venue in another city match by name.
		 */
		private static function unverified_location_fields( array $venue_metadata, array $engine ): array {
			$fields     = array(
				'city'  => 'venueCity',
				'state' => 'venueState',
			);
			$unverified = array();
			foreach ( $fields as $field => $engine_key ) {
				$value = trim( (string) ( $venue_metadata[ $field ] ?? '' ) );
				if ( '' !== $value && trim( (string) ( $engine[ $engine_key ] ?? '' ) ) !== $value ) {
					$unverified[] = $field;
				}
			}
			return $unverified;
		}

		/**
		 * The #2044 case: "Emmanuel Episcopal Church" in Baltimore matched the
		 * Athens, GA venue of the same name because the typed city never
		 * reached the engine, so the upsert's venueCity was unverified and
		 * venue resolution saw no geography. Seeding venue/venueCity keeps
		 * the city as verified evidence, so resolution takes the conflict path
		 * (new venue) instead of attaching to the other city's venue.
		 */
		public function test_typed_venue_and_city_are_seeded_as_engine_source_evidence(): void {
			$call = $this->submit_with_venue(
				$this->submission(
					array(
						'venue_name' => 'Emmanuel Episcopal Church',
						'event_city' => 'Baltimore',
					)
				),
				0
			);

			$initial_data = $call['initial_data'];
			$this->assertSame( 'Emmanuel Episcopal Church', $initial_data['venue'] );
			$this->assertSame( 'Baltimore', $initial_data['venueCity'] );
			$this->assertArrayNotHasKey( 'venue_term_id', $initial_data );

			// The AI upsert passes the city the submitter typed; it is now verified.
			$this->assertNotContains(
				'city',
				self::unverified_location_fields( array( 'city' => 'Baltimore' ), $initial_data )
			);
			// Before the fix (no engine venueCity) the same city was dropped.
			$this->assertContains(
				'city',
				self::unverified_location_fields( array( 'city' => 'Baltimore' ), array() )
			);
		}

		/** A city matching the existing venue's city is equally verified, so it still matches. */
		public function test_matching_city_is_seeded_so_existing_venue_still_matches(): void {
			$call = $this->submit_with_venue(
				$this->submission(
					array(
						'venue_name' => 'Emmanuel Episcopal Church',
						'event_city' => 'Athens',
					)
				),
				0
			);

			$this->assertSame( 'Athens', $call['initial_data']['venueCity'] );
			$this->assertSame(
				array(),
				self::unverified_location_fields( array( 'city' => 'Athens' ), $call['initial_data'] )
			);
		}

		public function test_empty_venue_fields_are_not_seeded(): void {
			$call = $this->submit_with_venue(
				$this->submission(
					array(
						'venue_name' => '',
						'event_city' => '',
					)
				),
				0
			);

			$this->assertArrayNotHasKey( 'venue', $call['initial_data'] );
			$this->assertArrayNotHasKey( 'venueCity', $call['initial_data'] );
		}

		public function test_typed_venue_without_city_seeds_only_the_venue(): void {
			$call = $this->submit_with_venue( $this->submission( array( 'venue_name' => 'Brand New Room' ) ), 0 );

			$this->assertSame( 'Brand New Room', $call['initial_data']['venue'] );
			$this->assertArrayNotHasKey( 'venueCity', $call['initial_data'] );
		}

		/** An explicit venue term is authoritative; no typed evidence is seeded. */
		public function test_chosen_venue_term_skips_venue_source_evidence(): void {
			$call = $this->submit_with_venue( $this->submission(), self::VENUE_ID );

			$this->assertSame( self::VENUE_ID, $call['initial_data']['venue_term_id'] );
			$this->assertArrayNotHasKey( 'venue', $call['initial_data'] );
			$this->assertArrayNotHasKey( 'venueCity', $call['initial_data'] );
		}

		/** The flyer path seeds the same evidence and its handler config carries venue_city. */
		public function test_flyer_submission_seeds_venue_evidence_and_handler_city(): void {
			$submission = $this->submission(
				array(
					'venue_name' => 'Emmanuel Episcopal Church',
					'event_city' => 'Baltimore',
				)
			);
			$workflow   = $this->invoke( 'buildWorkflow', $submission, array( 'stored_path' => '/dm-files/flyer.png' ) );
			$config     = $workflow['steps'][0]['handler_configs']['event_flyer'];

			$this->assertSame( 'Emmanuel Episcopal Church', $config['venue_name'] );
			$this->assertSame( 'Baltimore', $config['venue_city'] );
		}

		public function test_flyer_handler_config_gets_the_canonical_venue_name(): void {
			$submission = $this->invoke( 'applyChosenVenue', $this->submission(), self::VENUE_ID );
			$workflow   = $this->invoke( 'buildWorkflow', $submission, array( 'stored_path' => '/dm-files/flyer.png' ) );

			$this->assertSame( 'event_import', $workflow['steps'][0]['step_type'] );
			$this->assertSame( 'Recovery Room Tavern', $workflow['steps'][0]['handler_configs']['event_flyer']['venue_name'] );
		}
		/** Run the submission's venue pick and location split, then the workflow. */
		private function submit_typed( array $submission, int $venue_term_id = 0, array $source_events = array() ): array {
			$submission = $this->invoke( 'applyChosenVenue', $submission, $venue_term_id );
			$submission = EventSubmissionSource::applyEvents( $this->invoke( 'splitTypedVenueLocation', $submission ), $source_events );
			$result     = $this->invoke( 'executeDirect', $submission, null, '' );

			$this->assertIsArray( $result );

			return end( $this->stub_ability->calls );
		}

		/** The #2494 case: a full address typed as the venue no longer becomes the term name. */
		public function test_venue_address_blob_is_split_into_clean_name_and_evidence(): void {
			$call = $this->submit_typed(
				$this->submission(
					array(
						'venue_name' => 'Hyde Sunset, 8117 Sunset Blvd, Los Angeles, CA 90046',
						'event_city' => 'West Hollywood',
					)
				)
			);

			$submission = $call['initial_data']['submission'];
			$this->assertSame( 'Hyde Sunset', $submission['venue_name'] );
			$this->assertSame( '8117 Sunset Blvd', $submission['venue_address'] );
			$this->assertSame( 'West Hollywood', $submission['event_city'] );
			$this->assertSame( 'CA', $submission['venue_state'] );
			$this->assertSame( '90046', $submission['venue_zip'] );

			$initial_data = $call['initial_data'];
			$this->assertSame( 'Hyde Sunset', $initial_data['venue'] );
			$this->assertSame( '8117 Sunset Blvd', $initial_data['venueAddress'] );
			$this->assertSame( 'West Hollywood', $initial_data['venueCity'] );
			$this->assertSame( 'CA', $initial_data['venueState'] );
			$this->assertSame( '90046', $initial_data['venueZip'] );

			$message = self::ai_message( $call );
			$this->assertStringContainsString( "Venue: Hyde Sunset\n", $message );
			$this->assertStringContainsString( 'Venue address: 8117 Sunset Blvd', $message );
			$this->assertStringNotContainsString( 'Hyde Sunset, 8117', $message );
		}

		public function test_venue_address_blob_fills_an_empty_city(): void {
			$call = $this->submit_typed(
				$this->submission( array( 'venue_name' => 'Hyde Sunset, 8117 Sunset Blvd, Los Angeles, CA 90046' ) )
			);

			$this->assertSame( 'Los Angeles', $call['initial_data']['submission']['event_city'] );
			$this->assertSame( 'Los Angeles', $call['initial_data']['venueCity'] );
		}

		public function test_comma_venue_name_without_address_is_left_alone(): void {
			$call = $this->submit_typed( $this->submission( array( 'venue_name' => 'Bar, Restaurant & Grill' ) ) );

			$this->assertSame( 'Bar, Restaurant & Grill', $call['initial_data']['submission']['venue_name'] );
			$this->assertArrayNotHasKey( 'venueAddress', $call['initial_data'] );
			$this->assertArrayNotHasKey( 'venueState', $call['initial_data'] );
		}

		/** Submission 869340: a city typed as "City, ST" is split into city and state. */
		public function test_city_typed_with_state_is_split(): void {
			$call = $this->submit_typed(
				$this->submission(
					array(
						'venue_name' => 'The Echo',
						'event_city' => 'Los Angeles, CA 90026',
					)
				)
			);

			$this->assertSame( 'Los Angeles', $call['initial_data']['submission']['event_city'] );
			$this->assertSame( 'CA', $call['initial_data']['submission']['venue_state'] );
			$this->assertSame( 'Los Angeles', $call['initial_data']['venueCity'] );
			$this->assertSame( 'CA', $call['initial_data']['venueState'] );
			$this->assertSame( '90026', $call['initial_data']['venueZip'] );
			$this->assertArrayNotHasKey( 'venueAddress', $call['initial_data'] );
			$this->assertStringContainsString( "City: Los Angeles\nState: CA\n", self::ai_message( $call ) );
		}

		/** @dataProvider country_qualified_cities */
		public function test_country_qualified_city_seeds_location_and_currency( array $input, string $city, string $region, string $country, string $currency ): void {
			$call         = $this->submit_typed( $this->submission( $input ) );
			$initial_data = $call['initial_data'];
			$submission   = $initial_data['submission'];

			$this->assertSame( $city, $submission['event_city'] );
			$this->assertSame( $region, $submission['venue_state'] );
			$this->assertSame( $country, $submission['venue_country'] );
			$this->assertSame( $city, $initial_data['venueCity'] );
			$this->assertSame( $region, $initial_data['venueState'] );
			$this->assertSame( $country, $initial_data['venueCountry'] );
			$this->assertSame( $currency, $initial_data['priceCurrency'] );
			$this->assertStringContainsString( "City: {$city}\nState: {$region}\nCountry: {$country}\n", self::ai_message( $call ) );
		}

		public static function country_qualified_cities(): array {
			return array(
				'Australia'        => array( array( 'event_city' => 'Melbourne, Victoria, Australia' ), 'Melbourne', 'Victoria', 'AU', 'AUD' ),
				'matching state'   => array( array( 'event_city' => 'Melbourne, Victoria, Australia', 'venue_state' => 'Victoria' ), 'Melbourne', 'Victoria', 'AU', 'AUD' ),
				'matching country' => array( array( 'event_city' => 'London, England, United Kingdom', 'venue_country' => 'GB' ), 'London', 'England', 'GB', 'GBP' ),
				'UK'               => array( array( 'event_city' => 'London, England, UK' ), 'London', 'England', 'GB', 'GBP' ),
				'USA'              => array( array( 'event_city' => 'Austin, Texas, USA' ), 'Austin', 'Texas', 'US', 'USD' ),
				'US state code'    => array( array( 'event_city' => 'Austin, Texas, U.S.', 'venue_state' => 'TX' ), 'Austin', 'TX', 'US', 'USD' ),
				'accented region'  => array( array( 'event_city' => 'Paris, Île-de-France, France', 'venue_state' => 'ile-de-france' ), 'Paris', 'ile-de-france', 'FR', 'EUR' ),
				'Finland'          => array( array( 'event_city' => 'Helsinki, Uusimaa, Finland' ), 'Helsinki', 'Uusimaa', 'FI', 'EUR' ),
			);
		}

		/** @dataProvider ambiguous_cities */
		public function test_ambiguous_city_is_not_rewritten( array $input, string $country ): void {
			$call         = $this->submit_typed( $this->submission( $input ) );
			$initial_data = $call['initial_data'];
			$submission   = $initial_data['submission'];

			$this->assertSame( $input['event_city'], $submission['event_city'] );
			$this->assertSame( $input['venue_state'] ?? '', $submission['venue_state'] );
			$this->assertSame( $country, $submission['venue_country'] );
			if ( '' === $country ) {
				$this->assertArrayNotHasKey( 'venueCountry', $initial_data );
				$this->assertArrayNotHasKey( 'priceCurrency', $initial_data );
				$this->assertStringNotContainsString( 'Country:', self::ai_message( $call ) );
			}
		}

		public static function ambiguous_cities(): array {
			return array(
				'country conflict' => array( array( 'event_city' => 'Melbourne, Victoria, Australia', 'venue_country' => 'US' ), 'US' ),
				'region conflict'  => array( array( 'event_city' => 'Melbourne, Victoria, Australia', 'venue_state' => 'Queensland' ), 'AU' ),
				'no country'       => array( array( 'event_city' => 'Melbourne, Victoria' ), '' ),
				'bare ISO code'    => array( array( 'event_city' => 'Melbourne, AU' ), '' ),
				'non-US region'    => array( array( 'event_city' => 'Melbourne, Victoria, US' ), 'US' ),
				'extra locality'   => array( array( 'event_city' => 'Carlton, Melbourne, Victoria, Australia' ), 'AU' ),
			);
		}

		public function test_plain_us_city_and_zip_do_not_seed_country_or_currency(): void {
			foreach ( array( 'Charleston, SC' => '', 'Charleston, SC 29401' => '29401' ) as $city => $zip ) {
				$call         = $this->submit_typed( $this->submission( array( 'event_city' => $city ) ) );
				$initial_data = $call['initial_data'];

				$this->assertSame( 'Charleston', $initial_data['venueCity'] );
				$this->assertSame( 'SC', $initial_data['venueState'] );
				$this->assertSame( $zip, $initial_data['venueZip'] ?? '' );
				$this->assertSame( '', $initial_data['submission']['venue_country'] );
				$this->assertArrayNotHasKey( 'venueCountry', $initial_data );
				$this->assertArrayNotHasKey( 'priceCurrency', $initial_data );
			}
		}

		public function test_country_suffix_can_be_split_without_a_region(): void {
			$call         = $this->submit_typed( $this->submission( array( 'event_city' => 'Melbourne, Australia' ) ) );
			$initial_data = $call['initial_data'];

			$this->assertSame( 'Melbourne', $initial_data['venueCity'] );
			$this->assertArrayNotHasKey( 'venueState', $initial_data );
			$this->assertSame( 'AU', $initial_data['venueCountry'] );
			$this->assertSame( 'AUD', $initial_data['priceCurrency'] );
		}

		public function test_country_without_mapped_currency_does_not_seed_a_default(): void {
			$call = $this->submit_typed( $this->submission( array( 'event_city' => 'Reykjavik', 'venue_country' => 'IS' ) ) );

			$this->assertSame( 'IS', $call['initial_data']['venueCountry'] );
			$this->assertArrayNotHasKey( 'priceCurrency', $call['initial_data'] );
		}

		public function test_poppy_address_in_the_city_field_is_split_before_upsert(): void {
			$call = $this->submit_typed(
				$this->submission(
					array(
						'event_title' => '2 Chainz NYE',
						'venue_name'  => 'Poppy',
						'event_city'  => '755 N La Cienega Blvd, Los Angeles, CA 90069',
					)
				)
			);

			$this->assertSame( 'Poppy', $call['initial_data']['venue'] );
			$this->assertSame( '755 N La Cienega Blvd', $call['initial_data']['venueAddress'] );
			$this->assertSame( 'Los Angeles', $call['initial_data']['venueCity'] );
			$this->assertSame( 'CA', $call['initial_data']['venueState'] );
			$this->assertSame( '90069', $call['initial_data']['venueZip'] );
		}

		public function test_street_without_a_state_is_not_seeded_as_the_city(): void {
			$call = $this->submit_typed( $this->submission( array( 'event_city' => '755 N La Cienega Blvd' ) ) );

			$this->assertSame( '755 N La Cienega Blvd', $call['initial_data']['venueAddress'] );
			$this->assertArrayNotHasKey( 'venueCity', $call['initial_data'] );
		}

		public function test_ticket_listing_disambiguates_stateless_hollywood_before_upsert(): void {
			$submission = $this->submission(
				array(
					'event_title' => 'W Hollywood NYE',
					'event_date'  => '2026-12-31',
					'venue_name'  => 'W Hollywood',
					'event_city'  => 'Hollywood',
				)
			);
			$listing    = array(
				'title'        => 'W Hollywood NYE',
				'startDate'    => '2026-12-31',
				'venue'        => 'W Hollywood',
				'venueCity'    => 'Hollywood',
				'venueState'   => 'CA',
				'venueAddress' => '6250 Hollywood Blvd',
			);
			$other      = array_merge( $listing, array( 'venue' => 'Other venue', 'venueState' => 'FL' ) );
			$call       = $this->submit_typed( $submission, 0, array( $other, $listing ) );
			$this->assertSame( 'Hollywood', $call['initial_data']['venueCity'] );
			$this->assertSame( 'CA', $call['initial_data']['venueState'] );
			$this->assertSame( '6250 Hollywood Blvd', $call['initial_data']['venueAddress'] );

			$call = $this->submit_typed( $submission, 0, array( $other ) );
			$this->assertArrayNotHasKey( 'venueState', $call['initial_data'] );
		}

		public function test_presenter_and_placeholder_are_not_passed_to_upsert_as_artists(): void {
			$listing = array(
				'title'     => 'NYE Takeover',
				'startDate' => '2026-12-31',
				'venue'     => 'Minglewood Hall',
				'organizer' => 'Rising Frequency',
			);
			$listing['description'] = 'Featuring Earnest Artist, presented by Rising Frequency.';
			foreach ( array( 'Rising Frequency', 'Local DJs', 'Earnest Artist', 'Rising Frequency, Earnest Artist' ) as $lineup ) {
				$submission = $this->submission(
					array(
						'event_title'  => $listing['title'],
						'event_date'   => $listing['startDate'],
						'venue_name'   => $listing['venue'],
						'event_lineup' => $lineup,
					)
				);
				$call       = $this->submit_typed( $submission, 0, array( $listing ) );
				if ( str_contains( $lineup, 'Earnest Artist' ) ) {
					$this->assertSame( $lineup, $call['initial_data']['submission']['event_lineup'] );
					continue;
				}
				$this->assertSame( 'Rising Frequency', $call['initial_data']['organizer'] );
				$this->assertSame( '', $call['initial_data']['submission']['event_lineup'] );
				$this->assertSame( 'skip', $call['workflow']['steps'][1]['handler_configs']['upsert_event']['taxonomy_artist_selection'] );
				$this->assertStringNotContainsString( 'Lineup:', self::ai_message( $call ) );
			}
		}

		public function test_structured_performer_prevents_organizer_presented_reclassification(): void {
			$listing = array(
				'title'     => 'NYE Takeover',
				'startDate' => '2026-12-31',
				'venue'     => 'Minglewood Hall',
				'performer' => 'Earnest Artist',
				'organizer' => 'Rising Frequency',
			);
			$submission = $this->submission(
				array(
					'event_title'  => $listing['title'],
					'event_date'   => $listing['startDate'],
					'venue_name'   => $listing['venue'],
					'event_lineup' => 'Rising Frequency',
				)
			);
			$this->assertSame( $submission, EventSubmissionSource::applyEvents( $submission, array( $listing ) ) );
		}

		public function test_plain_city_is_unchanged(): void {
			$call = $this->submit_typed( $this->submission( array( 'event_city' => 'St. Louis' ) ) );

			$this->assertSame( 'St. Louis', $call['initial_data']['submission']['event_city'] );
			$this->assertArrayNotHasKey( 'venueState', $call['initial_data'] );
		}

		public function test_chosen_venue_term_skips_the_venue_split(): void {
			$call = $this->submit_typed(
				$this->submission( array( 'venue_name' => 'Hyde Sunset, 8117 Sunset Blvd, Los Angeles, CA 90046' ) ),
				self::VENUE_ID
			);

			$this->assertSame( 'Recovery Room Tavern', $call['initial_data']['submission']['venue_name'] );
			$this->assertSame( '', $call['initial_data']['submission']['venue_address'] );
			$this->assertArrayNotHasKey( 'venue', $call['initial_data'] );
		}
	}
}
