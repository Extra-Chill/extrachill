<?php
/**
 * Tests for `extrachill/ability-search`'s network fan-out.
 *
 * Local discovery reads the exposed registry directly, without requiring
 * agents/ability-search. Remote discovery reads Network's published catalogs
 * through the real reader.
 *
 * @package ExtraChillMcp\Tests
 */

declare( strict_types = 1 );

use ExtraChillMcp\Abilities\NetworkAbilitySearch;
use ExtraChillMcp\Tests\Support\RemoteSites;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

require_once __DIR__ . '/Support/siblings.php';

/**
 * @group extrachill-mcp
 * @group network
 */
class NetworkAbilitySearchTest extends WP_UnitTestCase {

	private NetworkAbilitySearch $search;

	public function set_up(): void {
		parent::set_up();

		RemoteSites::install();

		$this->search = new NetworkAbilitySearch( new \ExtraChillMcp\Access() );
	}

	public function test_cold_search_merges_remote_results_without_http(): void {
		add_filter( 'pre_http_request', fn () => $this->fail( 'Search must not make any HTTP requests.' ), 1 );
		foreach ( RemoteSites::keys() as $site_key ) {
			RemoteSites::publish_catalog( $site_key, array() );
		}
		RemoteSites::publish_catalog(
			'events',
			array(
				array(
					'name'         => 'extrachill/get-venue',
					'label'        => 'Get Venue',
					'description'  => 'Get a venue.',
					'category'     => 'extrachill-events',
					'input_schema' => array(
						'type'     => 'object',
						'required' => array( 'venue_id' ),
					),
				),
				array(
					'name'        => 'extrachill/list-forums',
					'label'       => 'List Forums',
					'description' => 'List community forums.',
					'category'    => 'extrachill-community',
				),
			)
		);

		// `+get` leaves out this plugin's own ability-search, which mentions venues.
		$result = $this->search->execute( array( 'query' => 'venue +get' ) );

		$this->assertSame( array_merge( array( 'main' ), RemoteSites::keys() ), $result['sites_queried'] );
		$this->assertCount( 1, $result['abilities'] );
		$this->assertSame( 'extrachill/get-venue', $result['abilities'][0]['name'] );
		$this->assertSame( 'events', $result['abilities'][0]['site'] );
		$this->assertSame( 'Get a venue.', $result['abilities'][0]['summary'] );
		$this->assertSame( array( 'venue_id' ), $result['abilities'][0]['required_fields'] );
		$this->assertSame( 1, $result['count'] );
		$this->assertSame( array(), $result['errors'] );
	}

	public function test_unpublished_site_is_reported_without_losing_other_results(): void {
		$published = array_values( array_diff( RemoteSites::keys(), array( 'events' ) ) );
		delete_site_option( 'ec_site_ability_catalog_events' );
		foreach ( $published as $site_key ) {
			RemoteSites::publish_catalog( $site_key, array( array( 'name' => "$site_key/zzqxfixture" ) ) );
		}

		$result = $this->search->execute( array( 'query' => 'zzqxfixture', 'limit' => 50 ) );

		$this->assertSame( array_merge( array( 'main' ), $published ), $result['sites_queried'] );
		$this->assertEqualsCanonicalizing( $published, array_column( $result['abilities'], 'site' ) );
		$this->assertSame( array( 'events' ), array_keys( $result['errors'] ) );
		$this->assertStringContainsString( 'has not published an ability catalog yet', $result['errors']['events'] );
	}

	public function test_fan_out_queries_every_remote_site_with_the_same_search_input(): void {
		$queried_sites = array();

		foreach ( RemoteSites::keys() as $site_key ) {
			add_filter(
				'pre_site_option_ec_site_ability_catalog_' . $site_key,
				static function () use ( $site_key, &$queried_sites ): string {
					$queried_sites[] = $site_key;
					return '[]';
				}
			);
		}

		$this->search->execute( array( 'query' => 'venue', 'limit' => 5 ) );

		$this->assertSame( RemoteSites::keys(), $queried_sites );
	}

	public function test_match_records_follows_the_substrate_query_syntax(): void {
		$records = array(
			array( 'name' => 'datamachine/instagram-account', 'label' => 'Instagram Account', 'description' => 'Check the Instagram connection.', 'category' => 'datamachine-socials' ),
			array( 'name' => 'datamachine/instagram-read', 'label' => 'Instagram Read', 'description' => 'Read recent posts.', 'category' => 'datamachine-socials' ),
			array( 'name' => 'extrachill/community-list-forums', 'label' => 'List Forums', 'description' => '', 'category' => 'extrachill-community' ),
		);

		$names = static fn( array $entries ): array => array_column( $entries, 'name' );

		$this->assertSame( array( 'datamachine/instagram-account', 'datamachine/instagram-read' ), $names( NetworkAbilitySearch::match_records( $records, 'instagram' ) ) );
		$this->assertSame( array( 'datamachine/instagram-read' ), $names( NetworkAbilitySearch::match_records( $records, 'instagram +recent' ) ) );
		$this->assertSame( array( 'extrachill/community-list-forums' ), $names( NetworkAbilitySearch::match_records( $records, 'select:extrachill/community-list-forums' ) ) );
		$this->assertCount( 3, NetworkAbilitySearch::match_records( $records, '' ) );
		$this->assertSame( 'List Forums', NetworkAbilitySearch::match_records( $records, 'forums' )[0]['summary'] );
	}

	public function test_remote_best_match_after_position_100_is_ranked_first(): void {
		$records = self::late_best_records();
		RemoteSites::publish_catalog( 'events', $records );

		$this->assertCount( 151, NetworkAbilitySearch::match_records( $records, 'event' ) );
		$result = $this->search->execute( array( 'query' => 'event', 'limit' => 1 ) );
		$this->assertSame( 1, $result['count'] );
		$this->assertSame( 'data-machine-events/update-event', $result['abilities'][0]['name'] );
		$this->assertSame( array( 'events' ), $result['abilities'][0]['sites'] );
	}

	public function test_local_best_match_after_position_100_is_ranked_first(): void {
		$records = self::late_best_records();
		if ( ! wp_has_ability_category( 'extrachill-mcp' ) ) {
			add_action(
				'wp_abilities_api_categories_init',
				static function (): void {
					if ( ! wp_has_ability_category( 'extrachill-mcp' ) ) {
						wp_register_ability_category(
							'extrachill-mcp',
							array(
								'label'       => 'Extra Chill MCP',
								'description' => 'Test category.',
							)
						);
					}
				}
			);
			do_action( 'wp_abilities_api_categories_init' );
		}
		$register = static function () use ( $records ): void {
			foreach ( $records as $record ) {
				if ( wp_has_ability( $record['name'] ) ) {
					continue;
				}
				wp_register_ability(
					$record['name'],
					$record + array(
						'category'            => 'extrachill-mcp',
						'execute_callback'    => '__return_empty_array',
						'permission_callback' => '__return_true',
						'meta'                => array( 'mcp' => array( 'public' => true ) ),
					)
				);
			}
		};
		add_action( 'wp_abilities_api_init', $register );
		try {
			do_action( 'wp_abilities_api_init' );
			$result = $this->search->execute( array( 'query' => 'event', 'limit' => 1 ) );
			$this->assertSame( 1, $result['count'] );
			$this->assertSame( 'data-machine-events/update-event', $result['abilities'][0]['name'] );
			$this->assertSame( array( 'main' ), $result['abilities'][0]['sites'] );
		} finally {
			remove_action( 'wp_abilities_api_init', $register );
			foreach ( $records as $record ) {
				wp_unregister_ability( $record['name'] );
			}
		}
	}

	private static function late_best_records(): array {
		$records = array();
		for ( $i = 0; $i < 150; ++$i ) {
			$records[] = array( 'name' => "extrachill/booking-{$i}", 'label' => 'Booking', 'description' => 'An event booking.' );
		}
		$records[] = array( 'name' => 'data-machine-events/update-event', 'label' => 'Update Event', 'description' => 'Update an existing event.' );
		return $records;
	}

	public function test_dedupe_lists_every_site_once_per_ability(): void {
		$merged = NetworkAbilitySearch::dedupe(
			array(
				array( 'name' => 'agents/list-chat-run-events', 'summary' => 'x', 'required_fields' => array(), 'site' => 'main' ),
				array( 'name' => 'data-machine-events/query-events', 'summary' => 'y', 'required_fields' => array(), 'site' => 'events' ),
				array( 'name' => 'agents/list-chat-run-events', 'summary' => 'x', 'required_fields' => array(), 'site' => 'events' ),
				array( 'name' => 'agents/list-chat-run-events', 'summary' => 'x', 'required_fields' => array(), 'site' => 'events' ),
			)
		);

		$this->assertCount( 2, $merged );
		$this->assertSame( 'agents/list-chat-run-events', $merged[0]['name'] );
		$this->assertSame( 'main', $merged[0]['site'] );
		$this->assertSame( array( 'main', 'events' ), $merged[0]['sites'] );
		$this->assertSame( array( 'events' ), $merged[1]['sites'] );
	}

	public function test_rank_prefers_name_hits_and_domain_abilities_over_shared_plumbing(): void {
		$entries = array(
			array( 'name' => 'extrachill/track-cta-click', 'summary' => 'Record a cta_click event.', 'sites' => array( 'main', 'events', 'shop' ) ),
			array( 'name' => 'agents/list-chat-run-events', 'summary' => 'List lifecycle events.', 'sites' => array( 'main', 'events', 'shop' ) ),
			array( 'name' => 'data-machine-events/update-venue', 'summary' => 'Update a venue.', 'sites' => array( 'events' ) ),
			array( 'name' => 'data-machine-events/query-events', 'summary' => 'Query events by date.', 'sites' => array( 'events' ) ),
		);

		$names = array_column( NetworkAbilitySearch::rank( $entries, 'event', 3 ), 'name' );

		// Local-name hit on a domain ability first; a domain namespace hit
		// next; the same local-name hit on shared plumbing (halved) after;
		// description-only plumbing last.
		$this->assertSame(
			array( 'data-machine-events/query-events', 'data-machine-events/update-venue', 'agents/list-chat-run-events', 'extrachill/track-cta-click' ),
			$names
		);

		$exact = NetworkAbilitySearch::rank( $entries, 'extrachill/track-cta-click', 3 );
		$this->assertSame( 'extrachill/track-cta-click', $exact[0]['name'] );
	}

	public function test_limit_is_global_and_top_hits_carry_a_compact_schema(): void {
		foreach ( array( 'artist', 'events' ) as $site_key ) {
			$records = array();
			for ( $i = 1; $i <= 6; $i++ ) {
				$records[] = array(
					'name'         => "{$site_key}/venue-tool-{$i}",
					'label'        => "Venue tool {$i}",
					'description'  => 'Venue helper.',
					'input_schema' => array(
						'type'       => 'object',
						'required'   => array( 'venue' ),
						'properties' => array(
							'venue'    => array( 'type' => 'integer', 'description' => 'Venue term ID.' ),
							'scope'    => array( 'type' => 'string', 'enum' => array( 'upcoming', 'past' ), 'default' => 'upcoming' ),
							'nested'   => array( 'type' => 'object', 'properties' => array( 'deep' => array( 'type' => 'string' ) ) ),
						),
					),
				);
			}
			RemoteSites::publish_catalog( $site_key, $records );
		}

		$result = $this->search->execute( array( 'query' => 'venue', 'limit' => 4 ) );

		$this->assertSame( 4, $result['count'] );
		$this->assertCount( 4, $result['abilities'] );
		$this->assertArrayHasKey( 'input_schema', $result['abilities'][0] );
		$this->assertArrayHasKey( 'input_schema', $result['abilities'][2] );
		$this->assertArrayNotHasKey( 'input_schema', $result['abilities'][3] );

		$schema = $result['abilities'][0]['input_schema'];
		$this->assertSame( array( 'venue' ), $schema['required'] );
		$this->assertSame( array( 'type' => 'integer', 'description' => 'Venue term ID.' ), $schema['properties']['venue'] );
		$this->assertSame( array( 'upcoming', 'past' ), $schema['properties']['scope']['enum'] );
		$this->assertSame( array( 'type' => 'object' ), $schema['properties']['nested'] );

		$selected = $this->search->execute( array( 'query' => 'select:events/venue-tool-5,artist/venue-tool-6' ) );
		$this->assertCount( 2, $selected['abilities'] );
		foreach ( $selected['abilities'] as $entry ) {
			$this->assertArrayHasKey( 'input_schema', $entry );
		}
	}

	public function test_select_of_a_remote_ability_includes_its_optional_properties(): void {
		RemoteSites::publish_catalog(
			'studio',
			array(
				array(
					'name'         => 'intelligence/wiki-create',
					'label'        => 'Create wiki article',
					'description'  => 'Create a wiki article.',
					'category'     => 'intelligence',
					'input_schema' => array(
						'type'       => 'object',
						'required'   => array( 'title' ),
						'properties' => array(
							'title'  => array( 'type' => 'string', 'description' => 'Article title.' ),
							'parent' => array( 'type' => 'integer', 'description' => 'Parent article ID.' ),
							'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'publish' ), 'default' => 'draft' ),
						),
					),
				),
			)
		);

		$result = $this->search->execute( array( 'query' => 'select:intelligence/wiki-create' ) );

		$this->assertCount( 1, $result['abilities'] );
		$schema = $result['abilities'][0]['input_schema'];
		$this->assertSame( array( 'title' ), $schema['required'] );
		$this->assertArrayHasKey( 'properties', $schema );
		$this->assertSame( array( 'type' => 'integer', 'description' => 'Parent article ID.' ), $schema['properties']['parent'] );
		$this->assertSame( array( 'draft', 'publish' ), $schema['properties']['status']['enum'] );
		$this->assertSame( 'draft', $schema['properties']['status']['default'] );
	}

	public function test_compact_schema_trims_long_descriptions(): void {
		$compact = NetworkAbilitySearch::compact_schema(
			array(
				'properties' => array(
					'q' => array( 'type' => 'string', 'description' => str_repeat( 'word ', 100 ) ),
				),
			)
		);

		$this->assertLessThanOrEqual( NetworkAbilitySearch::SCHEMA_DESCRIPTION_MAX + 3, strlen( $compact['properties']['q']['description'] ) );
		$this->assertArrayNotHasKey( 'required', $compact );
	}
}
