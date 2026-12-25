<?php
/**
 * Canonical event and venue adapter contract tests.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\Venue_Taxonomy;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the mounted contract files.

/** Feeds the adapters real venues, events and Data Machine Events results. */
final class CanonicalAdapterContractsTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	private const DME_CONTRACT_NAME = 'data-machine-events/calendar-occurrence';

	private const DME_CONTRACT_VERSION = 1;

	private const DME_CONTRACT_HASH = '8205592a3ba787343143c8b083299340150bd20399ae91a67042739d1d3cf6e2';

	/** Contracts shipped by the mounted Data Machine Events plugin. */
	private const CONTRACTS = WP_PLUGIN_DIR . '/data-machine-events/contracts';

	private const ROYAL_AMERICAN = array(
		'address'     => '970 Morrison Dr',
		'city'        => 'Charleston',
		'state'       => 'SC',
		'zip'         => '29403',
		'country'     => 'US',
		'coordinates' => '32.8007,-79.9362',
		'timezone'    => 'America/New_York',
		'website'     => 'https://theroyalamerican.com',
		'phone'       => '843-817-6925',
		'capacity'    => '250',
	);

	/** Create a venue with its stored details. */
	private function create_venue( string $name, array $details, string $slug = '' ): int {
		$venue = self::factory()->term->create(
			array_filter(
				array(
					'taxonomy'    => 'venue',
					'name'        => $name,
					'slug'        => $slug,
					'description' => 'Neighborhood music venue.',
				)
			)
		);
		foreach ( $details as $key => $value ) {
			update_term_meta( $venue, '_venue_' . $key, $value );
		}
		return $venue;
	}

	public function test_venue_list_primes_metadata_and_matches_detail_identity_fields(): void {
		global $wpdb;
		$venue = $this->create_venue( 'The Royal American', self::ROYAL_AMERICAN );
		$other = $this->create_venue( 'Pour House', array( 'address' => '1977 Maybank Hwy' ) + self::ROYAL_AMERICAN );
		foreach ( array( '+3 days', '+4 days' ) as $start ) {
			$this->create_event( array(), $start, array( 'venue' => $venue ) );
		}
		$this->create_event( array(), '+3 days', array( 'venue' => $other ) );

		$found = wp_get_ability( 'data-machine-events/list-venues' )->execute(
			array(
				'lat'    => 32.8,
				'lng'    => -79.9,
				'radius' => 25,
			)
		);
		$this->assertNotWPError( $found );
		$this->assertCount( 2, $found['venues'] );

		wp_cache_delete_multiple( array( $venue, $other ), 'term_meta' );
		$meta_queries = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$meta_queries, $wpdb ) {
				$meta_queries += (int) ( str_starts_with( $query, 'SELECT' ) && str_contains( $query, $wpdb->termmeta ) );
				return $query;
			}
		);
		$list = array_column( extrachill_events_transform_venue_list( $found['venues'] ), null, 'id' );
		$this->assertSame( 1, $meta_queries, 'One query loads the metadata of every listed venue.' );

		$detail = extrachill_events_ability_get_venue( array( 'id' => $venue ) );
		foreach ( array( 'id', 'name', 'slug', 'address', 'city', 'state', 'zip', 'country', 'latitude', 'longitude', 'coordinates', 'timezone', 'website' ) as $field ) {
			$this->assertNotEmpty( $detail[ $field ], $field );
			$this->assertSame( $detail[ $field ], $list[ $venue ][ $field ], $field );
		}
		$this->assertSame( '970 Morrison Dr, Charleston, SC, 29403', $list[ $venue ]['formatted_address'] );
		$this->assertSame( 2, $list[ $venue ]['event_count'] );
		$this->assertSame( '', $detail['url'] );
	}

	public function test_duplicate_check_delegates_all_identity_evidence_and_returns_canonical_venue(): void {
		$venue    = $this->create_venue( 'The Royal American', self::ROYAL_AMERICAN );
		$evidence = array(
			'name'    => 'Royal American',
			'address' => '970 Morrison Dr',
			'city'    => 'Charleston',
			'state'   => 'SC',
			'country' => 'US',
		);
		$asked    = array();
		$status   = '';
		$resolver = static function ( string $name, array $venue_data ) use ( &$asked, &$status ): array {
			$asked    = array_merge( array( 'name' => $name ), $venue_data );
			$identity = Venue_Taxonomy::resolve_venue_identity( $name, $venue_data );
			$status   = $identity['match_status'];
			return $identity;
		};

		$result = extrachill_events_find_duplicate_venues( $evidence, $resolver );
		$this->assertSame( $evidence, $asked );
		$this->assertCount( 1, $result );
		$this->assertSame( $venue, $result[0]['id'] );
		$this->assertSame( 'America/New_York', $result[0]['timezone'] );
		$this->assertSame( $result, extrachill_events_ability_check_venue_duplicate( $evidence ), 'The ability uses the same resolver.' );

		foreach ( array( 'the-foundry', 'the-foundry-2' ) as $slug ) {
			$this->create_venue( 'The Foundry', array( 'city' => 'Atlanta' ), $slug );
		}
		$this->assertSame(
			array(),
			extrachill_events_find_duplicate_venues(
				array(
					'name' => 'The Foundry',
					'city' => 'Atlanta',
				),
				$resolver
			)
		);
		$this->assertSame( 'ambiguous', $status );
	}

	public function test_calendar_adapter_preserves_canonical_event_and_occurrence_contracts(): void {
		$fixture = $this->load_pinned_dme_contract();
		$reads   = 0;
		add_filter(
			'get_post_metadata',
			static function ( $value, $post_id, $key ) use ( &$reads ) {
				$reads += (int) ( '_datamachine_ticket_url' === $key );
				return $value;
			},
			10,
			3
		);
		$event = extrachill_events_transform_calendar_event( $fixture );

		$this->assertSame( $fixture['event']['performer'], $event['performer'] );
		$this->assertSame( $fixture['event']['organizer'], $event['organizer'] );
		$this->assertSame( $fixture['event']['status'], $event['status'] );
		$this->assertSame( $fixture['occurrence']['display_context'], $event['occurrence_context'] );
		$this->assertSame( $fixture['occurrence']['display'], $event['occurrence_display'] );
		$this->assertSame( $fixture['event']['ticket']['url'], $event['ticket_url'] );
		$this->assertSame( 0, $reads, 'Canonical ticket URL must avoid the legacy meta fallback.' );
		$this->assertSame( $fixture['event']['id'], $event['id'] );
		$this->assertSame( get_permalink( $fixture['event']['id'] ), $event['permalink'] );
		$this->assertSame(
			$fixture['event']['date']['start_date'] . 'T' . $fixture['event']['date']['start_time'],
			$event['datetime']
		);
		$this->assertSame(
			$fixture['event']['date']['end_date'] . 'T' . $fixture['event']['date']['end_time'],
			$event['end_datetime']
		);
		foreach ( array( 'artist', 'location', 'promoter' ) as $taxonomy ) {
			$this->assertSame( $fixture['event']['taxonomies'][ $taxonomy ], $event['taxonomies'][ $taxonomy ] );
			$this->assertNotEmpty( $event['taxonomies'][ $taxonomy ] );
			foreach ( $event['taxonomies'][ $taxonomy ] as $term ) {
				$this->assertSame( array( 'term_id', 'name', 'slug' ), array_keys( $term ) );
			}
		}
		foreach ( array( 'address', 'formatted_address', 'city', 'state', 'zip', 'country', 'coordinates', 'timezone', 'website' ) as $field ) {
			$this->assertSame( $fixture['event']['venue'][ $field ], $event['venue'][ $field ], $field );
		}

		// Existing API callers retain their original transport fields.
		foreach ( array( 'id', 'title', 'datetime', 'end_datetime', 'venue', 'occurrence_display', 'ticket_url', 'permalink' ) as $field ) {
			$this->assertArrayHasKey( $field, $event );
		}
	}

	public function test_calendar_adapter_falls_back_to_legacy_ticket_meta_when_canonical_url_is_empty(): void {
		$fixture                           = $this->load_pinned_dme_contract();
		$fixture['event']['ticket']['url'] = '';

		$event = extrachill_events_transform_calendar_event( $fixture );

		$this->assertSame( 'https://tickets.example/fallback', $event['ticket_url'] );
	}

	public function test_calendar_contract_pin_rejects_producer_version_and_hash_drift(): void {
		$this->assertTrue( $this->verify_dme_contract_pin( self::DME_CONTRACT_VERSION, self::DME_CONTRACT_HASH ) );
		$this->assertFalse( $this->verify_dme_contract_pin( self::DME_CONTRACT_VERSION + 1, self::DME_CONTRACT_HASH ) );
		$this->assertFalse( $this->verify_dme_contract_pin( self::DME_CONTRACT_VERSION, str_repeat( '0', 64 ) ) );
	}

	/** The pinned contract example, for a real event that also has a legacy ticket URL. */
	private function load_pinned_dme_contract(): array {
		$this->assertTrue( $this->verify_dme_contract_pin( self::DME_CONTRACT_VERSION, self::DME_CONTRACT_HASH ) );
		$fixture                = json_decode( (string) file_get_contents( self::CONTRACTS . '/calendar-occurrence-v1.json' ), true, 512, JSON_THROW_ON_ERROR );
		$fixture['event']['id'] = $this->create_event( array( 'post_title' => $fixture['event']['title'] ) );
		update_post_meta( $fixture['event']['id'], '_datamachine_ticket_url', 'https://tickets.example/fallback' );

		return $fixture;
	}

	private function verify_dme_contract_pin( int $version, string $hash ): bool {
		$root          = self::CONTRACTS;
		$manifest_path = $root . '/calendar-occurrence-v1.manifest.json';
		$manifest      = json_decode( (string) file_get_contents( $manifest_path ), true, 512, JSON_THROW_ON_ERROR );
		$artifact_path = $root . '/' . $manifest['file'];

		return self::DME_CONTRACT_NAME === $manifest['name']
			&& $version === $manifest['version']
			&& hash_equals( $hash, $manifest['sha256'] )
			&& hash_equals( $manifest['sha256'], hash_file( 'sha256', $artifact_path ) );
	}
}
