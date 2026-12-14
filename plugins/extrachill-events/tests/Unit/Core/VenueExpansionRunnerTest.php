<?php
/** Per-city venue expansion behavior tests. */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueDiscoveryAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\VenueExpansionRunner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/VenueExpansionRunner.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueDiscoveryAbilities.php';

class VenueExpansionRunnerTest extends TestCase {
	public function test_discovery_returns_the_matched_known_term_id(): void {
		$method = new \ReflectionMethod( VenueDiscoveryAbilities::class, 'findKnownVenueId' );
		$method->setAccessible( true );

		$this->assertSame( 55, $method->invoke( new VenueDiscoveryAbilities(), 'The Lizard Lounge Boston', array( 'lizard lounge' => 55 ) ) );
	}

	public function test_discovery_does_not_match_unrelated_venues_on_a_generic_word(): void {
		$method = new \ReflectionMethod( VenueDiscoveryAbilities::class, 'findKnownVenueId' );
		$method->setAccessible( true );

		$this->assertSame( 0, $method->invoke( new VenueDiscoveryAbilities(), 'Copper Blues Rock Pub & Kitchen', array( 'the rock' => 9770 ) ) );
	}

	public function test_custom_discovery_query_keeps_the_requested_city(): void {
		$method = new \ReflectionMethod( VenueDiscoveryAbilities::class, 'buildSearchQuery' );
		$method->setAccessible( true );

		$this->assertSame( 'live music venue in Phoenix, AZ', $method->invoke( new VenueDiscoveryAbilities(), 'Phoenix, AZ', 'live music venue' ) );
		$this->assertSame( 'jazz clubs in Phoenix', $method->invoke( new VenueDiscoveryAbilities(), 'Phoenix, AZ', 'jazz clubs in Phoenix' ) );
	}

	public function test_discovery_rejects_results_outside_the_requested_location(): void {
		$method = new \ReflectionMethod( VenueDiscoveryAbilities::class, 'matchesRequestedLocation' );
		$method->setAccessible( true );
		$ability = new VenueDiscoveryAbilities();

		$this->assertTrue(
			$method->invoke(
				$ability,
				'Phoenix, AZ',
				array(
					'city'  => 'Phoenix',
					'state' => 'AZ',
				)
			)
		);
		$this->assertFalse(
			$method->invoke(
				$ability,
				'Phoenix, AZ',
				array(
					'city'  => 'Houston',
					'state' => 'TX',
				)
			)
		);
		$this->assertFalse(
			$method->invoke(
				$ability,
				'Phoenix, AZ',
				array(
					'city'  => 'Phoenix',
					'state' => 'OR',
				)
			)
		);
	}

	public function test_existing_city_venue_flow_and_verdict_are_idempotent(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'          => 'Known',
					'website'       => 'https://known.test',
					'is_known'      => true,
					'known_term_id' => 55,
				),
				array(
					'name'    => 'Flow',
					'website' => 'https://flow.test',
				),
				array(
					'name'    => 'Resume',
					'website' => 'https://resume.test',
				),
				array(
					'name'    => 'Unsupported',
					'website' => 'https://unsupported.test',
				),
				array(
					'name'    => 'No Site',
					'website' => '',
				),
			)
		);
		$runner    = new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ]; },
			static function ( string $url ) {
				if ( 'https://resume.test' === $url ) {
					return array(
						'verdict'           => QualifyVerdict::QUALIFIED_STRUCTURED,
						'events_url'        => 'https://resume.test/events',
						'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
						'qualifier_version' => self::qualifierVersion(),
					);
				}
				if ( 'https://unsupported.test' === $url ) {
					return array(
						'verdict'           => QualifyVerdict::UNSUPPORTED_SOURCE,
						'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
						'qualifier_version' => self::qualifierVersion(),
					);
				}
				return null;
			},
			static function ( string $url ) {
				if ( 'https://known.test' === $url ) {
					return array( 'flow_id' => 76 );
				}
				if ( 'https://flow.test' === $url ) {
					return array( 'flow_id' => 77 );
				}
				return 'https://resume.test/events' === $url ? array( 'flow_id' => 78 ) : null;
			},
			static function () {
				return array( 'updated_fields' => array() );
			}
		);
		$report    = $runner->runCity(
			array(
				'city'                 => 'Austin, TX',
				'max_venues'           => 5,
				'qualification_budget' => 5,
				'skip_existing'        => false,
			)
		);

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 'existing', $report['pipeline']['status'] );
		$this->assertSame( 9, $report['pipeline']['id'] );
		$this->assertSame( 0, $calls['qualify'] );
		$this->assertSame( 0, $calls['add'] );
		$this->assertSame( 3, $report['counts']['skipped'] );
		$this->assertSame( 0, $report['counts']['added'] );
		$this->assertSame( 2, $report['counts']['rejected'] );
		$this->assertSame( 1, $report['rejection_reasons'][ QualifyVerdict::UNSUPPORTED_SOURCE ] );
		$this->assertSame( 1, $report['rejection_reasons']['no_website'] );
	}

	public function test_default_skip_existing_refills_city_cap_from_later_candidates(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array( 'name' => 'Known Current', 'website' => 'https://current.test', 'is_known' => true, 'known_term_id' => 55 ),
				array( 'name' => 'Existing Flow', 'website' => 'https://flow.test' ),
				array( 'name' => 'Events Flow', 'website' => 'https://calendar.test' ),
				array( 'name' => 'New Lead', 'website' => 'https://new.test' ),
			)
		);
		$report    = ( new VenueExpansionRunner(
			static fn( string $name ) => $abilities[ $name ],
			static function ( string $url ): ?array {
				$prior = match ( $url ) {
					'https://current.test'  => array( 'verdict' => QualifyVerdict::EXTRACTION_GAP ),
					'https://calendar.test' => array( 'verdict' => QualifyVerdict::QUALIFIED_STRUCTURED, 'events_url' => 'https://calendar.test/events' ),
					default                 => null,
				};
				return null === $prior ? null : $prior + array( 'qualified_at' => gmdate( 'Y-m-d H:i:s' ), 'qualifier_version' => self::qualifierVersion() );
			},
			static fn( string $url ): ?array => in_array( $url, array( 'https://flow.test', 'https://calendar.test/events' ), true ) ? array( 'flow_id' => 99 ) : null
		) )->runCity( array( 'city' => 'A', 'max_venues' => 1 ) );

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 3, $report['counts']['skipped'] );
		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 1, $report['counts']['added'] );
		$this->assertSame( array( 'New Lead' ), array_column( $report['venues'], 'name' ) );
	}

	public function test_known_venue_missing_website_is_enriched_and_qualified_without_duplicate_term(): void {
		$calls     = array();
		$metadata  = array();
		$term_id   = 0;
		$add_input = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'          => 'Known Room',
					'website'       => 'https://known-room.test',
					'address'       => '123 Main St',
					'city'          => 'Boston',
					'state'         => 'MA',
					'zip'           => '02118',
					'country'       => 'US',
					'latitude'      => 42.34,
					'longitude'     => -71.07,
					'is_known'      => true,
					'known_term_id' => 55,
				),
			)
		);
		$abilities['extrachill/add-venue'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$calls, &$add_input ) {
				++$calls['add'];
				$add_input = $input;
				return array(
					'flow_id'       => 42,
					'venue_term_id' => 55,
				);
			}
		);
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			},
			static function ( int $known_term_id, array $candidate ) use ( &$term_id, &$metadata ) {
				$term_id  = $known_term_id;
				$metadata = $candidate;
				return array( 'updated_fields' => array_keys( $candidate ) );
			}
		) )->runCity( array( 'city' => 'Boston, MA', 'qualification_budget' => 1 ) );

		$this->assertSame( 55, $term_id );
		$this->assertSame( 'https://known-room.test', $metadata['website'] );
		$this->assertSame( '42.34,-71.07', $metadata['coordinates'] );
		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 1, $calls['add'] );
		$this->assertSame( 55, $add_input['venue_term_id'] );
		$this->assertSame( 1, $report['counts']['enriched'] );
		$this->assertSame( 'known_qualified', $report['venues'][0]['status'] );
		$this->assertSame( 55, $report['venues'][0]['known_term_id'] );
	}

	public function test_known_venue_qualification_spends_the_existing_budget(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array( 'name' => 'One', 'website' => 'https://one.test', 'is_known' => true, 'known_term_id' => 1 ),
				array( 'name' => 'Two', 'website' => 'https://two.test', 'is_known' => true, 'known_term_id' => 2 ),
			)
		);
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			},
			static function () {
				return array( 'updated_fields' => array( 'website' ) );
			}
		) )->runCity( array( 'city' => 'A', 'max_venues' => 2, 'qualification_budget' => 1 ) );

		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 1, $report['rate']['qualification_used'] );
		$this->assertSame( 1, $report['rejection_reasons']['rate_budget_exhausted'] );
		$this->assertSame( 'known_enriched', $report['venues'][1]['status'] );
	}

	public function test_known_venue_with_fresh_verdict_skips_requalification(): void {
		$calls     = array();
		$abilities = $this->abilities( $calls, array( array( 'name' => 'Current', 'website' => 'https://current.test', 'is_known' => true, 'known_term_id' => 8 ) ) );
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return array(
					'verdict'           => QualifyVerdict::EXTRACTION_GAP,
					'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
					'qualifier_version' => self::qualifierVersion(),
				);
			},
			static function () {
				return null;
			},
			static function () {
				return array( 'updated_fields' => array() );
			}
		) )->runCity( array( 'city' => 'A', 'qualification_budget' => 1 ) );

		$this->assertSame( 0, $calls['qualify'] );
		$this->assertSame( 0, $report['rate']['qualification_used'] );
		$this->assertSame( 1, $report['counts']['skipped'] );
		$this->assertSame( array(), $report['venues'] );
	}

	public function test_known_venue_with_existing_flow_is_skipped_after_fill_empty_enrichment(): void {
		$calls     = array();
		$abilities = $this->abilities( $calls, array( array( 'name' => 'Covered', 'website' => 'https://covered.test', 'is_known' => true, 'known_term_id' => 9 ) ) );
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return array( 'flow_id' => 99 );
			},
			static function () {
				return array( 'updated_fields' => array() );
			}
		) )->runCity( array( 'city' => 'A', 'qualification_budget' => 1, 'skip_existing' => false ) );

		$this->assertSame( 0, $calls['qualify'] );
		$this->assertSame( 0, $calls['add'] );
		$this->assertSame( 'known_skipped_current', $report['venues'][0]['status'] );
		$this->assertSame( 'existing_flow', $report['venues'][0]['current_reason'] );
		$this->assertSame( 99, $report['venues'][0]['flow_id'] );
	}

	public function test_partial_failure_can_resume_from_persisted_verdict(): void {
		$calls                                 = array();
		$abilities                             = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'Retry',
					'website' => 'https://retry.test',
				),
			)
		);
		$abilities['extrachill/qualify-venue'] = new VenueExpansionFakeAbility(
			static function () use ( &$calls ) {
				++$calls['qualify'];
				return new \WP_Error( 'http_timeout', 'Timed out.' );
			}
		);
		$first                                 = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null; }
		) )
			->runCity(
				array(
					'city'                 => 'A',
					'qualification_budget' => 1,
				)
			);
		$this->assertTrue( $first['retryable_failure'] );

		$resumed = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ]; },
			static function () {
				return array(
					'verdict'           => QualifyVerdict::QUALIFIED_STRUCTURED,
					'events_url'        => 'https://retry.test/events',
					'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
					'qualifier_version' => self::qualifierVersion(),
				); },
			static function () {
				return null; }
		) )->runCity(
			array(
				'city'                 => 'A',
				'qualification_budget' => 1,
			)
		);
		$this->assertSame( 'completed', $resumed['status'] );
		$this->assertSame( 1, $resumed['counts']['added'] );
		$this->assertSame( 1, $calls['qualify'], 'Resume must reuse the persisted verdict instead of spending another qualification operation.' );
	}

	public function test_rate_exhaustion_stops_qualification_without_creating_flow(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'One',
					'website' => 'https://one.test',
				),
				array(
					'name'    => 'Two',
					'website' => 'https://two.test',
				),
			)
		);
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null; }
		) )
			->runCity(
				array(
					'city'                 => 'A',
					'max_venues'           => 2,
					'qualification_budget' => 1,
				)
			);
		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 1, $calls['add'] );
		$this->assertSame( 1, $report['rejection_reasons']['rate_budget_exhausted'] );
		$this->assertSame( 1, $report['rate']['qualification_used'] );
	}

	public function test_stale_verdict_is_requalified_before_flow_creation(): void {
		$calls     = array();
		$abilities = $this->abilities( $calls, array( array( 'name' => 'Stale', 'website' => 'https://stale.test' ) ) );
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return array(
					'verdict'           => QualifyVerdict::QUALIFIED_STRUCTURED,
					'events_url'        => 'https://stale.test/old-events',
					'qualified_at'      => gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ),
					'qualifier_version' => self::qualifierVersion(),
				);
			},
			static function () {
				return null;
			}
		) )->runCity( array( 'city' => 'A', 'max_verdict_age_days' => 30 ) );

		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 1, $report['counts']['added'] );
	}

	public function test_add_venue_conflict_is_an_idempotent_rerun_skip(): void {
		$calls     = array();
		$abilities = $this->abilities( $calls, array( array( 'name' => 'Existing', 'website' => 'https://existing.test' ) ) );
		$abilities['extrachill/add-venue'] = new VenueExpansionFakeAbility(
			static function () use ( &$calls ) {
				++$calls['add'];
				return new \WP_Error( 'venue_exists', 'Exists.', array( 'flow_id' => 81 ) );
			}
		);
		$report = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return array(
					'verdict'           => QualifyVerdict::QUALIFIED_STRUCTURED,
					'events_url'        => 'https://existing.test/events',
					'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
					'qualifier_version' => self::qualifierVersion(),
				);
			},
			static function () {
				return null;
			}
		) )->runCity( array( 'city' => 'A' ) );

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 0, $report['counts']['added'] );
		$this->assertSame( 1, $report['counts']['skipped'] );
		$this->assertSame( 81, $report['venues'][0]['flow_id'] );
	}

	public function test_duplicate_candidate_url_is_skipped_after_same_run_creation(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array( 'name' => 'First Name', 'website' => 'https://duplicate.test' ),
				array( 'name' => 'Second Name', 'website' => 'https://duplicate.test' ),
			)
		);
		$report = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			}
		) )->runCity( array( 'city' => 'A', 'qualification_budget' => 2 ) );

		$this->assertSame( 1, $calls['add'] );
		$this->assertSame( 1, $report['counts']['added'] );
		$this->assertSame( 1, $report['counts']['skipped'] );
	}

	/** @dataProvider rejectedVerdicts */
	public function test_rejection_classes_never_create_flows( string $verdict ): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'Reject',
					'website' => 'https://reject.test',
				),
			)
		);
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ]; },
			static function () use ( $verdict ) {
				return array(
					'verdict'           => $verdict,
					'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
					'qualifier_version' => self::qualifierVersion(),
				); },
			static function () {
				return null; }
		) )->runCity( array( 'city' => 'A', 'skip_existing' => false ) );
		$this->assertSame( 0, $calls['add'] );
		$this->assertSame( 1, $report['rejection_reasons'][ $verdict ] );
	}

	public function rejectedVerdicts(): array {
		return array(
			'flyer only'  => array( QualifyVerdict::QUALIFIED_FOR_FLYER ),
			'unsupported' => array( QualifyVerdict::UNSUPPORTED_SOURCE ),
			'no evidence' => array( QualifyVerdict::EXTRACTION_GAP ),
			'covered'     => array( QualifyVerdict::COVERED_ELSEWHERE ),
		);
	}

	public function test_country_and_radius_match_add_city_contract(): void {
		$city_input = array();
		$calls      = array();
		$abilities  = $this->abilities( $calls, array() );
		$abilities['extrachill/add-city'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$city_input ) {
				$city_input = $input;
				return array( 'pipeline_id' => 12 );
			}
		);
		( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			}
		) )->runCity( array( 'city' => 'Berlin', 'country' => 'IN', 'radius' => 75 ) );

		$this->assertSame( 'Berlin, IN', $city_input['city'] );
		$this->assertSame( '75', $city_input['radius'] );
	}

	public function test_query_preset_and_budget_reach_discovery_and_room_size_is_reported(): void {
		$calls     = array();
		$discovery = array();
		$abilities = $this->abilities( $calls, array() );
		$abilities['extrachill/discover-venues'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$discovery ) {
				$discovery = $input;
				return array(
					'requests' => 7,
					'queries'  => array( 'jazz clubs in Leeds, GB', 'live music bar in Leeds, GB' ),
					'venues'   => array(
						array(
							'name'      => 'First Direct Arena',
							'website'   => '',
							'room_size' => 'large',
						),
						array(
							'name'      => 'Hyde Park Book Club',
							'website'   => '',
							'room_size' => 'small',
						),
						array(
							'name'    => 'Brudenell Social Club',
							'website' => '',
						),
					),
				);
			}
		);
		$report = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			}
		) )->runCity(
			array(
				'city'                   => 'Leeds',
				'country'                => 'GB',
				'query'                  => 'jazz clubs',
				'preset'                 => 'small-room',
				'max_discovery_requests' => 15,
			)
		);

		$this->assertSame( 'Leeds', $discovery['city'] );
		$this->assertSame( 'jazz clubs', $discovery['query'] );
		$this->assertSame( 'small-room', $discovery['preset'] );
		$this->assertSame( 'Leeds, GB', $discovery['location'] );
		$this->assertSame( 15, $discovery['max_requests'] );
		$this->assertSame( 7, $report['rate']['discovery_requests'] );
		$this->assertSame( 3, $report['counts']['discovered'], 'Room size never filters candidates.' );
		$this->assertSame( array( 'large', 'small', 'unknown' ), array_column( $report['venues'], 'room_size' ) );
		$this->assertSame( array( 'no_website', 'no_website', 'no_website' ), array_column( $report['venues'], 'verdict' ), 'Room size never changes verdicts.' );
	}

	public function test_small_town_radius_reaches_discovery_and_web_usage_is_reported(): void {
		$calls     = array();
		$discovery = array();
		$abilities = $this->abilities( $calls, array() );
		$abilities['extrachill/discover-venues'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$discovery ) {
				$discovery = $input;
				return array( 'web_search_requests' => 3, 'venues' => array() );
			}
		);
		$report = ( new VenueExpansionRunner( static fn( string $name ) => $abilities[ $name ] ) )->runCity(
			array( 'city' => 'Florence, SC', 'preset' => 'small-town', 'radius' => 10, 'max_discovery_requests' => 12 )
		);

		$this->assertSame( 'small-town', $discovery['preset'] );
		$this->assertSame( 10, $discovery['radius'] );
		$this->assertSame( 12, $discovery['max_requests'] );
		$this->assertSame( 3, $report['rate']['web_search_requests'] );
	}

	public function test_default_discovery_input_is_unchanged_without_query_or_preset(): void {
		$calls     = array();
		$discovery = array();
		$abilities = $this->abilities( $calls, array() );
		$abilities['extrachill/discover-venues'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$discovery ) {
				$discovery = $input;
				return array( 'venues' => array() );
			}
		);
		( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			}
		) )->runCity( array( 'city' => 'Austin, TX' ) );

		$this->assertSame(
			array(
				'city'          => 'Austin, TX',
				'query'         => 'music venues in Austin, TX',
				'include_known' => true,
			),
			$discovery
		);
	}

	/** A qualify run that reports a timeout gets a timeout row; the next venue still runs. */
	public function test_timed_out_venue_is_recorded_and_the_city_continues(): void {
		$calls                                 = array();
		$abilities                             = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'Rio Theatre',
					'website' => 'https://riotheatre.test',
				),
				array(
					'name'    => 'Next Room',
					'website' => 'https://next-room.test',
				),
			)
		);
		$abilities['extrachill/qualify-venue'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$calls ) {
				++$calls['qualify'];
				if ( 'https://riotheatre.test' === $input['url'] ) {
					return array(
						'verdict'   => QualifyVerdict::TIMEOUT,
						'timed_out' => true,
						'qualified' => false,
					);
				}
				return array(
					'verdict'    => QualifyVerdict::QUALIFIED_STRUCTURED,
					'events_url' => 'https://next-room.test/events',
				);
			}
		);
		$report                                = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			}
		) )->runCity(
			array(
				'city'                 => 'Santa Cruz, CA',
				'max_venues'           => 2,
				'qualification_budget' => 2,
			)
		);

		$this->assertSame( 'completed', $report['status'] );
		$this->assertArrayNotHasKey( 'retryable_failure', $report );
		$this->assertSame( 2, $calls['qualify'] );
		$this->assertSame( 'timeout', $report['venues'][0]['status'] );
		$this->assertSame( QualifyVerdict::TIMEOUT, $report['venues'][0]['verdict'] );
		$this->assertSame( 1, $report['rejection_reasons']['timeout'] );
		$this->assertSame( 1, $report['counts']['rejected'] );
		$this->assertSame( 'added', $report['venues'][1]['status'] );
		$this->assertSame( 1, $report['counts']['added'] );
	}

	/** The bounded per-venue cap reaches qualify-venue as an absolute deadline. */
	public function test_per_venue_deadline_is_propagated_into_qualify_input(): void {
		$calls                                 = array();
		$inputs                                = array();
		$abilities                             = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'One',
					'website' => 'https://one.test',
				),
			)
		);
		$abilities['extrachill/qualify-venue'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$inputs ) {
				$inputs[] = $input;
				return array( 'verdict' => QualifyVerdict::UNSUPPORTED_SOURCE );
			}
		);
		$runner                                = static function ( array $params ) use ( $abilities ) {
			return ( new VenueExpansionRunner(
				static function ( string $name ) use ( $abilities ) {
					return $abilities[ $name ];
				},
				static function () {
					return null;
				},
				static function () {
					return null;
				},
				null,
				static function (): float {
					return 5000.0;
				}
			) )->runCity( $params );
		};

		$base = array(
			'city'                 => 'A',
			'qualification_budget' => 1,
		);
		$runner( array_merge( $base, array( 'per_venue_timeout_seconds' => 45 ) ) );
		$runner( $base );
		$runner( array_merge( $base, array( 'per_venue_timeout_seconds' => 9999 ) ) );

		$this->assertSame( 5045.0, $inputs[0]['deadline'] );
		$this->assertSame( 45, $inputs[0]['timeout_seconds'] );
		$this->assertSame( 5000.0 + VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS, $inputs[1]['deadline'] );
		// Clamped to the default per-run budget so one venue never outlasts a run.
		$this->assertSame( VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS, $inputs[2]['timeout_seconds'] );
		$this->assertTrue( $inputs[0]['persist_verdict'] );
	}

	/** A timeout row is never a resumable checkpoint. */
	public function test_persisted_timeout_verdict_is_never_reused_as_a_checkpoint(): void {
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'Slow',
					'website' => 'https://slow.test',
				),
			)
		);
		$report    = ( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return array(
					'verdict'           => QualifyVerdict::TIMEOUT,
					'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
					'qualifier_version' => self::qualifierVersion(),
				);
			},
			static function () {
				return null;
			}
		) )->runCity(
			array(
				'city'                 => 'A',
				'qualification_budget' => 1,
			)
		);

		$this->assertSame( 1, $calls['qualify'] );
		$this->assertSame( 'added', $report['venues'][0]['status'] );
	}

	public function test_time_budget_returns_resumable_partial_report(): void {
		$calls  = array();
		$runner = $this->budgetRunner( $calls, 50 );
		$report = $runner->runCity(
			array(
				'city'                => 'Philadelphia, PA',
				'max_venues'          => 3,
				'time_budget_seconds' => 60,
			)
		);

		$this->assertSame( 'partial', $report['status'] );
		$this->assertArrayNotHasKey( 'retryable_failure', $report );
		$this->assertSame( 1, $calls['add_city'] );
		$this->assertSame( 1, $calls['discover'] );
		$this->assertSame( 2, $calls['qualify'] );
		$this->assertSame( 2, $report['counts']['added'] );
		$this->assertSame( 1, $report['remaining_venues'] );
		$this->assertSame( 60, $report['time_budget']['seconds'] );
		$this->assertSame( 2, $report['resume']['next_index'] );
		$this->assertCount( 3, $report['resume']['candidates'] );
		$this->assertCount( 2, $report['resume']['venues'] );
		$this->assertSame( 2, $report['resume']['rate']['qualification_used'] );
		$this->assertSame( 9, $report['resume']['pipeline']['id'] );
	}

	public function test_continuation_resumes_without_rediscovery_and_merges_counts(): void {
		$calls   = array();
		$errors  = array( array( 'code' => 'web_search_quota_exceeded', 'message' => 'Credits exhausted.' ) );
		$partial = $this->budgetRunner( $calls, 50, $errors )->runCity(
			array(
				'city'                => 'Philadelphia, PA',
				'preset'              => 'small-town',
				'max_venues'          => 3,
				'time_budget_seconds' => 60,
			)
		);

		$resume_calls = array();
		$report       = $this->budgetRunner( $resume_calls, 1 )->runCity(
			array(
				'city'                 => 'Philadelphia, PA',
				'max_venues'           => 3,
				'time_budget_seconds'  => 60,
				'resume'               => $partial['resume'],
				'continuation_attempt' => 1,
			)
		);

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 0, $resume_calls['add_city'] );
		$this->assertSame( 0, $resume_calls['discover'] );
		$this->assertSame( 1, $resume_calls['qualify'] );
		$this->assertSame( 3, $report['counts']['discovered'] );
		$this->assertSame( 3, $report['counts']['qualified'] );
		$this->assertSame( 3, $report['counts']['added'] );
		$this->assertSame( 3, $report['rate']['qualification_used'] );
		$this->assertSame( 1, $report['rate']['discovery_used'] );
		$this->assertSame( 'existing', $report['pipeline']['status'] );
		$this->assertSame( 1, $report['continuation_attempt'] );
		$this->assertSame( array( 'V0', 'V1', 'V2' ), array_column( $report['venues'], 'name' ) );
		$this->assertArrayNotHasKey( 'resume', $report );
		$this->assertSame( $errors, $report['web_search_errors'] );
		$this->assertSame( array( 'web_search_unavailable' ), $report['warnings'] );
	}

	public function test_time_budget_is_clamped(): void {
		$this->assertSame( VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS, VenueExpansionRunner::normalizeTimeBudget( null ) );
		$this->assertSame( VenueExpansionRunner::MIN_TIME_BUDGET_SECONDS, VenueExpansionRunner::normalizeTimeBudget( 1 ) );
		$this->assertSame( VenueExpansionRunner::MAX_TIME_BUDGET_SECONDS, VenueExpansionRunner::normalizeTimeBudget( 9999 ) );
	}

	/** Runner over three distinct venues; each qualification takes $step seconds of fake time. */
	private function budgetRunner( array &$calls, int $step, array $web_errors = array() ): VenueExpansionRunner {
		$calls     = array(
			'add_city' => 0,
			'discover' => 0,
			'qualify'  => 0,
			'add'      => 0,
		);
		$now       = 0;
		$abilities = array(
			'extrachill/add-city'        => new VenueExpansionFakeAbility(
				static function () use ( &$calls ) {
					++$calls['add_city'];
					return new \WP_Error( 'city_exists', 'Exists.', array( 'pipeline_id' => 9 ) );
				}
			),
			'extrachill/discover-venues' => new VenueExpansionFakeAbility(
				static function () use ( &$calls, $web_errors ) {
					++$calls['discover'];
					return array(
						'web_search_errors'      => $web_errors,
						'web_search_unavailable' => ! empty( $web_errors ),
						'venues'                 => array(
							array(
								'name'    => 'V0',
								'website' => 'https://v0.test',
							),
							array(
								'name'    => 'V1',
								'website' => 'https://v1.test',
							),
							array(
								'name'    => 'V2',
								'website' => 'https://v2.test',
							),
						),
					);
				}
			),
			'extrachill/qualify-venue'   => new VenueExpansionFakeAbility(
				static function ( array $input ) use ( &$calls, &$now, $step ) {
					++$calls['qualify'];
					$now += $step;
					return array(
						'verdict'    => QualifyVerdict::QUALIFIED_STRUCTURED,
						'events_url' => $input['url'] . '/events',
					);
				}
			),
			'extrachill/add-venue'       => new VenueExpansionFakeAbility(
				static function () use ( &$calls ) {
					++$calls['add'];
					return array( 'flow_id' => 100 + $calls['add'] );
				}
			),
		);
		return new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			},
			static function () {
				return array( 'updated_fields' => array() );
			},
			static function () use ( &$now ): float {
				return (float) $now;
			}
		);
	}

	/**
	 * The per-venue cap fits inside the per-run budget: with defaults (60s cap,
	 * 90s budget) one venue that runs to its cap pushes the run past budget and
	 * the remaining venues go to a continuation.
	 */
	public function test_slow_venue_hitting_per_venue_cap_triggers_continuation(): void {
		$now       = 0.0;
		$deadlines = array();
		$calls     = array();
		$abilities = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'Fast',
					'website' => 'https://fast.test',
				),
				array(
					'name'    => 'Slow',
					'website' => 'https://slow.test',
				),
				array(
					'name'    => 'Later',
					'website' => 'https://later.test',
				),
			)
		);
		$abilities['extrachill/qualify-venue'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$calls, &$now, &$deadlines ) {
				++$calls['qualify'];
				$deadlines[ $input['url'] ] = array( $input['deadline'], $input['timeout_seconds'] );
				if ( 'https://slow.test' === $input['url'] ) {
					$now = $input['deadline'];
					return array(
						'verdict'   => QualifyVerdict::TIMEOUT,
						'timed_out' => true,
						'qualified' => false,
					);
				}
				$now += 35;
				return array(
					'verdict'    => QualifyVerdict::QUALIFIED_STRUCTURED,
					'events_url' => $input['url'] . '/events',
				);
			}
		);
		$runner = new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			},
			null,
			static function () use ( &$now ): float {
				return (float) $now;
			}
		);

		$report = $runner->runCity(
			array(
				'city'                 => 'Denver, CO',
				'max_venues'           => 3,
				'qualification_budget' => 3,
			)
		);

		// Fast takes 35s; Slow starts at 35s with the full 60s cap and hits it at 95s > 90s.
		$this->assertSame( array( 35.0 + VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS, VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS ), $deadlines['https://slow.test'] );
		$this->assertSame( 'partial', $report['status'] );
		$this->assertSame( 2, $calls['qualify'] );
		$this->assertSame( 1, $report['rejection_reasons']['timeout'] );
		$this->assertSame( 1, $report['remaining_venues'] );
		$this->assertSame( 2, $report['resume']['next_index'] );
		$this->assertSame( VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS, $report['time_budget']['seconds'] );
		$this->assertSame( VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS, $report['time_budget']['per_venue_timeout_seconds'] );

		$now    = 1000.0;
		$resume = $runner->runCity(
			array(
				'city'                 => 'Denver, CO',
				'max_venues'           => 3,
				'qualification_budget' => 3,
				'resume'               => $report['resume'],
				'continuation_attempt' => 1,
			)
		);

		$this->assertSame( 'completed', $resume['status'] );
		$this->assertSame( 3, $calls['qualify'] );
		$this->assertSame( 1, $resume['rejection_reasons']['timeout'] );
		$this->assertSame( 2, $resume['counts']['added'] );
		$this->assertSame( array( 'added', 'timeout', 'added' ), array_column( $resume['venues'], 'status' ) );
	}

	/** A per-venue cap larger than the run budget is clamped to the budget. */
	public function test_per_venue_cap_is_clamped_to_run_budget(): void {
		$this->assertSame( 60, VenueExpansionRunner::effectivePerVenueTimeout( 60, 90 ) );
		$this->assertSame( 30, VenueExpansionRunner::effectivePerVenueTimeout( 60, 30 ) );
		$this->assertSame( 180, VenueExpansionRunner::effectivePerVenueTimeout( VenueExpansionRunner::MAX_PER_VENUE_TIMEOUT_SECONDS, VenueExpansionRunner::MAX_TIME_BUDGET_SECONDS ) );

		$calls                                 = array();
		$inputs                                = array();
		$abilities                             = $this->abilities(
			$calls,
			array(
				array(
					'name'    => 'One',
					'website' => 'https://one.test',
				),
			)
		);
		$abilities['extrachill/qualify-venue'] = new VenueExpansionFakeAbility(
			static function ( array $input ) use ( &$inputs ) {
				$inputs[] = $input;
				return array( 'verdict' => QualifyVerdict::UNSUPPORTED_SOURCE );
			}
		);
		( new VenueExpansionRunner(
			static function ( string $name ) use ( $abilities ) {
				return $abilities[ $name ];
			},
			static function () {
				return null;
			},
			static function () {
				return null;
			},
			null,
			static function (): float {
				return 100.0;
			}
		) )->runCity(
			array(
				'city'                      => 'A',
				'qualification_budget'      => 1,
				'time_budget_seconds'       => 30,
				'per_venue_timeout_seconds' => 120,
			)
		);

		$this->assertSame( 30, $inputs[0]['timeout_seconds'] );
		$this->assertSame( 130.0, $inputs[0]['deadline'] );
	}

	private function abilities( array &$calls, array $venues ): array {
		$calls = array(
			'qualify' => 0,
			'add'     => 0,
		);
		return array(
			'extrachill/add-city'        => new VenueExpansionFakeAbility(
				static function () {
					return new \WP_Error( 'city_exists', 'Exists.', array( 'pipeline_id' => 9 ) ); }
			),
			'extrachill/discover-venues' => new VenueExpansionFakeAbility(
				static function () use ( $venues ) {
					return array( 'venues' => $venues ); }
			),
			'extrachill/qualify-venue'   => new VenueExpansionFakeAbility(
				static function () use ( &$calls ) {
					++$calls['qualify'];
					return array(
						'verdict'    => QualifyVerdict::QUALIFIED_STRUCTURED,
						'events_url' => 'https://events.test',
					);
				}
			),
			'extrachill/add-venue'       => new VenueExpansionFakeAbility(
				static function () use ( &$calls ) {
					++$calls['add'];
					return array(
						'flow_id'       => 42,
						'venue_term_id' => 8,
					);
				}
			),
		);
	}

	private static function qualifierVersion(): string {
		return defined( 'EXTRACHILL_EVENTS_VERSION' ) ? (string) EXTRACHILL_EVENTS_VERSION : '';
	}
}

class VenueExpansionFakeAbility {
	/** @var callable */
	private $callback;

	public function __construct( callable $callback ) {
		$this->callback = $callback;
	}

	public function execute( array $input ) {
		return ( $this->callback )( $input );
	}
}
