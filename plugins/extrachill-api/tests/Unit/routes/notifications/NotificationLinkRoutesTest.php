<?php
/**
 * Notification links from cards and emails, followed through the real Users plugin.
 *
 * @package ExtraChill\API\Tests
 */

/** Follows the read, read-all and unsubscribe links as a signed-out browser would. */
class NotificationLinkRoutesTest extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private const NS = '/extrachill/v1/notifications/';

	/** @var int */
	private $user_id;

	public function set_up() {
		parent::set_up();
		extrachill_users_install_notifications_table();
		$this->user_id = self::factory()->user->create();

		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new RuntimeException( $status . ' ' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only redirect capture.
			},
			10,
			2
		);
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/** Each route has one public GET handler, owned by Users, with the arguments its links use. */
	public function test_routes_are_registered_once(): void {
		$expected = array(
			'read'        => array( 'ec_notifications_handle_read_redirect', array( 'token', 'to' ) ),
			'read-all'    => array( 'ec_notifications_handle_read_all', array( 'token', 'to' ) ),
			'unsubscribe' => array( 'ec_notifications_handle_unsubscribe', array( 'token' ) ),
		);
		$routes   = rest_get_server()->get_routes( 'extrachill/v1' );
		foreach ( $expected as $path => list( $callback, $args ) ) {
			$handlers = $routes[ self::NS . $path ];
			$this->assertCount( 1, $handlers, $path );
			$this->assertSame( array( 'GET' => true ), $handlers[0]['methods'], $path );
			$this->assertSame( '__return_true', $handlers[0]['permission_callback'], $path );
			$this->assertSame( $callback, $handlers[0]['callback'], $path );
			$this->assertTrue( is_callable( $callback ), $path );
			$this->assertSame( $args, array_keys( $handlers[0]['args'] ), $path );
			foreach ( $handlers[0]['args'] as $name => $arg ) {
				$this->assertEmpty( $arg['required'] ?? false, "$path $name must stay optional." );
			}
			$this->assertNull( ec_get_route_site_affinity( self::NS . $path ), 'Links work on the site that minted them.' );
		}
	}

	/** Only GET follows a link, and a malformed token fails validation. */
	public function test_other_methods_and_malformed_tokens_are_refused(): void {
		foreach ( array( 'read', 'read-all', 'unsubscribe' ) as $path ) {
			$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'POST', self::NS . $path ) )->get_status() );

			$request = new WP_REST_Request( 'GET', self::NS . $path );
			$request->set_query_params( array( 'token' => array( 'a' ) ) );
			$response = rest_do_request( $request );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
	}

	/** Following a link signed out marks only its own rows read, then redirects. */
	public function test_links_mark_rows_read_and_redirect(): void {
		$ids = $this->notify( array( 'a', 'b', 'c' ) );

		$this->assertSame( '302 ' . home_url( '/' ), $this->follow( ec_notifications_read_redirect_url( $ids[1], home_url( '/' ), $this->user_id ) ) );
		$this->assertSame( array( $ids[0], $ids[2] ), $this->unread() );
		$this->assertSame( 0, get_current_user_id(), 'The link does not sign the reader in.' );

		$this->assertSame( '302 ' . home_url( '/' ), $this->follow( ec_notifications_mark_all_read_url( home_url( '/' ), $this->user_id ) ) );
		$this->assertSame( array(), $this->unread() );
	}

	/** A bad link changes nothing and still redirects, never to a foreign host. */
	public function test_invalid_read_links_change_nothing_and_redirect_safely(): void {
		$ids      = $this->notify( array( 'a' ) );
		$fallback = '302 ' . ec_get_site_url( 'community' ) . '/notifications';
		foreach ( array( 'read', 'read-all' ) as $path ) {
			$url = $this->link(
				$path,
				array(
					'token' => 'forged',
					'to'    => rawurlencode( 'https://example.net/phish' ),
				)
			);
			$this->assertSame( $fallback, $this->follow( $url ) );
			$this->assertSame( $fallback, $this->follow( rest_url( self::NS . $path ) ) );
		}
		$this->assertSame( $ids, $this->unread() );
	}

	/** The email link opts its own recipient out and renders the confirmation page. */
	public function test_unsubscribe_link_opts_the_recipient_out(): void {
		$other = self::factory()->user->create();

		$html = $this->render( ec_notifications_unsubscribe_url( $this->user_id ) );

		$this->assertStringContainsString( '<h1>You&#039;re unsubscribed</h1>', $html );
		$this->assertStringStartsWith( '<!DOCTYPE html>', $html );
		$this->assertTrue( ec_notifications_email_user_opted_out( $this->user_id ) );
		$this->assertFalse( ec_notifications_email_user_opted_out( $other ) );
	}

	/** A forged link renders the invalid page and leaves emails on. */
	public function test_invalid_unsubscribe_link_changes_nothing(): void {
		$html = $this->render(
			$this->link(
				'unsubscribe',
				array( 'token' => 'forged' )
			)
		);

		$this->assertStringContainsString( '<h1>Unsubscribe link invalid</h1>', $html );
		$this->assertFalse( ec_notifications_email_user_opted_out( $this->user_id ) );
	}

	/** Correctly signed links from before signed tokens still redirect, but mark nothing read. */
	public function test_old_style_read_links_change_nothing_and_redirect(): void {
		$ids = $this->notify( array( 'a', 'b' ) );
		$old = array(
			'read'     => array(
				'id'  => $ids[0],
				'uid' => $this->user_id,
				'sig' => $this->old_signature( "ec_notifications_read|{$this->user_id}|{$ids[0]}" ),
			),
			'read-all' => array(
				'uid' => $this->user_id,
				'sig' => $this->old_signature( "ec_notifications_read_all|{$this->user_id}" ),
			),
		);
		foreach ( $old as $path => $args ) {
			$this->assertSame( '302 ' . home_url( '/' ), $this->follow( $this->link( $path, $args + array( 'to' => rawurlencode( home_url( '/' ) ) ) ) ) );
		}
		$this->assertSame( $ids, $this->unread() );
	}

	/** A correctly signed unsubscribe link from before signed tokens renders the invalid page. */
	public function test_old_style_unsubscribe_link_changes_nothing(): void {
		$issued = time();
		$html   = $this->render(
			$this->link(
				'unsubscribe',
				array(
					'uid' => $this->user_id,
					'ts'  => $issued,
					'sig' => $this->old_signature( "ec_notifications_unsubscribe|{$this->user_id}|$issued" ),
				)
			)
		);

		$this->assertStringContainsString( '<h1>Unsubscribe link invalid</h1>', $html );
		$this->assertFalse( ec_notifications_email_user_opted_out( $this->user_id ) );
	}

	/** Sign a message the way links were signed before extrachill_sign(). */
	private function old_signature( string $message ): string {
		return hash_hmac( 'sha256', $message, wp_salt( 'auth' ) );
	}

	private function link( string $path, array $args ): string {
		return add_query_arg( $args, rest_url( self::NS . $path ) );
	}

	/** Dispatch the GET request a browser makes for this URL. */
	private function dispatch( string $url ): void {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
		// Plain permalinks carry the route as a query argument.
		$path = $params['rest_route'] ?? substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( '/' . rest_get_url_prefix() ) );
		unset( $params['rest_route'] );
		$request = new WP_REST_Request( 'GET', '/' . ltrim( $path, '/' ) );
		$request->set_query_params( $params );
		rest_do_request( $request );
	}

	/** Status and location of the redirect a link ends in. */
	private function follow( string $url ): string {
		try {
			$this->dispatch( $url );
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'The link must redirect.' );
	}

	/** Page a link prints, up to its footer link. The real handler exits right after it. */
	private function render( string $url ): string {
		$stop = static function ( $translation, $text, $domain ) {
			if ( 'extrachill-users' === $domain && 'Back to Extra Chill' === $text ) {
				throw new RuntimeException( 'page rendered' );
			}
			return $translation;
		};
		add_filter( 'gettext', $stop, 10, 3 );
		ob_start();
		try {
			$this->dispatch( $url );
		} catch ( RuntimeException $rendered ) {
			$this->assertSame( 'page rendered', $rendered->getMessage() );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			remove_filter( 'gettext', $stop, 10 );
		}
		$this->fail( 'The link must render a page.' );
	}

	/** Send the user one notification per key and return their IDs. */
	private function notify( array $keys ): array {
		$actor = self::factory()->user->create();
		$ids   = array();
		foreach ( $keys as $key ) {
			$receipt = ec_users_notify_with_receipts(
				$this->user_id,
				array(
					'actor_id'        => $actor,
					'type'            => 'test_notice',
					'title'           => 'Test notice',
					'link'            => home_url( '/' ),
					'producer'        => 'tests.read',
					'idempotency_key' => $key,
				)
			);
			$ids[]   = $receipt['recipients'][ $this->user_id ]['notification_id'];
		}
		return $ids;
	}

	private function unread(): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND is_read = 0 ORDER BY id', extrachill_users_notifications_table_name(), $this->user_id ) )
		);
	}
}
