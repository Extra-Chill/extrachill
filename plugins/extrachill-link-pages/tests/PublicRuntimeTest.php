<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class PublicRuntimeTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
		$this->create_link_page( 40, array( 'post_title' => 'Legacy Page', 'post_name' => 'legacy-page' ) );
		$this->create_profile();
		$this->create_place();
		$this->request( '/', 'example.test' );
	}

	private function assignPostOwner(): void {
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
	}

	public function test_generic_persistence_preserves_defaults_ids_and_does_not_write_on_read(): void {
		$image = $this->create_image( 55 );
		$page_saves = $this->spy_action( 'ec_link_page_save' );
		$purges = $this->spy_action( 'extrachill_cache_purge_post' );
		$this->assignPostOwner();
		$saved_hooks = $this->spy_action( 'ec_link_page_persistence_saved' );
		$before = $this->stored_meta();
		$data = ec_read_link_page_persistence( 40 );
		$this->assertSame( '#121212', $data['css_vars']['--link-page-background-color'] );
		$this->assertSame( $before, $this->stored_meta() );

		$invalid = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--bad' => 'x' ) ) );
		$this->assertSame( 'unsupported_link_page_css_var', $this->error_code( $invalid ) );
		$this->assertSame( $before, $this->stored_meta() );

		$saved = ec_save_link_page_persistence( 40, array(
			'bio' => '<b>Short</b>',
			'links' => array( array( 'id' => 'new-1', 'section_title' => '<b>Listen</b>', 'links' => array( array( 'id' => '', 'link_text' => '<i>Song</i>', 'link_url' => 'https://example.com/song' ) ) ) ),
			'css_vars' => array( '--link-page-text-color' => '#ABC', '--link-page-card-bg-color' => '#fff' ),
			'redirect_enabled' => true,
			'redirect_target_url' => 'https://example.com/live',
			'background_image_id' => 55,
		) );
		$this->assertSame( '40-section-1', $saved['links'][0]['id'] );
		$this->assertSame( '40-link-1', $saved['links'][0]['links'][0]['id'] );
		$this->assertSame( 'Short', $saved['bio'] );
		$this->assertArrayNotHasKey( '--bad', get_post_meta( 40, '_link_page_custom_css_vars', true ) );
		$this->assertSame( $image, $saved['background_image_url'] );
		$this->assertSame( array( 40 ), array_column( $saved_hooks->getArrayCopy(), 0 ) );
		$this->assertCount( 0, $page_saves );
		$this->assertCount( 0, $purges );
	}

	public function test_owner_neutral_creation_detects_slug_and_owner_collisions_and_compensates(): void {
		$this->assignPostOwner();
		$this->assertSame( 40, ec_create_owned_link_page( 'post:4:profile:20', 'Existing', 'unused' ) );
		$this->assertSame( 'link_page_slug_conflict', $this->error_code( ec_create_owned_link_page( 'term:7:place:30', 'Place', 'legacy-page' ) ) );
		$before = $this->stored_posts();
		add_filter( 'wp_insert_post_data', static fn( $data ) => array( 'post_name' => $data['post_name'] . '-2' ) + $data );
		$this->assertSame( 'link_page_slug_conflict', $this->error_code( ec_create_owned_link_page( 'term:7:place:30', 'Place', 'place' ) ) );
		$this->assertSame( $before, $this->stored_posts() );
	}

	public function test_owner_locked_provisioning_reports_winner_without_breaking_integer_wrapper(): void {
		$first = ec_provision_owned_link_page( 'term:7:place:30', 'Place', 'place' );
		$this->assertTrue( $first['created'] );
		$this->assertIsInt( $first['link_page_id'] );
		$this->assertSame( array( 'GET' => 1, 'RELEASE' => 1 ), array_count_values( $this->lock_queries ) );
		$second = ec_provision_owned_link_page( 'term:7:place:30', 'Ignored', 'other' );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['link_page_id'], $second['link_page_id'] );
		$this->assertSame( array( 'GET' => 2, 'RELEASE' => 2 ), array_count_values( $this->lock_queries ) );
		$this->assertSame( $first['link_page_id'], ec_create_owned_link_page( 'term:7:place:30', 'Ignored', 'other' ) );
	}

	public function test_composed_save_finalizes_under_exact_lock_before_one_success_hook(): void {
		$hooks = array();
		foreach ( array( 'ec_test_owner_finalized', 'ec_link_page_persistence_saved' ) as $hook ) {
			add_action( $hook, static function () use ( &$hooks, $hook ) { $hooks[] = $hook; } );
		}
		update_post_meta( 40, '_link_page_bio_text', 'Before' );
		$result = ec_save_link_page_persistence_composed(
			40,
			array( 'bio' => 'After' ),
			function ( $link_page_id, $persistence ) use ( &$finalizer_lock ) {
				$finalizer_lock = array(
					$this->lock_is_held(),
					$GLOBALS['ec_link_page_lock_scope']['link_page_id'] ?? 0,
				);
				do_action( 'ec_test_owner_finalized', $link_page_id, $persistence['bio'] );
				return true;
			}
		);

		$this->assertSame( 'After', $result['bio'] );
		$this->assertSame( array( true, 40 ), $finalizer_lock );
		$this->assertSame( array( 'ec_test_owner_finalized', 'ec_link_page_persistence_saved' ), $hooks );
		$this->assertSame( 1, count( array_keys( $hooks, 'ec_link_page_persistence_saved', true ) ) );
	}

	public function test_composed_save_finalizer_failure_restores_generic_storage_without_success_hook(): void {
		$saved = $this->spy_action( 'ec_link_page_persistence_saved' );
		update_post_meta( 40, '_link_page_bio_text', 'Before' );
		$result = ec_save_link_page_persistence_composed(
			40,
			array( 'bio' => 'After' ),
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); }
		);

		$this->assertSame( 'owner_finalization_failed', $this->error_code( $result ) );
		$this->assertSame( 'Before', get_post_meta( 40, '_link_page_bio_text', true ) );
		$this->assertCount( 0, $saved );
	}

	public function test_composed_profile_image_save_rolls_back_image_and_source_tracking(): void {
		$seeded = ec_save_link_page_persistence(
			40,
			array(
				'profile_image_id'        => 155,
				'profile_image_source_id' => 55,
			)
		);
		$this->assertSame( 155, $seeded['profile_image_id'] );
		$this->assertFalse( $seeded['profile_image_is_owned'] );

		$result = ec_save_link_page_persistence_composed(
			40,
			array( 'profile_image_id' => 200 ),
			function ( $id, $data ) {
				$this->assertSame( 200, $data['profile_image_id'] );
				$this->assertTrue( $data['profile_image_is_owned'] );
				$this->assertSame( '', get_post_meta( $id, '_link_page_profile_image_source_id', true ) );
				return new WP_Error( 'owner_finalization_failed', 'Failed.' );
			}
		);

		$this->assertSame( 'owner_finalization_failed', $this->error_code( $result ) );
		$restored = ec_read_link_page_persistence( 40 );
		$this->assertSame( 155, $restored['profile_image_id'] );
		$this->assertFalse( $restored['profile_image_is_owned'] );
		$this->assertSame( '55', get_post_meta( 40, '_link_page_profile_image_source_id', true ) );
	}

	public function test_composed_save_reports_compensation_failure_with_finalizer_cause(): void {
		$saved = $this->spy_action( 'ec_link_page_persistence_saved' );
		update_post_meta( 40, '_link_page_bio_text', 'Before' );
		$this->fail_meta_writes( 2 );
		$result = ec_save_link_page_persistence_composed(
			40,
			array( 'bio' => 'After' ),
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); }
		);

		$this->assertSame( 'link_page_save_compensation_failed', $this->error_code( $result ) );
		$this->assertSame( 'owner_finalization_failed', $result->get_error_data()['cause'] );
		$this->assertCount( 0, $saved );
	}

	public function test_composed_provision_finalizes_under_page_lock_before_one_creation_hook(): void {
		$hooks = array();
		foreach ( array( 'ec_test_owner_finalized', 'ec_owned_link_page_created' ) as $hook ) {
			add_action( $hook, static function () use ( &$hooks, $hook ) { $hooks[] = $hook; } );
		}
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Place',
			'place',
			function ( $link_page_id, $owner_reference ) use ( &$finalizer_lock ) {
				$finalizer_lock = array(
					$this->lock_is_held(),
					$GLOBALS['ec_link_page_lock_scope']['link_page_id'] ?? 0,
				);
				do_action( 'ec_test_owner_finalized', $link_page_id, $owner_reference );
				return true;
			}
		);

		$this->assertTrue( $result['created'] );
		$this->assertSame( array( true, $result['link_page_id'] ), $finalizer_lock );
		$this->assertSame( array( 'GET' => 2, 'RELEASE' => 2 ), array_count_values( $this->lock_queries ) );
		$this->assertFalse( $this->lock_is_held() );
		$this->assertSame( array( 'ec_test_owner_finalized', 'ec_owned_link_page_created' ), $hooks );
		$this->assertSame( 1, count( array_keys( $hooks, 'ec_owned_link_page_created', true ) ) );
	}

	public function test_composed_existing_provision_finalizes_under_exact_lock_without_creation_hook(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		$existing = ec_provision_owned_link_page( 'term:7:place:30', 'Place', 'place' );
		$created->exchangeArray( array() );
		$this->lock_queries = array();
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Ignored',
			'other',
			function ( $link_page_id, $owner_reference ) use ( &$existing_finalizer ) {
				$existing_finalizer = array(
					$link_page_id,
					$owner_reference,
					$this->lock_is_held(),
					$GLOBALS['ec_link_page_lock_scope']['link_page_id'] ?? 0,
				);
				return true;
			}
		);

		$this->assertSame( array( 'link_page_id' => $existing['link_page_id'], 'created' => false ), $result );
		$this->assertSame( array( $existing['link_page_id'], 'term:7:place:30', true, $existing['link_page_id'] ), $existing_finalizer );
		$this->assertSame( array( 'GET' => 2, 'RELEASE' => 2 ), array_count_values( $this->lock_queries ) );
		$this->assertCount( 0, $created );
	}

	public function test_composed_existing_provision_finalizer_failure_preserves_page(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		$existing = ec_provision_owned_link_page( 'term:7:place:30', 'Place', 'place' );
		$before_posts = $this->stored_posts();
		$before_meta  = $this->stored_meta();
		$created->exchangeArray( array() );
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Ignored',
			'other',
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); }
		);

		$this->assertSame( 'owner_finalization_failed', $this->error_code( $result ) );
		$this->assertSame( $before_posts, $this->stored_posts() );
		$this->assertSame( $before_meta, $this->stored_meta() );
		$this->assertSame( $existing['link_page_id'], ec_get_link_page_id_for_owner( 'term:7:place:30' ) );
		$this->assertCount( 0, $created );
	}

	public function test_composed_existing_provision_finalizer_context_leak_fails_closed(): void {
		$existing = ec_provision_owned_link_page( 'term:7:place:30', 'Place', 'place' );
		$before = $this->stored_posts();
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Ignored',
			'other',
			static function () { switch_to_blog( 7 ); return true; }
		);

		$this->assertSame( 'link_page_mutation_finalizer_context_leak', $this->error_code( $result ) );
		$this->assertSame( 13, get_current_blog_id() );
		$this->assertSame( $before, $this->stored_posts() );
		$this->assertSame( $existing['link_page_id'], ec_get_link_page_id_for_owner( 'term:7:place:30' ) );
	}

	public function test_composed_provision_finalizer_failure_removes_page_without_creation_hook(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		$before = $this->stored_posts();
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Place',
			'place',
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); }
		);

		$this->assertSame( 'owner_finalization_failed', $this->error_code( $result ) );
		$this->assertSame( $before, $this->stored_posts() );
		$this->assertCount( 0, $created );
	}

	public function test_failed_composed_force_provision_restores_replaced_page(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		$this->assignPostOwner();
		$before = $this->stored_posts();
		$result = ec_provision_owned_link_page_composed(
			'post:4:profile:20',
			'Replacement',
			'legacy-page',
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); },
			true
		);

		$this->assertSame( 'owner_finalization_failed', $this->error_code( $result ) );
		$this->assertSame( $before, $this->stored_posts() );
		$this->assertSame( 'legacy-page', get_post_field( 'post_name', 40 ) );
		$this->assertSame( array( 'post:4:profile:20' ), ec_get_stored_link_page_owner_references( 40 ) );
		$this->assertCount( 0, $created );
	}

	public function test_composed_provision_reports_creation_compensation_failure(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		add_filter( 'pre_delete_post', '__return_false' );
		$result = ec_provision_owned_link_page_composed(
			'term:7:place:30',
			'Place',
			'place',
			static function () { return new WP_Error( 'owner_finalization_failed', 'Failed.' ); }
		);

		$this->assertSame( 'link_page_creation_compensation_failed', $this->error_code( $result ) );
		$this->assertSame( 'owner_finalization_failed', $result->get_error_data()['cause'] );
		$this->assertCount( 0, $created );
	}

	public function test_composed_mutation_api_signatures_and_finalizer_validation_are_exact(): void {
		$signatures = array(
			'ec_save_link_page_persistence_composed' => array( 3, 3 ),
			'ec_provision_owned_link_page_composed'  => array( 4, 6 ),
		);
		foreach ( $signatures as $function => $expected ) {
			$reflection = new ReflectionFunction( $function );
			$this->assertSame( $expected, array( $reflection->getNumberOfRequiredParameters(), $reflection->getNumberOfParameters() ) );
		}
		$this->assertSame( 'invalid_link_page_mutation_finalizer', $this->error_code( ec_save_link_page_persistence_composed( 40, array(), null ) ) );
		$this->assertSame( 'invalid_link_page_mutation_finalizer', $this->error_code( ec_provision_owned_link_page_composed( 'term:7:place:30', 'Place', 'place', null ) ) );
	}

	public function test_owner_locked_precondition_denial_creates_nothing(): void {
		$created = $this->spy_action( 'ec_owned_link_page_created' );
		$before = $this->stored_posts();
		$result = ec_provision_owned_link_page( 'term:7:place:30', 'Denied', 'denied', false, static function () { return new WP_Error( 'revoked', 'Revoked.' ); } );
		$this->assertSame( 'revoked', $result->get_error_code() );
		$this->assertSame( $before, $this->stored_posts() );
		$this->assertCount( 0, $created );
	}

	public function test_owner_locked_precondition_is_contained_and_fails_closed(): void {
		$cases = array(
			'link_page_provision_precondition_context_leak' => static function () { switch_to_blog( 7 ); return true; },
			'link_page_provision_precondition_exception' => static function () { throw new RuntimeException( 'failed' ); },
			'link_page_provision_precondition_invalid_result' => static function () { return 'yes'; },
		);
		foreach ( $cases as $code => $callback ) {
			$before = $this->stored_posts();
			$result = ec_provision_owned_link_page( 'term:7:place:30', 'Denied', 'denied', false, $callback );
			$this->assertSame( $code, $result->get_error_code() );
			$this->assertSame( $before, $this->stored_posts() );
			$this->assertSame( 13, get_current_blog_id() );
		}

		$before = $this->stored_posts();
		$result = ec_provision_owned_link_page(
			'term:7:place:30',
			'Denied',
			'denied',
			false,
			static function () {
				switch_to_blog( 7 );
				$GLOBALS['_wp_switched_stack'] = array();
				add_action( 'switch_blog', static function (): void { $GLOBALS['blog_id'] = 7; } );
				return true;
			}
		);
		remove_all_actions( 'switch_blog' );
		add_action( 'switch_blog', 'wp_switch_roles_and_user', 1, 2 );
		$this->route_to( 13 );
		$this->assertSame( 'link_page_provision_precondition_restore_failed', $result->get_error_code() );
		$this->assertSame( $before, $this->stored_posts() );
	}

	public function test_stored_projection_renders_without_owner_provider_and_rejects_corruption(): void {
		$image = $this->create_image( 55 );
		$id = ec_create_owned_link_page( 'term:7:place:30', 'Stored Place', 'stored-place' );
		$record = ec_save_link_page_public_projection_snapshot(
			$id,
			'term:7:place:30',
			array(
				'display_title'   => 'Stale Owner Title',
				'bio'             => "Public snapshot\nSecond line",
				'profile_img_url' => 'https://media.example/place.jpg',
				'social_links'    => array( array( 'type' => 'web', 'url' => 'https://place.example' ) ),
				'body_attributes' => array( 'data-owner-type' => 'place' ),
				'seo'             => array(
					'canonical'   => 'https://place.example/events/live%20music/',
					'description' => "Venue description\nSecond line",
					'schema'      => array( array( '@type' => 'Place', 'url' => 'https://place.example/events/live%20music/', 'description' => "Venue description\nSecond line", 'image' => 'https://media.example/place.jpg' ) ),
				),
			)
		);
		$this->assertIsArray( $record );
		$projection = ec_get_link_page_public_projection( $id );
		$this->assertSame( 'Stored Place', $projection['display_title'] );
		$this->assertSame( '', $projection['bio'] );
		$this->assertSame( '', $projection['profile_img_url'] );
		$this->assertArrayNotHasKey( 'image', $projection['seo']['schema'][0] );
		$this->assertIsArray( ec_save_link_page_persistence( $id, array( 'bio' => "<b>Page bio</b>\n\nSecond paragraph", 'display_title' => 'Page Title', 'profile_image_id' => 55 ) ) );
		$projection = ec_get_link_page_public_projection( $id );
		$this->assertSame( "Page bio\n\nSecond paragraph", $projection['bio'] );
		$this->assertSame( 'Page Title', $projection['display_title'] );
		$this->assertSame( $image, $projection['profile_img_url'] );
		$this->assertSame( $image, $projection['seo']['schema'][0]['image'] );
		$this->assertSame( 'https://place.example/events/live%20music/', $projection['seo']['schema'][0]['url'] );
		$this->assertSame( "Venue description\nSecond line", $projection['seo']['schema'][0]['description'] );
		$this->assertSame( 'place', $projection['body_attributes']['data-owner-type'] );
		$this->assertIsCallable( $projection['social_renderer'] );

		$record['owner_checksum'] = str_repeat( '0', 64 );
		update_post_meta( $id, EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY, $record );
		$corrupt = ec_get_link_page_public_projection( $id );
		$this->assertSame( 'link_page_public_snapshot_corrupt', $corrupt->get_error_code() );
		$this->assertSame( 500, $corrupt->get_error_data()['status'] );
	}

	public function test_stored_social_links_keep_custom_labels_and_reject_other_keys(): void {
		$id      = ec_create_owned_link_page( 'term:7:place:30', 'Stored Place', 'stored-place' );
		$project = static function ( array $social ) use ( $id ) {
			return ec_save_link_page_public_projection_snapshot(
				$id,
				'term:7:place:30',
				array(
					'display_title' => 'Stored Place',
					'social_links'  => array( $social ),
				)
			);
		};
		$merch   = array(
			'type' => 'custom',
			'url'  => 'https://merch.example',
		);
		$web     = array(
			'type' => 'web',
			'url'  => 'https://place.example',
		);

		$this->assertIsArray( $project( $merch + array( 'custom_label' => '<b>Merch</b>' ) ) );
		$projection = ec_get_link_page_public_projection( $id );
		$this->assertSame( array( $merch + array( 'custom_label' => 'Merch' ) ), $projection['social_links'] );
		$this->assertStringContainsString( 'aria-label="Merch"', ec_render_link_page_social_links( $projection['social_links'] ) );

		$this->assertIsArray( $project( $web + array( 'custom_label' => '' ) ) );
		$this->assertSame( array( $web ), ec_get_link_page_public_projection( $id )['social_links'] );
		$this->assertSame( 'invalid_link_page_public_snapshot', $project( $web + array( 'id' => 'social-1' ) )->get_error_code() );
	}

	public function test_stored_schema_rejects_invalid_utf8_controls_and_oversize_values(): void {
		foreach ( array( "\xC3\x28", "unsafe\x01control", str_repeat( 'x', 2049 ) ) as $invalid ) {
			$this->assertFalse( ec_validate_link_page_public_schema_value( array( 'description' => $invalid ) ) );
		}
		$this->assertTrue( ec_validate_link_page_public_schema_value( array( 'description' => "Line one\nLine two", 'url' => 'https://example.com/live%20music/' ) ) );
	}

	public function test_force_creation_replaces_owner_and_preserves_requested_slug(): void {
		$this->assignPostOwner();
		$id = ec_create_owned_link_page( 'post:4:profile:20', 'Replacement', 'legacy-page', true );

		$this->assertIsInt( $id );
		$this->assertNotSame( 40, $id );
		$this->assertSame( 'legacy-page', get_post_field( 'post_name', $id ) );
		$this->assertSame( 'legacy-page-replaced-40', get_post_field( 'post_name', 40 ) );
		$this->assertSame( 'post:4:profile:20', ec_get_link_page_owner( $id )['reference'] );
		$this->assertSame( array(), ec_get_stored_link_page_owner_references( 40 ) );
	}

	public function test_term_owner_uses_same_create_read_save_and_public_projection_runtime(): void {
		$id = ec_create_owned_link_page( 'term:7:place:30', 'Term Page', 'term-page' );
		$this->assertIsInt( $id );
		$this->assertSame( 'term:7:place:30', ec_get_link_page_owner( $id )['reference'] );
		ec_register_link_page_public_projection_provider( 'term-fixture', static function ( $context ) {
			return 'term' === $context['owner']['kind'] ? array( 'display_title' => 'Term Page', 'bio' => 'Term bio', 'tracking_url' => 'https://api.example/click' ) : null;
		} );
		$projection = ec_get_link_page_public_projection( $id );
		$this->assertSame( 'Term Page', $projection['display_title'] );
		$this->assertSame( 'https://extrachill.link/term-page/', $projection['_context']['public_url'] );
		$this->assertIsArray( ec_save_link_page_persistence( $id, array( 'bio' => 'Saved' ) ) );
		ec_with_blog( 7, static fn() => wp_delete_term( 30, 'place' ) );
		$this->assertSame( 'invalid_link_page_owner_object', $this->error_code( ec_get_link_page_public_projection( $id ) ) );
	}

	public function test_legacy_fixture_projection_preserves_public_contract_without_generic_branches(): void {
		$this->assignPostOwner();
		ec_register_link_page_public_projection_provider( 'legacy-fixture', static function ( $context ) {
			if ( 'post:4:profile:20' !== $context['owner_reference'] ) return null;
			return array(
				'display_title' => 'Legacy Owner',
				'bio' => 'Legacy bio',
				'profile_img_url' => 'https://media.example/profile.jpg',
				'body_attributes' => array( 'data-extrch-artist-id' => '20', 'data-extrch-permissions-api-url' => 'https://api.example/permissions' ),
				'social_links' => array( array( 'type' => 'web', 'url' => 'https://example.com' ) ),
				'social_renderer' => static function () { return '<div class="extrch-link-page-socials"></div>'; },
				'seo' => array( 'og_type' => 'profile' ),
				'tracking_url' => 'https://api.example/analytics/click',
				'css_vars' => array( '--link-page-title-font-family' => 'Artist Font' ),
			);
		} );
		$projection = ec_get_link_page_public_projection( 40 );
		$this->assertSame( 'Legacy Page', $projection['display_title'] );
		$this->assertSame( '', $projection['profile_img_url'] );
		$this->assertSame( '20', $projection['body_attributes']['data-extrch-artist-id'] );
		$this->assertSame( 'Artist Font', $projection['css_vars']['--link-page-title-font-family'] );
		$this->assertSame( 'https://extrachill.link/legacy-page/', ec_get_link_page_public_url( 40 ) );
		$html = ec_render_link_page_section( array( 'section_title' => 'Listen', 'links' => array( array( 'link_text' => 'Song', 'link_url' => 'https://youtube.com/watch?v=abcdefghijk' ) ) ), 40, true );
		$this->assertStringContainsString( 'extrch-link-button-wrapper', $html );
		$this->assertStringContainsString( 'extrch-share-item-trigger', $html );
		$this->assertStringContainsString( 'extrch-youtube-embed-link', $html );
	}

	public function test_projection_registry_is_deterministic_fail_closed_and_context_safe(): void {
		$this->assignPostOwner();
		ec_register_link_page_public_projection_provider( 'z', static function () use ( &$order ) { $order[] = 'z'; return null; }, 20 );
		ec_register_link_page_public_projection_provider( 'a', static function () use ( &$order ) { $order[] = 'a'; return array( 'display_title' => 'Page' ); }, 5 );
		$this->assertSame( 'Legacy Page', ec_get_link_page_public_projection( 40 )['display_title'] );
		$this->assertSame( array( 'a', 'z' ), $order );
		$this->assertFalse( method_exists( ec_link_page_public_projection_registry(), 'unregister' ) );

		$this->clear_providers();
		ec_register_link_page_public_projection_provider( 'leak', static function () { switch_to_blog( 7 ); return array( 'display_title' => 'Unsafe' ); } );
		$this->assertSame( 'link_page_public_projection_provider_context_leak', $this->error_code( ec_get_link_page_public_projection( 40 ) ) );
		$this->assertSame( 13, get_current_blog_id() );
	}

	public function test_live_projection_provider_preserves_explicit_404_status(): void {
		$this->assignPostOwner();
		ec_register_link_page_public_projection_provider( 'missing-owner', static function () { return new WP_Error( 'public_owner_unavailable', 'Unavailable.', array( 'status' => 404 ) ); } );
		$result = ec_get_link_page_public_projection( 40 );
		$this->assertSame( 'public_owner_unavailable', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_core_sitemap_requests_are_left_to_core(): void {
		$this->request( '/wp-sitemap.xml', 'extrachill.link', array() );
		set_query_var( 'sitemap', 'index' );
		$redirects = array();
		$capture   = static function ( $terminate, $url ) use ( &$redirects ) {
			$redirects[] = $url;
			return false;
		};
		add_filter( 'ec_link_page_terminate_request', $capture, 10, 2 );
		ec_resolve_link_page_public_query();
		$this->assertSame( array(), $redirects );
		$this->assertFalse( isset( $GLOBALS['wp_query']->queried_object_id ) );
	}

	public function test_resolved_page_clears_home_flags(): void {
		// Regression: on the dedicated site the bare slug parses as the blog
		// home, so is_home() stayed true and analytics skipped view tracking.
		$this->request( '/legacy-page/', 'extrachill.link', array( 'is_home' => true, 'is_archive' => true ) );
		ec_resolve_link_page_public_query();
		$this->assertTrue( $GLOBALS['wp_query']->is_singular );
		$this->assertFalse( $GLOBALS['wp_query']->is_home );
		$this->assertFalse( $GLOBALS['wp_query']->is_archive );
	}

	public function test_canonical_guard_uses_the_requested_host_not_server_name(): void {
		// Regression: nginx sets SERVER_NAME to the vhost's first name
		// (extrachill.com), so the guard never matched and core 301'd
		// /slug to /slug/ on the Link Pages site.
		$_SERVER['SERVER_NAME'] = 'extrachill.com';
		$_SERVER['HTTP_HOST']   = 'extrachill.link';
		$this->assertFalse( ec_prevent_link_page_public_canonical_redirect( 'https://extrachill.link/band/', 'https://extrachill.link/band' ) );
		$this->assertFalse( ec_prevent_link_page_public_canonical_redirect( 'https://extrachill.link/band/', '' ) );
		$_SERVER['HTTP_HOST'] = 'extrachill.com';
		$this->assertSame( 'https://extrachill.com/x/', ec_prevent_link_page_public_canonical_redirect( 'https://extrachill.com/x/', 'https://extrachill.com/x' ) );
	}

	public function test_public_routing_root_valid_unknown_extra_chill_www_and_head_contracts(): void {
		$this->request( '/legacy-page/' );
		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		ec_resolve_link_page_public_query();
		$this->assertSame( 200, $this->status );
		$this->assertSame( 40, $GLOBALS['wp_query']->queried_object_id );
		$this->assertFalse( $GLOBALS['wp_query']->is_404 );
		$this->assertFalse( ec_prevent_link_page_public_canonical_redirect( 'redirect', 'request' ) );

		wp_update_post( array( 'ID' => 40, 'post_name' => 'extra-chill' ) );
		$this->request( '/' );
		ec_resolve_link_page_public_query();
		$this->assertSame( 40, $GLOBALS['wp_query']->queried_object_id );
		wp_update_post( array( 'ID' => 40, 'post_name' => 'legacy-page' ) );

		foreach ( array( '/missing/', '/missing/tab/' ) as $path ) {
			$this->request( $path, 'www.extrachill.link', array( 'is_home' => true ) );
			ec_resolve_link_page_public_query();
			$this->assertNull( $this->redirect, $path );
			$this->assertSame( 404, $this->status, $path );
			$this->assertTrue( $GLOBALS['wp_query']->is_404, $path );
			$this->assertFalse( $GLOBALS['wp_query']->is_home, $path );
			$this->assertFalse( is_front_page(), $path );
		}

		$this->request( '/extra-chill/', 'www.extrachill.link' );
		ec_resolve_link_page_public_query();
		$this->assertSame( array( 'https://extrachill.link/', 301, false ), $this->redirect );
	}

	public function test_unknown_slug_delegates_to_query_set_404(): void {
		$this->request( '/missing/', 'extrachill.link', array( 'is_home' => true ) );
		$delegated = $this->spy_action( 'set_404' );

		ec_resolve_link_page_public_query();

		$this->assertSame( array( array( $GLOBALS['wp_query'] ) ), $delegated->getArrayCopy() );
		$this->assertSame( 404, $this->status );
	}

	public function test_resolved_public_query_sets_truthful_singular_post_contract(): void {
		$this->assignPostOwner();
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a new request.
		$setup           = $this->spy_action( 'the_post' );
		$this->request( '/legacy-page/' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		ec_resolve_link_page_public_query();
		$this->assertSame( 200, $this->status );
		$this->assertSame( 40, get_the_ID() );
		$this->assertSame( 40, $GLOBALS['post']->ID );
		$this->assertSame( 40, $GLOBALS['wp_query']->post->ID );
		$this->assertSame( -1, $GLOBALS['wp_query']->current_post );
		$this->assertSame( array( 40 ), array_map( static fn( $call ) => $call[0]->ID, $setup->getArrayCopy() ) );
	}

	public function test_public_template_wins_over_theme_router_that_replaces_singular_template(): void {
		$this->assignPostOwner();
		$this->request( '/legacy-page/' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		ec_resolve_link_page_public_query();

		// Mirror a theme router registered at the default priority that
		// unconditionally swaps in its own singular template (the Extra Chill
		// theme's extrachill_route_templates does exactly this for is_single()).
		add_filter(
			'template_include',
			static function ( $template ) {
				return '/theme/inc/single/single-post.php';
			},
			10
		);

		$this->assertSame( PHP_INT_MAX, has_filter( 'template_include', 'ec_link_page_public_template' ), 'The public template filter must run after every theme router.' );

		$template = apply_filters( 'template_include', '/theme/index.php' );
		$this->assertSame( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/single-link-page.php', $template );
	}

	public function test_css_variable_block_preserves_quoted_font_families(): void {
		$block = ec_link_page_css_variables_style_block(
			array(
				'--link-page-title-font-family' => "'Loft Sans', Helvetica, Arial, sans-serif",
				'--link-page-body-font-family'  => '"Open Sans", sans-serif',
				'--link-page-background-color'  => '#121212',
				'--link-page-unset'             => null,
			),
			'extrch-link-page-custom-vars'
		);
		$this->assertStringContainsString( "--link-page-title-font-family:'Loft Sans', Helvetica, Arial, sans-serif;", $block );
		$this->assertStringContainsString( '--link-page-body-font-family:"Open Sans", sans-serif;', $block );
		$this->assertStringContainsString( '--link-page-background-color:#121212;', $block );
		$this->assertStringNotContainsString( '&#039;', $block, 'CSS values must not be HTML-entity escaped inside a style element.' );
		$this->assertStringNotContainsString( '&quot;', $block );
		$this->assertStringNotContainsString( '--link-page-unset', $block );
	}

	public function test_css_variable_block_neutralises_style_breakout_sequences(): void {
		$block = ec_link_page_css_variables_style_block( array( '--x' => 'a</style><script>1</script>{b};c' ) );
		$this->assertStringNotContainsString( '</style>', substr( $block, 0, -8 ), 'A value must not be able to close the style element early.' );
		$this->assertStringNotContainsString( '{b}', $block );
		$this->assertSame( 1, substr_count( $block, '</style>' ) );
	}

	public function test_pageview_origin_answer_claims_only_own_link_pages(): void {
		$this->assignPostOwner();

		$this->assertTrue(
			ec_answer_link_page_pageview_origin_host( false, 'extrachill.link', 40 ),
			'A Link Page served on this runtime\'s public host must be claimed.'
		);
		$this->assertTrue(
			ec_answer_link_page_pageview_origin_host( false, 'www.extrachill.link', 40 ),
			'The www host serves the same pages.'
		);
		$this->assertFalse(
			ec_answer_link_page_pageview_origin_host( false, 'attacker.example', 40 ),
			'A foreign host must never be claimed.'
		);
		$this->assertFalse(
			ec_answer_link_page_pageview_origin_host( false, 'extrachill.link', 0 ),
			'Route views stay first-party; this runtime never claims post ID zero.'
		);
		$this->assertTrue(
			ec_answer_link_page_pageview_origin_host( true, 'attacker.example', 0 ),
			'An already-allowed host is passed through untouched.'
		);
	}

	public function test_enabled_redirect_without_a_usable_target_does_not_error(): void {
		$this->assertFalse(
			ec_link_page_has_configured_redirect( array( 'settings' => array( 'redirect_enabled' => true, 'redirect_target_url' => '' ) ) ),
			'Toggling redirect on without saving a destination is a half-finished edit, not a configured redirect.'
		);
		$this->assertFalse(
			ec_link_page_has_configured_redirect( array( 'settings' => array( 'redirect_enabled' => true, 'redirect_target_url' => 'not a url' ) ) ),
			'An unusable target must not be treated as configured.'
		);
		$this->assertFalse(
			ec_link_page_has_configured_redirect( array( 'settings' => array( 'redirect_enabled' => false, 'redirect_target_url' => 'https://example.com/x' ) ) ),
			'A target without the toggle is not a configured redirect.'
		);
		$this->assertTrue(
			ec_link_page_has_configured_redirect( array( 'settings' => array( 'redirect_enabled' => true, 'redirect_target_url' => 'https://example.com/x' ) ) ),
			'A genuinely usable target is a configured redirect.'
		);
	}

	public function test_public_query_renders_normally_when_redirect_target_is_unset(): void {
		$this->assignPostOwner();
		$terminations = $this->spy_action( 'ec_link_page_terminate_request' );
		$this->request( '/legacy-page/' );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		ec_resolve_link_page_public_query();

		$this->assertSame( 200, $this->status, 'An unconfigured redirect must never downgrade a renderable page to an error status.' );
		$this->assertCount( 0, $terminations, 'No redirect may be attempted without a usable target.' );
	}

	public function test_successful_redirect_invokes_production_termination_seam(): void {
		$terminations = $this->spy_action( 'ec_link_page_terminate_request' );
		$this->assertTrue( ec_link_page_public_redirect( 'https://extrachill.link/target', 302, true ) );
		$this->assertSame( array( 'https://extrachill.link/target', 302 ), array_slice( $terminations[0], 1 ) );
		$this->assertSame( array( 'https://extrachill.link/target', 302, true ), $this->redirect );
	}

	public function test_failed_or_unsafe_redirect_never_terminates(): void {
		$terminations = $this->spy_action( 'ec_link_page_terminate_request' );
		$unsafe = ec_link_page_public_redirect( 'ftp://example.com/file', 302 );
		$this->assertSame( 'invalid_link_page_redirect_url', $this->error_code( $unsafe ) );
		$this->assertCount( 0, $terminations );

		add_filter( 'wp_redirect', '__return_false', 99 );
		$failed = ec_link_page_public_redirect( 'https://example.com/target', 302 );
		$this->assertSame( 'link_page_redirect_failed', $this->error_code( $failed ) );
		$this->assertCount( 0, $terminations );
	}

	public function test_component_and_social_callback_failures_propagate(): void {
		$projection = array(
			'_context' => array( 'owner' => array() ),
			'components' => array( 'before_header' => array( static function () { throw new RuntimeException( 'failed' ); } ) ),
			'social_renderer' => null,
			'social_links' => array(),
		);
		$result = ec_prepare_link_page_public_render( $projection, array( 'settings' => array( 'social_icons_position' => 'above' ) ) );
		$this->assertSame( 'link_page_public_projection_provider_exception', $this->error_code( $result ) );

		$projection['components'] = array();
		$projection['social_links'] = array( array( 'type' => 'web', 'url' => 'https://example.com' ) );
		$projection['social_renderer'] = static function () { switch_to_blog( 7 ); return '<div></div>'; };
		$result = ec_prepare_link_page_public_render( $projection, array( 'settings' => array( 'social_icons_position' => 'above' ) ) );
		$this->assertSame( 'link_page_public_projection_provider_context_leak', $this->error_code( $result ) );
	}

	public function test_deleted_canonical_owner_shape_carries_public_404_status(): void {
		$this->create_link_page( 12714, array( 'post_name' => 'deleted-owner' ) );
		update_post_meta( 12714, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:12711' );
		$result = ec_get_link_page_public_projection( 12714 );
		$this->assertSame( 'invalid_link_page_owner_object', $this->error_code( $result ) );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_join_exclusions_direct_cpt_temporary_redirect_cache_canonical_and_sitemap(): void {
		add_filter( 'ec_link_page_public_special_route', static function ( $route, $path ) { return 'join' === $path ? array( 'url' => 'https://owner.example/login/?from_join=true', 'status' => 301 ) : $route; }, 10, 2 );
		add_filter( 'ec_link_page_public_exclusions', static function ( $excluded ) { $excluded[] = 'owner-management'; return $excluded; } );
		$this->request( '/join/' );
		ec_resolve_link_page_public_query();
		$this->assertSame( 'https://owner.example/login/?from_join=true', $this->redirect[0] );

		$rules = $GLOBALS['wp_rewrite']->extra_rules_top;
		$GLOBALS['wp_rewrite']->extra_rules_top = array();
		ec_register_link_page_public_rewrites();
		$regex = (string) array_key_first( $GLOBALS['wp_rewrite']->extra_rules_top );
		$GLOBALS['wp_rewrite']->extra_rules_top = $rules;
		$this->assertStringContainsString( 'owner\-management', $regex );
		$regex = '#' . $regex . '#';
		$this->assertSame( 1, preg_match( $regex, 'band-name/' ) );
		$this->assertSame( 0, preg_match( $regex, 'robots.txt' ) );
		$this->assertSame( 0, preg_match( $regex, 'favicon.ico' ) );
		$this->assertSame( array( 'page' => 1 ), ec_exclude_link_page_from_core_sitemap( array( 'page' => 1, 'ec_link_page' => 1 ) ) );
		$this->assertSame( array( 'https://extrachill.link/legacy-page/' ), ec_link_page_public_urls( 40 ) );
		$this->assertSame( ec_link_page_public_urls( 40 ), ec_link_page_cache_post_change_urls( null, 40, 'ec_link_page' ) );
		$this->assertSame( 'https://extrachill.link/legacy-page/', ec_link_page_sitemap_urls( array() )[0]['loc'] );

		$this->request( '/', 'owner.example', array( 'is_singular' => true, 'queried_object' => get_post( 40 ) ) );
		$_SERVER['QUERY_STRING'] = 'utm=1';
		ec_redirect_direct_link_page_request();
		$this->assertSame( array( 'https://extrachill.link/legacy-page/?utm=1', 301, true ), $this->redirect );

		ec_save_link_page_persistence( 40, array( 'redirect_enabled' => true, 'redirect_target_url' => 'https://example.com/temporary' ) );
		ec_redirect_direct_link_page_request();
		$this->assertSame( array( 'https://example.com/temporary', 302, false ), $this->redirect );
	}

	public function test_expiration_removes_only_expired_links(): void {
		$this->assignPostOwner();
		ec_save_link_page_persistence( 40, array( 'link_expiration_enabled' => true, 'links' => array( array( 'id' => '40-section-1', 'section_title' => '', 'links' => array( array( 'id' => '40-link-1', 'link_text' => 'Old', 'link_url' => 'https://old.example', 'expires_at' => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => '40-link-2', 'link_text' => 'New', 'link_url' => 'https://new.example', 'expires_at' => gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) ) ) ) ) ) );
		ec_cleanup_expired_link_page_links();
		$links = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( '40-link-2', $links[0]['links'][0]['id'] );
		$this->assertCount( 1, $links[0]['links'] );
	}

	public function test_public_analytics_remains_browser_owned(): void {
		$this->assertFalse( function_exists( 'ec_record_link_page_public_view' ) );
		$source = file_get_contents( dirname( __DIR__ ) . '/templates/single-link-page.php' );
		$this->assertStringNotContainsString( 'view_recorded', $source );
		$this->assertStringContainsString( 'extrch-public-tracking', file_get_contents( dirname( __DIR__ ) . '/inc/public-runtime.php' ) );
	}

	public function test_cross_blog_operations_use_only_canonical_storage_and_restore_caller(): void {
		$this->assignPostOwner();
		switch_to_blog( 7 );
		$other_site = $this->stored_meta();
		$this->assertSame( 40, ec_get_link_page_id_for_owner( 'post:4:profile:20' ) );
		$this->assertSame( 40, ec_read_link_page_persistence( 40 )['link_page_id'] );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'bio' => 'Cross blog' ) ) );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertSame( $other_site, $this->stored_meta() );
		restore_current_blog();
		$this->assertSame( 'Cross blog', get_post_meta( 40, '_link_page_bio_text', true ) );

		switch_to_blog( 7 );
		// Public storage site: only its own sitemap lists Link Pages.
		$this->assertSame( array(), ec_link_page_sitemap_urls( array() ) );
		// Storage site with sitemaps off: fall back to listing them here.
		update_blog_option( 13, 'blog_public', 0 );
		$urls = ec_link_page_sitemap_urls( array() );
		$this->assertSame( 'https://extrachill.link/legacy-page/', $urls[0]['loc'] );
		$this->assertSame( 7, get_current_blog_id() );
		restore_current_blog();
	}

	public function test_multisite_storage_without_provider_fails_closed(): void {
		remove_all_filters( 'ec_link_page_storage_blog_id' );
		$this->assertSame( 0, ec_get_link_page_storage_blog_id() );
		$this->assertSame( 'link_page_storage_unavailable', $this->error_code( ec_read_link_page_persistence( 40 ) ) );
	}

	public function test_persistent_ids_reject_cross_page_duplicates_and_lock_failure(): void {
		$cross_page = ec_sanitize_link_page_links( array( array( 'id' => '41-section-1', 'links' => array() ) ), 40 );
		$this->assertSame( 'invalid_link_page_element_id', $this->error_code( $cross_page ) );

		$duplicate = ec_sanitize_link_page_links(
			array(
				array( 'id' => '40-section-1', 'links' => array( array( 'id' => '40-link-1', 'link_text' => 'One', 'link_url' => 'https://one.example' ) ) ),
				array( 'id' => '40-section-1', 'links' => array() ),
			),
			40
		);
		$this->assertSame( 'duplicate_link_page_element_id', $this->error_code( $duplicate ) );

		$allow_locks = $this->refuse_locks();
		$locked = ec_sanitize_link_page_links( array(), 40 );
		$this->assertSame( 'link_page_id_lock_failed', $this->error_code( $locked ) );
		$allow_locks();
		$this->lock_queries = array();
		$composed = ec_with_link_page_lock_scope( 40, static function () { return ec_with_link_page_id_lock( 40, '__return_true' ); } );
		$this->assertTrue( $composed );
		$this->assertSame( array( 'GET' => 1, 'RELEASE' => 1 ), array_count_values( $this->lock_queries ) );
		$conflict = ec_with_link_page_lock_scope( 40, static function () { return ec_with_link_page_lock_scope( 41, '__return_true' ); } );
		$this->assertSame( 'link_page_lock_scope_conflict', $this->error_code( $conflict ) );
	}

	public function test_existing_production_legacy_ids_survive_but_new_legacy_ids_fail(): void {
		$legacy_id = 'link_1763889579_RU8dCXRaH';
		$stored    = array();
		for ( $index = 1; $index <= 18; ++$index ) {
			$stored[] = array(
				'id'            => '40-section-' . $index,
				'section_title' => 'Section ' . $index,
				'links'         => array( array( 'id' => 1 === $index ? $legacy_id : '40-link-' . $index, 'link_text' => 'Link ' . $index, 'link_url' => 'https://example.com/' . $index ) ),
			);
		}
		update_post_meta( 40, '_link_page_links', $stored );
		$stored[0]['links'][0]['link_text'] = 'Updated legacy link';
		$result = ec_save_link_page_persistence( 40, array( 'links' => $stored ) );
		$this->assertIsArray( $result );
		$this->assertSame( $legacy_id, $result['links'][0]['links'][0]['id'] );

		$stored[0]['links'][] = array( 'id' => 'link_1763889580_NEWVALUE', 'link_text' => 'Injected', 'link_url' => 'https://example.com/new' );
		$invalid = ec_save_link_page_persistence( 40, array( 'links' => $stored ) );
		$this->assertSame( 'invalid_link_page_element_id', $this->error_code( $invalid ) );
	}

	public function test_existing_large_data_uri_is_preserved_but_cannot_be_introduced_or_changed(): void {
		$data_uri = 'url(data:image/svg+xml;base64,' . str_repeat( 'A', 96 * 1024 ) . ')';
		update_post_meta( 40, '_link_page_custom_css_vars', array( '--link-page-background-image-url' => $data_uri, '--link-page-text-color' => '#111111' ) );
		$result = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-text-color' => '#222222' ) ) );
		$this->assertIsArray( $result );
		$this->assertSame( $data_uri, get_post_meta( 40, '_link_page_custom_css_vars', true )['--link-page-background-image-url'] );

		$changed = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-background-image-url' => $data_uri . 'x' ) ) );
		$this->assertSame( 'invalid_link_page_css_value', $this->error_code( $changed ) );

		delete_post_meta( 40, '_link_page_custom_css_vars' );
		$introduced = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-background-image-url' => $data_uri ) ) );
		$this->assertSame( 'invalid_link_page_css_value', $this->error_code( $introduced ) );
	}

	public function test_advisory_lock_remains_held_through_metadata_writes(): void {
		$held = array();
		add_filter( 'update_post_metadata', function ( $check ) use ( &$held ) { $held[] = $this->lock_is_held(); return $check; } );
		$result = ec_save_link_page_persistence( 40, array( 'bio' => 'Locked write' ) );
		$this->assertIsArray( $result );
		$this->assertSame( array( true ), array_unique( $held ), 'Every write happens under the lock.' );
		$this->assertFalse( $this->lock_is_held() );
	}

	public function test_css_and_redirect_validation_fail_closed_without_writes(): void {
		$this->assignPostOwner();
		$before = $this->stored_meta();
		foreach ( array( 'red;display:none', 'url(javascript:alert(1))', '/*breakout*/', 'red}' ) as $value ) {
			$result = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-text-color' => $value ) ) );
			$this->assertSame( 'invalid_link_page_css_value', $this->error_code( $result ) );
		}
		$redirect = ec_save_link_page_persistence( 40, array( 'redirect_target_url' => 'javascript:alert(1)' ) );
		$this->assertSame( 'invalid_link_page_redirect_url', $this->error_code( $redirect ) );
		$this->assertSame( $before, $this->stored_meta() );
	}

	public function test_metadata_save_compensates_prior_writes_and_emits_no_success_hooks(): void {
		$this->assignPostOwner();
		update_post_meta( 40, '_link_page_custom_css_vars', array( '--link-page-text-color' => '#111111' ) );
		update_post_meta( 40, '_link_page_bio_text', 'Before' );
		$before = get_post_meta( 40 );
		$this->fail_meta_writes( 2 );
		$hooks = array_map( array( $this, 'spy_action' ), array( 'ec_link_page_persistence_saved', 'ec_link_page_save', 'extrachill_cache_purge_post' ) );
		$result = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-text-color' => '#222222' ), 'bio' => 'After' ) );
		$this->assertSame( 'link_page_save_failed', $this->error_code( $result ) );
		$this->assertSame( $before, get_post_meta( 40 ) );
		$this->assertSame( array( 0, 0, 0 ), array_map( 'count', $hooks ) );
	}

	public function test_expiration_keeps_malformed_and_removes_expired_flat_links(): void {
		$this->assignPostOwner();
		update_post_meta( 40, '_link_expiration_enabled', '1' );
		update_post_meta(
			40,
			'_link_page_links',
			array(
				array( 'id' => '40-link-1', 'link_text' => 'Malformed', 'link_url' => 'https://bad.example', 'expires_at' => 'not-a-date' ),
				array( 'id' => '40-link-2', 'link_text' => 'Future', 'link_url' => 'https://future.example', 'expires_at' => gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) ),
				array( 'id' => '40-link-3', 'link_text' => 'Expired', 'link_url' => 'https://expired.example', 'expires_at' => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ),
			)
		);
		$this->assertTrue( ec_cleanup_expired_link_page_links() );
		$links = get_post_meta( 40, '_link_page_links', true );
		$this->assertSame( array( '40-link-1', '40-link-2' ), array_column( $links, 'id' ) );
	}

	public function test_compensation_failure_is_explicit_and_preserves_primary_cause(): void {
		$this->assignPostOwner();
		update_post_meta( 40, '_link_page_custom_css_vars', array( '--link-page-text-color' => '#111111' ) );
		update_post_meta( 40, '_link_page_bio_text', 'Before' );
		$this->fail_meta_writes( 2, 3 );
		$result = ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-text-color' => '#222222' ), 'bio' => 'After' ) );
		$this->assertSame( 'link_page_save_compensation_failed', $this->error_code( $result ) );
		$this->assertSame( 'link_page_save_failed', $result->get_error_data()['cause'] );
	}

	public function test_create_and_delete_request_cache_contract_once(): void {
		$purges = $this->spy_action( 'extrachill_cache_purge_post' );
		$id = ec_create_owned_link_page( 'term:7:place:30', 'Cache Page', 'cache-page' );
		$this->assertCount( 0, $purges );
		do_action( 'ec_link_page_save', $id );
		$this->assertSame( array( array( $id ) ), $purges->getArrayCopy() );
		ec_purge_link_page_before_delete( $id );
		$this->assertSame( array( array( $id ), array( $id ) ), $purges->getArrayCopy() );
	}
}
