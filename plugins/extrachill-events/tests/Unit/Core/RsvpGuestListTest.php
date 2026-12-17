<?php
/**
 * Password-gated, capacity-limited guest list (extrachill#433).
 *
 * Covers capacity enforcement in RsvpPassesTable, the password gate on the
 * guest RSVP and the logged-in claim, the rule
 * that a bare Going mark (or the enable-time backfill) never issues a pass
 * on a gated event, and the door-facing counts.
 *
 * Shims share global keys with sibling files in the rsvp-perks-unit suite
 * (`event_management_test` posts, `event_perk_test` meta,
 * `rsvp_pass_mail_test` mail, `rsvp_guest_test` marks/transients), so load
 * order doesn't matter.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- File intentionally pairs WP function shims with the test case class.

use ExtraChillEvents\Core\RsvpPassesTable;

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['event_management_test']['posts'][ $post_id ] ?? null;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		unset( $single );
		return $GLOBALS['event_perk_test']['meta'][ $post_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value ) {
		$GLOBALS['event_perk_test']['meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $key ) {
		unset( $GLOBALS['event_perk_test']['meta'][ $post_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_hash_password' ) ) {
	function wp_hash_password( $password ) {
		return password_hash( (string) $password, PASSWORD_BCRYPT, array( 'cost' => 4 ) );
	}
}

if ( ! function_exists( 'wp_check_password' ) ) {
	function wp_check_password( $password, $hash, $user_id = '' ) {
		unset( $user_id );
		return password_verify( (string) $password, (string) $hash );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 7;
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return $GLOBALS['rsvp_pass_mail_test']['users'][ $user_id ] ?? false;
	}
}

if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return trim( (string) $email );
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post ) {
		return 'https://events.extrachill.com/events/' . $post->ID;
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

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = null ) {
		unset( $domain );
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = null ) {
		unset( $domain );
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'ec_send_email_queued' ) ) {
	function ec_send_email_queued( array $args ) {
		$GLOBALS['rsvp_pass_mail_test']['sent'][] = $args;
		return $GLOBALS['rsvp_pass_mail_test']['result'] ?? array( 'success' => true );
	}
}

if ( ! function_exists( 'ec_users_get_event_attendees_full' ) ) {
	function ec_users_get_event_attendees_full( int $event_id, int $blog_id = 0, int $limit = 200 ): array {
		unset( $blog_id, $limit );
		return $GLOBALS['rsvp_pass_mail_test']['attendees'][ $event_id ] ?? array();
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['rsvp_guest_test']['transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		unset( $expiration );
		$GLOBALS['rsvp_guest_test']['transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'ec_users_mark_event' ) ) {
	/** Same double as RsvpGuestRsvpTest: fires ec_users_event_marked on a new mark. */
	function ec_users_mark_event( int $user_id, int $event_id, int $blog_id = 0 ) {
		$GLOBALS['rsvp_guest_test']['marks'][]         = array( $user_id, $event_id, $blog_id );
		$GLOBALS['rsvp_guest_test']['claim_at_mark'][] = extrachill_events_rsvp_claim_url_handoff( $user_id );

		$key = $user_id . ':' . $event_id;
		if ( isset( $GLOBALS['rsvp_guest_test']['marked'][ $key ] ) ) {
			return false;
		}
		$GLOBALS['rsvp_guest_test']['marked'][ $key ] = true;
		do_action( 'ec_users_event_marked', $user_id, $event_id, $blog_id );
		return true;
	}
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
}

if ( ! function_exists( 'extrachill_events_guest_list_url' ) ) {
	function extrachill_events_guest_list_url( int $event_id ): string {
		return 'https://events.extrachill.com/events/' . $event_id . '/guest-list';
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	// Same shape as RsvpPassQrUrlsTest's stub, which loads first in the suite.
	function add_query_arg( ...$args ): string {
		if ( 2 === count( $args ) && is_array( $args[0] ) ) {
			$pairs = array();
			foreach ( $args[0] as $k => $v ) {
				$pairs[] = $k . '=' . $v;
			}
			return $args[1] . ( false === strpos( $args[1], '?' ) ? '?' : '&' ) . implode( '&', $pairs );
		}
		list( $key, $value, $url ) = $args;
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	// Same key as OwnerGuestListTest's shim.
	function get_current_user_id() {
		return (int) ( $GLOBALS['owner_list_test']['current_user'] ?? 0 );
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/admin/event-perks.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-pass-service.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-guest-service.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-sort.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-bulk-add.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/RsvpPassAbilities.php';

/** Stateful $wpdb matching RsvpPassesTable's query shapes, plus GET_LOCK and the count query. */
final class RsvpGuestListFakeWpdb {

	public $prefix = 'wp_7_';

	public $insert_id = 0;

	/** @var array<int, array<string, mixed>> */
	public $rows = array();

	/** @var int|null GET_LOCK calls that may still succeed; null = unlimited. */
	public $lock_budget = null;

	/** @var bool Whether GET_LOCK succeeds. */
	public $lock_available = true;

	/** @var string[] */
	public $lock_calls = array();

	private $next_id = 1;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			static function ( $matched ) use ( &$args, &$i ) {
				$value = $args[ $i++ ];
				return '%d' === $matched[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function get_var( $query ) {
		if ( str_starts_with( $query, 'SELECT GET_LOCK' ) ) {
			$this->lock_calls[] = 'get';
			if ( null !== $this->lock_budget ) {
				if ( $this->lock_budget <= 0 ) {
					return '0';
				}
				--$this->lock_budget;
			}
			return $this->lock_available ? '1' : '0';
		}
		if ( str_starts_with( $query, 'SELECT RELEASE_LOCK' ) ) {
			$this->lock_calls[] = 'release';
			return '1';
		}
		return null;
	}

	public function insert( $table, $data ) {
		unset( $table );
		$data['id']      = $this->next_id++;
		$this->rows[]    = $data;
		$this->insert_id = $data['id'];
		return 1;
	}

	public function update( $table, $data, $where ) {
		unset( $table );
		$count = 0;
		foreach ( $this->rows as $index => $row ) {
			foreach ( $where as $key => $value ) {
				if ( ( $row[ $key ] ?? null ) != $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Test double.
					continue 2;
				}
			}
			$this->rows[ $index ] = array_merge( $row, $data );
			++$count;
		}
		return $count;
	}

	public function get_row( $query, $output = null ) {
		unset( $output );
		if ( preg_match( '/SUM\(.*WHERE event_id = (\d+)/', $query, $match ) ) {
			$claimed    = 0;
			$checked_in = 0;
			foreach ( $this->rows as $row ) {
				if ( (int) $row['event_id'] !== (int) $match[1] ) {
					continue;
				}
				$claimed    += in_array( $row['status'], array( 'active', 'redeemed' ), true ) ? 1 : 0;
				$checked_in += 'redeemed' === $row['status'] ? 1 : 0;
			}
			return array(
				'claimed'    => (string) $claimed,
				'checked_in' => (string) $checked_in,
			);
		}
		if ( preg_match( "/WHERE code = '([^']+)'/", $query, $match ) ) {
			foreach ( $this->rows as $row ) {
				if ( $row['code'] === $match[1] ) {
					return $row;
				}
			}
			return null;
		}
		if ( preg_match( '/WHERE event_id = (\d+) AND user_id = (\d+)/', $query, $match ) ) {
			foreach ( $this->rows as $row ) {
				if ( (int) $row['event_id'] === (int) $match[1] && isset( $row['user_id'] ) && (int) $row['user_id'] === (int) $match[2] ) {
					return $row;
				}
			}
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		unset( $output );
		if ( preg_match( '/WHERE event_id = (\d+) AND user_id IS NULL/', $query, $match ) ) {
			return array_values(
				array_filter(
					$this->rows,
					static function ( $row ) use ( $match ) {
						return (int) $row['event_id'] === (int) $match[1] && ! isset( $row['user_id'] );
					}
				)
			);
		}
		return array();
	}

	public function query( $query ) {
		// Redeem compare-and-set: UPDATE ... WHERE id = N AND status = 'active'.
		if ( preg_match( "/SET status = '(\w+)', redeemed_at = '([^']+)', redeemed_by_user_id = (\d+).*WHERE id = (\d+) AND status = '(\w+)'/", $query, $m ) ) {
			foreach ( $this->rows as $index => $row ) {
				if ( (int) $row['id'] === (int) $m[4] && $row['status'] === $m[5] ) {
					$this->rows[ $index ]['status']              = $m[1];
					$this->rows[ $index ]['redeemed_at']         = $m[2];
					$this->rows[ $index ]['redeemed_by_user_id'] = (int) $m[3];
					return 1;
				}
			}
		}
		return 0;
	}

	/** Seed a pass row directly. */
	public function seed( int $event_id, int $user_id, string $status ): void {
		$this->insert(
			'',
			array(
				'event_id' => $event_id,
				'user_id'  => $user_id,
				'code'     => 'SEED-' . $user_id,
				'status'   => $status,
			)
		);
	}
}

/** Double of the extrachill-users resolve-account-by-email ability: one user per email. */
final class RsvpGuestListResolveAbility {
	/** @var array<int, array> */
	public array $calls = array();

	public function execute( array $input ) {
		$this->calls[] = $input;
		return array(
			'user_id'   => 5000 + count( $this->calls ),
			'created'   => true,
			'unclaimed' => false,
			'claim_url' => '',
		);
	}
}

final class RsvpGuestListTest extends PHPUnit\Framework\TestCase {

	private const EVENT_ID = 640348;
	private const PASSWORD = 'boogieman';

	private RsvpGuestListResolveAbility $ability;

	private RsvpGuestListFakeWpdb $db;

	/** @var mixed */
	private $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new RsvpGuestListFakeWpdb();
		$GLOBALS['wpdb']     = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test double.

		$this->ability                       = new RsvpGuestListResolveAbility();
		$ability                             = $this->ability;
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $ability ) {
			return 'extrachill/resolve-account-by-email' === $name ? $ability : null;
		};

		$GLOBALS['rsvp_guest_test'] = array(
			'marks'         => array(),
			'claim_at_mark' => array(),
			'marked'        => array(),
			'transients'    => array(),
		);
		$users                      = array();
		foreach ( array_merge( range( 1, 10 ), range( 5001, 5010 ) ) as $id ) {
			$users[ $id ] = (object) array(
				'ID'           => $id,
				'user_email'   => "u{$id}@example.com",
				'display_name' => "u{$id}",
			);
		}
		$GLOBALS['rsvp_pass_mail_test'] = array(
			'sent'      => array(),
			'result'    => array( 'success' => true ),
			'users'     => $users,
			'attendees' => array(),
		);

		$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ] = (object) array(
			'ID'          => self::EVENT_ID,
			'post_title'  => 'DRUZIN (Official Boogieman Fest After Party)',
			'post_type'   => 'data_machine_events',
			'post_status' => 'publish',
		);
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]        = array(
			'_extrachill_event_perk_enabled' => true,
			'_extrachill_event_perk_text'    => 'Extra Chill guest list',
		);
		extrachill_events_set_perk_password( self::EVENT_ID, self::PASSWORD );
		extrachill_events_set_perk_capacity( self::EVENT_ID, 2 );

		remove_action( 'ec_users_event_marked', 'extrachill_events_rsvp_pass_on_marked', 10 );
		add_action( 'ec_users_event_marked', 'extrachill_events_rsvp_pass_on_marked', 10, 3 );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the runtime database.
		unset(
			$GLOBALS['ec_test_ability_resolver'],
			$GLOBALS['rsvp_guest_test'],
			$GLOBALS['rsvp_pass_mail_test'],
			$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ],
			$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]
		);
	}

	private function guest( string $email, string $password = self::PASSWORD ) {
		return extrachill_events_guest_rsvp( self::EVENT_ID, $email, array(), $password );
	}

	/** The display name must not occupy WordPress's post-slug query arg. */
	public function test_named_pass_link_uses_a_non_reserved_query_arg(): void {
		$url = extrachill_events_guest_list_pass_link( self::EVENT_ID, 'ABCDE-FGH2J-K3LMN', 'Sam' );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );

		$this->assertSame(
			array(
				'pass'  => 'ABCDE-FGH2J-K3LMN',
				'guest' => 'Sam',
			),
			$args
		);
	}

	public function test_password_is_stored_hashed_never_plaintext(): void {
		$stored = $GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ][ EXTRACHILL_EVENTS_PERK_PASSWORD_META ];

		$this->assertNotSame( self::PASSWORD, $stored );
		$this->assertTrue( extrachill_events_perk_password_required( self::EVENT_ID ) );
		$this->assertTrue( extrachill_events_perk_check_password( self::EVENT_ID, self::PASSWORD ) );
		$this->assertFalse( extrachill_events_perk_check_password( self::EVENT_ID, 'wrong' ) );
		$this->assertFalse( extrachill_events_perk_check_password( self::EVENT_ID, '' ) );
	}

	public function test_clearing_password_opens_the_list(): void {
		extrachill_events_set_perk_password( self::EVENT_ID, '' );

		$this->assertFalse( extrachill_events_perk_password_required( self::EVENT_ID ) );
		$this->assertTrue( extrachill_events_perk_check_password( self::EVENT_ID, '' ) );
	}

	public function test_table_stops_issuing_at_capacity(): void {
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 1, 2 ) );
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 2, 2 ) );
		$this->assertNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 3, 2 ) );

		// A holder still gets their pass back on a full list.
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 1, 2 ) );
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->db->lock_calls );
	}

	public function test_redeemed_counts_and_revoked_frees_a_spot(): void {
		$this->db->seed( self::EVENT_ID, 1, 'redeemed' );
		$this->db->seed( self::EVENT_ID, 2, 'revoked' );

		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 3, 2 ) );
		$this->assertNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 2, 2 ) );
		$this->assertSame(
			array(
				'claimed'    => 2,
				'checked_in' => 1,
			),
			RsvpPassesTable::count_for_event( self::EVENT_ID )
		);
	}

	public function test_no_lock_means_no_pass(): void {
		$this->db->lock_available = false;

		$this->assertNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 1, 2 ) );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_unlimited_capacity_skips_the_lock(): void {
		$this->assertNotNull( RsvpPassesTable::issue_or_reactivate( self::EVENT_ID, 1 ) );
		$this->assertSame( array(), $this->db->lock_calls );
	}

	public function test_guest_with_password_gets_a_pass(): void {
		$this->assertSame( array( 'status' => 'rsvped' ), $this->guest( 'a@example.com' ) );
		$this->assertCount( 1, $this->db->rows );
		$this->assertCount( 1, $GLOBALS['rsvp_pass_mail_test']['sent'] );
	}

	public function test_wrong_or_missing_password_is_rejected_before_any_account_work(): void {
		$this->assertSame( 'invalid_password', $this->guest( 'a@example.com', 'nope' )->get_error_code() );
		$this->assertSame( 'invalid_password', $this->guest( 'a@example.com', '' )->get_error_code() );
		$this->assertSame( array(), $this->ability->calls );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_full_list_rejects_before_any_account_work(): void {
		$this->guest( 'a@example.com' );
		$this->guest( 'b@example.com' );
		$calls = count( $this->ability->calls );

		$this->assertSame( 'guest_list_full', $this->guest( 'c@example.com' )->get_error_code() );
		$this->assertCount( $calls, $this->ability->calls );
		$this->assertCount( 2, $this->db->rows );
	}

	public function test_bare_going_mark_never_issues_on_a_gated_event(): void {
		do_action( 'ec_users_event_marked', 1, self::EVENT_ID, 7 );

		$this->assertSame( array(), $this->db->rows );
		$this->assertSame( array(), $GLOBALS['rsvp_pass_mail_test']['sent'] );
	}

	public function test_backfill_skips_gated_events(): void {
		$GLOBALS['rsvp_pass_mail_test']['attendees'][ self::EVENT_ID ] = array( array( 'user_id' => 1 ) );

		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( self::EVENT_ID ) );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_logged_in_claim_returns_the_pass(): void {
		$result = extrachill_events_claim_guest_list_pass( self::EVENT_ID, 1, self::PASSWORD );

		$this->assertTrue( $result['issued'] );
		$this->assertSame( 'active', $result['status'] );
		$this->assertSame( $this->db->rows[0]['code'], $result['code'] );
		$this->assertSame( 'Extra Chill guest list', $result['perk_text'] );
	}

	public function test_already_going_user_can_claim_with_the_password(): void {
		do_action( 'ec_users_event_marked', 1, self::EVENT_ID, 7 );
		$GLOBALS['rsvp_guest_test']['marked'][ '1:' . self::EVENT_ID ] = true;

		$result = extrachill_events_claim_guest_list_pass( self::EVENT_ID, 1, self::PASSWORD );

		$this->assertTrue( $result['issued'] );
		$this->assertCount( 1, $this->db->rows );
		$this->assertCount( 1, $GLOBALS['rsvp_pass_mail_test']['sent'] );
	}

	public function test_logged_in_claim_needs_the_password_and_a_spot(): void {
		$this->assertSame( 'invalid_password', extrachill_events_claim_guest_list_pass( self::EVENT_ID, 1, 'nope' )->get_error_code() );

		extrachill_events_claim_guest_list_pass( self::EVENT_ID, 1, self::PASSWORD );
		extrachill_events_claim_guest_list_pass( self::EVENT_ID, 2, self::PASSWORD );

		$this->assertSame( 'guest_list_full', extrachill_events_claim_guest_list_pass( self::EVENT_ID, 3, self::PASSWORD )->get_error_code() );
		// The holder can still pull their pass up on a full list.
		$this->assertTrue( extrachill_events_claim_guest_list_pass( self::EVENT_ID, 1, self::PASSWORD )['issued'] );
	}

	public function test_counts_and_door_summary(): void {
		$this->db->seed( self::EVENT_ID, 1, 'redeemed' );

		$counts = extrachill_events_get_guest_list_counts( self::EVENT_ID );

		$this->assertSame( 2, $counts['capacity'] );
		$this->assertSame( 1, $counts['spots_left'] );
		$this->assertFalse( $counts['full'] );
		$this->assertSame( '1 of 2 checked in. 1 spot left.', extrachill_events_format_guest_list_count( $counts ) );

		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		$this->assertNull( extrachill_events_get_guest_list_counts( self::EVENT_ID )['spots_left'] );
	}

	public function test_guest_list_pass_needs_name_and_password_only(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, '  ' )->get_error_code() );
		$this->assertSame( 'invalid_password', extrachill_events_issue_guest_list_pass( self::EVENT_ID, 'nope', 'Sarah' )->get_error_code() );
		$this->assertSame( array(), $this->db->rows, 'Rejected requests leave no trace.' );

		$pass = extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' );

		$this->assertSame( 'Sarah', $pass['name'] );
		$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}-[A-Z2-9]{5}-[A-Z2-9]{5}$/', $pass['code'] );
		$this->assertFalse( $pass['emailed'] );
		$this->assertSame( 1, $pass['spots_left'] );
		$this->assertArrayNotHasKey( 'user_id', $this->db->rows[0], 'No account is attached.' );
		$this->assertSame( 'Sarah', $this->db->rows[0]['guest_name'] );
		$this->assertSame( array(), $this->ability->calls, 'No account is resolved or created.' );
		$this->assertSame( array(), $GLOBALS['rsvp_pass_mail_test']['sent'] );
	}

	public function test_guest_list_passes_stop_at_capacity_under_the_lock(): void {
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'A' );
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'B' );

		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'C' )->get_error_code() );
		$this->assertCount( 2, $this->db->rows );
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->db->lock_calls );

		$this->db->lock_available = false;
		$this->db->rows           = array();
		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'D' )->get_error_code(), 'Fails closed without the lock.' );
	}

	public function test_guest_list_pass_requires_a_gated_list(): void {
		extrachill_events_set_perk_password( self::EVENT_ID, '' );

		$this->assertSame( 'guest_list_unavailable', extrachill_events_issue_guest_list_pass( self::EVENT_ID, '', 'Sarah' )->get_error_code() );
	}

	public function test_guest_list_pass_rejects_a_bad_optional_email(): void {
		$this->assertSame( 'invalid_email', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah', 'not-an-email' )->get_error_code() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_guest_list_pass_redeems_once_by_code_on_its_own_event(): void {
		$pass = extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' );

		$this->assertSame( 'rsvp_pass_not_found', RsvpPassesTable::redeem_by_code( 999, $pass['code'], 38 )->get_error_code() );

		$first = RsvpPassesTable::redeem_by_code( self::EVENT_ID, $pass['code'], 38 );
		$this->assertFalse( $first['already_redeemed'] );
		$this->assertSame( 38, $first['redeemed_by_user_id'] );

		$this->assertTrue( RsvpPassesTable::redeem_by_code( self::EVENT_ID, $pass['code'], 38 )['already_redeemed'] );
		$this->assertSame( 1, extrachill_events_get_guest_list_counts( self::EVENT_ID )['checked_in'] );

		$guests = RsvpPassesTable::list_guest_passes( self::EVENT_ID );
		$this->assertCount( 1, $guests );
		$this->assertSame( 'redeemed', $guests[0]['status'] );
	}

	public function test_host_adds_a_guest_by_name_without_the_password(): void {
		$pass = extrachill_events_add_guest_list_name( self::EVENT_ID, '  Jake +1 ', '', 38 );

		$this->assertSame( 'Jake +1', $pass['name'] );
		$this->assertMatchesRegularExpression( '/^[A-Z2-9]{5}-[A-Z2-9]{5}-[A-Z2-9]{5}$/', $pass['code'] );
		$this->assertStringContainsString( 'pass=' . rawurlencode( $pass['code'] ), $pass['pass_url'] );
		$this->assertFalse( $pass['emailed'] );
		$this->assertSame( 1, $pass['spots_left'] );
		$this->assertArrayNotHasKey( 'user_id', $this->db->rows[0], 'No account is attached.' );
		$this->assertSame( 38, $this->db->rows[0]['issued_by_user_id'], 'The door can see who comped the guest.' );
		$this->assertSame( array(), $this->ability->calls, 'No account is resolved or created.' );
	}

	public function test_password_claims_record_no_host(): void {
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' );

		$this->assertArrayNotHasKey( 'issued_by_user_id', $this->db->rows[0] );
	}

	public function test_host_added_guests_share_the_spots_with_password_claims(): void {
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );

		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Late add', '', 38 )->get_error_code() );
		$this->assertSame( 'guest_list_full', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Walk-up' )->get_error_code() );
		$this->assertCount( 2, $this->db->rows );
	}

	public function test_adding_a_guest_needs_a_name_and_a_guest_list(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_add_guest_list_name( self::EVENT_ID, '  ', '', 38 )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', 'nope', 38 )->get_error_code() );
		$this->assertSame( 'event_not_found', extrachill_events_add_guest_list_name( 999, 'Jake', '', 38 )->get_error_code() );

		unset( $GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_event_perk_enabled'] );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 )->get_error_code() );
		$this->assertSame( array(), $this->db->rows, 'Rejected adds leave no trace.' );
	}

	/**
	 * Hosts add names in every mode (extrachill#1246), with no password
	 * involved: host_list, password, and going (no password at all).
	 *
	 * @dataProvider every_mode
	 */
	public function test_adding_a_guest_works_in_every_mode( string $mode, bool $keep_password ): void {
		if ( ! $keep_password ) {
			extrachill_events_set_perk_password( self::EVENT_ID, '' );
		}
		extrachill_events_set_perk_mode( self::EVENT_ID, $mode );

		$pass = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );

		$this->assertIsArray( $pass );
		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertCount( 1, $this->db->rows );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function every_mode(): array {
		return array(
			'host_list, no password'  => array( 'host_list', false ),
			'host_list, old password' => array( 'host_list', true ),
			'password'                => array( 'password', true ),
			'going, no password'      => array( 'going', false ),
		);
	}

	public function test_plus_ones_add_the_primary_and_companion_passes_the_typed_form_would(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 10 );

		$pass = extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, '  Jake ', 3, '', 38 );

		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertSame( array( 'Jake +1', 'Jake +2', 'Jake +3' ), array_column( $pass['plus_ones'], 'name' ) );
		$this->assertSame( array( 'Jake', 'Jake +1', 'Jake +2', 'Jake +3' ), array_column( $this->db->rows, 'guest_name' ) );
		$this->assertSame( array( 38, 38, 38, 38 ), array_map( 'intval', array_column( $this->db->rows, 'issued_by_user_id' ) ) );
		$this->assertSame( 6, $pass['spots_left'], 'Each plus-one uses a spot.' );
		$this->assertSame( 6, extrachill_events_get_guest_list_counts( self::EVENT_ID )['spots_left'] );
		foreach ( $pass['plus_ones'] as $companion ) {
			$this->assertStringContainsString( 'pass=' . rawurlencode( $companion['code'] ), $companion['pass_url'] );
		}

		// The door groups the companions under the primary, same as typed names.
		$sorted = extrachill_events_sort_guest_rows(
			array_merge(
				$this->db->rows,
				array(
					array(
						'guest_name' => 'Jake Adams',
						'pass_id'    => 99,
					),
				)
			)
		);
		$this->assertSame( array( 'Jake', 'Jake +1', 'Jake +2', 'Jake +3', 'Jake Adams' ), array_column( $sorted, 'guest_name' ) );
		$this->assertSame( array( 0, 0, 0, 0, 4 ), array_column( $sorted, 'door_group' ) );
	}

	public function test_no_plus_ones_is_a_plain_add(): void {
		$pass = extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', 0, '', 38 );

		$this->assertSame( 'Jake', $pass['name'] );
		$this->assertSame( array(), $pass['plus_ones'] );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_a_party_the_list_cannot_hold_is_refused_whole(): void {
		$error = extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', 2, '', 38 );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'guest_list_full', $error->get_error_code() );
		$this->assertSame( array(), $this->db->rows, 'Nothing is issued when the party does not fit.' );
	}

	public function test_a_companion_lost_to_a_race_revokes_the_whole_party(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 10 );
		$this->db->lock_budget = 2;

		$error = extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', 3, '', 38 );

		$this->assertSame( 'guest_list_full', $error->get_error_code() );
		$this->assertSame( array( 'revoked', 'revoked' ), array_column( $this->db->rows, 'status' ) );
		$this->assertSame( 10, extrachill_events_get_guest_list_counts( self::EVENT_ID )['spots_left'] );
	}

	public function test_plus_ones_are_capped_at_ten_by_default(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );

		$this->assertSame( 10, extrachill_events_guest_list_max_plus_ones( self::EVENT_ID ) );
		$this->assertSame( 'too_many_plus_ones', extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', 11, '', 38 )->get_error_code() );
		$this->assertSame( 'invalid_plus_ones', extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', -1, '', 38 )->get_error_code() );
		$this->assertCount( 10, extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake', 10, '', 38 )['plus_ones'] );
		$this->assertCount( 11, $this->db->rows );
	}

	public function test_a_venue_cap_is_read_as_a_clamped_number(): void {
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( '' ), 'No venue setting means the default.' );
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( false ) );
		$this->assertSame( 10, extrachill_events_normalize_max_plus_ones( 'lots' ) );
		$this->assertSame( 4, extrachill_events_normalize_max_plus_ones( '4' ) );
		$this->assertSame( 0, extrachill_events_normalize_max_plus_ones( '0' ), 'A venue can turn plus-ones off.' );
		$this->assertSame( 0, extrachill_events_normalize_max_plus_ones( -3 ) );
		$this->assertSame( EXTRACHILL_EVENTS_PLUS_ONES_CEILING, extrachill_events_normalize_max_plus_ones( '500' ) );
	}

	public function test_plus_ones_and_a_typed_plus_one_are_not_combined(): void {
		$error = extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Jake +1', 1, '', 38 );

		$this->assertSame( 'plus_one_in_name', $error->get_error_code() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_add_guest_list_name_ability_takes_plus_ones(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 5 );

		$result = ( new \ExtraChillEvents\Abilities\RsvpPassAbilities() )->add_guest_list_name(
			array(
				'event_id'  => self::EVENT_ID,
				'name'      => 'Jake',
				'plus_ones' => 2,
			)
		);

		$this->assertSame( 'Jake', $result['name'] );
		$this->assertSame( array( 'Jake +1', 'Jake +2' ), array_column( $result['plus_ones'], 'name' ) );
		$this->assertSame( 2, $result['spots_left'] );

		$plain = ( new \ExtraChillEvents\Abilities\RsvpPassAbilities() )->add_guest_list_name(
			array(
				'event_id' => self::EVENT_ID,
				'name'     => 'Sam',
			)
		);
		$this->assertSame( array(), $plain['plus_ones'], 'Without plus_ones the ability adds one name, as before.' );
		$this->assertCount( 4, $this->db->rows );
	}

	public function test_bulk_add_dedupes_against_the_batch_and_the_list(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_apply_perk_access( self::EVENT_ID, 'host_list', null, true );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );

		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Jane Doe\n\n jane  doe \nJAKE\nSam\n", 'text', 38 );

		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 2, $result['already_listed'], 'A repeat in the batch and a name already on the list.' );
		$this->assertSame( 0, $result['not_added'] );
		$this->assertSame( array( 'Jane Doe', 'Sam' ), $result['names'] );
		$this->assertSame( array( 'Jake', 'Jane Doe', 'Sam' ), array_column( $this->db->rows, 'guest_name' ) );
		$this->assertSame( 38, (int) $this->db->rows[1]['issued_by_user_id'] );

		$again = extrachill_events_add_guest_list_names( self::EVENT_ID, "Jane Doe\nSam", 'text', 38 );
		$this->assertSame( 0, $again['added'], 'Re-sending the same list adds nothing.' );
	}

	public function test_bulk_add_puts_names_on_a_named_door_list(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );

		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Amy\nJake\nZed", 'text', 38, '  WholyTickets ' );

		$this->assertSame( 'WholyTickets', $result['list'] );
		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 1, $result['already_listed'], 'A name on the guest list is not put on the door twice.' );
		$this->assertArrayNotHasKey( 'door_list', $this->db->rows[0], 'A plain add stays on the guest list.' );
		$this->assertSame( array( 'WholyTickets', 'WholyTickets' ), array( $this->db->rows[1]['door_list'], $this->db->rows[2]['door_list'] ) );

		extrachill_events_add_guest_list_names( self::EVENT_ID, 'Sam', 'text', 38, 'Guest list' );
		$this->assertArrayNotHasKey( 'door_list', $this->db->rows[3], '"Guest list" is the guest list, not a new list.' );
	}

	/**
	 * A typed or pasted "Name +N" is Name with N + 1 tickets, the same as
	 * the plus-ones dropdown, so partial check-in applies (extrachill#2221).
	 */
	public function test_bulk_add_reads_name_plus_n_as_a_party(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );

		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Aaron Blake +2\nSam\nJo + 1", 'text', 38, 'Wholly Ticket' );

		$this->assertSame( 0, $result['not_added'] );
		$this->assertSame( 0, $result['already_listed'] );
		$this->assertSame( 6, $result['added'], 'Aaron Blake and 2 plus-ones, Sam, Jo and 1 plus-one.' );
		$this->assertSame( array( 'Aaron Blake', 'Aaron Blake +1', 'Aaron Blake +2', 'Sam', 'Jo', 'Jo +1' ), array_column( $this->db->rows, 'guest_name' ) );
		$this->assertSame( array_fill( 0, 6, 'Wholly Ticket' ), array_column( $this->db->rows, 'door_list' ), 'The party stays on the chosen list.' );

		// One party at the door: the plus-ones group under the primary.
		$sorted = extrachill_events_sort_guest_rows( array_slice( $this->db->rows, 0, 3 ) );
		$this->assertSame( array( 0, 0, 0 ), array_column( $sorted, 'door_group' ) );

		// Pasting the same list again adds nothing.
		$again = extrachill_events_add_guest_list_names( self::EVENT_ID, "Aaron Blake +2\nSam", 'text', 38 );
		$this->assertSame( 0, $again['added'] );
		$this->assertSame( 2, $again['already_listed'] );
		$this->assertCount( 6, $this->db->rows );
	}

	public function test_bulk_add_keeps_a_hand_typed_companion_and_plain_names_as_typed(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Mike', '', 38 );

		// "Jake" and "Jake +1" typed by hand, and "Mike +1" for Mike already
		// on the list, stay single companion passes; plain names are untouched.
		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Jake +1\nJake\nMike +1\nBlink 182\nTom+Jerry", 'text', 38 );

		$this->assertSame( 5, $result['added'] );
		$this->assertSame( array( 'Mike', 'Jake +1', 'Jake', 'Mike +1', 'Blink 182', 'Tom+Jerry' ), array_column( $this->db->rows, 'guest_name' ) );
	}

	public function test_bulk_add_party_over_the_plus_one_cap_or_the_list_is_not_added(): void {
		// Capacity 2 by default: "Aaron +2" needs 3 spots.
		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Sam\nAaron +2\nZed", 'text', 38 );
		$this->assertSame( array( 'Sam', 'Zed' ), $result['names'] );
		$this->assertSame( 1, $result['not_added'] );
		$this->assertSame( array( 'Sam', 'Zed' ), array_column( array_filter( $this->db->rows, static fn( $row ) => 'active' === $row['status'] ), 'guest_name' ) );

		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		$over = extrachill_events_add_guest_list_names( self::EVENT_ID, "Lee +11\nKim", 'text', 38 );
		$this->assertSame( array( 'Kim' ), $over['names'], 'More plus-ones than the venue allows is not added.' );
		$this->assertSame( 1, $over['not_added'] );
	}

	public function test_bulk_add_reads_a_csv_upload(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );

		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "Name,Email\n\"Doe, Jane\",jane@example.com\nSam,\n", 'csv', 38 );

		$this->assertSame( array( 'Doe, Jane', 'Sam' ), $result['names'] );
	}

	public function test_bulk_add_stops_at_capacity_and_reports_the_rest(): void {
		$result = extrachill_events_add_guest_list_names( self::EVENT_ID, "A\nB\nC\nD", 'text', 38 );

		$this->assertSame( 2, $result['added'] );
		$this->assertSame( 2, $result['not_added'] );
		$this->assertCount( 2, $this->db->rows );
	}

	public function test_bulk_add_needs_names_and_a_guest_list(): void {
		$this->assertSame( 'guest_names_required', extrachill_events_add_guest_list_names( self::EVENT_ID, "\n  \n", 'text', 38 )->get_error_code() );

		unset( $GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_event_perk_enabled'] );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_names( self::EVENT_ID, 'Jake', 'text', 38 )->get_error_code() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_host_list_refuses_every_self_serve_claim(): void {
		extrachill_events_apply_perk_access( self::EVENT_ID, 'host_list', null, true );

		$claim = extrachill_events_issue_guest_list_pass( self::EVENT_ID, '', 'Sarah' );
		$this->assertInstanceOf( WP_Error::class, $claim );
		$this->assertSame( 'guest_list_host_managed', $claim->get_error_code() );

		// Even the old password, had one been kept, claims nothing.
		extrachill_events_set_perk_password( self::EVENT_ID, self::PASSWORD );
		$this->assertSame( 'guest_list_host_managed', extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' )->get_error_code() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_host_list_going_grants_nothing(): void {
		extrachill_events_apply_perk_access( self::EVENT_ID, 'host_list', null, true );

		$this->assertFalse( extrachill_events_rsvp_pass_may_issue( self::EVENT_ID, 7 ) );
		extrachill_events_rsvp_pass_on_marked( 7, self::EVENT_ID, (int) get_current_blog_id() );
		$this->assertSame( 0, extrachill_events_backfill_rsvp_passes( self::EVENT_ID ) );
		$this->assertSame( array(), $this->db->rows );
		$this->assertSame( array(), $GLOBALS['rsvp_pass_mail_test']['sent'] );
	}

	public function test_password_mode_still_claims_with_the_password(): void {
		$this->assertSame( 'password', extrachill_events_get_perk_mode( self::EVENT_ID ), 'A legacy password list reads as password mode.' );
		$this->assertSame( 'invalid_password', extrachill_events_issue_guest_list_pass( self::EVENT_ID, 'nope', 'Sarah' )->get_error_code() );
		$this->assertIsArray( extrachill_events_issue_guest_list_pass( self::EVENT_ID, self::PASSWORD, 'Sarah' ) );
		$this->assertFalse( extrachill_events_rsvp_pass_may_issue( self::EVENT_ID, 7 ), 'Going alone grants no spot on a password list.' );
	}

	public function test_going_mode_still_issues_on_going(): void {
		extrachill_events_apply_perk_access( self::EVENT_ID, null, null, true );

		$this->assertSame( 'going', extrachill_events_get_perk_mode( self::EVENT_ID ) );
		$this->assertTrue( extrachill_events_rsvp_pass_may_issue( self::EVENT_ID, 7 ) );
		extrachill_events_rsvp_pass_on_marked( 7, self::EVENT_ID, (int) get_current_blog_id() );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_adding_a_guest_with_an_email_sends_the_pass(): void {
		$pass = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', 'jake@example.com', 38 );

		$this->assertTrue( $pass['emailed'] );
		$this->assertCount( 1, $GLOBALS['rsvp_pass_mail_test']['sent'] );
		$this->assertSame( 'jake@example.com', $GLOBALS['rsvp_pass_mail_test']['sent'][0]['to'] );
		$this->assertSame( $pass['pass_url'], $GLOBALS['rsvp_pass_mail_test']['sent'][0]['context']['cta_url'] );
	}

	public function test_removing_a_guest_frees_the_spot(): void {
		$pass = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Amy', '', 38 );

		$result = extrachill_events_remove_guest_list_name( self::EVENT_ID, strtolower( $pass['code'] ) );

		$this->assertTrue( $result['removed'] );
		$this->assertSame( 1, $result['spots_left'] );
		$this->assertSame( 'revoked', $this->db->rows[0]['status'] );
		$this->assertSame( 1, extrachill_events_get_guest_list_counts( self::EVENT_ID )['claimed'] );
		$door = RsvpPassesTable::redeem_by_code( self::EVENT_ID, $pass['code'], 38 );
		$this->assertSame( 'rsvp_pass_revoked', $door->get_error_code(), 'A removed guest does not get in.' );
		$this->assertStringContainsString( 'Not on the list', $door->get_error_message() );
	}

	public function test_removing_a_paid_pass_requires_a_refund_and_leaves_it_active(): void {
		$this->db->insert(
			RsvpPassesTable::table_name(),
			array(
				'event_id'        => self::EVENT_ID,
				'code'            => 'PAID-PASS',
				'guest_name'      => 'Pat Buyer',
				'status'          => RsvpPassesTable::STATUS_ACTIVE,
				'order_reference' => 'order-1',
			)
		);
		$original = $this->db->rows[0];

		$result = extrachill_events_remove_guest_list_name( self::EVENT_ID, ' paid-pass ' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'paid_ticket_not_removable', $result->get_error_code() );
		$this->assertStringContainsString( 'refund', $result->get_error_message() );
		$this->assertSame( $original, $this->db->rows[0] );

		// The write itself must reject paid passes, even without the service check.
		$this->assertFalse( RsvpPassesTable::revoke_by_code( self::EVENT_ID, 'PAID-PASS' ) );
		$this->assertSame( $original, $this->db->rows[0] );
	}

	public function test_removing_never_undoes_a_check_in_or_touches_other_events_or_accounts(): void {
		$pass = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Jake', '', 38 );
		RsvpPassesTable::redeem_by_code( self::EVENT_ID, $pass['code'], 38 );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( self::EVENT_ID, $pass['code'] )->get_error_code() );
		$this->assertSame( 'redeemed', $this->db->rows[0]['status'] );

		$other = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Amy', '', 38 );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( 999, $other['code'] )->get_error_code() );

		$this->db->seed( self::EVENT_ID, 7, 'active' );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( self::EVENT_ID, 'SEED-7' )->get_error_code(), 'Account passes are revoked by un-RSVPing, not here.' );
		$this->assertSame( 'guest_not_removable', extrachill_events_remove_guest_list_name( self::EVENT_ID, '' )->get_error_code() );
	}
	public function test_naming_the_rest_renames_passes_still_out_and_keeps_their_codes(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		$mike  = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Mike', '', 38 );
		$plus1 = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Mike +1', '', 38 );
		$plus2 = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Mike +2', '', 38 );
		RsvpPassesTable::redeem_by_code( self::EVENT_ID, $mike['code'], 38 );

		$result = extrachill_events_rename_guest_list_passes(
			self::EVENT_ID,
			array(
				array(
					'code' => strtolower( $plus1['code'] ),
					'name' => '  Sarah   Jones ',
				),
				array(
					'code' => $plus2['code'],
					'name' => '',
				),
			)
		);

		$this->assertSame( 1, $result['renamed'] );
		$this->assertSame( 1, $result['skipped'], 'A blank name leaves the pass as it was.' );
		$this->assertSame( array( $plus1['code'] => 'Sarah Jones' ), $result['names'] );
		$this->assertSame( 'Sarah Jones', $this->db->rows[1]['guest_name'] );
		$this->assertSame( 'Mike +2', $this->db->rows[2]['guest_name'] );
		$this->assertSame( 'active', $this->db->rows[1]['status'], 'Renaming never checks anyone in.' );
		$this->assertSame( 3, extrachill_events_get_guest_list_counts( self::EVENT_ID )['claimed'], 'Same spots held.' );

		$door = RsvpPassesTable::redeem_by_code( self::EVENT_ID, $plus1['code'], 38 );
		$this->assertFalse( $door['already_redeemed'], 'The named guest checks in on their own with the same code.' );
	}

	public function test_naming_the_rest_skips_checked_in_account_and_other_event_passes(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		$mike = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Mike', '', 38 );
		RsvpPassesTable::redeem_by_code( self::EVENT_ID, $mike['code'], 38 );
		$this->db->seed( self::EVENT_ID, 7, 'active' );

		$result = extrachill_events_rename_guest_list_passes(
			999,
			array()
		);
		$this->assertSame( 0, $result['renamed'] );

		$result = extrachill_events_rename_guest_list_passes(
			self::EVENT_ID,
			array(
				array(
					'code' => $mike['code'],
					'name' => 'Someone Else',
				),
				array(
					'code' => 'SEED-7',
					'name' => 'Someone Else',
				),
				array(
					'code' => 'NOPE',
					'name' => 'Someone Else',
				),
			)
		);

		$this->assertSame( 0, $result['renamed'] );
		$this->assertSame( 3, $result['skipped'] );
		$this->assertSame( 'Mike', $this->db->rows[0]['guest_name'], 'A checked-in name stays as it was.' );
		$this->assertArrayNotHasKey( 'guest_name', $this->db->rows[1], 'Account passes are never renamed.' );

		$other = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Amy', '', 38 );
		$this->assertSame(
			0,
			extrachill_events_rename_guest_list_passes(
				999,
				array(
					array(
						'code' => $other['code'],
						'name' => 'Hijack',
					),
				)
			)['renamed'],
			'A code from another event is not renamed.'
		);
		$this->assertSame( 'Amy', $this->db->rows[2]['guest_name'] );
	}
}
