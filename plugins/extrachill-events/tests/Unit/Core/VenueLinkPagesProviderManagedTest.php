<?php
/**
 * Managed WordPress coverage for the optional Link Pages runtime boundary.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

use ExtraChillEvents\Providers\LinkPagesProvider;

/** Verifies missing optional runtime states fail soft without partial registration. */
final class VenueLinkPagesProviderManagedTest extends WP_UnitTestCase {

	/** @var array<int,string> */
	private $active_plugins;

	/** @var array<string,int> */
	private $network_plugins;

	protected function setUp(): void {
		parent::setUp();
		$this->active_plugins  = (array) get_option( 'active_plugins', array() );
		$this->network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		unset( $GLOBALS['extrachill_events_venue_link_pages_error'] );
		delete_option( 'extrachill_events_venue_link_pages_logged_error' );
		$this->set_runtime_active( false );
	}

	protected function tearDown(): void {
		update_option( 'active_plugins', $this->active_plugins );
		update_site_option( 'active_sitewide_plugins', $this->network_plugins );
		unset( $GLOBALS['extrachill_events_venue_link_pages_error'] );
		delete_option( 'extrachill_events_venue_link_pages_logged_error' );
		parent::tearDown();
	}

	/** An absent or installed-but-inactive runtime remains an observable soft failure. */
	public function test_absent_and_inactive_runtime_fail_soft(): void {
		foreach ( array( 'absent', 'inactive' ) as $state ) {
			$result = LinkPagesProvider::validate_runtime();
			$this->assertWPError( $result, $state );
			$this->assertSame( 'venue_link_pages_runtime_not_configured', $result->get_error_code(), $state );
		}
	}

	/** The loaded runtime with a storage site is accepted, whether activated on this site or across the network. */
	public function test_active_runtime_with_storage_validates(): void {
		$this->set_runtime_active( true );
		$this->assertTrue( LinkPagesProvider::validate_runtime() );

		$this->set_runtime_active( false );
		update_site_option( 'active_sitewide_plugins', array( 'extrachill-link-pages/extrachill-link-pages.php' => time() ) + $this->network_plugins );
		$this->assertTrue( LinkPagesProvider::validate_runtime() );
	}

	/** An active, loaded runtime is refused while no site can store its pages. */
	public function test_runtime_without_a_storage_site_is_refused(): void {
		$this->set_runtime_active( true );
		$this->assertTrue( LinkPagesProvider::validate_runtime() );
		$storage = ec_get_link_page_storage_blog_id();
		update_blog_status( $storage, 'archived', 1 );
		$this->assertSame( 0, ec_get_link_page_storage_blog_id() );

		$result = LinkPagesProvider::validate_runtime();

		update_blog_status( $storage, 'archived', 0 );
		$this->assertWPError( $result );
		$this->assertSame( 'venue_link_pages_storage_unavailable', $result->get_error_code() );
	}

	/** `validate_runtime()` never translates on `plugins_loaded`; messages stay in English until render time. */
	public function test_validate_runtime_error_messages_are_untranslated(): void {
		$result = LinkPagesProvider::validate_runtime();
		$this->assertWPError( $result );
		$this->assertSame( 'Extra Chill Link Pages must be active before venue Link Pages can load.', $result->get_error_message() );
	}

	/** The stored integration error is translated only when the admin notice actually renders. */
	public function test_error_notice_translates_the_stored_error(): void {
		LinkPagesProvider::initialize();
		ob_start();
		LinkPagesProvider::error_notice();
		$output = ob_get_clean();
		$this->assertStringContainsString( __( 'Extra Chill Link Pages must be active before venue Link Pages can load.', 'extrachill-events' ), $output );
	}

	/** A permanently-unsatisfied optional dependency logs its failure at most once, not on every request. */
	public function test_record_error_logs_only_once_per_distinct_error_code(): void {
		LinkPagesProvider::initialize();
		$this->assertSame( 'venue_link_pages_runtime_not_configured', get_option( 'extrachill_events_venue_link_pages_logged_error' ) );

		update_option( 'extrachill_events_venue_link_pages_logged_error', 'venue_link_pages_runtime_not_configured' );
		LinkPagesProvider::initialize();
		LinkPagesProvider::initialize();
		$this->assertSame( 'venue_link_pages_runtime_not_configured', get_option( 'extrachill_events_venue_link_pages_logged_error' ) );
	}

	/** Toggle only the configured activation signal; never load standalone code. */
	private function set_runtime_active( bool $active ): void {
		$plugins = array_values( array_diff( (array) get_option( 'active_plugins', array() ), array( 'extrachill-link-pages/extrachill-link-pages.php' ) ) );
		if ( $active ) {
			$plugins[] = 'extrachill-link-pages/extrachill-link-pages.php';
		}
		update_option( 'active_plugins', $plugins );
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		unset( $network['extrachill-link-pages/extrachill-link-pages.php'] );
		update_site_option( 'active_sitewide_plugins', $network );
	}
}
