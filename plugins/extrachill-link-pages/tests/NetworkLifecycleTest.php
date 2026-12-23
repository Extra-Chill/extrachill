<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class NetworkLifecycleTest extends LinkPagesTestCase {
	/** Rewrite flushes, as [site ID, whether Link Pages were registered]. */
	private array $flushes = array();

	/** Whether the next flush throws. */
	private bool $flush_fails = false;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter(
			'rewrite_rules_array',
			function ( $rules ) {
				if ( $this->flush_fails ) {
					throw new RuntimeException( 'flush failed' );
				}
				$this->flushes[] = array( get_current_blog_id(), post_type_exists( 'ec_link_page' ) );
				return $rules;
			}
		);
	}

	/** Behave as if WordPress has not finished loading. */
	private function rewind_wp_loaded(): int {
		$count = (int) did_action( 'wp_loaded' );
		unset( $GLOBALS['wp_actions']['wp_loaded'] );
		return $count;
	}

	public function test_network_activation_and_deactivation_touch_only_canonical_storage(): void {
		$site_queries = $this->spy_action( 'pre_get_sites' );
		$this->route_to( 7 );

		$this->assertTrue( ec_prepare_link_pages_activation( true ) );
		$this->assertSame( array( array( 13, true ) ), $this->flushes );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
		$this->assertFalse( get_site_option( 'ec_link_page_storage_blog_id' ) );

		$this->flushes = array();
		ec_deactivate_link_pages( true );
		// Rules are flushed once, after the type is gone.
		$this->assertSame( array( array( 13, false ) ), $this->flushes );
		$this->assertFalse( post_type_exists( 'ec_link_page' ) );
		$this->assertCount( 0, $site_queries );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertFalse( get_site_option( 'ec_link_page_storage_blog_id' ) );
	}

	public function test_unconfigured_network_activation_fails_and_ignores_the_retired_site_option(): void {
		remove_all_filters( 'ec_link_page_storage_blog_id' );
		$this->assertSame( 0, ec_get_link_page_storage_blog_id() );
		$this->assertSame( 'link_page_network_storage_unconfigured', $this->error_code( ec_prepare_link_pages_activation( true ) ) );

		update_site_option( 'ec_link_page_storage_blog_id', 13 );
		$this->assertSame( 0, ec_get_link_page_storage_blog_id() );
		$this->assertSame( 'link_page_network_storage_unconfigured', $this->error_code( ec_prepare_link_pages_activation( true ) ) );
	}

	/** @dataProvider unusable_site_flags */
	public function test_unusable_sites_cannot_store_link_pages( string $flag ): void {
		$this->assertSame( 13, ec_validate_link_page_storage_blog_id( 13 ) );
		update_blog_status( 13, $flag, 1 );
		$this->assertSame( 0, ec_validate_link_page_storage_blog_id( 13 ) );
		update_blog_status( 13, $flag, 0 );
		$this->assertSame( 0, ec_validate_link_page_storage_blog_id( 999 ) );
	}

	public function unusable_site_flags(): array {
		return array( array( 'deleted' ), array( 'archived' ), array( 'spam' ) );
	}

	public function test_standalone_deactivation_unregisters_before_its_single_flush(): void {
		$this->assertTrue( ec_prepare_link_pages_activation( false ) );
		$this->flushes = array();

		ec_deactivate_link_pages( false );

		$this->assertSame( array( array( 13, false ) ), $this->flushes );
		$this->assertFalse( post_type_exists( 'ec_link_page' ) );
	}

	public function test_deactivation_reports_unregistration_failure_without_flushing(): void {
		$this->assertTrue( ec_prepare_link_pages_activation( false ) );
		$this->flushes = array();
		// Core refuses to unregister built-in types.
		get_post_type_object( 'ec_link_page' )->_builtin = true;

		$this->assertSame( 'ec_link_pages_post_type_unregistration_failed', $this->error_code( ec_unregister_and_flush_link_pages_site() ) );
		$this->assertSame( array(), $this->flushes );
		get_post_type_object( 'ec_link_page' )->_builtin = false;
	}

	public function test_network_failure_is_explicit_and_restores_nested_entry_context(): void {
		$this->flush_fails = true;
		switch_to_blog( 7 );
		switch_to_blog( 13 );

		$this->assertSame( 'ec_link_pages_site_callback_failed', $this->error_code( ec_prepare_link_pages_activation( true ) ) );
		$this->assertSame( array(), $this->flushes );
		$this->assertSame( 13, get_current_blog_id() );
		$this->assertSame( array( 13, 7 ), $GLOBALS['_wp_switched_stack'] );
		$this->assertTrue( $GLOBALS['switched'] );
		restore_current_blog();
		restore_current_blog();
	}

	public function test_activation_hook_terminates_on_observable_network_failure(): void {
		$this->route_to( 7 );
		// A drop-in that keeps the caller on its own site.
		$stay = static function ( $new_blog_id ) {
			if ( 13 === (int) $new_blog_id ) {
				$GLOBALS['blog_id'] = 7;
			}
		};
		add_action( 'switch_blog', $stay );

		try {
			ec_activate_link_pages( true );
			$this->fail( 'Activation should terminate.' );
		} catch ( WPDieException $exception ) {
			$this->assertStringContainsString( 'could not enter a site context', $exception->getMessage() );
		} finally {
			remove_action( 'switch_blog', $stay );
		}

		$this->assertSame( 'ec_link_pages_site_switch_failed', $GLOBALS['ec_link_pages_runtime_error']->get_error_code() );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
	}

	public function test_activation_fails_instead_of_deferring_flush_outside_site_context(): void {
		$this->rewind_wp_loaded();
		$this->assertSame( 'ec_link_pages_rewrite_flush_too_early', $this->error_code( ec_prepare_link_pages_activation( false ) ) );
		$this->assertSame( array(), $this->flushes );
	}

	public function test_only_a_new_storage_site_is_flushed_and_only_while_network_active(): void {
		$this->route_to( 7 );
		$active = get_site_option( 'active_sitewide_plugins' );
		update_site_option( 'active_sitewide_plugins', array() );
		ec_initialize_link_pages_site( get_site( 13 ) );
		$this->assertSame( array(), $this->flushes );

		update_site_option( 'active_sitewide_plugins', array( EXTRACHILL_LINK_PAGES_PLUGIN_BASENAME => time() ) + $active );
		ec_initialize_link_pages_site( get_site( 4 ) );
		$this->assertSame( array(), $this->flushes );
		ec_initialize_link_pages_site( get_site( 13 ) );
		$this->assertSame( array( array( 13, true ) ), $this->flushes );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
	}

	public function test_new_site_initialized_before_wp_loaded_is_flushed_later_in_its_own_context(): void {
		$this->route_to( 7 );
		update_site_option( 'active_sitewide_plugins', array( EXTRACHILL_LINK_PAGES_PLUGIN_BASENAME => time() ) );
		$loaded = $this->rewind_wp_loaded();

		ec_initialize_link_pages_site( get_site( 4 ) );
		$this->assertSame( array(), $GLOBALS['ec_link_pages_queued_site_flushes'] ?? array() );
		ec_initialize_link_pages_site( get_site( 13 ) );
		$this->assertSame( array(), $this->flushes );

		$GLOBALS['wp_actions']['wp_loaded'] = $loaded; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress finishes loading.
		$this->assertTrue( ec_flush_queued_link_pages_sites() );
		$this->assertSame( array( array( 13, true ) ), $this->flushes );
		$this->assertSame( 7, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
	}
}
