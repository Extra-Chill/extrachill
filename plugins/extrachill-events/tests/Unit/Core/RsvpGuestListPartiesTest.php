<?php
/**
 * Venue invites bands / management to fill guest list spots (extrachill#1128).
 *
 * Covers: allotments off means only the event's overall capacity applies;
 * with allotments on, each party is capped (under the capacity lock);
 * revoked and invalid invite tokens are rejected; only token hashes are
 * stored; and the door list attributes each guest to the party that added
 * them ("Jake (Slim S.O.U.L.)").
 *
 * Shims share global keys with sibling files in the rsvp-perks-unit suite
 * (`event_management_test` posts, `event_perk_test` meta,
 * `rsvp_pass_mail_test` mail/users), so load order doesn't matter.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- File intentionally pairs WP function shims with the test case class.

use ExtraChillEvents\Core\GuestListPartiesTable;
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

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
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

if ( ! function_exists( 'mysql2date' ) ) {
	function mysql2date( $format, $date ) {
		unset( $format );
		return (string) $date;
	}
}

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( $date ) {
		return (string) $date;
	}
}

if ( ! function_exists( 'ec_send_email_queued' ) ) {
	function ec_send_email_queued( array $args ) {
		$GLOBALS['rsvp_pass_mail_test']['sent'][] = $args;
		return $GLOBALS['rsvp_pass_mail_test']['result'] ?? array( 'success' => true );
	}
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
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

require_once dirname( __DIR__, 3 ) . '/inc/admin/event-perks.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/GuestListPartiesTable.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-pass-service.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-guest-service.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-parties.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/event-management-authority.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-door.php';

/** Stateful $wpdb covering the passes table and the party table query shapes. */
final class RsvpGuestListPartiesFakeWpdb {

	public $prefix = 'wp_7_';

	public $insert_id = 0;

	/** @var array<int, array<string, mixed>> Pass rows. */
	public $passes = array();

	/** @var array<int, array<string, mixed>> Party rows. */
	public $parties = array();

	/** @var string[] */
	public $lock_calls = array();

	private $next_id = 1;

	public function prepare( $query, ...$args ) {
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

	private function is_party_table( string $sql_or_table ): bool {
		return false !== strpos( $sql_or_table, 'guest_list_parties' );
	}

	public function get_var( $query ) {
		if ( str_starts_with( $query, 'SELECT GET_LOCK' ) ) {
			$this->lock_calls[] = 'get';
			return '1';
		}
		if ( str_starts_with( $query, 'SELECT RELEASE_LOCK' ) ) {
			$this->lock_calls[] = 'release';
			return '1';
		}
		if ( preg_match( '/COUNT\(\*\).*WHERE event_id = (\d+) AND party_id = (\d+)/', $query, $m ) ) {
			// "status = 'pending'" counts names waiting for approval (extrachill#1129); otherwise spots held.
			$statuses = preg_match( "/status = '(\w+)'/", $query, $s ) ? array( $s[1] ) : array( 'active', 'redeemed' );
			$count    = 0;
			foreach ( $this->passes as $row ) {
				$count += ( (int) $row['event_id'] === (int) $m[1] && (int) ( $row['party_id'] ?? 0 ) === (int) $m[2] && in_array( $row['status'], $statuses, true ) ) ? 1 : 0;
			}
			return (string) $count;
		}
		return null;
	}

	public function insert( $table, $data ) {
		$data['id']      = $this->next_id++;
		$this->insert_id = $data['id'];
		if ( $this->is_party_table( $table ) ) {
			$this->parties[] = $data;
		} else {
			$this->passes[] = $data;
		}
		return 1;
	}

	public function update( $table, $data, $where ) {
		$rows  = $this->is_party_table( $table ) ? 'parties' : 'passes';
		$count = 0;
		foreach ( $this->{$rows} as $index => $row ) {
			foreach ( $where as $key => $value ) {
				if ( ( $row[ $key ] ?? null ) != $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Test double.
					continue 2;
				}
			}
			$this->{$rows}[ $index ] = array_merge( $row, $data );
			++$count;
		}
		return $count;
	}

	public function get_row( $query, $output = null ) {
		unset( $output );
		if ( $this->is_party_table( $query ) ) {
			foreach ( $this->parties as $row ) {
				if ( preg_match( '/WHERE id = (\d+)/', $query, $m ) && (int) $row['id'] === (int) $m[1] ) {
					return $row;
				}
				if ( preg_match( "/WHERE token_hash = '([a-f0-9]+)'/", $query, $m ) && $row['token_hash'] === $m[1] ) {
					return $row;
				}
			}
			return null;
		}
		if ( preg_match( '/SUM\(.*WHERE event_id = (\d+)/', $query, $match ) ) {
			$claimed    = 0;
			$checked_in = 0;
			foreach ( $this->passes as $row ) {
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
			foreach ( $this->passes as $row ) {
				if ( $row['code'] === $match[1] ) {
					return $row;
				}
			}
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		unset( $output );
		if ( $this->is_party_table( $query ) && preg_match( '/WHERE event_id = (\d+)/', $query, $m ) ) {
			return array_values(
				array_filter(
					$this->parties,
					static function ( $row ) use ( $m ) {
						return (int) $row['event_id'] === (int) $m[1];
					}
				)
			);
		}
		if ( preg_match( '/WHERE event_id = (\d+) AND user_id IS NULL/', $query, $m ) ) {
			return array_values(
				array_filter(
					$this->passes,
					static function ( $row ) use ( $m ) {
						return (int) $row['event_id'] === (int) $m[1] && ! isset( $row['user_id'] );
					}
				)
			);
		}
		return array();
	}

	public function query( $query ) {
		if ( preg_match( "/SET status = '(\w+)', redeemed_at = '([^']+)', redeemed_by_user_id = (\d+).*WHERE id = (\d+) AND status = '(\w+)'/", $query, $m ) ) {
			foreach ( $this->passes as $index => $row ) {
				if ( (int) $row['id'] === (int) $m[4] && $row['status'] === $m[5] ) {
					$this->passes[ $index ]['status']      = $m[1];
					$this->passes[ $index ]['redeemed_at'] = $m[2];
					return 1;
				}
			}
		}
		return 0;
	}
}

final class RsvpGuestListPartiesTest extends PHPUnit\Framework\TestCase {

	private const EVENT_ID = 640349;
	private const HOST_ID  = 38;

	private RsvpGuestListPartiesFakeWpdb $db;

	/** @var mixed */
	private $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new RsvpGuestListPartiesFakeWpdb();
		$GLOBALS['wpdb']     = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test double.

		$GLOBALS['rsvp_pass_mail_test'] = array(
			'sent'      => array(),
			'result'    => array( 'success' => true ),
			'users'     => array(
				self::HOST_ID => (object) array(
					'ID'           => self::HOST_ID,
					'user_email'   => 'host@example.com',
					'display_name' => 'Lo-Fi Host',
				),
			),
			'attendees' => array(),
		);

		$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ] = (object) array(
			'ID'          => self::EVENT_ID,
			'post_title'  => 'Boogie Man After Party',
			'post_type'   => 'data_machine_events',
			'post_status' => 'publish',
		);
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]        = array(
			'_extrachill_event_perk_enabled' => true,
			'_extrachill_event_perk_text'    => 'Extra Chill guest list',
		);
		extrachill_events_set_perk_password( self::EVENT_ID, 'boogieman' );
		extrachill_events_set_perk_capacity( self::EVENT_ID, 3 );
		// The host may set the show up, so may add a walk-up (extrachill#2408).
		$GLOBALS['event_management_test']['editable_posts'][ self::HOST_ID ] = array( self::EVENT_ID );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the runtime database.
		unset(
			$GLOBALS['rsvp_pass_mail_test'],
			$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ],
			$GLOBALS['event_management_test']['editable_posts'][ self::HOST_ID ],
			$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ],
			$GLOBALS['ec_test_filters']['extrachill_events_user_can_set_up_event']
		);
	}

	/**
	 * Invite a party and return its raw token.
	 *
	 * @param string   $name      Party name.
	 * @param int|null $allotment Allotment.
	 * @return string
	 */
	private function invite( string $name = 'Slim S.O.U.L.', ?int $allotment = null ): string {
		$result = extrachill_events_create_guest_list_party( self::EVENT_ID, $name, 'mgmt@example.com', $allotment, self::HOST_ID );
		$this->assertIsArray( $result );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $result['invite_url'], $m ) );
		return $m[1];
	}

	public function test_allotments_are_off_by_default(): void {
		$this->assertFalse( extrachill_events_guest_list_allotments_enabled( self::EVENT_ID ) );

		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );
		$this->assertTrue( extrachill_events_guest_list_allotments_enabled( self::EVENT_ID ) );
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, false );
		$this->assertFalse( extrachill_events_guest_list_allotments_enabled( self::EVENT_ID ) );
	}

	public function test_invite_emails_a_private_link_and_stores_only_its_hash(): void {
		$token = $this->invite();

		$this->assertCount( 1, $this->db->parties );
		$party = $this->db->parties[0];
		$this->assertSame( 'Slim S.O.U.L.', $party['name'] );
		$this->assertSame( self::HOST_ID, $party['created_by_user_id'] );
		$this->assertArrayNotHasKey( 'allotment', $party, 'No allotment unless the host gives one.' );
		$this->assertSame( GuestListPartiesTable::hash_token( $token ), $party['token_hash'] );
		$this->assertStringNotContainsString( $token, serialize( $this->db->parties ), 'The raw token is never stored.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test-only flattening.

		$sent = $GLOBALS['rsvp_pass_mail_test']['sent'];
		$this->assertCount( 1, $sent );
		$this->assertSame( 'mgmt@example.com', $sent[0]['to'] );
		$this->assertStringContainsString( $token, $sent[0]['context']['cta_url'] );
	}

	public function test_invite_needs_a_name_an_email_and_a_guest_list(): void {
		$this->assertSame( 'party_name_required', extrachill_events_create_guest_list_party( self::EVENT_ID, '  ', 'a@example.com' )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_events_create_guest_list_party( self::EVENT_ID, 'Band', '' )->get_error_code() );

		extrachill_events_set_perk_password( self::EVENT_ID, '' );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_create_guest_list_party( self::EVENT_ID, 'Band', 'a@example.com' )->get_error_code() );
		$this->assertSame( array(), $this->db->parties );
	}

	public function test_allotments_off_uses_overall_capacity_only(): void {
		// An allotment stored while allotments are off is ignored.
		$token = $this->invite( 'Slim S.O.U.L.', 1 );

		$first = extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		$this->assertSame( 'Jake', $first['name'] );
		$this->assertNull( $first['party_spots_left'] );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Amy' ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Rae' ) );

		$this->assertSame( 'guest_list_full', extrachill_events_party_add_guest_list_name( $token, 'Late' )->get_error_code(), 'The event capacity (3) is the only bound.' );
		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Host comp', '', self::HOST_ID )->get_error_code(), 'Band names share the spots with host comps.' );
		$this->assertCount( 3, $this->db->passes );
	}

	public function test_allotments_off_with_unlimited_capacity_never_caps_a_band(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		$token = $this->invite();

		foreach ( range( 1, 6 ) as $n ) {
			$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Guest ' . $n ) );
		}
		$this->assertSame( array(), $this->db->lock_calls, 'Nothing to count, so no lock.' );
	}

	public function test_allotment_cap_is_enforced_when_on(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );

		$this->assertSame( 'allotment_required', extrachill_events_create_guest_list_party( self::EVENT_ID, 'Band', 'a@example.com' )->get_error_code() );

		$slim  = $this->invite( 'Slim S.O.U.L.', 2 );
		$other = $this->invite( 'Druzin Mgmt', 1 );

		$this->assertSame( 1, extrachill_events_party_add_guest_list_name( $slim, 'Jake' )['party_spots_left'] );
		$this->assertSame( 0, extrachill_events_party_add_guest_list_name( $slim, 'Amy' )['party_spots_left'] );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $slim, 'Rae' )->get_error_code() );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $other, 'Sam' ), 'Each party has its own cap.' );
		$this->assertCount( 3, $this->db->passes );

		// Locked count-and-issue for every capped add.
		$this->assertSame( array( 'get', 'release', 'get', 'release', 'get', 'release' ), $this->db->lock_calls );

		// Raising the allotment opens a spot; removing a name gives one back.
		$slim_id = (int) $this->db->parties[0]['id'];
		$this->assertSame( 1, extrachill_events_set_guest_list_party_allotment( self::EVENT_ID, $slim_id, 3 )['spots_left'] );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $slim, 'Rae' ) );
		$jake = $this->db->passes[0]['code'];
		$this->assertTrue( extrachill_events_party_remove_guest_list_name( $slim, $jake )['removed'] );
		$this->assertSame( 1, extrachill_events_list_guest_list_parties( self::EVENT_ID )['parties'][0]['spots_left'] );

		// The door reads each band's spots for "N of M in" (extrachill#2389).
		$spots = array();
		foreach ( extrachill_events_door_list_guest_rows( self::EVENT_ID ) as $row ) {
			$spots[ $row['source'] ] = $row['party_spots'];
		}
		$this->assertSame( 3, $spots['Slim S.O.U.L.'] );
		$this->assertSame( 1, $spots['Druzin Mgmt'] );
	}

	public function test_effective_allotment_math(): void {
		$this->assertNull( GuestListPartiesTable::effective_allotment( array() ), 'No allotment of any kind.' );
		$this->assertSame( 8, GuestListPartiesTable::effective_allotment( array( 'member_count' => 4, 'spots_per_member' => 2 ) ), '4 members x 2 spots.' );
		$this->assertSame( 8, GuestListPartiesTable::effective_allotment( array( 'member_count' => '4', 'spots_per_member' => '2' ) ), 'Database strings count the same.' );
		$this->assertSame( 3, GuestListPartiesTable::effective_allotment( array( 'allotment' => 3, 'member_count' => 4, 'spots_per_member' => 2 ) ), 'An explicit allotment overrides the per-member math.' );
		$this->assertSame( 0, GuestListPartiesTable::effective_allotment( array( 'allotment' => 0, 'member_count' => 4, 'spots_per_member' => 2 ) ), 'An explicit 0 still overrides.' );
		$this->assertNull( GuestListPartiesTable::effective_allotment( array( 'member_count' => 4 ) ), 'Members alone give no allotment.' );
		$this->assertNull( GuestListPartiesTable::effective_allotment( array( 'member_count' => 4, 'spots_per_member' => null ) ) );
		$this->assertSame( 0, GuestListPartiesTable::effective_allotment( array( 'member_count' => 0, 'spots_per_member' => 2 ) ) );
	}

	public function test_spots_per_member_caps_the_band(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );

		// Members x spots per member stands in for the required allotment.
		$this->assertSame( 'allotment_required', extrachill_events_create_guest_list_party( self::EVENT_ID, 'Band', 'a@example.com', null, self::HOST_ID, array( 'member_count' => 3 ) )->get_error_code() );
		$this->assertSame( 'invalid_per_member', extrachill_events_create_guest_list_party( self::EVENT_ID, 'Band', 'a@example.com', null, self::HOST_ID, array( 'member_count' => -1, 'spots_per_member' => 2 ) )->get_error_code() );
		$this->assertSame( array(), $this->db->parties );

		$created = extrachill_events_create_guest_list_party( self::EVENT_ID, 'SUSTO', 'band@example.com', null, self::HOST_ID, array( 'member_count' => 2, 'spots_per_member' => 2 ) );
		$this->assertSame( 4, $created['allotment'] );
		$this->assertSame( 2, $created['member_count'] );
		$this->assertSame( 2, $created['spots_per_member'] );
		$this->assertArrayNotHasKey( 'allotment', $this->db->parties[0], 'No explicit allotment is stored.' );
		$this->assertStringContainsString( 'You have 4 spots.', $GLOBALS['rsvp_pass_mail_test']['sent'][0]['context']['body_html'] );
		$this->assertSame( 1, preg_match( '#/guest-invite/([a-f0-9]{64})/$#', $created['invite_url'], $m ) );
		$token = $m[1];

		foreach ( array( 3, 2, 1, 0 ) as $left ) {
			$this->assertSame( $left, extrachill_events_party_add_guest_list_name( $token, 'Guest ' . $left )['party_spots_left'] );
		}
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Fifth' )->get_error_code() );
		$this->assertCount( 4, $this->db->passes );

		$party_id = (int) $this->db->parties[0]['id'];
		$summary  = extrachill_events_list_guest_list_parties( self::EVENT_ID )['parties'][0];
		$this->assertSame( array( 4, null, 2, 2, 0 ), array( $summary['allotment'], $summary['set_allotment'], $summary['member_count'], $summary['spots_per_member'], $summary['spots_left'] ) );

		// One more member opens two spots.
		$summary = extrachill_events_set_guest_list_party_limits( self::EVENT_ID, $party_id, array( 'member_count' => 3 ) );
		$this->assertSame( array( 6, 2 ), array( $summary['allotment'], $summary['spots_left'] ) );

		// An explicit allotment overrides; clearing it falls back to the per-member math.
		$summary = extrachill_events_set_guest_list_party_limits( self::EVENT_ID, $party_id, array( 'allotment' => 5 ) );
		$this->assertSame( array( 5, 5, 3, 1 ), array( $summary['allotment'], $summary['set_allotment'], $summary['member_count'], $summary['spots_left'] ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Fifth' ) );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Sixth' )->get_error_code() );

		$summary = extrachill_events_set_guest_list_party_limits( self::EVENT_ID, $party_id, array( 'allotment' => null ) );
		$this->assertSame( array( 6, null, 1 ), array( $summary['allotment'], $summary['set_allotment'], $summary['spots_left'] ) );
		$this->assertIsArray( extrachill_events_party_add_guest_list_name( $token, 'Sixth' ) );

		// Clearing spots per member with no allotment fails closed.
		extrachill_events_set_guest_list_party_limits( self::EVENT_ID, $party_id, array( 'spots_per_member' => null ) );
		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Seventh' )->get_error_code() );
		$this->assertSame( 'invalid_per_member', extrachill_events_set_guest_list_party_limits( self::EVENT_ID, $party_id, array( 'spots_per_member' => -2 ) )->get_error_code() );
	}

	public function test_per_member_allotment_is_enforced_under_the_lock_and_grows_on_approval(): void {
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );
		extrachill_events_set_perk_capacity( self::EVENT_ID, 0 );
		extrachill_events_create_guest_list_party( self::EVENT_ID, 'Little Stranger', 'band@example.com', null, self::HOST_ID, array( 'member_count' => 1, 'spots_per_member' => 1 ) );
		$party_id = (int) $this->db->parties[0]['id'];
		$cap      = extrachill_events_guest_list_party_cap( self::EVENT_ID, $this->db->parties[0] );
		$this->assertSame( 1, $cap );

		$this->assertNotNull( RsvpPassesTable::issue_anonymous( self::EVENT_ID, 0, 'Jake', 0, $party_id, $cap ) );
		$this->assertNull( RsvpPassesTable::issue_anonymous( self::EVENT_ID, 0, 'Amy', 0, $party_id, $cap ), 'The per-member cap holds under the lock.' );

		// Granting more spots grows from the per-member allotment, not from zero.
		$this->assertTrue( GuestListPartiesTable::set_spot_request( self::EVENT_ID, $party_id, 2, '' ) );
		$this->assertTrue( GuestListPartiesTable::close_spot_request( self::EVENT_ID, $party_id, 2, self::HOST_ID ) );
		$this->assertSame( 3, (int) $this->db->parties[0]['allotment'] );
	}

	public function test_allotment_is_enforced_by_the_table_under_the_lock(): void {
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );
		$this->invite( 'Slim S.O.U.L.', 1 );
		$party_id = (int) $this->db->parties[0]['id'];

		$this->assertNotNull( RsvpPassesTable::issue_anonymous( self::EVENT_ID, 0, 'Jake', 0, $party_id, 1 ) );
		$this->assertNull( RsvpPassesTable::issue_anonymous( self::EVENT_ID, 0, 'Amy', 0, $party_id, 1 ), 'A racing add past the pre-check still stops at the cap.' );
		$this->assertSame( $party_id, $this->db->passes[0]['party_id'] );
	}

	public function test_turning_allotments_on_fails_closed_for_parties_without_one(): void {
		$token = $this->invite();
		extrachill_events_set_guest_list_allotments( self::EVENT_ID, true );

		$this->assertSame( 'party_allotment_full', extrachill_events_party_add_guest_list_name( $token, 'Jake' )->get_error_code() );
		$this->assertSame( array(), $this->db->passes );
	}

	public function test_revoked_token_is_rejected_and_existing_names_stay(): void {
		$token = $this->invite();
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		$party_id = (int) $this->db->parties[0]['id'];

		$revoked = extrachill_events_revoke_guest_list_party( self::EVENT_ID, $party_id );
		$this->assertTrue( $revoked['revoked'] );
		$this->assertSame( 1, $revoked['kept_guests'] );

		$this->assertSame( 'invite_revoked', extrachill_events_party_add_guest_list_name( $token, 'Amy' )->get_error_code() );
		$this->assertSame( 'invite_revoked', extrachill_events_party_remove_guest_list_name( $token, $this->db->passes[0]['code'] )->get_error_code() );
		$this->assertCount( 1, $this->db->passes );
		$this->assertSame( 'active', $this->db->passes[0]['status'], 'Revoking keeps names already on the list.' );

		// The host still removes them one by one.
		$this->assertTrue( extrachill_events_remove_guest_list_name( self::EVENT_ID, $this->db->passes[0]['code'] )['removed'] );
		$this->assertSame( 'party_not_revocable', extrachill_events_revoke_guest_list_party( self::EVENT_ID, $party_id )->get_error_code() );
	}

	public function test_invalid_tokens_are_rejected_without_writing(): void {
		$this->invite();

		foreach ( array( '', 'nope', str_repeat( 'a', 64 ), str_repeat( 'g', 64 ) ) as $bad ) {
			$this->assertSame( 'invalid_invite', extrachill_events_party_add_guest_list_name( $bad, 'Jake' )->get_error_code(), "Token '{$bad}' is rejected." );
		}
		$this->assertSame( array(), $this->db->passes );
	}

	public function test_revoking_another_events_party_is_refused(): void {
		$this->invite();
		$party_id = (int) $this->db->parties[0]['id'];

		$this->assertSame( 'party_not_revocable', extrachill_events_revoke_guest_list_party( 999, $party_id )->get_error_code() );
		$this->assertSame( 'party_not_found', extrachill_events_set_guest_list_party_allotment( 999, $party_id, 4 )->get_error_code() );
		$this->assertSame( 'active', $this->db->parties[0]['status'] );
	}

	public function test_a_party_only_removes_its_own_guests(): void {
		$slim  = $this->invite( 'Slim S.O.U.L.' );
		$other = $this->invite( 'Druzin Mgmt' );
		extrachill_events_party_add_guest_list_name( $slim, 'Jake' );
		$host_comp = extrachill_events_add_guest_list_name( self::EVENT_ID, 'Comp', '', self::HOST_ID );

		$this->assertSame( 'guest_not_removable', extrachill_events_party_remove_guest_list_name( $other, $this->db->passes[0]['code'] )->get_error_code() );
		$this->assertSame( 'guest_not_removable', extrachill_events_party_remove_guest_list_name( $slim, $host_comp['code'] )->get_error_code() );
		$this->assertSame( array( 'active', 'active' ), array_column( $this->db->passes, 'status' ) );

		$this->assertCount( 1, extrachill_events_guest_list_party_passes( $this->db->parties[0] ) );
		$this->assertCount( 0, extrachill_events_guest_list_party_passes( $this->db->parties[1] ) );
	}

	public function test_door_list_shows_each_guests_source(): void {
		$token = $this->invite( 'Slim S.O.U.L.' );
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Comp', '', self::HOST_ID );
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, 'boogieman', 'Walk-up' );

		$rows = extrachill_events_door_list_guest_rows( self::EVENT_ID );

		$this->assertSame( array( 'Jake (Slim S.O.U.L.)', 'Comp', 'Walk-up' ), array_column( $rows, 'label' ) );
		$this->assertSame( array( 'Slim S.O.U.L.', '', '' ), array_column( $rows, 'source' ) );
		$this->assertSame( array( null, null, null ), array_column( $rows, 'party_spots' ), 'Allotments off: the door counts the band\'s names, not spots (extrachill#2389).' );
		$this->assertSame( array( '', 'Lo-Fi Host', '' ), array_column( $rows, 'added_by' ), 'Host comps keep "Added by".' );

		// The verify page resolves the same source from the pass row.
		$this->assertSame( 'Slim S.O.U.L.', extrachill_events_guest_list_pass_party_name( $this->db->passes[0] ) );
		$this->assertSame( '', extrachill_events_guest_list_pass_party_name( $this->db->passes[1] ) );
	}

	public function test_door_list_drops_removed_guests_but_keeps_checked_in_ones(): void {
		$token = $this->invite();
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_party_add_guest_list_name( $token, 'Amy' );
		RsvpPassesTable::redeem_by_code( self::EVENT_ID, $this->db->passes[0]['code'], self::HOST_ID );
		extrachill_events_party_remove_guest_list_name( $token, $this->db->passes[1]['code'] );

		$rows = extrachill_events_door_list_guest_rows( self::EVENT_ID );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'redeemed', $rows[0]['status'] );
		$this->assertSame( 'Jake (Slim S.O.U.L.)', $rows[0]['label'] );
	}

	public function test_ticket_buyers_are_on_the_door_even_without_a_guest_list(): void {
		// The row shape RsvpPassesTable::issue_tickets() writes: no account,
		// the buyer's name, and the order (extrachill#1702).
		foreach ( array( 'Pat Buyer', 'Pat Buyer' ) as $index => $name ) {
			$this->db->insert(
				RsvpPassesTable::table_name(),
				array(
					'event_id'          => self::EVENT_ID,
					'code'              => 'TICKET' . $index,
					'guest_name'        => $name,
					'status'            => RsvpPassesTable::STATUS_ACTIVE,
					'order_reference'   => 'order-1',
					'payment_reference' => 'pi_1',
				)
			);
		}
		extrachill_events_add_guest_list_name( self::EVENT_ID, 'Comp', '', self::HOST_ID );

		$rows = extrachill_events_door_list_guest_rows( self::EVENT_ID );
		$this->assertSame( array( 'Ticket · Pat Buyer', 'Ticket · Pat Buyer', 'Comp' ), array_column( $rows, 'label' ) );
		$this->assertSame( array( 'order-1', 'order-1', null ), array_column( $rows, 'order_reference' ), 'The door template distinguishes order-backed passes from comps by nullability.' );
	}

	public function test_turning_the_guest_list_off_keeps_every_name_on_the_door_and_checking_in(): void {
		// A night's list: a host comp with a plus-one, a band's guest, a
		// password claim, a Wholly Ticket import and a paid ticket.
		$token = $this->invite( 'Slim S.O.U.L.', 10 );
		extrachill_events_set_perk_capacity( self::EVENT_ID, 20 );
		extrachill_events_party_add_guest_list_name( $token, 'Jake' );
		extrachill_events_add_guest_list_name_with_plus_ones( self::EVENT_ID, 'Comp', 1, '', self::HOST_ID );
		extrachill_events_issue_guest_list_pass( self::EVENT_ID, 'boogieman', 'Walk-up' );
		$outside_passes = array(
			'IMPORT' => array(
				'guest_name'      => 'Wholly Buyer',
				'idempotency_key' => 'wholly_ticket:1',
			),
			'TICKET' => array(
				'guest_name'      => 'Pat Buyer',
				'order_reference' => 'order-1',
			),
		);
		foreach ( $outside_passes as $code => $extra ) {
			$this->db->insert(
				RsvpPassesTable::table_name(),
				$extra + array(
					'event_id' => self::EVENT_ID,
					'code'     => $code,
					'status'   => RsvpPassesTable::STATUS_ACTIVE,
				)
			);
		}
		$before = extrachill_events_door_list_guest_rows( self::EVENT_ID );
		$this->assertCount( 6, $before );

		// Setup → Turn off, mid-night (extrachill#2386).
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_event_perk_enabled'] = false;
		$this->assertFalse( extrachill_events_perk_enabled( self::EVENT_ID ) );

		$after = extrachill_events_door_list_guest_rows( self::EVENT_ID );
		$this->assertSame( array_column( $before, 'code' ), array_column( $after, 'code' ), 'Every name stays on the door list.' );

		// Check-in keeps working for a name added before the switch.
		$comp = $after[ array_search( 'Comp', array_column( $after, 'guest_name' ), true ) ];
		$this->assertIsArray( RsvpPassesTable::redeem_by_code( self::EVENT_ID, $comp['code'], self::HOST_ID ) );
		$this->assertContains( 'redeemed', array_column( extrachill_events_door_list_guest_rows( self::EVENT_ID ), 'status' ), 'The check-in shows on the door.' );

		// Off only stops new names: host adds, band adds and claims.
		$this->assertSame( 'guest_list_unavailable', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Late', '', self::HOST_ID )->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_party_add_guest_list_name( $token, 'Late Band Guest' ) );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_issue_guest_list_pass( self::EVENT_ID, 'boogieman', 'Late Claim' ) );
		$this->assertCount( 6, extrachill_events_door_list_guest_rows( self::EVENT_ID ) );
	}

	public function test_door_template_renders_the_label(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/templates/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level template read.
		$rows   = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/core/guest-list-door.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.

		// Guest rows always carry `label`; attendee rows fall back to their
		// account display name (extrachill#1757 normalized the door row shape).
		$this->assertStringContainsString( "\$row['label']         = (string) ( \$row['label'] ?? \$row['display_name'] ?? '' );", $rows );
		// The host screen row's first line is the name alone; the source
		// (band or vendor) and Added by move to a small second line (extrachill#2221).
		$this->assertStringContainsString( "(string) ( \$row['door_name'] ?? \$row['label'] );", $rows );
		$this->assertStringContainsString( "esc_html( (string) \$door_row['name'] )", $source );
		$this->assertStringContainsString( 'extrachill_events_door_row_meta( $door_row )', $source );
		$this->assertStringContainsString( 'Added by %s', $rows );

		// One source only (extrachill#2231): the band or vendor wins over Added by.
		$this->assertSame(
			'Slim S.O.U.L.',
			extrachill_events_door_row_meta(
				array(
					'source'   => 'Slim S.O.U.L.',
					'added_by' => 'Gardner',
				)
			),
			'A band\'s guest shows the band, not who added them.'
		);
		$this->assertSame( 'Added by Gardner', extrachill_events_door_row_meta( array( 'added_by' => 'Gardner' ) ), 'Only hand-added names say who added them.' );
		$this->assertSame( '', extrachill_events_door_row_meta( array( 'source' => 'Venue list', 'owner_list' => true ) ), 'Standing-list names already carry their list.' );
		$this->assertSame( 'Wholly Ticket', extrachill_events_door_row_meta( array( 'source' => 'Wholly Ticket', 'door_list' => 'Wholly Ticket', 'added_by' => 'Gardner' ) ), 'An imported buyer shows the vendor.' );
	}

	/**
	 * An owner or manager adds a walk-up and checks them in at once
	 * (extrachill#2392, #2408): recorded as "Walk-up, added by <name>".
	 */
	public function test_door_walk_up_is_added_checked_in_and_recorded_with_the_staffer(): void {
		$result = extrachill_events_add_door_walk_up( self::EVENT_ID, '  Walk   Up Wendy ', self::HOST_ID );

		$this->assertIsArray( $result );
		$this->assertSame( 'Walk Up Wendy', $result['name'] );
		$this->assertTrue( $result['walk_up'] );
		$this->assertTrue( $result['checked_in'], 'The walk-up is checked in in the same tap.' );
		$this->assertNotSame( '', $result['redeemed_at'] );

		$this->assertCount( 1, $this->db->passes );
		$pass = $this->db->passes[0];
		$this->assertSame( 'redeemed', $pass['status'] );
		$this->assertSame( self::HOST_ID, $pass['issued_by_user_id'], 'The staffer who added them is recorded.' );
		$this->assertTrue( RsvpPassesTable::is_walk_up( $pass ) );
		$this->assertFalse( RsvpPassesTable::is_photo_import( $pass ) );

		$rows = extrachill_events_door_list_guest_rows( self::EVENT_ID );
		$this->assertCount( 1, $rows );
		$this->assertTrue( $rows[0]['walk_up'] );
		$this->assertSame( 'Lo-Fi Host', $rows[0]['added_by'] );
		$this->assertSame( '', $rows[0]['source'], 'A walk-up is not a band guest or a vendor import.' );
		$this->assertSame( 'guest_list', $rows[0]['source_kind'], 'Walk-ups sit in the guest list section.' );
		$this->assertSame( 'Walk-up, added by Lo-Fi Host', extrachill_events_door_row_meta( $rows[0] ) );
	}

	/**
	 * Door staff may work the door but not set the show up, so a walk-up is
	 * refused with a 403 and nothing is written (extrachill#2408).
	 */
	public function test_door_staff_cannot_add_a_walk_up(): void {
		$this->assertTrue( extrachill_events_user_can_manage_event( self::HOST_ID, self::EVENT_ID ), 'Still works the door.' );
		add_filter( 'extrachill_events_user_can_set_up_event', static fn() => false );

		$result = extrachill_events_add_door_walk_up( self::EVENT_ID, 'Talked Their Way In', self::HOST_ID );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'walk_up_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->db->passes, 'Nothing is written.' );

		// A user with no rights on the show at all is refused the same way.
		$this->assertSame( 'walk_up_forbidden', extrachill_events_add_door_walk_up( self::EVENT_ID, 'Stranger', 999 )->get_error_code() );
		$this->assertSame( array(), $this->db->passes );
	}

	/** The owner approved them, so neither a full list nor the guest list switch blocks a walk-up. */
	public function test_door_walk_up_works_on_a_full_list_and_with_the_guest_list_off(): void {
		extrachill_events_set_perk_capacity( self::EVENT_ID, 1 );
		$this->assertIsArray( extrachill_events_add_guest_list_name( self::EVENT_ID, 'Comp', '', self::HOST_ID ) );
		$this->assertSame( 'guest_list_full', extrachill_events_add_guest_list_name( self::EVENT_ID, 'Late', '', self::HOST_ID )->get_error_code() );

		$this->assertTrue( extrachill_events_add_door_walk_up( self::EVENT_ID, 'Walk Up Wendy', self::HOST_ID )['checked_in'], 'The owner approved them: no spot cap.' );

		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_event_perk_enabled'] = false;
		$this->assertTrue( extrachill_events_add_door_walk_up( self::EVENT_ID, 'Walk Up Will', self::HOST_ID )['checked_in'], 'Ticket-only shows take walk-ups too.' );

		$this->assertEqualsCanonicalizing(
			array( 'Comp', 'Walk Up Wendy', 'Walk Up Will' ),
			array_column( extrachill_events_door_list_guest_rows( self::EVENT_ID ), 'guest_name' ),
			'With the guest list off, walk-ups and every name already added stay on the door (extrachill#2386).'
		);
	}

	/** A blank name or an unknown event adds nothing. */
	public function test_door_walk_up_needs_a_name_and_a_real_event(): void {
		$this->assertSame( 'guest_name_required', extrachill_events_add_door_walk_up( self::EVENT_ID, '   ', self::HOST_ID )->get_error_code() );
		$this->assertSame( 'event_not_found', extrachill_events_add_door_walk_up( 999999, 'Walk Up Wendy', self::HOST_ID )->get_error_code() );
		$this->assertSame( array(), $this->db->passes );
	}
}
