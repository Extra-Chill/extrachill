<?php
/**
 * Stored redirects from retired documentation addresses.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

final class LegacyRedirectTest extends DocsSiteTestCase {

	/** Page the stored redirect points to. */
	private int $page_id = 0;

	/** Request address to restore after each test. */
	private ?string $request_uri = null;

	public function set_up() {
		parent::set_up();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$this->page_id     = $this->create_page( 'connect-your-assistant', $this->create_page( 'mcp' ) );
		update_option( 'extrachill_docs_legacy_redirects', array( '/mcp/connect/' => $this->page_id ), false );
	}

	public function tear_down() {
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}
		parent::tear_down();
	}

	/** Request an address and return the redirect it sends, or null when it sends none. */
	private function redirect_for( string $request_uri ): ?array {
		$_SERVER['REQUEST_URI'] = $request_uri;

		$sent = null;
		// Throwing stops the handler before it exits the test process.
		$capture = static function ( $location, $status ) use ( &$sent ) {
			$sent = array( $location, $status );
			throw new RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $capture, 10, 2 );
		try {
			extrachill_docs_redirect_legacy_path();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $capture, 10 );
		}
		return $sent;
	}

	public function test_a_stored_address_redirects_permanently_to_its_page(): void {
		$expected = array( get_permalink( $this->page_id ), 301 );

		$this->assertSame( 1, has_action( 'template_redirect', 'extrachill_docs_redirect_legacy_path' ) );
		$this->assertFalse( post_type_exists( 'ec_doc' ), 'The retired post type is not needed.' );
		$this->assertSame( $expected, $this->redirect_for( '/mcp/connect/' ) );
		$this->assertSame( $expected, $this->redirect_for( '/mcp/connect?ref=email' ) );
	}

	public function test_an_address_that_is_not_stored_does_not_redirect(): void {
		$this->assertSame( 0, extrachill_docs_redirect_target( '/unknown/missing/' ) );
		$this->assertNull( $this->redirect_for( '/unknown/missing/' ) );
	}

	public function test_an_unpublished_page_is_not_a_redirect_target(): void {
		wp_update_post(
			array(
				'ID'          => $this->page_id,
				'post_status' => 'draft',
			)
		);

		$this->assertNull( $this->redirect_for( '/mcp/connect/' ) );
	}

	public function test_a_page_at_the_stored_address_does_not_redirect_to_itself(): void {
		wp_update_post(
			array(
				'ID'        => $this->page_id,
				'post_name' => 'connect',
			)
		);

		$this->assertNull( $this->redirect_for( '/mcp/connect/' ) );
	}
}
