<?php
/**
 * Community's registration of the Local Scene digest subscription.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Applies the real filter and asks the Users plugin which identities it accepts. */
class LocalSceneDigestSettingsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private const ENTITIES = 'extrachill_users_entity_subscription_entities';

	/** Community maps the digest to locations and keeps the other plugins' entities. */
	public function test_digest_entity_is_added_to_registered_entities(): void {
		$this->assertSame( 10, has_filter( self::ENTITIES, 'extrachill_community_register_local_scene_digest_entity' ) );
		$entities = apply_filters( self::ENTITIES, array( 'artist' => 'artist' ) );
		$this->assertSame( 'location', $entities['local_scene_digest'] );
		$this->assertSame( 'artist', $entities['artist'] );
	}

	/** Users accepts the digest for a location, only because Community registered it. */
	public function test_users_accepts_the_digest_identity(): void {
		$identity = array(
			'entity_type' => 'local_scene_digest',
			'taxonomy'    => 'location',
			'slug'        => 'charleston-sc',
		);
		$this->assertSame( $identity, extrachill_users_normalize_entity_subscription( 'local_scene_digest', 'location', 'charleston-sc' ) );
		$this->assertWPError( extrachill_users_normalize_entity_subscription( 'local_scene_digest', 'artist', 'charleston-sc' ) );

		remove_filter( self::ENTITIES, 'extrachill_community_register_local_scene_digest_entity' );
		$this->assertWPError( extrachill_users_normalize_entity_subscription( 'local_scene_digest', 'location', 'charleston-sc' ) );
	}
}
