<?php
/**
 * Purpose-bound notification unsubscribe email links.
 *
 * @package ExtraChill\Users
 */
class Test_Notification_Unsubscribe_Token extends WP_UnitTestCase {
	/** Load the public URL and verifier entry points. */
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/inc/notifications/unsubscribe.php';
	}

	/** New URLs contain only a token, which resolves to the recipient. */
	public function test_new_url_round_trip(): void {
		$user_id = self::factory()->user->create();
		parse_str( wp_parse_url( ec_notifications_unsubscribe_url( $user_id ), PHP_URL_QUERY ), $params );
		// Plain permalinks carry the REST route itself as a query arg; that is
		// routing, not payload.
		unset( $params['rest_route'] );
		$this->assertSame( array( 'token' ), array_keys( $params ) );
		$this->assertSame( $user_id, ec_notifications_unsubscribe_verify( $params['token'] ) );
		$this->assertNull( extrachill_verify( 'users.notifications_unsubscribe', $params['token'], time() + EC_NOTIFICATIONS_UNSUBSCRIBE_TTL + 1 ) );
	}

	/** Links signed the old way (uid, ts, sig) are rejected, even with a correct signature. */
	public function test_old_style_links_are_rejected(): void {
		$user_id = self::factory()->user->create();
		$issued  = time();
		$sig     = hash_hmac( 'sha256', "ec_notifications_unsubscribe|$user_id|$issued", wp_salt( 'auth' ) );

		$this->assertWPError( ec_notifications_unsubscribe_verify( '' ) );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $sig ) );
	}

	/** Purpose separation, expiry, and recipient existence remain mandatory. */
	public function test_invalid_tokens(): void {
		$user_id = self::factory()->user->create();
		$claims  = array( 'user_id' => $user_id );
		$foreign = extrachill_sign( 'users.notification_read_all', $claims, EC_NOTIFICATIONS_UNSUBSCRIBE_TTL );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $foreign ) );
		$foreign = extrachill_sign( 'users.notification_read', $claims, HOUR_IN_SECONDS );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $foreign ) );
		$missing = extrachill_sign( 'users.notifications_unsubscribe', array( 'user_id' => 999999999 ), HOUR_IN_SECONDS );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $missing ) );
		$token = extrachill_sign( 'users.notifications_unsubscribe', $claims, EC_NOTIFICATIONS_UNSUBSCRIBE_TTL );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $token, time() + EC_NOTIFICATIONS_UNSUBSCRIBE_TTL + 1 ) );
		$token = extrachill_sign( 'users.notifications_unsubscribe', array( 'user_id' => 0 ), EC_NOTIFICATIONS_UNSUBSCRIBE_TTL );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $token ) );
	}

	/** Changing the claims or the signature invalidates the token. */
	public function test_tampered_tokens_are_rejected(): void {
		$token             = extrachill_sign( 'users.notifications_unsubscribe', array( 'user_id' => self::factory()->user->create() ), HOUR_IN_SECONDS );
		$other             = extrachill_sign( 'users.notifications_unsubscribe', array( 'user_id' => self::factory()->user->create() ), HOUR_IN_SECONDS );
		list( $claims )    = explode( '.', $other );
		list( , $foreign ) = explode( '.', $token );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $claims . '.' . $foreign ) );
		$this->assertWPError( ec_notifications_unsubscribe_verify( $claims . '.tampered' ) );
	}
}
