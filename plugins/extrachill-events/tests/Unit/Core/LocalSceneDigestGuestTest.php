<?php
/**
 * Email-only Local Scene digest signup (extrachill-events#989).
 *
 * Covers: unknown email gets an unclaimed account and one confirmation
 * email with the claim link but no subscription; confirming subscribes and
 * saves the city only when the account has none; a claimed account gets no
 * claim link; tampered, cross-purpose and expired links are rejected; repeat
 * requests are throttled; the response never leaks anything; every request
 * records its city on the account as pending until confirmed (#465).
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- File intentionally pairs WP function shims with the test case class.

require_once dirname( __DIR__ ) . '/Core/Stubs/class-wpterm.php';

$GLOBALS['guest_digest_test'] = array();

if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		unset( $field, $taxonomy );
		return $GLOBALS['guest_digest_test']['terms'][ $value ] ?? false;
	}
}
if ( ! function_exists( 'get_ancestors' ) ) {
	function get_ancestors( $id, $object_type = '', $resource_type = '' ) {
		unset( $object_type, $resource_type );
		return $GLOBALS['guest_digest_test']['ancestors'][ $id ] ?? array();
	}
}
if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term ) {
		return $GLOBALS['guest_digest_test']['term_link_error'] ?? 'https://events.example/location/' . $term->slug . '/';
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://events.example' . $path;
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return trim( (string) $email );
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		if ( ! isset( $GLOBALS['guest_digest_test']['users'][ $user_id ] ) ) {
			return false;
		}
		$email = array_search( $user_id, $GLOBALS['guest_digest_test']['emails'] ?? array(), true );
		return (object) array(
			'ID'         => $user_id,
			'user_email' => false === $email ? '' : $email,
		);
	}
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		unset( $single );
		return $GLOBALS['guest_digest_test']['user_meta'][ $user_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['guest_digest_test']['user_meta'][ $user_id ][ $key ] = $value;
		++$GLOBALS['guest_digest_test']['meta_writes'];
		return true;
	}
}
if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key ) {
		$existed = isset( $GLOBALS['guest_digest_test']['user_meta'][ $user_id ][ $key ] );
		unset( $GLOBALS['guest_digest_test']['user_meta'][ $user_id ][ $key ] );
		return $existed;
	}
}
if ( ! function_exists( 'get_users' ) ) {
	/** Returns the IDs of accounts carrying the queried meta key. */
	function get_users( $args = array() ) {
		$GLOBALS['guest_digest_test']['user_queries'][] = $args;
		$GLOBALS['guest_digest_test']['get_users_args'] = $args;
		$ids = array();
		foreach ( $GLOBALS['guest_digest_test']['user_meta'] ?? array() as $user_id => $meta ) {
			if ( isset( $meta[ $args['meta_key'] ?? '' ] ) ) {
				$ids[] = (string) $user_id;
			}
		}
		return $ids;
	}
}
if ( ! function_exists( 'extrachill_users_entity_subscription_counts' ) ) {
	/** Scripted counts-only aggregate reader. */
	function extrachill_users_entity_subscription_counts( $producer, $entity_type, $taxonomy, $since = null ) {
		$GLOBALS['guest_digest_test']['count_calls'][] = compact( 'producer', 'entity_type', 'taxonomy', 'since' );
		return $GLOBALS['guest_digest_test']['counts'][ $entity_type ] ?? array(
			'total' => array(),
			'new'   => array(),
		);
	}
}
if ( ! function_exists( 'extrachill_users_entity_subscription_status' ) ) {
	function extrachill_users_entity_subscription_status( $user_id, $entity_type, $taxonomy, $slug ) {
		return array( 'subscribed' => ! empty( $GLOBALS['guest_digest_test']['subscriptions'][ $user_id . '|' . $entity_type . '|' . $taxonomy . '|' . $slug ] ) );
	}
}
if ( ! function_exists( 'extrachill_users_list_entity_subscriptions' ) ) {
	/**
	 * Lists the test subscriptions as extrachill-users does; `listing_error` forces the per-city fallback.
	 *
	 * @param int $user_id  User ID.
	 * @param int $page     Page number.
	 * @param int $per_page Results per page.
	 */
	function extrachill_users_list_entity_subscriptions( $user_id, $page = 1, $per_page = 50 ) {
		if ( ! empty( $GLOBALS['guest_digest_test']['listing_error'] ) ) {
			return new WP_Error( 'entity_subscriptions_read_failed', 'unavailable' );
		}
		$rows = array();
		foreach ( array_keys( array_filter( $GLOBALS['guest_digest_test']['subscriptions'] ?? array() ) ) as $key ) {
			$parts = explode( '|', (string) $key );
			if ( (int) $parts[0] === (int) $user_id ) {
				$rows[] = array(
					'entity_type' => $parts[1],
					'taxonomy'    => $parts[2],
					'slug'        => $parts[3],
				);
			}
		}
		$total = count( $rows );
		return array(
			'subscriptions' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'page'          => $page,
			'per_page'      => $per_page,
			'total'         => $total,
			'total_pages'   => (int) ceil( $total / $per_page ),
		);
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) {
		unset( $field );
		$id = $GLOBALS['guest_digest_test']['emails'][ $value ] ?? 0;
		return $id ? (object) array( 'ID' => $id ) : false;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['guest_digest_test']['transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		unset( $expiration );
		$GLOBALS['guest_digest_test']['transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) {
		unset( $domain );
		return esc_html( $text );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'wp_print_scripts' ) ) {
	/** Prints the test script queue the way WordPress prints enqueued handles. */
	function wp_print_scripts() {
		foreach ( $GLOBALS['guest_digest_test']['script_queue'] ?? array() as $handle ) {
			echo '<script id="' . htmlspecialchars( (string) $handle, ENT_QUOTES, 'UTF-8' ) . '-js"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Test double of wp_print_scripts().
		}
		$GLOBALS['guest_digest_test']['script_queue'] = array();
	}
}
if ( ! function_exists( 'ec_send_email_queued' ) ) {
	function ec_send_email_queued( array $args ) {
		$GLOBALS['guest_digest_test']['mail'][] = $args;
		return $GLOBALS['guest_digest_test']['mail_result'] ?? array(
			'success'   => true,
			'action_id' => 86618159,
		);
	}
}
if ( ! function_exists( 'extrachill_users_subscribe_to_entity' ) ) {
	function extrachill_users_subscribe_to_entity( $user_id, $entity_type, $taxonomy, $slug ) {
		$key = $user_id . '|' . $entity_type . '|' . $taxonomy . '|' . $slug;
		if ( empty( $GLOBALS['guest_digest_test']['subscriptions'][ $key ] ) ) {
			$GLOBALS['guest_digest_test']['subscriptions'][ $key ] = true;
			do_action( 'extrachill_users_entity_subscription_created', $user_id, compact( 'entity_type', 'taxonomy', 'slug' ) );
		}
		return array( 'subscribed' => true );
	}
}
if ( ! function_exists( 'extrachill_users_get_local_scene' ) ) {
	function extrachill_users_get_local_scene( int $user_id ) {
		$slug = $GLOBALS['guest_digest_test']['scenes'][ $user_id ] ?? '';
		return '' === $slug ? null : array( 'slug' => $slug );
	}
}
if ( ! function_exists( 'extrachill_users_set_local_scene' ) ) {
	function extrachill_users_set_local_scene( int $user_id, string $value ) {
		$GLOBALS['guest_digest_test']['scenes'][ $user_id ] = $value;
		return true;
	}
}

if ( ! defined( 'EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED' ) ) {
	define( 'EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED', 'local_scene_digest_subscribed' );
}

require_once dirname( __DIR__, 4 ) . '/extrachill-network/inc/core/signed-token.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/local-scene-digest.php';
require_once dirname( __DIR__, 3 ) . '/inc/single-event/scene-digest-offer.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/local-scene-digest-guest.php';

/** Records the resolve-account-by-email calls and returns a scripted account. */
final class GuestDigestResolveAbility {
	public array $calls = array();
	public array $account;

	public function __construct( array $account ) {
		$this->account = $account;
	}

	public function execute( array $input ) {
		$this->calls[] = $input;
		return $this->account;
	}
}

/** Records analytics events. */
final class GuestDigestTrackAbility {
	public array $events = array();

	public function execute( array $input ) {
		$this->events[] = $input;
		return true;
	}
}

final class LocalSceneDigestGuestTest extends PHPUnit\Framework\TestCase {

	private GuestDigestResolveAbility $resolve;
	private GuestDigestTrackAbility $track;

	protected function setUp(): void {
		$GLOBALS['guest_digest_test'] = array(
			'terms'         => array(
		'charleston' => new WP_Term( (object) array(
		'term_id' => 1618,
		'name' => 'Charleston',
		'slug' => 'charleston',
		'taxonomy' => 'location'
			) ) ),
			'ancestors'     => array( 1618 => array( 22, 1 ) ),
			'users'         => array( 42 => true ),
			'mail'          => array(),
			'transients'    => array(),
			'subscriptions' => array(),
			'scenes'        => array(),
			'script_queue'  => array(),
			'user_meta'     => array(),
			'meta_writes'   => 0,
			'emails'        => array( 'new@example.com' => 42 ),
		);
		$this->resolve = new GuestDigestResolveAbility(
			array(
				'user_id'   => 42,
				'claim_url' => 'https://extrachill.com/claim?key=abc',
			)
		);
		$this->track   = new GuestDigestTrackAbility();
		$resolve       = $this->resolve;
		$track         = $this->track;
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $resolve, $track ) {
			if ( 'extrachill/resolve-account-by-email' === $name ) {
				return $resolve;
			}
			return 'extrachill/track-analytics-event' === $name ? $track : null;
		};
		extrachill_events_digest_subscription_context( array() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ec_test_ability_resolver'], $GLOBALS['ec_test_filters']['extrachill_events_standalone_page_assets'], $GLOBALS['ec_test_filters']['extrachill_events_guest_digest_reminder_max_age'] );
	}

	/** A normalized entry with no delivery record, as legacy rows read back. */
	private function legacy_entry( ?int $requested_at, ?int $confirmed_at = null ): array {
		return array(
			'requested_at'    => $requested_at,
			'confirmed_at'    => $confirmed_at,
			'email_status'    => null,
			'email_queued_at' => null,
			'email_action_id' => null,
			'email_error'     => null,
			'email_sent_at'   => null,
			'sends'           => null,
			'reminded_at'     => null,
		);
	}

	/** Stand in for Extra Chill Analytics: its listener enqueues the visitor-minting tracker. */
	private function hook_analytics_view_tracker(): void {
		add_action(
			'extrachill_events_standalone_page_assets',
			static function () {
				$GLOBALS['guest_digest_test']['script_queue'][] = 'extrachill-view-tracking';
			},
			20
		);
	}

	private function confirm_params(): array {
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$url = $GLOBALS['guest_digest_test']['mail'][0]['context']['cta_url'];
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $params );
		return $params;
	}

	public function test_unknown_email_gets_one_confirm_email_with_claim_link_and_no_subscription(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertSame( 'local_scene_digest', $this->resolve->calls[0]['registration_source'] );
		$this->assertSame( 'https://events.example/location/charleston/', $this->resolve->calls[0]['registration_page'] );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$mail = $GLOBALS['guest_digest_test']['mail'][0];
		$this->assertSame( 'new@example.com', $mail['to'] );
		$this->assertStringContainsString( "this week's shows in Charleston", $mail['subject'] );
		$this->assertStringContainsString( 'https://extrachill.com/claim?key=abc', $mail['context']['body_html'] );
		$this->assertStringStartsWith( 'https://events.example/location/charleston/?ec_digest_confirm=1', $mail['context']['cta_url'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'] );
	}

	public function test_term_link_error_omits_registration_page_without_blocking_signup(): void {
		$GLOBALS['guest_digest_test']['term_link_error'] = new WP_Error( 'invalid_term', 'Invalid term.' );

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertArrayNotHasKey( 'registration_page', $this->resolve->calls[0] );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
	}

	public function test_confirm_subscribes_saves_city_and_tracks_via_guest(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$result = extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertTrue( $result['subscribed'] );
		$this->assertArrayHasKey( '42|local_scene_digest|location|charleston', $GLOBALS['guest_digest_test']['subscriptions'] );
		$this->assertSame( 'charleston', $GLOBALS['guest_digest_test']['scenes'][42] );
		$this->assertCount( 1, $this->track->events );
		$this->assertSame( 'guest', $this->track->events[0]['event_data']['via'] );
		$this->assertSame( 'email_confirm', $this->track->events[0]['event_data']['surface'] );
	}

	public function test_confirm_keeps_an_existing_local_scene(): void {
		$GLOBALS['guest_digest_test']['scenes'][42] = 'austin';
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertSame( 'austin', $GLOBALS['guest_digest_test']['scenes'][42] );
	}

	public function test_claimed_account_gets_no_claim_link(): void {
		$this->resolve->account = array( 'user_id' => 42 );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'known@example.com' );

		$this->assertStringNotContainsString( 'Set your password', $GLOBALS['guest_digest_test']['mail'][0]['context']['body_html'] );
	}

	public function test_legacy_confirmation_cutoff(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$expires = time() + 60;
		$params  = array(
		'user' => 42,
		'location' => 'charleston',
		'expires' => $expires,
		'signature' => extrachill_events_guest_digest_signature( 42, 'charleston', $expires )
		);
		$this->assertIsArray( extrachill_events_verify_guest_digest_confirm( $params, EXTRACHILL_SIGN_LEGACY_UNTIL - 1 ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_verify_guest_digest_confirm( $params, EXTRACHILL_SIGN_LEGACY_UNTIL ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_verify_guest_digest_confirm( $params, EXTRACHILL_SIGN_LEGACY_UNTIL + 1 ) );
	}

	public function test_tampered_cross_purpose_and_expired_links_are_rejected(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params = $this->confirm_params();

		$other_user         = $params;
		$other_user['token'] = extrachill_sign( 'events.guest_digest_confirm', array(
		'user_id' => 43,
		'slug' => 'charleston'
		), 3600 );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $other_user ) );

		$bad_sig              = $params;
		$bad_sig['token'] = 'invalid';
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $bad_sig ) );

		// An unsubscribe signature over the same user/city/expiry is not a confirm.
		$unsub              = $params;
		$unsub['token'] = extrachill_sign( 'events.digest_unsubscribe', array(
		'user_id' => 42,
		'slug' => 'charleston'
		), 3600 );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $unsub ) );

		$expires = time() - 1;
		$expired = array(
			'user'      => '42',
			'location'  => 'charleston',
			'expires'   => (string) $expires,
			'signature' => extrachill_events_guest_digest_signature( 42, 'charleston', $expires ),
		);
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $expired ) );

		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'] );
	}

	public function test_repeat_request_is_throttled_but_answers_the_same(): void {
		$first  = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$second = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
	}

	public function test_response_leaks_nothing_about_the_account(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertStringNotContainsString( '42', (string) wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'claim', (string) wp_json_encode( $result ) );
	}

	public function test_non_city_location_and_bad_email_are_rejected_without_mail(): void {
		$GLOBALS['guest_digest_test']['ancestors'][1618] = array( 1 );

		$this->assertSame( 'city_not_found', extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' )->get_error_code() );

		$GLOBALS['guest_digest_test']['ancestors'][1618] = array( 22, 1 );
		$this->assertSame( 'invalid_email', extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'not-an-email' )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['user_meta'] );
	}

	private function add_venue(): void {
		$GLOBALS['guest_digest_test']['terms']['lofi-brewing'] = new WP_Term( (object) array(
		'term_id' => 300,
		'name' => 'Lofi Brewing',
		'slug' => 'lofi-brewing',
		'taxonomy' => 'venue'
		) );
	}

	public function test_venue_guest_signup_is_double_opt_in_and_subscribes_only_the_venue(): void {
		$this->add_venue();

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertSame( 'venue_show_updates', $this->resolve->calls[0]['registration_source'] );
		$mail = $GLOBALS['guest_digest_test']['mail'][0];
		$this->assertSame( 'Confirm to get Lofi Brewing show updates', $mail['subject'] );
		$this->assertStringContainsString( 'when Lofi Brewing has shows coming up', $mail['context']['body_html'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'], 'Nothing is subscribed before the inbox owner confirms.' );
		$this->assertSame( array(), extrachill_events_get_guest_digest_requests( 42 ), 'Venue requests stay out of the city request ledger.' );

		$params = $this->confirm_params();
		$page   = extrachill_events_guest_digest_confirm_page( $params, false );
		$this->assertSame( 'Get Lofi Brewing show updates?', $page['title'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'], 'GET never subscribes.' );

		$done = extrachill_events_guest_digest_confirm_page( $params, true );
		$this->assertStringContainsString( 'Upcoming shows at Lofi Brewing', $done['message'] );
		$this->assertSame( array( '42|venue_show_updates|venue|lofi-brewing' ), array_keys( $GLOBALS['guest_digest_test']['subscriptions'] ) );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['scenes'], 'Following a venue never sets the Local Scene.' );
		$this->assertSame( array(), $this->track->events, 'City digest analytics are not emitted for venue consent.' );
	}

	public function test_venue_and_city_signups_throttle_independently_and_reject_unknown_venues(): void {
		$this->add_venue();
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );
		$this->assertCount( 2, $GLOBALS['guest_digest_test']['mail'] );

		$this->assertSame( 'venue_not_found', extrachill_events_guest_subscribe_local_scene_digest( 'nowhere', 'new@example.com', array(), 'venue' )->get_error_code() );

		// A city confirm token cannot be replayed as venue consent, and vice versa.
		$forged = array(
		'token' => extrachill_sign( 'events.guest_digest_confirm', array(
		'user_id' => 42,
		'slug' => 'charleston',
		'scope' => 'venue'
		), 3600 ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $forged ) );
		$unknown = array(
		'token' => extrachill_sign( 'events.guest_digest_confirm', array(
		'user_id' => 42,
		'slug' => 'lofi-brewing',
		'scope' => 'artist'
		), 3600 ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $unknown ) );
	}

	private function add_city( string $slug, int $term_id ): void {
		$GLOBALS['guest_digest_test']['terms'][ $slug ]     = new WP_Term( (object) array(
		'term_id' => $term_id,
		'name' => ucfirst( $slug ),
		'slug' => $slug,
		'taxonomy' => 'location'
		) );
		$GLOBALS['guest_digest_test']['ancestors'][ $term_id ] = array( 22, 1 );
	}

	public function test_request_records_pending_city_without_subscribing_or_setting_scene(): void {
		$before = time();
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$requests = extrachill_events_get_guest_digest_requests( 42 );
		$this->assertSame( array( 'charleston' ), array_keys( $requests ) );
		$this->assertGreaterThanOrEqual( $before, $requests['charleston']['requested_at'] );
		$this->assertNull( $requests['charleston']['confirmed_at'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['scenes'] );
		$this->assertSame( array(), $this->track->events );
	}

	public function test_confirm_marks_the_request_confirmed_and_keeps_requested_at(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$requested_at = extrachill_events_get_guest_digest_requests( 42 )['charleston']['requested_at'];

		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( $requested_at, $entry['requested_at'] );
		$this->assertIsInt( $entry['confirmed_at'] );
		$this->assertGreaterThanOrEqual( $requested_at, $entry['confirmed_at'] );
	}

	public function test_failed_confirm_leaves_the_request_pending(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params              = $this->confirm_params();
		$params['token'] = 'invalid';

		$this->assertInstanceOf( WP_Error::class, extrachill_events_confirm_guest_digest( $params ) );
		$this->assertNull( extrachill_events_get_guest_digest_requests( 42 )['charleston']['confirmed_at'] );
	}

	public function test_repeat_request_inside_throttle_is_recorded_idempotently(): void {
		// Seed an earlier request so a reset of requested_at would be visible.
		$GLOBALS['guest_digest_test']['user_meta'][42]['_ec_local_scene_digest_requests'] = array(
			'charleston' => array(
				'requested_at' => 1000,
				'confirmed_at' => null,
			),
		);
		$GLOBALS['guest_digest_test']['transients'][ extrachill_events_guest_digest_resend_key( 42, 'charleston' ) ] = 1;

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( 0, $GLOBALS['guest_digest_test']['meta_writes'] );
		$this->assertSame(
			array( 'charleston' => $this->legacy_entry( 1000 ) ),
			extrachill_events_get_guest_digest_requests( 42 )
		);
	}

	public function test_throttled_first_request_is_still_recorded(): void {
		$GLOBALS['guest_digest_test']['transients'][ extrachill_events_guest_digest_resend_key( 42, 'charleston' ) ] = 1;

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertArrayHasKey( 'charleston', extrachill_events_get_guest_digest_requests( 42 ) );
	}

	public function test_multiple_cities_are_tracked_independently(): void {
		$this->add_city( 'austin', 2000 );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'austin', 'new@example.com' );
		$this->assertCount( 2, $GLOBALS['guest_digest_test']['mail'] );

		$url = $GLOBALS['guest_digest_test']['mail'][1]['context']['cta_url'];
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $params );
		extrachill_events_confirm_guest_digest( $params );

		$requests = extrachill_events_get_guest_digest_requests( 42 );
		$this->assertSame( array( 'charleston', 'austin' ), array_keys( $requests ) );
		$this->assertNull( $requests['charleston']['confirmed_at'] );
		$this->assertIsInt( $requests['austin']['confirmed_at'] );
		$this->assertSame( 'austin', $GLOBALS['guest_digest_test']['scenes'][42] );
	}

	public function test_requests_are_bounded_dropping_the_oldest(): void {
		$seed = array();
		for ( $i = 0; $i < EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX; $i++ ) {
			$seed[ 'city-' . $i ] = array(
				'requested_at' => 1000 + $i,
				'confirmed_at' => null,
			);
		}
		$GLOBALS['guest_digest_test']['user_meta'][42]['_ec_local_scene_digest_requests'] = $seed;

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$requests = extrachill_events_get_guest_digest_requests( 42 );
		$this->assertCount( EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX, $requests );
		$this->assertArrayHasKey( 'charleston', $requests );
		$this->assertArrayNotHasKey( 'city-0', $requests );
		$this->assertArrayHasKey( 'city-1', $requests );
	}

	public function test_analytics_never_carries_the_city(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertStringNotContainsString( 'charleston', (string) wp_json_encode( $this->track->events ) );
	}

	public function test_privacy_exporter_and_eraser_cover_the_requests(): void {
		$this->assertArrayHasKey( 'extrachill-events-guest-digest-requests', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'extrachill-events-guest-digest-requests', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$export = extrachill_events_export_guest_digest_requests( 'new@example.com' );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'charleston', $export['data'][0]['data'][0]['value'] );

		$erase = extrachill_events_erase_guest_digest_requests( 'new@example.com' );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertSame( array(), extrachill_events_get_guest_digest_requests( 42 ) );
		$this->assertSame( array(), extrachill_events_export_guest_digest_requests( 'nobody@example.com' )['data'] );
	}

	public function test_pending_requests_are_counted_per_city_across_accounts(): void {
		$GLOBALS['guest_digest_test']['user_meta'] = array(
			42 => array(
				EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META => array(
					'charleston' => array(
						'requested_at' => 100,
						'confirmed_at' => null,
					),
					'austin'     => array(
						'requested_at' => 100,
						'confirmed_at' => 200,
					),
					'Denver'     => array( 'requested_at' => 150 ),
				),
			),
			43 => array(
				EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META => array(
					'charleston' => array( 'requested_at' => 300 ),
					'boise'      => array( 'confirmed_at' => 400 ),
				),
			),
			44 => array( 'unrelated_meta' => 'x' ),
			45 => array( EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META => 'corrupt' ),
		);

		$this->assertSame(
			array(
				'charleston' => 2,
				'denver'     => 1,
			),
			extrachill_events_count_pending_guest_digest_requests()
		);
		$query = $GLOBALS['guest_digest_test']['user_queries'][0];
		$this->assertSame( EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, $query['meta_key'] );
		$this->assertSame( 'ID', $query['fields'] );
		$this->assertSame( array(), extrachill_events_tally_pending_guest_digest_requests( array() ) );
	}

	public function test_digest_subscriber_counts_use_scope_producer_and_window(): void {
		$GLOBALS['guest_digest_test']['counts'] = array(
			EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY => array(
				'total' => array(
					'charleston' => 3,
					'austin'     => '2',
					''           => 5,
					'empty'      => 0,
				),
				'new'   => array( 'charleston' => 1 ),
			),
			EXTRACHILL_EVENTS_VENUE_UPDATES_ENTITY      => new WP_Error( 'entity_subscription_producer_forbidden', 'nope' ),
		);

		$city = extrachill_events_digest_subscriber_counts( 'location', '2026-12-01 00:00:00' );
		$this->assertSame(
			array(
				'total' => array(
					'austin'     => 2,
					'charleston' => 3,
				),
				'new'   => array( 'charleston' => 1 ),
			),
			$city
		);
		$this->assertSame(
			array(
				'producer'    => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER,
				'entity_type' => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY,
				'taxonomy'    => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY,
				'since'       => '2026-12-01 00:00:00',
			),
			$GLOBALS['guest_digest_test']['count_calls'][0]
		);

		// A reader error degrades to empty maps instead of failing the report.
		$this->assertSame(
			array(
				'total' => array(),
				'new'   => array(),
			),
			extrachill_events_digest_subscriber_counts( 'venue' )
		);
		$this->assertSame( EXTRACHILL_EVENTS_VENUE_UPDATES_PRODUCER, $GLOBALS['guest_digest_test']['count_calls'][1]['producer'] );

		// The producer filter authorizes the counts read (notification delivery, slugless entity).
		$this->assertTrue(
			extrachill_events_authorize_local_scene_digest_producer(
				false,
				EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_PRODUCER,
				array(
					'entity_type' => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY,
					'taxonomy'    => EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY,
					'slug'        => '',
				),
				'notification'
			)
		);
	}

	public function test_subscriber_summary_totals_confirmed_cities_and_pending(): void {
		$GLOBALS['guest_digest_test']['counts']    = array(
			EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY => array(
				'total' => array(
					'austin'     => 2,
					'charleston' => 3,
				),
				'new'   => array(),
			),
		);
		$GLOBALS['guest_digest_test']['user_meta'] = array(
			42 => array(
				EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META => array(
					'charleston' => array( 'requested_at' => 100 ),
					'boise'      => array( 'requested_at' => 100 ),
				),
			),
		);

		$this->assertSame(
			array(
				'total_subscribers'      => 5,
				'cities'                 => 2,
				'pending_guest_requests' => 2,
			),
			extrachill_events_local_scene_digest_subscriber_summary()
		);
	}

	public function test_get_confirm_page_loads_visitor_cookie_mint_without_subscribing(): void {
		$this->hook_analytics_view_tracker();
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params = $this->confirm_params();

		$page = extrachill_events_guest_digest_confirm_page( $params, false );

		$this->assertTrue( $page['page_assets'] );
		$this->assertStringContainsString( '<form method="post"', $page['action_html'] );
		$this->assertStringContainsString( 'name="token" value="' . $params['token'] . '"', $page['action_html'] );

		$html = extrachill_events_build_local_scene_digest_unsubscribe_page( $page['title'], $page['message'], $page['action_html'], extrachill_events_standalone_page_scripts_html() );
		$this->assertStringContainsString( '<script id="extrachill-view-tracking-js"></script></body>', $html );

		// GET alone (a link scanner) never subscribes or tracks anything.
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'] );
		$this->assertSame( array(), $this->track->events );
	}

	public function test_post_confirm_subscribes_and_skips_page_assets(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$page = extrachill_events_guest_digest_confirm_page( $this->confirm_params(), true );

		$this->assertSame( "You're in", $page['title'] );
		$this->assertFalse( $page['page_assets'] );
		$this->assertArrayHasKey( '42|local_scene_digest|location|charleston', $GLOBALS['guest_digest_test']['subscriptions'] );
		$this->assertCount( 1, $this->track->events );
	}

	public function test_invalid_confirm_link_gets_no_form_assets_or_subscription(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params              = $this->confirm_params();
		$params['token'] = 'invalid';

		foreach ( array( false, true ) as $is_post ) {
			$page = extrachill_events_guest_digest_confirm_page( $params, $is_post );
			$this->assertSame( 'Confirmation link invalid', $page['title'] );
			$this->assertSame( '', $page['action_html'] );
			$this->assertFalse( $page['page_assets'] );
		}
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['subscriptions'] );
	}

	public function test_standalone_page_without_assets_prints_no_scripts(): void {
		$this->hook_analytics_view_tracker();

		$html = extrachill_events_build_local_scene_digest_unsubscribe_page( 'Unsubscribe?', 'Message', '<form></form>' );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringEndsWith( '</div></body></html>', $html );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['script_queue'] );
	}
	public function test_queue_success_is_recorded_on_the_request_entry(): void {
		$before = time();
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( 'queued', $entry['email_status'] );
		$this->assertSame( 86618159, $entry['email_action_id'] );
		$this->assertGreaterThanOrEqual( $before, $entry['email_queued_at'] );
		$this->assertNull( $entry['email_error'] );
		$this->assertNull( $entry['email_sent_at'] );
		$this->assertSame( 1, $entry['sends'] );
		$this->assertNull( $entry['reminded_at'] );

		$this->assertSame(
			array(
				'purpose' => 'guest_digest_confirm',
				'user_id' => 42,
				'slug'    => 'charleston',
			),
			$GLOBALS['guest_digest_test']['mail'][0]['correlation']
		);
	}

	public function test_queue_failure_is_recorded_with_its_error_code(): void {
		$GLOBALS['guest_digest_test']['mail_result'] = array(
			'success'    => false,
			'error'      => 'Ability datamachine/send-email-queued is not registered.',
			'error_code' => 'ability_invalid_input',
		);

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result, 'A failed queue still answers opaquely.' );
		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( 'failed', $entry['email_status'] );
		$this->assertSame( 'ability_invalid_input', $entry['email_error'] );
		$this->assertNull( $entry['email_action_id'] );
		$this->assertNull( $entry['sends'] );
		$this->assertArrayNotHasKey( extrachill_events_guest_digest_resend_key( 42, 'charleston' ), $GLOBALS['guest_digest_test']['transients'], 'A failed send is not throttled.' );
	}

	public function test_result_listener_flips_the_entry_to_sent(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$before = time();

		do_action(
			'datamachine_queued_email_result',
			'sent',
			array(
				'purpose' => 'guest_digest_confirm',
				'user_id' => 42,
				'slug'    => 'charleston',
			),
			array( 'action_id' => 86618159 )
		);

		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( 'sent', $entry['email_status'] );
		$this->assertGreaterThanOrEqual( $before, $entry['email_sent_at'] );
		$this->assertSame( 86618159, $entry['email_action_id'] );
		$this->assertSame( 1, $entry['sends'] );
	}

	public function test_result_listener_flips_the_entry_to_failed(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		do_action(
			'datamachine_queued_email_result',
			'failed',
			array(
				'purpose' => 'guest_digest_confirm',
				'user_id' => 42,
				'slug'    => 'charleston',
			),
			array( 'error' => 'smtp_rejected' )
		);

		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( 'failed', $entry['email_status'] );
		$this->assertSame( 'smtp_rejected', $entry['email_error'] );
		$this->assertNull( $entry['email_sent_at'] );
	}

	public function test_result_listener_ignores_foreign_unknown_and_stale_results(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$writes = $GLOBALS['guest_digest_test']['meta_writes'];

		$ours = array(
			'purpose' => 'guest_digest_confirm',
			'user_id' => 42,
			'slug'    => 'charleston',
		);
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'purpose' => 'rsvp_pass' ) ), array() );
		do_action( 'datamachine_queued_email_result', 'sent', array(), array() );
		do_action( 'datamachine_queued_email_result', 'retrying', $ours, array() );
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'slug' => 'austin' ) ), array() );
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'user_id' => 99 ) ), array() );
		do_action( 'datamachine_queued_email_result', 'failed', $ours, array( 'action_id' => 1 ) );

		$this->assertSame( $writes, $GLOBALS['guest_digest_test']['meta_writes'] );
		$this->assertSame( 'queued', extrachill_events_get_guest_digest_requests( 42 )['charleston']['email_status'] );
	}

	public function test_confirm_email_uses_the_minimal_template_with_a_preheader(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$mail = $GLOBALS['guest_digest_test']['mail'][0];
		$this->assertSame( 'extrachill/minimal', $mail['template'] );
		$this->assertSame( "Tap Confirm to start getting this week's shows in Charleston.", $mail['context']['preheader'] );
		$this->assertSame( "Confirm to get this week's shows in Charleston", $mail['subject'] );
	}

	public function test_venue_confirm_email_is_minimal_and_uncorrelated(): void {
		$this->add_venue();

		extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );

		$mail = $GLOBALS['guest_digest_test']['mail'][0];
		$this->assertSame( 'extrachill/minimal', $mail['template'] );
		$this->assertNotSame( '', $mail['context']['preheader'] );
		$this->assertArrayNotHasKey( 'correlation', $mail );
	}

	public function test_typo_domains_get_a_suggestion(): void {
		$this->assertSame( 'name@yahoo.com', extrachill_events_guest_digest_email_suggestion( 'name@yahoo.con' ) );
		$this->assertSame( 'name@gmail.com', extrachill_events_guest_digest_email_suggestion( 'name@gmial.com' ) );
		$this->assertSame( 'name@gmail.com', extrachill_events_guest_digest_email_suggestion( 'name@gamil.con' ) );
		$this->assertSame( 'name@gmail.com', extrachill_events_guest_digest_email_suggestion( 'name@GMAL.COM' ) );
		$this->assertSame( 'name@hotmail.com', extrachill_events_guest_digest_email_suggestion( 'name@hotmial.com' ) );
		$this->assertSame( 'name@outlook.com', extrachill_events_guest_digest_email_suggestion( 'name@outlok.com' ) );
		$this->assertSame( 'name@yahoo.com', extrachill_events_guest_digest_email_suggestion( 'name@yahooo.com' ) );
		$this->assertSame( 'name@yahoo.com', extrachill_events_guest_digest_email_suggestion( 'name@yaho.com' ) );
		$this->assertSame( 'name@icloud.com', extrachill_events_guest_digest_email_suggestion( 'name@icloud.co' ) );
		$this->assertSame( 'name@att.com', extrachill_events_guest_digest_email_suggestion( 'name@att.cmo' ) );
		$this->assertSame( 'name@msn.com', extrachill_events_guest_digest_email_suggestion( 'name@msn.comm' ) );
		$this->assertSame( 'name@aol.com', extrachill_events_guest_digest_email_suggestion( 'name@aol.cm' ) );

		foreach ( array( 'name@yahoo.com', 'name@att.net', 'name@icloud.com', 'name@example.co.uk', 'name@company.co' ) as $clean ) {
			$this->assertNull( extrachill_events_guest_digest_email_suggestion( $clean ), $clean );
		}
	}

	public function test_typo_domain_signup_is_rejected_with_a_suggestion_before_any_account(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'name@yahoo.con' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
		$this->assertSame( 'Did you mean name@yahoo.com?', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'name@yahoo.com', $result->get_error_data()['suggestion'] );
		$this->assertSame( array(), $this->resolve->calls );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['user_meta'] );
	}

	public function test_legacy_entries_without_delivery_fields_still_normalize(): void {
		$GLOBALS['guest_digest_test']['user_meta'][42]['_ec_local_scene_digest_requests'] = array(
			'charleston' => array(
				'requested_at' => '1000',
				'confirmed_at' => null,
			),
			'austin'     => array(
				'requested_at' => 2000,
				'confirmed_at' => 2070,
				'email_status' => 'bogus',
			),
		);

		$requests = extrachill_events_get_guest_digest_requests( 42 );

		$this->assertSame( $this->legacy_entry( 1000 ), $requests['charleston'] );
		$this->assertSame( $this->legacy_entry( 2000, 2070 ), $requests['austin'] );

		// Confirming a legacy row keeps its shape and adds only confirmed_at.
		$this->add_city( 'austin', 2000 );
		extrachill_events_mark_guest_digest_request_confirmed( 42, 'charleston' );
		$entry = extrachill_events_get_guest_digest_requests( 42 )['charleston'];
		$this->assertSame( 1000, $entry['requested_at'] );
		$this->assertIsInt( $entry['confirmed_at'] );
		$this->assertNull( $entry['email_status'] );
	}

	/** Seed one account's ledger relative to $now. */
	private function seed_requests( int $user_id, array $entries ): void {
		$GLOBALS['guest_digest_test']['user_meta'][ $user_id ]['_ec_local_scene_digest_requests'] = $entries;
	}

	/**
	 * Add a second guest account with its own address.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Account email.
	 */
	private function add_user( int $user_id, string $email ): void {
		$GLOBALS['guest_digest_test']['users'][ $user_id ]  = true;
		$GLOBALS['guest_digest_test']['emails'][ $email ] = $user_id;
	}

	/**
	 * Raw account-level reminder stamp.
	 *
	 * @param int $user_id User ID.
	 * @return mixed
	 */
	private function account_reminded_at( int $user_id ) {
		return $GLOBALS['guest_digest_test']['user_meta'][ $user_id ]['_ec_local_scene_digest_reminded_at'] ?? null;
	}

	public function test_reminder_sweep_picks_the_most_recent_due_request_and_stamps_the_account(): void {
		$now = 1800000000;
		foreach ( array( 'austin' => 2000, 'denver' => 2001, 'boston' => 2002, 'toronto' => 2004 ) as $slug => $id ) {
			$this->add_city( $slug, $id );
		}
		$this->seed_requests(
			42,
			array(
				'boston'     => array( 'requested_at' => $now - 5 * DAY_IN_SECONDS ),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
				'austin'     => array( 'requested_at' => $now - HOUR_IN_SECONDS ),
				'denver'     => array( 'requested_at' => $now - 40 * DAY_IN_SECONDS ),
				'toronto'    => array( 'requested_at' => null ),
			)
		);

		$this->assertSame(
			array(
				'reminded' => 1,
				'skipped'  => 0,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);

		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$mail = $GLOBALS['guest_digest_test']['mail'][0];
		$this->assertSame( 'new@example.com', $mail['to'] );
		$this->assertSame( "Still want this week's shows in Charleston?", $mail['subject'] );
		$this->assertSame( 'extrachill/minimal', $mail['template'] );
		$this->assertStringStartsWith( 'https://events.example/location/charleston/?ec_digest_confirm=1', $mail['context']['cta_url'] );
		$this->assertSame( 'charleston', $mail['correlation']['slug'] );

		$this->assertSame( $now, $this->account_reminded_at( 42 ) );
		$requests = extrachill_events_get_guest_digest_requests( 42 );
		$this->assertSame( $now, $requests['charleston']['reminded_at'] );
		$this->assertSame( 'queued', $requests['charleston']['email_status'] );
		$this->assertSame( 1, $requests['charleston']['sends'] );
		foreach ( array( 'boston', 'austin', 'denver', 'toronto' ) as $slug ) {
			$this->assertNull( $requests[ $slug ]['reminded_at'], $slug );
		}

		// The reminded link confirms like the original.
		$this->assertTrue( extrachill_events_confirm_guest_digest( $this->confirm_params() )['subscribed'] );
	}

	public function test_multi_city_user_gets_exactly_one_reminder_across_sweeps(): void {
		$now = 1800000000;
		$this->add_city( 'austin', 2000 );
		$this->add_city( 'denver', 2001 );
		$this->seed_requests(
			42,
			array(
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
				'austin'     => array( 'requested_at' => $now - 3 * DAY_IN_SECONDS ),
				'denver'     => array( 'requested_at' => $now - 4 * DAY_IN_SECONDS ),
			)
		);

		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now )['reminded'] );
		foreach ( array( 1, 2, 7 ) as $days_later ) {
			$this->assertSame(
				array(
					'reminded' => 0,
					'skipped'  => 0,
				),
				extrachill_events_run_guest_digest_reminder_sweep( $now + $days_later * DAY_IN_SECONDS )
			);
		}

		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$requests = extrachill_events_get_guest_digest_requests( 42 );
		$this->assertNull( $requests['austin']['reminded_at'] );
		$this->assertNull( $requests['denver']['reminded_at'] );
	}

	public function test_account_reminded_at_blocks_reminders_even_after_a_new_request(): void {
		$GLOBALS['guest_digest_test']['user_meta'][42]['_ec_local_scene_digest_reminded_at'] = 1700000000;
		$this->seed_requests( 42, array( 'charleston' => array( 'requested_at' => time() - 2 * DAY_IN_SECONDS ) ) );

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep()['reminded'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );

		// A later request for another city gets its normal confirm email, never a reminder.
		$this->add_city( 'austin', 2000 );
		extrachill_events_guest_subscribe_local_scene_digest( 'austin', 'new@example.com' );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( "Confirm to get this week's shows in Austin", $GLOBALS['guest_digest_test']['mail'][0]['subject'] );

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( time() + 2 * DAY_IN_SECONDS )['reminded'] );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( 1700000000, $this->account_reminded_at( 42 ) );
	}

	public function test_legacy_per_city_reminder_stamp_also_blocks_the_account(): void {
		$now = 1800000000;
		$this->add_city( 'athens', 2003 );
		$this->seed_requests(
			42,
			array(
				'athens'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'reminded_at'  => $now - DAY_IN_SECONDS,
				),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
			)
		);

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( $now )['reminded'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
	}

	public function test_user_confirmed_in_one_city_gets_no_reminder_for_the_others(): void {
		$now = 1800000000;
		$this->add_city( 'dallas', 2002 );
		$this->seed_requests(
			42,
			array(
				'dallas'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'confirmed_at' => $now - 3 * DAY_IN_SECONDS + 30,
				),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
			)
		);
		// Unsubscribed since, so only the confirmation itself blocks.
		$GLOBALS['guest_digest_test']['subscriptions'] = array();

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 1,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertNull( $this->account_reminded_at( 42 ) );
	}

	public function test_failed_send_blocks_the_reminder(): void {
		$now = 1800000000;
		$this->add_city( 'austin', 2000 );
		$this->seed_requests(
			42,
			array(
				'austin'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'email_status' => 'failed',
					'email_error'  => 'smtp_rejected',
				),
				'charleston' => array(
					'requested_at' => $now - 2 * DAY_IN_SECONDS,
					'email_status' => 'sent',
				),
			)
		);

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 1,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertNull( $this->account_reminded_at( 42 ) );
	}

	public function test_reminder_body_carries_the_ignore_line(): void {
		$now = 1800000000;
		$this->seed_requests( 42, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );

		extrachill_events_run_guest_digest_reminder_sweep( $now );

		$body = $GLOBALS['guest_digest_test']['mail'][0]['context']['body_html'];
		$this->assertStringContainsString( esc_html( "Ignore this and we won't email you again." ), $body );

		// The first confirm email keeps its own copy.
		$first = extrachill_events_render_guest_digest_email_body( $GLOBALS['guest_digest_test']['terms']['charleston'], 'https://events.example/confirm' );
		$this->assertStringNotContainsString( esc_html( "we won't email you again" ), $first );
	}

	public function test_reminder_sweep_respects_the_filterable_max_age(): void {
		$now = 1800000000;
		$this->add_city( 'denver', 2001 );
		$this->seed_requests( 42, array( 'denver' => array( 'requested_at' => $now - 40 * DAY_IN_SECONDS ) ) );

		extrachill_events_run_guest_digest_reminder_sweep( $now );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'], 'Default max age is 30 days.' );

		add_filter( 'extrachill_events_guest_digest_reminder_max_age', static fn() => 50 * DAY_IN_SECONDS );
		extrachill_events_run_guest_digest_reminder_sweep( $now );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( "Still want this week's shows in Denver?", $GLOBALS['guest_digest_test']['mail'][0]['subject'] );
	}

	public function test_reminder_sweep_skips_typo_domains_and_accounts_subscribed_to_any_city(): void {
		$now = 1800000000;
		$this->add_user( 43, 'x@yahoo.con' );
		$this->seed_requests( 43, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		$this->seed_requests( 42, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		// Subscribed to a city it never requested as a guest.
		$GLOBALS['guest_digest_test']['subscriptions']['42|local_scene_digest|location|austin'] = true;

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 2,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );
		$this->assertNull( extrachill_events_get_guest_digest_requests( 43 )['charleston']['reminded_at'] );
		$this->assertNull( extrachill_events_get_guest_digest_requests( 42 )['charleston']['reminded_at'] );
		$this->assertNull( $this->account_reminded_at( 42 ) );
		$this->assertNull( $this->account_reminded_at( 43 ) );
	}

	public function test_subscription_check_falls_back_to_every_requested_city(): void {
		$now = 1800000000;
		$this->add_city( 'austin', 2000 );
		$GLOBALS['guest_digest_test']['listing_error'] = true;
		$this->seed_requests(
			42,
			array(
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
				'austin'     => array( 'requested_at' => $now - 40 * DAY_IN_SECONDS ),
			)
		);
		$GLOBALS['guest_digest_test']['subscriptions']['42|local_scene_digest|location|austin'] = true;

		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now )['skipped'] );
		$this->assertSame( array(), $GLOBALS['guest_digest_test']['mail'] );

		unset( $GLOBALS['guest_digest_test']['subscriptions']['42|local_scene_digest|location|austin'] );
		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now )['reminded'] );
	}

	public function test_reminder_sweep_is_bounded_per_run(): void {
		$now = 1800000000;
		$this->add_user( 43, 'other@example.com' );
		$this->seed_requests( 42, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		$this->seed_requests( 43, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );

		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertCount( 1, $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertCount( 2, $GLOBALS['guest_digest_test']['mail'] );
		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertSame( array( 'new@example.com', 'other@example.com' ), array_column( $GLOBALS['guest_digest_test']['mail'], 'to' ) );
	}

	public function test_privacy_exporter_and_eraser_cover_the_account_reminder_stamp(): void {
		$now = 1800000000;
		$this->seed_requests( 42, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		extrachill_events_run_guest_digest_reminder_sweep( $now );

		$items = array_column( extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'], 'data', 'item_id' );
		$this->assertSame( gmdate( 'c', $now ), $items['guest-digest-reminder'][0]['value'] );

		$this->assertTrue( extrachill_events_erase_guest_digest_requests( 'new@example.com' )['items_removed'] );
		$this->assertNull( $this->account_reminded_at( 42 ) );
		$this->assertSame( array(), extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'] );
	}

	public function test_operator_listing_masks_emails_and_filters_by_status(): void {
		$this->seed_requests(
			42,
			array(
				'charleston' => array(
					'requested_at' => 1000,
					'email_status' => 'sent',
				),
				'austin'     => array(
					'requested_at' => 2000,
					'confirmed_at' => 2030,
				),
			)
		);

		$rows = extrachill_events_list_guest_digest_requests();
		$this->assertSame( array( 'austin', 'charleston' ), array_column( $rows, 'slug' ) );
		$this->assertSame( 'n***@example.com', $rows[0]['email'] );
		$this->assertStringNotContainsString( 'new@example.com', (string) wp_json_encode( $rows ) );
		$this->assertSame( 'confirmed', $rows[0]['status'] );
		$this->assertSame( 'sent', $rows[1]['email_status'] );
		$this->assertArrayHasKey( 'reminded_at', $rows[1] );

		$this->assertSame( array( 'charleston' ), array_column( extrachill_events_list_guest_digest_requests( 'pending' ), 'slug' ) );
		$this->assertSame( array( 'austin' ), array_column( extrachill_events_list_guest_digest_requests( 'confirmed' ), 'slug' ) );
		$this->assertSame( 0, $GLOBALS['guest_digest_test']['get_users_args']['blog_id'] );
	}

	public function test_privacy_exporter_includes_delivery_fields(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$fields = array_column( extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'queued', $fields['Confirmation email status'] );
		$this->assertSame( '86618159', $fields['Confirmation email reference'] );
		$this->assertSame( '1', $fields['Confirmation emails queued'] );
		$this->assertSame( '', $fields['Reminder sent'] );
		$this->assertSame( '', $fields['Confirmation email sent'] );
		$this->assertArrayHasKey( 'Confirmation email queued', $fields );
		$this->assertArrayHasKey( 'Confirmation email error', $fields );
	}
}
