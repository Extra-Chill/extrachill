<?php
/**
 * Purpose-bound links that mark one or all notifications read.
 *
 * @package ExtraChill\Users
 */

/**
 * Verify read and read-all links, their legacy form, and the route behind them.
 */
class Test_Notification_Read_Token extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	/** Whether the link marks everything read. */
	public static function flows(): array {
		return array(
			'one notification'  => array( false ),
			'all notifications' => array( true ),
		);
	}

	private function link_params( bool $all, int $user_id, int $notification_id = 9 ): array {
		$url = $all
			? ec_notifications_mark_all_read_url( home_url( '/' ), $user_id )
			: ec_notifications_read_redirect_url( $notification_id, home_url( '/' ), $user_id );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
		return $params;
	}

	/**
	 * @dataProvider flows
	 */
	public function test_new_links_round_trip_and_expire( bool $all ): void {
		$user_id = self::factory()->user->create();
		$params  = $this->link_params( $all, $user_id );

		$this->assertArrayNotHasKey( 'uid', $params );
		$this->assertArrayNotHasKey( 'sig', $params );
		$this->assertSame(
			array(
				'user_id'         => $user_id,
				'notification_id' => $all ? 0 : 9,
			),
			ec_notifications_read_verify( 0, 0, '', $params['token'], $all )
		);
		$this->assertNull( ec_notifications_read_verify( 0, 0, '', $params['token'], $all, time() + 90 * DAY_IN_SECONDS + 1 ) );
	}

	/**
	 * @dataProvider flows
	 */
	public function test_legacy_links_stop_at_the_cutoff( bool $all ): void {
		$user_id = self::factory()->user->create();
		$sig     = $all ? ec_notifications_read_all_signature( $user_id ) : ec_notifications_read_signature( $user_id, 9 );

		$this->assertNotNull( ec_notifications_read_verify( $user_id, 9, $sig, '', $all, EXTRACHILL_SIGN_LEGACY_UNTIL - 1 ) );
		$this->assertNull( ec_notifications_read_verify( $user_id, 9, $sig, '', $all, EXTRACHILL_SIGN_LEGACY_UNTIL ) );
		$this->assertNull( ec_notifications_read_verify( $user_id, 9, $sig, '', $all, EXTRACHILL_SIGN_LEGACY_UNTIL + 1 ) );
	}

	/**
	 * @dataProvider flows
	 */
	public function test_other_purposes_and_missing_users_are_rejected( bool $all ): void {
		$params  = $this->link_params( $all, self::factory()->user->create() );
		$missing = extrachill_sign(
			$all ? 'users.notification_read_all' : 'users.notification_read',
			array(
				'user_id'         => 999999999,
				'notification_id' => 9,
			),
			HOUR_IN_SECONDS
		);

		$this->assertNull( ec_notifications_read_verify( 0, 0, '', $params['token'], ! $all ) );
		$this->assertNull( ec_notifications_read_verify( 0, 0, '', $missing, $all ) );
	}

	/** Following a link signed out marks only its own rows read, then redirects. */
	public function test_links_mark_rows_read_and_redirect(): void {
		extrachill_users_install_notifications_table();
		$user_id = self::factory()->user->create();
		$actor   = self::factory()->user->create();
		$ids     = array();
		foreach ( array( 'a', 'b', 'c' ) as $key ) {
			$receipt = ec_users_notify_with_receipts(
				$user_id,
				array(
					'actor_id'        => $actor,
					'type'            => 'upvote',
					'title'           => 'Upvoted',
					'link'            => home_url( '/' ),
					'producer'        => 'tests.read',
					'idempotency_key' => $key,
				)
			);
			$ids[]   = $receipt['recipients'][ $user_id ]['notification_id'];
		}
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( (string) $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only redirect capture.
			}
		);
		wp_set_current_user( 0 );

		$this->assertSame( home_url( '/' ), $this->follow( 'read', $this->link_params( false, $user_id, $ids[1] ) ) );
		$this->assertSame( array( $ids[0], $ids[2] ), $this->unread( $user_id ) );
		$this->assertSame( 0, get_current_user_id(), 'The link does not sign the reader in.' );

		$this->assertSame( home_url( '/' ), $this->follow( 'read-all', $this->link_params( true, $user_id ) ) );
		$this->assertSame( array(), $this->unread( $user_id ) );
	}

	private function follow( string $route, array $params ): string {
		$GLOBALS['wp_rest_server'] = null;
		$request                   = new WP_REST_Request( 'GET', '/extrachill/v1/notifications/' . $route );
		$request->set_query_params(
			array(
				'token' => $params['token'],
				'to'    => rawurldecode( $params['to'] ),
			)
		);
		try {
			rest_do_request( $request );
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'The link must redirect.' );
	}

	private function unread( int $user_id ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND is_read = 0 ORDER BY id', extrachill_users_notifications_table_name(), $user_id ) )
		);
	}
}
