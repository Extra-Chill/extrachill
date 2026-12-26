<?php
/**
 * Purpose-bound links that mark one or all notifications read.
 *
 * @package ExtraChill\Users
 */

/**
 * Verify read and read-all links.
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

	private function link_params( bool $all, int $user_id ): array {
		$url = $all
			? ec_notifications_mark_all_read_url( home_url( '/' ), $user_id )
			: ec_notifications_read_redirect_url( 9, home_url( '/' ), $user_id );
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
			ec_notifications_read_verify( $params['token'], $all )
		);
		$this->assertNull( ec_notifications_read_verify( $params['token'], $all, time() + 90 * DAY_IN_SECONDS + 1 ) );
	}

	/**
	 * @dataProvider flows
	 */
	public function test_old_style_links_are_rejected( bool $all ): void {
		$user_id = self::factory()->user->create();
		$message = $all ? "ec_notifications_read_all|$user_id" : "ec_notifications_read|$user_id|9";

		$this->assertNull( ec_notifications_read_verify( '', $all ) );
		$this->assertNull( ec_notifications_read_verify( hash_hmac( 'sha256', $message, wp_salt( 'auth' ) ), $all ) );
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

		$this->assertNull( ec_notifications_read_verify( $params['token'], ! $all ) );
		$this->assertNull( ec_notifications_read_verify( $missing, $all ) );
	}
}
