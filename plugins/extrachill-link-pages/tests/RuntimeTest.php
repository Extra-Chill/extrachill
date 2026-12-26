<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class RuntimeTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
		$this->create_profile();
		$this->create_link_page();
		$this->create_place();
	}

	private function owner(): array {
		return array( 'kind' => 'post', 'blog_id' => 4, 'subtype' => 'profile', 'object_id' => 20 );
	}


	public function test_post_type_registration_arguments_are_stable(): void {
		$this->assertSame( 'ec_link_page', ec_link_page_post_type() );
		$args = null;
		add_filter(
			'register_post_type_args',
			static function ( $registered, $type ) use ( &$args ) {
				$args = 'ec_link_page' === $type ? $registered : $args;
				return $registered;
			},
			10,
			2
		);
		unregister_post_type( 'ec_link_page' );
		ec_register_link_page_post_type();
		unset( $args['label'], $args['description'], $args['labels'] );
		$this->assertSame(
			array(
				'supports'            => array( 'title', 'custom-fields', 'author' ),
				'hierarchical'        => false,
				'public'              => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'menu_position'       => 6,
				'menu_icon'           => 'dashicons-admin-links',
				'show_in_admin_bar'   => true,
				'show_in_nav_menus'   => true,
				'can_export'          => true,
				'has_archive'         => false,
				'exclude_from_search' => false,
				'publicly_queryable'  => true,
				'rewrite'             => array( 'slug' => 'link-page' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'show_in_rest'        => true,
			),
			$args
		);
	}

	public function test_post_term_and_cross_blog_references_restore_context(): void {
		$this->assertSame( 'post:4:profile:20', ec_format_link_page_owner_reference( $this->owner() ) );
		$this->assertSame( 'term:7:place:30', ec_normalize_link_page_owner_reference( 'term:7:place:30' ) );
		$this->assertSame( 13, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
		$this->assertSame( 'invalid_link_page_owner_object', $this->error_code( ec_normalize_link_page_owner_reference( 'post:7:missing:30' ) ) );
	}

	public function test_only_the_stored_reference_decides_ownership_from_any_site(): void {
		switch_to_blog( 4 );
		$this->assertSame( 'link_page_owner_not_found', $this->error_code( ec_get_link_page_owner( 40 ) ) );
		$this->assertSame( 0, ec_get_link_page_id_for_owner( $this->owner() ) );
		$this->assertTrue( ec_assign_link_page_owner( 40, $this->owner() ) );
		$this->assertSame( 'post:4:profile:20', ec_get_link_page_owner( 40 )['reference'] );
		$this->assertSame( 40, ec_get_link_page_id_for_owner( $this->owner() ) );
		$this->assertSame( 4, get_current_blog_id() );
		restore_current_blog();
		$this->assertSame( array( 'post:4:profile:20' ), get_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY ) );
	}

	/** Live Events versions make exactly these calls until their next release. */
	public function test_retained_compatibility_registration_is_accepted_and_ignored(): void {
		$callback = array( '\\ExtraChill\\LinkPages\\Owned_Link_Pages', 'compatibility_provider' );
		$this->assertTrue( ec_can_register_link_page_owner_compatibility_provider( 'events-venues', $callback ) );
		$this->assertTrue( ec_register_link_page_owner_compatibility_provider( 'events-venues', $callback ) );
		$this->assertSame( 0, ec_get_link_page_id_for_owner( $this->owner() ) );
	}

	public function test_page_stored_under_another_owner_is_neither_found_nor_reassigned(): void {
		$this->create_profile( 21 );
		update_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:21' );
		$this->assertSame( 0, ec_get_link_page_id_for_owner( $this->owner() ) );
		$this->assertSame( 'link_page_owner_conflict', $this->error_code( ec_assign_link_page_owner( 40, $this->owner() ) ) );
		$this->assertSame( array( 'post:4:profile:21' ), get_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY ) );
	}

	public function test_uniqueness_conflicts(): void {
		$this->create_link_page( 41 );
		$this->assertTrue( ec_assign_link_page_owner( 40, $this->owner() ) );
		$this->assertSame( 'link_page_owner_conflict', $this->error_code( ec_assign_link_page_owner( 41, $this->owner() ) ) );
		update_post_meta( 41, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:20' );
		$this->assertSame( 'duplicate_link_pages_for_owner', $this->error_code( ec_get_link_page_id_for_owner( $this->owner() ) ) );
	}

	public function test_malformed_and_duplicate_stored_references_fail(): void {
		add_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'broken' );
		$this->assertSame( 'invalid_link_page_owner_reference', $this->error_code( ec_get_link_page_owner( 40 ) ) );
		update_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:20' );
		add_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:20' );
		$this->assertSame( 'duplicate_link_page_owner_references', $this->error_code( ec_get_link_page_owner( 40 ) ) );
		$this->assertSame( 'duplicate_link_page_owner_references', $this->error_code( ec_assign_link_page_owner( 40, $this->owner() ) ) );
	}

	public function test_assignment_losing_a_race_is_compensated(): void {
		$this->create_link_page( 41 );
		$competitor = static function () use ( &$competitor ) {
			remove_action( 'added_post_meta', $competitor );
			update_post_meta( 41, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:20' );
		};
		add_action( 'added_post_meta', $competitor );
		$this->assertSame( 'duplicate_link_pages_for_owner', $this->error_code( ec_assign_link_page_owner( 40, $this->owner() ) ) );
		$this->assertFalse( metadata_exists( 'post', 40, EC_LINK_PAGE_OWNER_META_KEY ) );
	}

	public function test_operation_target_failures_and_context(): void {
		$this->assertTrue( ec_assign_link_page_owner( 40, $this->owner() ) );
		$this->assertSame( 40, ec_resolve_link_page_operation_target( 'post:4:profile:20' )['link_page_id'] );
		$this->assertSame( 'invalid_link_page_operation_target', $this->error_code( ec_read_link_page( array() ) ) );
		$this->assertSame( 'link_page_operation_provider_missing', $this->error_code( ec_read_link_page( 40 ) ) );

		ec_register_link_page_operation_provider( 'thrower', static function () { switch_to_blog( 7 ); throw new RuntimeException( 'failure' ); } );
		$this->assertSame( 'link_page_operation_provider_exception', $this->error_code( ec_read_link_page( 40 ) ) );
		$this->assertSame( 13, get_current_blog_id() );
		$this->assertFalse( $GLOBALS['switched'] );
	}

	public function test_operation_provider_site_switch_is_undone_for_a_switched_caller(): void {
		$this->assertTrue( ec_assign_link_page_owner( 40, $this->owner() ) );
		ec_register_link_page_operation_provider( 'switcher', static function () { switch_to_blog( 7 ); return null; } );
		switch_to_blog( 4 );
		$stack = $GLOBALS['_wp_switched_stack'];
		$this->assertSame( 'link_page_operation_provider_missing', $this->error_code( ec_read_link_page( 40 ) ) );
		$this->assertSame( 4, get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
		restore_current_blog();
	}

	public function test_ownership_change_during_authorization_stops_the_operation(): void {
		$this->create_profile( 21 );
		update_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:20' );
		$executed = false;
		ec_register_link_page_operation_provider( 'mutator', static function () use ( &$executed ) { return array(
			'authorize' => static function () { update_post_meta( 40, EC_LINK_PAGE_OWNER_META_KEY, 'post:4:profile:21' ); return true; },
			'read' => static function () use ( &$executed ) { $executed = true; return array(); },
			'save' => static function () { return array(); },
		); } );
		$this->assertSame( 'link_page_not_found', $this->error_code( ec_read_link_page( 40 ) ) );
		$this->assertFalse( $executed );
	}

	public function test_operation_provider_order_and_payloads_are_stable(): void {
		$this->assertTrue( ec_assign_link_page_owner( 40, $this->owner() ) );
		$order = array();
		foreach ( array( array( 'z', 20 ), array( 'a', 5 ) ) as $provider ) {
			ec_register_link_page_operation_provider( $provider[0], static function () use ( $provider, &$order ) { $order[] = $provider[0]; return 'z' === $provider[0] ? array( 'authorize' => '__return_true', 'read' => static function ( $target ) { return $target; }, 'save' => static function ( $target, $data ) { return $data + $target; } ) : null; }, $provider[1] );
		}
		$this->assertSame( 40, ec_read_link_page( 40 )['link_page_id'] );
		$this->assertSame( 'value', ec_save_link_page( 40, array( 'saved' => 'value' ) )['saved'] );
		$this->assertSame( array( 'a', 'z', 'a', 'z' ), $order );
		$this->assertFalse( method_exists( ec_link_page_operation_provider_registry(), 'unregister' ) );
	}
}
