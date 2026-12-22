<?php
/**
 * Subscription inventory resolved through the sites that own each entity.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Answers for the owning sites' abilities, which are not active on Community. */
class SubscriptionInventoryTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}
	use MemberFixtures;

	private const ABILITY = 'extrachill/community-resolve-subscription-entities';
	private const ARTIST  = 'extrachill/artist-public-projections';
	private const EVENTS  = 'extrachill/events-public-entity-projections';
	private const BLOG    = 'extrachill/blog-public-entity-projections';

	/** Sign in and answer for every owning site. */
	public function set_up(): void {
		$this->set_up_community_site();
		wp_set_current_user( $this->member( 'Subscriber' ) );
		$this->provide_ability(
			self::ARTIST,
			static fn( $input ) => array(
				'schema_version' => '1',
				'items'          => array_map( static fn( $slug ) => self::owner_row( $slug, 'https://artist.example.com/' ), $input['slugs'] ),
			)
		);
		$items = static fn( $input ) => array(
			'schema_version' => '1',
			'items'          => array_map( static fn( $item ) => array( 'entity_type' => $item['entity_type'] ) + self::owner_row( $item['slug'], 'https://example.com/' ), $input['items'] ),
		);
		$this->provide_ability( self::EVENTS, $items );
		$this->provide_ability( self::BLOG, $items );
	}

	/** Put the replaced abilities back. */
	public function tear_down(): void {
		$this->restore_abilities();
		$this->tear_down_community_site();
	}

	/**
	 * One owner response row; the slug `missing` is unknown to its owner.
	 *
	 * @param string $slug Entity slug.
	 * @param string $base Owning site URL.
	 * @return array
	 */
	private static function owner_row( string $slug, string $base ): array {
		$missing = 'missing' === $slug;
		return array(
			'slug'   => $slug,
			'status' => $missing ? 'not_found' : 'resolved',
			'name'   => $missing ? '' : ucwords( str_replace( '-', ' ', $slug ) ),
			'url'    => $missing ? '' : $base . $slug . '/',
		);
	}

	/**
	 * Build a stored identity.
	 *
	 * @param string $type     Entity type.
	 * @param string $slug     Slug.
	 * @param string $taxonomy Taxonomy; defaults to the entity type.
	 * @return array
	 */
	private static function identity( string $type, string $slug, string $taxonomy = '' ): array {
		return array(
			'entity_type' => $type,
			'taxonomy'    => '' === $taxonomy ? $type : $taxonomy,
			'slug'        => $slug,
		);
	}

	/**
	 * Every supported identity pair.
	 *
	 * @return array[]
	 */
	private static function identities(): array {
		return array(
			self::identity( 'artist', 'kid-lake' ),
			self::identity( 'festival', 'high-water' ),
			self::identity( 'venue', 'music-farm' ),
			self::identity( 'location', 'charleston-sc' ),
			self::identity( 'local_scene_digest', 'charleston-sc', 'location' ),
		);
	}

	/**
	 * Resolve identities through the registered ability.
	 *
	 * @param array ...$identities Identities.
	 * @return array Resolved entities.
	 */
	private function resolve( array ...$identities ): array {
		$result = wp_get_ability( self::ABILITY )->execute(
			array(
				'schema_version' => '1',
				'identities'     => $identities,
			)
		);
		$this->assertNotWPError( $result );
		$this->assertSame( '1', $result['schema_version'] );
		return $result['entities'];
	}

	/** Schemas are exact and enumerate every identity and status. */
	public function test_contract_is_exact(): void {
		$ability = wp_get_ability( self::ABILITY );
		$input   = $ability->get_input_schema();
		$list    = $input['properties']['identities'];
		$output  = $ability->get_output_schema();

		$this->assertFalse( $input['additionalProperties'] );
		$this->assertSame( array( 'schema_version', 'identities' ), $input['required'] );
		$this->assertSame( array( 1, 100, true ), array( $list['minItems'], $list['maxItems'], $list['uniqueItems'] ) );
		$this->assertCount( 5, $list['items']['oneOf'] );
		$this->assertFalse( $output['additionalProperties'] );
		$this->assertCount( 25, $output['properties']['entities']['items']['oneOf'] );
	}

	/** Only signed-in members can resolve. */
	public function test_requires_a_signed_in_member(): void {
		wp_set_current_user( 0 );
		$input = array(
			'schema_version' => '1',
			'identities'     => self::identities(),
		);
		$this->assertFalse( wp_get_ability( self::ABILITY )->check_permissions( $input ) );
	}

	/** Version one accepts every supported identity pair. */
	public function test_accepts_every_identity_pair(): void {
		$this->assertTrue(
			wp_get_ability( self::ABILITY )->validate_input(
				array(
					'schema_version' => '1',
					'identities'     => self::identities(),
				)
			)
		);
	}

	/**
	 * Malformed inputs.
	 *
	 * @return array<string,array{array}>
	 */
	public static function malformed_inputs(): array {
		$artist = self::identity( 'artist', 'kid-lake' );
		$valid  = array(
			'schema_version' => '1',
			'identities'     => array( $artist ),
		);
		$many   = array_map( static fn( $number ) => self::identity( 'artist', 'artist-' . $number ), range( 1, 101 ) );
		return array(
			'unknown version'  => array( array_merge( $valid, array( 'schema_version' => '2' ) ) ),
			'empty batch'      => array( array_merge( $valid, array( 'identities' => array() ) ) ),
			'oversized batch'  => array( array_merge( $valid, array( 'identities' => $many ) ) ),
			'duplicate'        => array( array_merge( $valid, array( 'identities' => array( $artist, $artist ) ) ) ),
			'mismatched pair'  => array( array_merge( $valid, array( 'identities' => array( self::identity( 'artist', 'kid-lake', 'venue' ) ) ) ) ),
			'invalid slug'     => array( array_merge( $valid, array( 'identities' => array( self::identity( 'artist', 'Kid Lake' ) ) ) ) ),
			'additional field' => array( array_merge( $valid, array( 'extra' => true ) ) ),
		);
	}

	/**
	 * Core validation rejects malformed input.
	 *
	 * @dataProvider malformed_inputs
	 * @param array $input Ability input.
	 */
	public function test_rejects_malformed_input( array $input ): void {
		$this->assertWPError( wp_get_ability( self::ABILITY )->validate_input( $input ) );
	}

	/** Each output status is valid only with its own presentation. */
	public function test_output_schema_ties_presentation_to_status(): void {
		$schema   = wp_get_ability( self::ABILITY )->get_output_schema();
		$statuses = array( 'resolved', 'not_found', 'provider_unavailable', 'provider_error', 'malformed_response' );
		$valid    = array(
			'schema_version' => '1',
			'entities'       => array(),
		);
		foreach ( self::identities() as $index => $identity ) {
			$valid['entities'][] = extrachill_community_unresolved_subscription_entity( $identity, $statuses[ $index ] );
		}
		$valid['entities'][0] = array_merge(
			$valid['entities'][0],
			array(
				'name'     => 'Kid Lake',
				'url'      => 'https://artist.example.com/kid-lake/',
				'resolved' => true,
			)
		);
		$this->assertTrue( rest_validate_value_from_schema( $valid, $schema, 'output' ) );

		$unresolved                                = $valid;
		$unresolved['entities'][0]['resolved']     = false;
		$stale                                     = $valid;
		$stale['entities'][1]['name']              = 'Stale name';
		$additional                                = $valid;
		$additional['entities'][2]['extra']        = true;
		$unknown_version                           = $valid;
		$unknown_version['schema_version']         = '2';
		foreach ( compact( 'unresolved', 'stale', 'additional', 'unknown_version' ) as $case => $output ) {
			$this->assertWPError( rest_validate_value_from_schema( $output, $schema, 'output' ), $case );
		}
	}

	/** Mixed batches go to their owners and come back in input order. */
	public function test_mixed_batch_keeps_order_and_owner_presentation(): void {
		$entities = $this->resolve(
			self::identity( 'venue', 'music-farm' ),
			self::identity( 'artist', 'kid-lake' ),
			self::identity( 'location', 'missing' ),
			self::identity( 'local_scene_digest', 'charleston-sc', 'location' ),
			self::identity( 'festival', 'high-water' )
		);
		$this->assertSame( array( 'music-farm', 'kid-lake', 'missing', 'charleston-sc', 'high-water' ), array_column( $entities, 'slug' ) );
		$this->assertSame( array( 'resolved', 'resolved', 'not_found', 'resolved', 'resolved' ), array_column( $entities, 'status' ) );
		$this->assertSame( array( true, true, false, true, true ), array_column( $entities, 'resolved' ) );
		$this->assertSame( 'https://artist.example.com/kid-lake/', $entities[1]['url'] );
	}

	/** An owner that is missing, failing or on another version gets its own status. */
	public function test_owner_failures_are_explicit(): void {
		$artist = self::identity( 'artist', 'kid-lake' );

		wp_unregister_ability( self::ARTIST );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->assertSame( 'provider_unavailable', $this->resolve( $artist )[0]['status'] );

		$this->provide_ability( self::ARTIST, static fn() => new WP_Error( 'owner_failed', 'Failed.' ) );
		$this->assertSame( 'provider_error', $this->resolve( $artist )[0]['status'] );

		$this->provide_ability(
			self::ARTIST,
			static fn() => array(
				'schema_version' => '2',
				'items'          => array(),
			)
		);
		$this->assertSame( 'malformed_response', $this->resolve( $artist )[0]['status'] );
	}

	/** Owner rows must match the requested identity and order. */
	public function test_owner_rows_must_match_the_request(): void {
		$this->provide_ability(
			self::EVENTS,
			static fn( $input ) => array(
				'schema_version' => '1',
				'items'          => array( array( 'entity_type' => $input['items'][0]['entity_type'] ) + self::owner_row( 'wrong-order', 'https://example.com/' ) ),
			)
		);
		$this->assertSame( 'malformed_response', $this->resolve( self::identity( 'venue', 'music-farm' ) )[0]['status'] );
	}

	/** Resolving never leaves the current site; the owners do their own routing. */
	public function test_resolution_does_not_switch_sites(): void {
		$switches = did_action( 'switch_blog' );
		$this->resolve( ...self::identities() );
		$this->assertSame( $switches, did_action( 'switch_blog' ) );
	}
}
