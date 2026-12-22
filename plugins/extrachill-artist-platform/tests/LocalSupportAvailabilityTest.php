<?php

require_once __DIR__ . '/support/base-test-case.php';

final class LocalSupportAvailabilityTest extends EC_Artist_Platform_TestCase {
	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	public function test_shared_scene_survives_opt_out_and_drives_discovery(): void {
		$artist_id = array_key_first( $this->profiles );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$saved = extrachill_artist_platform_set_local_scene( $artist_id, 'austin' );
			$this->assertSame( 'austin', $saved['slug'] );
			$this->assertWPError( extrachill_artist_platform_set_local_scene( $artist_id, 'not-a-real-scene' ) );
		} finally {
			restore_current_blog();
		}
		$result = extrachill_artist_platform_update_local_support_availability( $artist_id, true, null, $this->manager_id );
		$this->assertSame( 'austin', $result['scene']['slug'] );
		$result = extrachill_artist_platform_update_local_support_availability( $artist_id, false, null, $this->manager_id );
		$this->assertFalse( $result['available'] );
		$this->assertSame( 'austin', $result['scene']['slug'] );
		$list = extrachill_artist_platform_ability_artists_list( array( 'local_scene' => 'austin' ) );
		$this->assertContains( $artist_id, array_column( $list['artists'], 'id' ) );
		foreach ( $list['artists'] as $artist ) {
			$this->assertSame( 'austin', $artist['local_scene'] );
		}
	}

	public function test_backfill_is_dry_run_by_default_and_preserves_existing_scenes(): void {
		$artist_id = array_key_first( $this->profiles );
		switch_to_blog( $this->artist_blog_id() );
		try {
			delete_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META );
			update_post_meta( $artist_id, '_local_city', 'Charleston, SC' );
		} finally {
			restore_current_blog();
		}
		$rows = extrachill_artist_platform_backfill_local_scenes();
		$this->assertIsArray( $rows );
		$this->assertNull( extrachill_artist_platform_get_local_support_availability( $artist_id )['scene'] );
		$this->assertIsArray( extrachill_artist_platform_backfill_local_scenes( true ) );
		$this->assertSame( 'charleston', extrachill_artist_platform_get_local_support_availability( $artist_id )['scene']['slug'] );
		switch_to_blog( $this->artist_blog_id() );
		update_post_meta( $artist_id, '_local_city', 'Austin, TX' );
		restore_current_blog();
		extrachill_artist_platform_backfill_local_scenes( true );
		$this->assertSame( 'charleston', extrachill_artist_platform_get_local_support_availability( $artist_id )['scene']['slug'] );
	}

	public function test_legacy_form_save_uses_shared_scene_writer_and_display_fallback(): void {
		$artist_id = array_key_first( $this->profiles );
		switch_to_blog( $this->artist_blog_id() );
		try {
			update_post_meta( $artist_id, '_local_city', 'Legacy hometown' );
			delete_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META );
			$this->assertSame( 'Legacy hometown', extrachill_artist_platform_get_local_scene_label( $artist_id ) );
			$data = ec_prepare_artist_profile_save_data( array( 'local_scene' => 'austin' ) );
			$this->assertTrue( ec_handle_artist_profile_save( $artist_id, $data ) );
			$this->assertSame( 'austin', get_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META, true ) );
			$scene = extrachill_artist_platform_resolve_local_support_scene( 'austin' );
			$this->assertSame( $scene['hierarchy']['label'] ?? $scene['name'], extrachill_artist_platform_get_local_scene_label( $artist_id ) );
			$this->assertWPError( ec_handle_artist_profile_save( $artist_id, array( 'local_scene' => 'not-a-real-scene' ) ) );
			$this->assertSame( 'austin', get_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META, true ) );
			$this->assertSame( 'Legacy hometown', get_post_meta( $artist_id, '_local_city', true ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_scene_writes_and_exact_list_filter(): void {
		list( $first, , $austin, $opted_out ) = array_keys( $this->profiles );

		$list = extrachill_artist_platform_ability_artists_list( array( 'local_scene' => 'Austin' ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( array( $austin ), array_column( $list['artists'], 'id' ) );
		$this->assertWPError( extrachill_artist_platform_ability_artists_list( array( 'local_scene' => 'not-a-real-scene' ) ) );

		$this->assertSame( 'austin', extrachill_artist_platform_set_local_scene( $first, 'Austin' )['slug'] );
		$this->assertSame( 'austin', get_post_meta( $first, '_local_support_scene', true ) );
		$this->assertWPError( extrachill_artist_platform_set_local_scene( $first, 'not-a-real-scene' ) );
		$this->assertSame( 'austin', get_post_meta( $first, '_local_support_scene', true ) );

		// The manager's own scene is only a default for an artist without one.
		delete_post_meta( $opted_out, '_local_support_scene' );
		$result = extrachill_artist_platform_update_local_support_availability( $opted_out, true, null, $this->manager_id );
		$this->assertSame( 'charleston', $result['scene']['slug'] );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_backfill_reports_unmatched_labels_and_writes_only_on_apply(): void {
		list( $matched, $unmatched, $existing ) = array_keys( $this->profiles );
		foreach ( array(
			$matched   => 'Charleston, SC',
			$unmatched => 'Atlantis',
		) as $artist_id => $label ) {
			delete_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META );
			update_post_meta( $artist_id, '_local_city', $label );
		}
		$read_meta = fn() => array_map( 'get_post_meta', array_keys( $this->profiles ) );
		$before    = $read_meta();

		$rows = extrachill_artist_platform_backfill_local_scenes();
		$this->assertSame( $before, $read_meta(), 'A dry run writes nothing.' );
		$statuses = array_column( $rows, 'status', 'artist_id' );
		$this->assertCount( 2, $rows, 'Artists that have a scene are skipped.' );
		$this->assertSame( 'matched', $statuses[ $matched ] );
		$this->assertSame( 'unmatched', $statuses[ $unmatched ] );

		extrachill_artist_platform_backfill_local_scenes( true );
		$this->assertSame( 'charleston', get_post_meta( $matched, EXTRACHILL_ARTIST_LOCAL_SCENE_META, true ) );
		$this->assertSame( 'austin', get_post_meta( $existing, EXTRACHILL_ARTIST_LOCAL_SCENE_META, true ) );
		$this->assertSame( '', get_post_meta( $unmatched, EXTRACHILL_ARTIST_LOCAL_SCENE_META, true ) );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	private $manager_id;
	private $stale_manager_id;
	private $profiles;
	private $producer_filter_on;

	protected function setUp(): void {
		parent::setUp();

		$this->manager_id       = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->stale_manager_id = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );

		// Seed the canonical local scenes the extrachill-users resolver reads.
		switch_to_blog( ec_get_blog_id( 'events' ) );
		try {
			if ( ! taxonomy_exists( 'location' ) ) {
				register_taxonomy( 'location', 'post', array( 'public' => true ) );
			}
			// Canonical locations are hierarchical: region > state > city.
			$region = wp_insert_term( 'United States', 'location', array( 'slug' => 'united-states' ) );
			if ( is_wp_error( $region ) ) {
				$region_id = (int) ( get_term_by( 'slug', 'united-states', 'location' )->term_id ?? 0 );
			} else {
				$region_id = (int) $region['term_id'];
			}
			foreach ( array(
				'South Carolina' => 'south-carolina',
				'Texas'          => 'texas',
			) as $state_name => $state_slug ) {
				$state                    = wp_insert_term( $state_name, 'location', array(
					'slug'   => $state_slug,
					'parent' => $region_id,
				) );
				$state_ids[ $state_slug ] = is_wp_error( $state )
					? (int) ( get_term_by( 'slug', $state_slug, 'location' )->term_id ?? 0 )
					: (int) $state['term_id'];
			}
			foreach ( array(
				'Charleston' => array( 'charleston', 'south-carolina' ),
				'Austin'     => array( 'austin', 'texas' ),
			) as $name => $parts ) {
				if ( ! get_term_by( 'slug', $parts[0], 'location' ) ) {
					wp_insert_term( $name, 'location', array(
						'slug'   => $parts[0],
						'parent' => $state_ids[ $parts[1] ],
					) );
				}
			}
		} finally {
			restore_current_blog();
		}
		update_user_meta( $this->manager_id, EXTRACHILL_USERS_LOCAL_SCENE_META_KEY, 'charleston' );

		$this->profiles = array();
		$index          = 0;
		foreach ( array(
			'Test Band'      => array(
				'scene'   => 'charleston',
				'members' => array( $this->manager_id, $this->stale_manager_id ),
				'genres'  => array( 'rock' ),
			),
			'Excluded Band'  => array(
				'scene'   => 'charleston',
				'members' => array( $this->manager_id ),
				'genres'  => array( 'hip-hop' ),
			),
			'Austin Band'    => array(
				'scene'   => 'austin',
				'members' => array( $this->manager_id ),
				'genres'  => array(),
			),
			'Opted Out Band' => array(
				'scene'     => 'charleston',
				'members'   => array( $this->manager_id ),
				'opted_out' => true,
				'genres'    => array(),
			),
		) as $name => $config ) {
			$profile_id                    = $this->create_artist_profile( $name );
			$term_id                       = $this->create_artist_term( 'ls-band-' . ( ++$index ), $profile_id );
			$this->profiles[ $profile_id ] = $config;
			switch_to_blog( $this->artist_blog_id() );
			update_post_meta( $profile_id, '_artist_term_id', $term_id );
			if ( empty( $config['opted_out'] ) ) {
				update_post_meta( $profile_id, '_local_support_available', '1' );
			}
			update_post_meta( $profile_id, '_local_support_scene', $config['scene'] );
			update_post_meta( $profile_id, '_local_city', 'Display City' );
			if ( ! empty( $config['genres'] ) ) {
				$genre_ids = array();
				foreach ( $config['genres'] as $genre_slug ) {
					$term = get_term_by( 'slug', $genre_slug, 'genre' );
					if ( $term ) {
						$genre_ids[] = (int) $term->term_id;
					} else {
						$created     = wp_insert_term( strtoupper( $genre_slug ), 'genre', array( 'slug' => $genre_slug ) );
						$genre_ids[] = is_wp_error( $created ) ? 0 : (int) $created['term_id'];
					}
				}
				wp_set_object_terms( $profile_id, array_filter( $genre_ids ), 'genre', false );
			}
			restore_current_blog();
			foreach ( array_unique( $config['members'] ) as $member_id ) {
				$this->create_artist_membership( (int) $member_id, $profile_id );
			}
		}

		$this->producer_filter_on             = new stdClass();
		$this->producer_filter_on->authorized = array();
	}

	/**
	 * Authorize a producer through the real permission filter.
	 */
	private function authorize_producer( string $producer ): void {
		$this->producer_filter_on->authorized[] = $producer;
		$state                                  = $this->producer_filter_on;
		$this->ec_inject_filter(
			'extrachill_artist_platform_local_support_producer_authorized',
			static function ( $authorized, $candidate_producer ) use ( $state ) {
				return in_array( $candidate_producer, $state->authorized, true );
			},
			100
		);
	}

	public function test_manager_abilities_enforce_the_exact_artist_on_permission_and_execution_paths(): void {
		$get    = wp_get_ability( 'extrachill/artist-get-local-support-availability' );
		$update = wp_get_ability( 'extrachill/artist-update-local-support-availability' );
		$ids    = array_keys( $this->profiles );
		$owned  = $ids[0];
		$other  = $ids[1];

		wp_set_current_user( $this->manager_id );
		$permitted = $get->check_permissions( array( 'id' => $owned ) );
		if ( ! $permitted ) {
			$this->fail( wp_json_encode( array(
				'owned'       => $owned,
				'team_ids'    => $this->user_artist_team_ids( $this->manager_id ),
				'manage'      => ec_can_manage_artist( $this->manager_id, $owned ),
				'artists_for' => ec_get_artists_for_user( $this->manager_id ),
			) ) );
		}
		$this->assertTrue( $permitted );
		$this->assertTrue( $update->check_permissions( array(
			'id'        => $owned,
			'available' => true,
		) ) );

		// Narrow the manager to one artist; the other profiles are denied.
		foreach ( $this->user_artist_team_ids( $this->manager_id ) as $artist_id ) {
			if ( $artist_id !== $other ) {
				$this->assertTrue( ec_remove_artist_membership( $this->manager_id, $artist_id ) );
			}
		}
		$this->create_artist_membership( $this->manager_id, $other );

		$this->assertFalse( $get->check_permissions( array( 'id' => $owned ) ) );
		$this->assertSame( 'artist_access_denied', extrachill_artist_platform_ability_get_local_support_availability( array( 'id' => $owned ) )->get_error_code() );
		$this->assertSame( 'artist_access_denied', extrachill_artist_platform_ability_update_local_support_availability( array(
			'id'        => $owned,
			'available' => false,
		) )->get_error_code() );
	}

	public function test_opt_in_defaults_to_manager_local_scene_and_validates_overrides(): void {
		wp_set_current_user( $this->manager_id );
		$ids   = array_keys( $this->profiles );
		$owned = $ids[0];
		delete_post_meta( $owned, '_local_support_available' );
		delete_post_meta( $owned, '_local_support_scene' );

		$result = extrachill_artist_platform_ability_update_local_support_availability(
			array(
				'id'        => $owned,
				'available' => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			$this->fail( 'update failed: ' . $result->get_error_code() . ' ' . $result->get_error_message() );
		}
		$this->assertTrue( $result['available'] );
		$this->assertSame( 'charleston', $result['scene']['slug'] );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$stored_scene = get_post_meta( $owned, '_local_support_scene', true );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( 'charleston', $stored_scene );

		$invalid = extrachill_artist_platform_ability_update_local_support_availability(
			array(
				'id'         => $owned,
				'available'  => true,
				'scene_slug' => 'made-up-city',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'location_not_found', $invalid->get_error_code() );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$stored_scene = get_post_meta( $owned, '_local_support_scene', true );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( 'charleston', $stored_scene );

		$override = extrachill_artist_platform_ability_update_local_support_availability(
			array(
				'id'         => $owned,
				'available'  => true,
				'scene_slug' => 'austin',
			)
		);
		$this->assertSame( 'austin', $override['scene']['slug'] );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$override_scene = get_post_meta( $owned, '_local_support_scene', true );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( 'austin', $override_scene );
	}

	public function test_opt_in_without_any_scene_points_to_the_info_tab_field(): void {
		$artist_id = array_key_first( $this->profiles );
		switch_to_blog( $this->artist_blog_id() );
		try {
			delete_post_meta( $artist_id, EXTRACHILL_ARTIST_LOCAL_SCENE_META );
		} finally {
			restore_current_blog();
		}
		delete_user_meta( $this->manager_id, EXTRACHILL_USERS_LOCAL_SCENE_META_KEY );
		delete_user_meta( $this->manager_id, EXTRACHILL_USERS_DEFAULT_EVENT_LOCATION_META_KEY );

		$result = extrachill_artist_platform_update_local_support_availability( $artist_id, true, null, $this->manager_id );

		$this->assertWPError( $result );
		$this->assertSame( 'local_support_scene_required', $result->get_error_code() );
		// Plain wording that names the Info tab's "Local Scene" field (#1573).
		$this->assertSame( "Set your artist's Local Scene on the Info tab first.", $result->get_error_message() );
		$this->assertStringNotContainsStringIgnoringCase( 'canonical', $result->get_error_message() );
	}

	public function test_opt_out_immediately_removes_artist_from_candidate_resolution(): void {
		// Candidate resolution requires canonical artist term IDs, which serialize
		// through the MySQL-only binding lock.
		$this->ec_require_mysql_advisory_locks();
		$this->authorize_producer( 'extrachill-events-local-support' );
		$ids   = array_keys( $this->profiles );
		$owned = $ids[0];
		$excl  = $ids[1];
		wp_set_current_user( $this->manager_id );

		$before = extrachill_artist_platform_resolve_local_support_candidates( 'extrachill-events-local-support', 'charleston' );
		if ( is_wp_error( $before ) ) {
			$this->fail( 'resolve failed: ' . $before->get_error_code() . ' ' . $before->get_error_message() );
		}
		$this->assertSame( array( $owned, $excl ), array_map( 'intval', array_column( $before['candidates'], 'artist_profile_id' ) ) );

		extrachill_artist_platform_ability_update_local_support_availability( array(
			'id'        => $owned,
			'available' => false,
		) );
		$after = extrachill_artist_platform_resolve_local_support_candidates( 'extrachill-events-local-support', 'charleston' );
		$this->assertSame( array( $excl ), array_map( 'intval', array_column( $after['candidates'], 'artist_profile_id' ) ) );
	}

	public function test_private_candidate_contract_filters_and_discloses_only_valid_manager_ids(): void {
		// Candidate resolution requires canonical artist term IDs, which serialize
		// through the MySQL-only binding lock.
		$this->ec_require_mysql_advisory_locks();
		$this->authorize_producer( 'extrachill-events-local-support' );
		$ids   = array_keys( $this->profiles );
		$owned = $ids[0];
		$excl  = $ids[1];
		wp_set_current_user( 0 );

		$ability = wp_get_ability( 'extrachill/artist-query-local-support-candidates' );
		$input   = array(
			'producer'           => 'extrachill-events-local-support',
			'scene_slug'         => 'charleston',
			'genres'             => array( 'rock' ),
			'exclude_artist_ids' => array( $excl ),
		);

		$this->assertFalse( $ability->check_permissions( $input ) );
		$this->assertSame( 'local_support_producer_forbidden', extrachill_artist_platform_ability_query_local_support_candidates( $input )->get_error_code() );

		$this->authorize_producer( 'extrachill-events-local-support' );
		$this->assertTrue( $ability->check_permissions( $input ) );
		$result = $ability->execute( $input );

		$this->assertNotEmpty( $result['candidates'] );
		$candidate = $result['candidates'][0];
		$this->assertSame( $owned, (int) $candidate['artist_profile_id'] );
		$this->assertSame( 'Display City', $candidate['local_city'] );
		$this->assertArrayNotHasKey( 'email', $candidate );
		$this->assertArrayNotHasKey( 'phone', $candidate );
		$this->assertArrayNotHasKey( 'subscribers', $candidate );
		$this->assertStringNotContainsString( '@example.com', wp_json_encode( $result ) );
	}

	public function test_genre_filter_intersects_resolved_slugs_instead_of_exact_matching(): void {
		// Candidate resolution requires canonical artist term IDs, which serialize
		// through the MySQL-only binding lock.
		$this->ec_require_mysql_advisory_locks();
		$this->authorize_producer( 'extrachill-events-local-support' );
		$ids   = array_keys( $this->profiles );
		$owned = $ids[0];
		$excl  = $ids[1];

		// 'rap' resolves to the hip-hop slug; the free-text legacy values would
		// never survive an exact string comparison.
		$result = extrachill_artist_platform_resolve_local_support_candidates(
			'extrachill-events-local-support',
			'charleston',
			array( 'rap' )
		);
		if ( is_wp_error( $result ) ) {
			$this->fail( 'resolve failed: ' . $result->get_error_code() . ' ' . $result->get_error_message() );
		}
		if ( array( $excl ) !== array_map( 'intval', array_column( $result['candidates'], 'artist_profile_id' ) ) ) {
			switch_to_blog( $this->artist_blog_id() );
			$debug = array(
				'available' => get_posts( array(
					'post_type'   => 'artist_profile',
					'post_status' => 'publish',
					'fields'      => 'ids',
					'meta_key'    => EXTRACHILL_ARTIST_LOCAL_SUPPORT_AVAILABLE_META,
					'meta_value'  => '1',
				) ),
				'term_ids'  => array_map( fn( $id ) => ec_get_artist_term_id( $id ), array_keys( $this->profiles ) ),
				'managers'  => array_map( fn( $id ) => $this->artist_team_member_ids( $id ), array_keys( $this->profiles ) ),
				'scenes'    => array_map( fn( $id ) => get_post_meta( $id, EXTRACHILL_ARTIST_LOCAL_SUPPORT_SCENE_META, true ), array_keys( $this->profiles ) ),
			);
			restore_current_blog();
			$this->fail( wp_json_encode( $debug ) );
		}
		$this->assertSame( array( $excl ), array_map( 'intval', array_column( $result['candidates'], 'artist_profile_id' ) ) );

		$unresolvable = extrachill_artist_platform_resolve_local_support_candidates(
			'extrachill-events-local-support',
			'charleston',
			array( 'idk' )
		);
		$this->assertSame( array(), $unresolvable['candidates'] );
		$this->assertGreaterThan( 0, $owned );
	}
}
