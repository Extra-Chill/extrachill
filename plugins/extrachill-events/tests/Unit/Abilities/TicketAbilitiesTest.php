<?php
/** Plain-PHP ticket lifecycle regression tests using the plugin bootstrap. */
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Core\RsvpPassesTable;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/ticket-checkout.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/page-cache.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-pass-service.php';
class WP_Term {
	public $slug = 'lofi';
}
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- WordPress double for the isolated ticket suite.
class WP_Post {
	public $ID            = 10;
	public $post_status   = 'publish';
	public $post_password = '';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- WordPress doubles for the isolated ticket suite.
function is_singular( $type ) { return 'data_machine_events' === $type && isset( $GLOBALS['ticket_share_post'] ); }
function get_queried_object_id() { return isset( $GLOBALS['ticket_share_post'] ) ? $GLOBALS['ticket_share_post']->ID : 0; }
function get_term( $id, $taxonomy ) { return 12 === $id ? new WP_Term() : null; }
function extrachill_events_digest_scope( $scope ) { return array(
	'entity'   => 'venue_show_updates',
	'taxonomy' => 'venue',
); }
function extrachill_users_subscribe_to_entity( ...$args ) { $GLOBALS['ticket_subscriptions'][] = $args; }

require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/TicketAbilities.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/priority-boost-service-authority.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/ticket-service-authority.php';
require_once dirname( __DIR__, 4 ) . '/extrachill-network/inc/commerce/ticket-service-contract.php';

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' ); }
// Network contract double: verified claims on the active request must match a registered target grant.
function ec_cross_site_request_has_service_grant( string $service_id, string $scope ): bool {
	$request = $GLOBALS['ticket_request'] ?? null;
	$claims  = $GLOBALS['ticket_claims'] ?? array();
	if ( ! $request || $service_id !== ( $claims['service_id'] ?? '' ) || $scope !== ( $claims['scope'] ?? '' ) ) {
		return false; }
	foreach ( extrachill_events_ticket_target_grants() as $grant ) {
		$matches = $grant['method'] === $request['method'] && $grant['route'] === $request['route'];
		foreach ( array( 'service_id', 'scope', 'source_site_id', 'target_site_id', 'target_host' ) as $field ) {
			$matches = $matches && (string) $grant[ $field ] === (string) ( $claims[ $field ] ?? '' );
		}
		if ( $matches ) {
			return true; }
	}
	return false;
}
function extrachill_events_guest_list_pass_link( $id, $code, $name = '' ) { return 'https://events.test/' . $id . '/guest-list/?pass=' . $code; }
function extrachill_events_send_guest_list_pass_email( $id, $email, $code, $name = '', $subject = '' ) {
	$GLOBALS['ticket_emails'][]     = $code;
	$GLOBALS['ticket_email_args'][] = array( $email, $code, $subject );
	return empty( $GLOBALS['ticket_email_fail'] );
}
function datamachine_get_event_timing( int $id ): string { return $GLOBALS['ticket_timing'][ $id ] ?? 'past'; }
function data_machine_events_parse_event_data( $post ): ?array {
	return $GLOBALS['ticket_event_data'][ $post->ID ] ?? null;
}
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['ticket_meta'][ $id ][ $key ] ?? ''; }
function get_post( $id ) { return (object) array(
	'ID'          => (int) $id,
	'post_author' => $GLOBALS['ticket_author'] ?? 0,
	'post_type'   => 'data_machine_events',
	'post_status' => $GLOBALS['ticket_post_status'],
	'post_title'  => 'Test show',
); }
function get_permalink( $id ) { return 'https://events.test/' . $id; }
function get_page_by_path( $slug ) { return 'test-show' === $slug ? get_post( 10 ) : null; }
function number_format_i18n( $number, $decimals = 0 ) { return number_format( $number, $decimals ); }
function get_post_type( $id ) { return 10 === (int) $id ? 'data_machine_events' : 'post'; }
function extrachill_events_get_perk_capacity( $id ) { return 3; }
function ec_get_blog_id( $site ) { return 'events' === $site ? 7 : 8; }
function ec_get_site_url( $site ) { return 'https://' . $site . '.test'; }
function get_current_user_id() { return 1; }
// Off-site listing purge doubles: Events is blog 7, main and artist are blog 8.
function get_current_blog_id() { return $GLOBALS['ticket_blog'] ?? 7; }
function switch_to_blog( $id ) { $GLOBALS['ticket_blog_stack'][] = get_current_blog_id();
	$GLOBALS['ticket_blog'] = (int) $id; }
function restore_current_blog() { $GLOBALS['ticket_blog'] = array_pop( $GLOBALS['ticket_blog_stack'] ); }
function get_the_terms( $id, $taxonomy ) { return $GLOBALS['ticket_event_terms'][ $id ][ $taxonomy ] ?? false; }
function extrachill_events_read_artist_mapping_claims( int $local ) {
	$GLOBALS['ticket_listing_log'][] = array( 'claims', get_current_blog_id(), $local );
	return $GLOBALS['ticket_artist_claims'][ $local ] ?? array(); }
function ec_get_artist_identity( array $by ) { return $GLOBALS['ticket_identities'][ $by['term_id'] ] ?? null; }
function extrachill_cache_delete_url( $url ) { $GLOBALS['ticket_listing_log'][] = array( 'delete', $url, get_current_blog_id() );
	return 1; }
function ec_get_link_page_id_for_owner( $reference ) { return $GLOBALS['ticket_link_pages'][ $reference ] ?? 0; }
function ec_with_link_page_storage_blog( $callback ) { switch_to_blog( 9 );
	try { return $callback( 9 ); } finally { restore_current_blog(); } }
function extrachill_events_queue_upcoming_shows_owner_refresh( array $references ) { $GLOBALS['ticket_listing_log'][] = array( 'refresh', $references ); }
function extrachill_events_user_can_manage_event( $user, $event ) { return ! empty( $GLOBALS['ticket_event_manager'] ); }
function extrachill_events_user_hosts_event( $user, $event ) { return ! empty( $GLOBALS['ticket_event_manager'] ); }
function user_can( $user, $cap ) { return false; }
function ec_feature_available( $feature, $user ) { return 'shop' === $feature; }
function ec_get_artists_for_user( $user ) { return $GLOBALS['ticket_artist_memberships'][ $user ] ?? array(); }
function ec_can_manage_artist( $user, $artist ) { return in_array( $artist, ec_get_artists_for_user( $user ), true ); }
// Members own the artist's money unless listed as a bandmate without finance access (extrachill#2672).
function ec_can_manage_artist_finances( $user, $artist ) { return ec_can_manage_artist( $user, $artist ) && ! in_array( $artist, $GLOBALS['ticket_artist_bandmates'][ $user ] ?? array(), true ); }
function get_the_title( $id ) { return 'Test show'; }
foreach ( array(
	'_n'         => static fn( $one, $many, $n ) => 1 === $n ? $one : $many,
	'esc_html'   => static fn( $t ) => $t,
	'esc_html__' => static fn( $t ) => $t,
	'esc_url'    => static fn( $t ) => $t,
) as $name => $impl ) {
	if ( ! function_exists( $name ) ) {
		$GLOBALS['ticket_impl'][ $name ] = $impl;
		eval( "function {$name}( ...\$a ) { return ( \$GLOBALS['ticket_impl']['{$name}'] )( ...\$a ); }" );
	}
}
function ec_send_email_queued( array $args ) { $GLOBALS['dispute_mail'][] = $args;
	return array( 'success' => true ); }
// Recipient lookup is Events-internal and covered by its own tests; record the seller asked for.
eval( 'namespace ExtraChillEvents\Abilities; class CommerceSellerNotifications { public static function get_data( string $type, int $id ): array { $GLOBALS["dispute_seller"] = array( $type, $id ); return array( "name" => "Lo-Fi", "recipients" => array( "owner@example.com" ) ); } }' );
function ec_cross_site_rest_request( $site, $method, $path, $args = array() ) {
	$GLOBALS['shop_calls'][]     = array( $site, $method, $path, $args['query'] ?? array() );
	$GLOBALS['shop_call_args'][] = $args;
	return $GLOBALS['shop_status'];
}

/** Query-shape fake: transactions retain a snapshot for rollback tests. */
final class TicketWpdb {
	public $prefix      = 'wp_';
	public $rows        = array();
	public $fail_insert = false;
	public $before_key_lock;
	public $key_locked      = false;
	public $capacity_locked = false;
	public $in_transaction  = false;
	private $snapshot       = array();
	public function prepare( $sql, ...$args ) {
		foreach ( $args as $arg ) {
			$sql = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( $arg ) . "'", $sql, 1 ); }
		return $sql;
	}
	public function get_var( $sql ) {
		if ( strpos( $sql, 'GET_LOCK' ) !== false ) {
			if ( strpos( $sql, 'ec_ticket_' ) !== false ) {
				if ( $this->before_key_lock ) {
					$callback              = $this->before_key_lock;
					$this->before_key_lock = null;
					$callback(); // Another delivery commits before this waiter acquires the key lock.
				}
				$this->key_locked = true;
			} else {
				$this->capacity_locked = true; }
			return 1;
		}
		if ( strpos( $sql, 'RELEASE_LOCK' ) !== false ) {
			if ( strpos( $sql, 'ec_ticket_' ) !== false ) {
				$this->key_locked = false; } else {
				$this->capacity_locked = false; }
				return 1;
		}
		return count( array_filter( $this->rows, static function ( $row ) { return in_array( $row['status'], array( 'active', 'redeemed' ), true );
		} ) );
	}
	public function get_row( $sql, $format ) { return array(
		'claimed'    => $this->get_var( $sql ),
		'checked_in' => 0,
	); }
	public function get_results( $sql, $format ) {
		if ( strpos( $sql, 'GROUP BY ticket_type' ) !== false ) {
			$counts = array();
			foreach ( $this->rows as $row ) {
				if ( in_array( $row['status'], array( 'active', 'redeemed' ), true ) ) {
					$type                     = $row['ticket_type'] ?? null;
					$counts[ (string) $type ] = array(
						'ticket_type' => $type,
						'sold'        => ( $counts[ (string) $type ]['sold'] ?? 0 ) + 1,
					);
				}
			}
			return array_values( $counts );
		}
		if ( strpos( $sql, 'idempotency_key' ) !== false && ( ! $this->key_locked || ! $this->capacity_locked ) ) {
			throw new \RuntimeException( 'Replay lookup must hold both locks.' );
		}
		preg_match( "/WHERE (idempotency_key|order_reference) = '([^']+)'/", $sql, $match );
		return array_values( array_filter( $this->rows, static function ( $row ) use ( $match ) { return $row[ $match[1] ] === $match[2];
		} ) );
	}
	public function query( $sql ) {
		if ( 'START TRANSACTION' === $sql ) {
			$this->snapshot       = $this->rows;
			$this->in_transaction = true; }
		if ( 'ROLLBACK' === $sql ) {
			$this->rows = $this->snapshot; }
		if ( in_array( $sql, array( 'COMMIT', 'ROLLBACK' ), true ) ) {
			$this->in_transaction = false; }
		return 1;
	}
	public function insert( $table, $data ) {
		if ( $this->fail_insert && count( $this->rows ) === 1 ) {
			return false; }
		$data['id']   = count( $this->rows ) + 1;
		$this->rows[] = $data;
		return 1;
	}
	public function update( $table, $data, $where ) {
		$count = 0;
		foreach ( $this->rows as &$row ) {
			if ( ! array_diff_assoc( $where, $row ) ) {
				$row = array_merge( $row, $data );
				++$count; }
		}
		return $count;
	}
}

if ( ! function_exists( 'remove_accents' ) ) {
	function remove_accents( $text ) { return $text; }
}

final class TicketAbilitiesTest extends \PHPUnit\Framework\TestCase {
	public function test_venue_subscription_requires_explicit_consent_and_a_venue_seller(): void {
		$GLOBALS['ticket_subscriptions'] = array();
		extrachill_events_ticket_subscribe_venue( array(
			'type' => 'venue',
			'id'   => 12,
		), 9, false );
		extrachill_events_ticket_subscribe_venue( array(
			'type' => 'promoter',
			'id'   => 12,
		), 9, true );
		$this->assertSame( array(), $GLOBALS['ticket_subscriptions'] );
		extrachill_events_ticket_subscribe_venue( array(
			'type' => 'venue',
			'id'   => 12,
		), 9, true );
		$this->assertSame( array( array( 9, 'venue_show_updates', 'venue', 'lofi' ) ), $GLOBALS['ticket_subscriptions'] );
	}

	protected function setUp(): void {
		$GLOBALS['ticket_author']     = 0;
		$GLOBALS['ticket_event_manager'] = false;
		$GLOBALS['ticket_artist_memberships'] = array();
		$GLOBALS['ticket_artist_bandmates']   = array();
		$GLOBALS['ticket_request']    = null;
		$GLOBALS['ticket_claims']     = array();
		$GLOBALS['ticket_emails']     = array();
		$GLOBALS['ticket_email_args'] = array();
		$GLOBALS['ticket_email_fail'] = false;
		$GLOBALS['dispute_mail']      = array();
		$GLOBALS['wpdb']              = new TicketWpdb();
		$GLOBALS['ticket_timing']     = array( 10 => 'upcoming' );
		$GLOBALS['ticket_event_data'] = array();
		$GLOBALS['ticket_post_status'] = 'publish';
		$GLOBALS['shop_calls']        = array();
		$GLOBALS['shop_call_args']    = array();
		$GLOBALS['shop_status']       = array( 'can_receive_payments' => true );
		$GLOBALS['ticket_meta']       = array(
			10 => array(
				'_extrachill_ticket_offer' => array(
					'tickets_enabled'    => true,
					'ticket_price_minor' => 1500,
					'ticket_quantity'    => 0,
					'ticket_seller'      => array(
						'type' => 'venue',
						'id'   => 2,
					),
				),
			),
		);
	}
	private function issue( $quantity = 2, $key = 'key', $order = 'cs_123' ) {
		return RsvpPassesTable::issue_tickets( 10, $quantity, 3, 0, 'Guest', $key, $order, 'pi_123' );
	}
	public function test_ticket_metadata_changes_purge_only_the_event(): void {
		$purged = array();
		$record = static function ( int $event_id ) use ( &$purged ): void {
			$purged[] = $event_id;
		};
		add_action( 'extrachill_cache_purge_post', $record );
		try {
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
				$meta_ids = 'deleted_post_meta' === $hook ? array( 123 ) : 123;
				foreach ( array( TicketAbilities::META_KEY, TicketAbilities::CANCELLED_META ) as $key ) {
					$purged = array();
					do_action( $hook, $meta_ids, '10', $key, '1' );
					$this->assertSame( array( 10 ), $purged, "$hook: $key" );
				}
			}
			$purged = array();
			do_action( 'updated_post_meta', 123, 10, '_unrelated', '1' );
			do_action( 'updated_post_meta', 123, 11, TicketAbilities::META_KEY, array() );
			$this->assertSame( array(), $purged );
		} finally {
			remove_action( 'extrachill_cache_purge_post', $record );
		}
	}

	public function test_offer_purge_reaches_artist_profiles_and_link_pages(): void {
		$GLOBALS['ticket_listing_log']  = array();
		$GLOBALS['ticket_blog_stack']   = array();
		$GLOBALS['ticket_event_terms']  = array(
			10 => array(
				'artist' => array( (object) array( 'term_id' => 51 ) ),
				'venue'  => array( (object) array( 'term_id' => 12 ) ),
			),
		);
		$GLOBALS['ticket_artist_claims'] = array( 51 => array( 101, 102 ) );
		$GLOBALS['ticket_identities']    = array(
			101 => array( 'profile_id' => 31, 'binding_valid' => true, 'permalink' => 'https://artist.test/band/' ),
			// An unbound canonical claim has no profile to purge.
			102 => array( 'profile_id' => 32, 'binding_valid' => false, 'permalink' => 'https://artist.test/other/' ),
		);
		$GLOBALS['ticket_link_pages']    = array( 'post:8:artist_profile:31' => 41, 'term:7:venue:12' => 42 );
		$link_purges                     = array();
		$record                          = static function ( $post_id ) use ( &$link_purges ): void {
			if ( 9 === get_current_blog_id() ) {
				$link_purges[] = $post_id;
			}
		};
		add_action( 'extrachill_cache_purge_post', $record );
		try {
			do_action( 'extrachill_cache_purge_post', 10 );
			$this->assertSame(
				array(
					array( 'claims', 8, 51 ),
					array( 'delete', 'https://artist.test/band/', 8 ),
					array( 'refresh', array( 'post:8:artist_profile:31' ) ),
				),
				$GLOBALS['ticket_listing_log']
			);
			$this->assertSame( array( 41, 42 ), $link_purges, 'Both owners\' Link Pages are purged on their storage site.' );
			$this->assertSame( 7, get_current_blog_id() );

			// Other posts, and purges on other sites, do not fan out.
			$GLOBALS['ticket_listing_log'] = array();
			$link_purges                   = array();
			do_action( 'extrachill_cache_purge_post', 11 );
			$GLOBALS['ticket_blog'] = 9;
			do_action( 'extrachill_cache_purge_post', 10 );
			$this->assertSame( array(), $GLOBALS['ticket_listing_log'] );
			$this->assertSame( array( 10 ), $link_purges, 'Only the direct Link Page purge ran.' );
		} finally {
			$GLOBALS['ticket_blog'] = 7;
			unset( $GLOBALS['ticket_event_terms'] );
			remove_action( 'extrachill_cache_purge_post', $record );
		}
	}

	public function test_ticket_inventory_purges_after_committed_changes_only(): void {
		$GLOBALS['ticket_meta'][10][TicketAbilities::META_KEY]['ticket_quantity'] = 1;
		$purged = array();
		$record = function ( int $event_id ) use ( &$purged ): void {
			$this->assertFalse( $GLOBALS['wpdb']->in_transaction );
			$this->assertFalse( $GLOBALS['wpdb']->capacity_locked );
			$this->assertFalse( $GLOBALS['wpdb']->key_locked );
			$offer    = ( new TicketAbilities() )->offer( array( 'event' => $event_id ) );
			$purged[] = array( $event_id, $offer['remaining'], $offer['sale_open'] );
		};
		add_action( 'extrachill_cache_purge_post', $record );
		try {
			$GLOBALS['wpdb']->fail_insert = true;
			$this->assertInstanceOf( WP_Error::class, RsvpPassesTable::issue_tickets( 10, 2, 0, 0, 'Guest', 'failed', 'cs_failed', 'pi_failed' ) );
			$this->assertSame( array(), $purged );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
			$GLOBALS['wpdb']->fail_insert = false;

			$this->assertCount( 1, RsvpPassesTable::issue_tickets( 10, 1, 0, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
			$this->assertCount( 1, RsvpPassesTable::issue_tickets( 10, 1, 0, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
			$this->assertNull( RsvpPassesTable::issue_tickets( 10, 1, 0, 1, 'Guest', 'other', 'cs_other', 'pi_other' ) );
			$this->assertSame( array( array( 10, 0, false ) ), $purged );

			$this->assertSame( array( 'revoked' => 1 ), RsvpPassesTable::revoke_ticket_order( 'cs_123', 'seller_refund' ) );
			$this->assertSame( array( 'revoked' => 0 ), RsvpPassesTable::revoke_ticket_order( 'cs_123', 'seller_refund' ) );
			$this->assertSame( array( array( 10, 0, false ), array( 10, 1, true ) ), $purged );

			$this->assertCount( 1, $this->issue( 1, 'other', 'cs_other' ) );
			$this->assertSame( array( 'revoked' => 1 ), RsvpPassesTable::revoke_ticket_order( 'cs_other', 'dispute' ) );
			$this->assertSame( 1, RsvpPassesTable::restore_ticket_order( 'cs_other', 'dispute' )['restored'] );
			$this->assertSame( 0, RsvpPassesTable::restore_ticket_order( 'cs_other', 'dispute' )['restored'] );
			$this->assertSame( array( array( 10, 0, false ), array( 10, 1, true ), array( 10, 0, false ), array( 10, 1, true ), array( 10, 0, false ) ), $purged );
		} finally {
			remove_action( 'extrachill_cache_purge_post', $record );
		}
	}

	public function test_offer_and_defaults(): void {
		$offer = ( new TicketAbilities() )->offer( array( 'event' => 10 ) );
		$this->assertSame( 1500, $offer['price_minor'] );
		$this->assertSame( 'usd', $offer['currency'] );
		$this->assertSame( 3, $offer['remaining'] );
		$this->assertTrue( $offer['sale_open'] );
		$this->assertFalse( TicketAbilities::settings( 11 )['tickets_enabled'] );
	}
	public function test_imported_cancellation_closes_an_in_stock_offer_without_changing_settings(): void {
		$ability = new TicketAbilities();
		$input   = array( 'event' => 10 );
		foreach ( array( 'EventCancelled', 'https://schema.org/EventCancelled' ) as $status ) {
			$GLOBALS['ticket_event_data'][10] = array( 'eventStatus' => $status );
			$offer = $ability->offer( $input );
			$this->assertTrue( $offer['cancelled'] );
			$this->assertFalse( $offer['enabled'] );
			$this->assertFalse( $offer['sale_open'] );
			$this->assertSame( 3, $offer['remaining'] );
			$this->assertTrue( TicketAbilities::settings( 10 )['tickets_enabled'] );
			$this->assertSame( '', get_post_meta( 10, TicketAbilities::CANCELLED_META, true ) );
			$this->assertSame( 'ticket_show_cancelled', TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => true ) )->get_error_code() );
		}

		$GLOBALS['ticket_event_data'][10] = array( 'eventStatus' => 'EventScheduled' );
		$offer = $ability->offer( $input );
		$this->assertFalse( $offer['cancelled'] );
		$this->assertTrue( $offer['sale_open'] );
	}

	public function test_calendar_offer_follows_repricing_sellout_and_cancellation(): void {
		$ability = new TicketAbilities();
		$input   = array( 'events' => array( 'test-show', 10, 11, 'missing-show' ) );
		$offer   = array(
			'url'   => 'https://events.test/10',
			'state' => 'open',
			'label' => 'Buy tickets — USD 15.00',
		);
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$GLOBALS['ticket_meta'][10][ TicketAbilities::META_KEY ]['ticket_price_minor'] = 2275;
		$offer['label'] = 'Buy tickets — USD 22.75';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$this->issue( 3 );
		$offer['state'] = 'sold_out';
		$offer['label'] = 'Sold out';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$GLOBALS['ticket_meta'][10][ TicketAbilities::META_KEY ]['tickets_enabled'] = false;
		$GLOBALS['ticket_meta'][10][ TicketAbilities::CANCELLED_META ]             = '1';
		$offer['state'] = 'cancelled';
		$offer['label'] = 'Cancelled';
		$this->assertSame( array( 'offers' => array( $offer ) ), $ability->calendar_offers( $input ) );

		$GLOBALS['ticket_timing'][10] = 'past';
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
		$GLOBALS['ticket_timing'][10] = 'upcoming';

		$GLOBALS['ticket_post_status'] = 'draft';
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
	}

	public function test_calendar_offer_reports_an_imported_cancellation_without_a_buy_label(): void {
		$ability = new TicketAbilities();
		$GLOBALS['ticket_event_data'][10] = array( 'eventStatus' => 'https://schema.org/EventCancelled' );
		$this->assertSame(
			array( 'offers' => array( array( 'url' => 'https://events.test/10', 'state' => 'cancelled', 'label' => 'Cancelled' ) ) ),
			$ability->calendar_offers( array( 'events' => array( 10 ) ) )
		);

		// A show that never sold native tickets gets no ticket state from Extra Chill.
		$GLOBALS['ticket_meta'][10][ TicketAbilities::META_KEY ]['tickets_enabled'] = false;
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( array( 'events' => array( 10 ) ) ) );
	}

	public function test_calendar_offer_uses_only_available_public_tiers(): void {
		$this->tiered();
		$ability = new TicketAbilities();
		$input   = array( 'events' => array( 10 ) );
		$this->assertSame( 'Buy tickets from USD 10.00', $ability->calendar_offers( $input )['offers'][0]['label'] );

		RsvpPassesTable::issue_tickets( 10, 1, 3, 0, 'Guest', 'early', 'cs_early', 'pi_early', 'early-bird' );
		$this->assertSame( 'Buy tickets — USD 15.00', $ability->calendar_offers( $input )['offers'][0]['label'] );

		$GLOBALS['ticket_timing'][10] = 'past';
		$this->assertSame( array( 'offers' => array() ), $ability->calendar_offers( $input ) );
	}

	public function test_share_description_tracks_native_ticket_changes(): void {
		$GLOBALS['ticket_share_post']        = new WP_Post();
		$GLOBALS['ec_test_ability_resolver'] = static fn( $name ) => 'extrachill/get-calendar-ticket-offers' === $name
			? new class() {
				public function execute( array $input ) {
					TestCase::assertSame( array( 'events' => array( 10 ) ), $input );
					return ( new TicketAbilities() )->calendar_offers( $input );
				}
			}
			: null;

		$data = array(
			'og:title'       => 'Test show',
			'og:url'         => 'https://events.test/10',
			'og:image'       => 'https://events.test/flyer.jpg',
			'og:description' => 'A night of live music.',
		);

		$share_data = static fn() => apply_filters( 'extrachill_seo_open_graph_data', $data );
		$settings   = &$GLOBALS['ticket_meta'][10][ TicketAbilities::META_KEY ];

		try {
			$this->assertSame( array_replace( $data, array( 'og:description' => 'Buy tickets — USD 15.00. A night of live music.' ) ), $share_data() );
			$settings['ticket_price_minor'] = 3025;
			$this->assertSame( 'Buy tickets — USD 30.25. A night of live music.', $share_data()['og:description'] );

			$this->tiered();
			$this->assertSame( 'Buy tickets from USD 10.00. A night of live music.', $share_data()['og:description'] );
			unset( $settings['ticket_types'] );

			$GLOBALS['ticket_timing'][10] = 'past';
			$this->assertSame( $data, $share_data(), 'A finished show keeps its plain description.' );
			$GLOBALS['ticket_timing'][10] = 'upcoming';

			$this->issue( 3 );
			$this->assertSame( 'Sold out. A night of live music.', $share_data()['og:description'] );

			$settings['tickets_enabled'] = false;
			$this->assertSame( $data, $share_data(), 'Turning tickets off is not cancellation.' );
			$GLOBALS['ticket_meta'][10][ TicketAbilities::CANCELLED_META ] = '1';
			$this->assertSame( 'Cancelled. A night of live music.', $share_data()['og:description'] );

			$GLOBALS['ticket_share_post'] = null;
			$this->assertSame( $data, $share_data(), 'Other pages are untouched.' );
		} finally {
			unset( $GLOBALS['ticket_share_post'], $GLOBALS['ec_test_ability_resolver'] );
		}
	}
	public function test_output_reports_a_missing_seller_as_null_and_keeps_input_strict(): void {
		$unset = TicketAbilities::output_settings( TicketAbilities::settings( 11 ) );
		$this->assertNull( $unset['ticket_seller'] );
		$this->assertNull( TicketAbilities::output_settings( array(
			'ticket_seller' => array(
				'type' => 'venue',
				'id'   => 0,
			),
		) )['ticket_seller'] );
		$this->assertNull( TicketAbilities::output_settings( array() )['ticket_seller'] );
		$this->assertSame( array(
			'type' => 'venue',
			'id'   => 2,
		), TicketAbilities::output_settings( TicketAbilities::settings( 10 ) )['ticket_seller'] );
		$this->assertSame( 0, TicketAbilities::settings( 11 )['ticket_seller']['id'], 'Storage keeps the internal ID-0 default.' );
		$this->assertSame( array( 'object', 'null' ), TicketAbilities::output_fields()['ticket_seller']['type'] );
		$this->assertSame( 'object', TicketAbilities::fields()['ticket_seller']['type'] );
		$this->assertSame( 1, TicketAbilities::output_fields()['ticket_seller']['properties']['id']['minimum'] );
	}
	public function test_sale_follows_event_timing(): void {
		$GLOBALS['ticket_timing'][10] = 'ongoing';
		$this->assertTrue( ( new TicketAbilities() )->offer( array( 'event' => 10 ) )['sale_open'] );
		$GLOBALS['ticket_timing'][10] = 'past';
		$this->assertFalse( ( new TicketAbilities() )->offer( array( 'event' => 10 ) )['sale_open'] );
	}
	public function test_invalid_offer_and_seller_authority(): void {
		$this->assertSame( 'invalid_ticket_offer', TicketAbilities::validate_settings( 10, array( 'ticket_price_minor' => 0 ) )->get_error_code() );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 10, array(
			'ticket_seller' => array(
				'type' => 'venue',
				'id'   => 4,
			),
		) )->get_error_code() );
	}
	public function test_artist_can_open_sales_on_their_published_submission(): void {
		$GLOBALS['ticket_author'] = 1;
		$GLOBALS['ticket_artist_memberships'] = array( 1 => array( 21 ) );
		$GLOBALS['ticket_meta'][11]['_datamachine_submitted_by'] = '1';
		$seller = array( 'type' => 'artist', 'id' => 21 );
		$input  = array( 'event' => '11', 'ticket_seller' => $seller, 'tickets_enabled' => true, 'ticket_price_minor' => 1500 );

		$this->assertTrue( TicketAbilities::can_set_up_as_artist( 1, 11 ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( 1, 11 ) );
		$this->assertFalse( TicketAbilities::is_artist_ticket_update( 1, 11, $input + array( 'capacity' => 8 ) ) );
		$settings = TicketAbilities::validate_settings( 11, $input );
		$this->assertIsArray( $settings );
		$this->assertSame( $seller, TicketAbilities::output_settings( $settings )['ticket_seller'] );
		$this->assertContains( 'artist', TicketAbilities::fields()['ticket_seller']['properties']['type']['enum'] );
		$this->assertSame( $seller, $GLOBALS['shop_calls'][0][3]['input']['seller'] );

		$GLOBALS['shop_status'] = array( 'can_receive_payments' => false );
		$this->assertSame( 'ticket_seller_payments_unavailable', TicketAbilities::validate_settings( 11, $input )->get_error_code() );
	}

	public function test_artist_ticket_setup_cannot_take_over_unrelated_events_or_sellers(): void {
		$GLOBALS['ticket_author'] = 1;
		$GLOBALS['ticket_artist_memberships'] = array( 1 => array( 21 ) );
		$GLOBALS['ticket_meta'][11]['_datamachine_submitted_by'] = '1';
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 1, 10 ), 'Authorship without a submission is not enough.' );
		$GLOBALS['ticket_meta'][10]['_datamachine_submitted_by'] = '1';
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 1, 10 ), 'An existing venue offer is not theirs to change.' );
		$GLOBALS['ticket_post_status'] = 'pending';
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 1, 11 ) );
		$GLOBALS['ticket_post_status'] = 'publish';
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 0, 11 ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, array( 'ticket_seller' => array( 'type' => 'venue', 'id' => 2 ) ) )->get_error_code() );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, array( 'ticket_seller' => array( 'type' => 'artist', 'id' => 22 ) ) )->get_error_code() );
		$GLOBALS['ticket_event_manager'] = true;
		$GLOBALS['ticket_meta'][11][ TicketAbilities::META_KEY ] = array( 'ticket_seller' => array( 'type' => 'artist', 'id' => 22 ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, array( 'ticket_quantity' => 5 ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['shop_calls'] );
	}

	/** extrachill#2672: membership edits the show; selling as the artist needs finance access. */
	public function test_bandmate_without_finance_access_cannot_sell_as_the_artist(): void {
		$GLOBALS['ticket_author'] = 1;
		$GLOBALS['ticket_meta'][11]['_datamachine_submitted_by'] = '1';
		$seller = array( 'type' => 'artist', 'id' => 21 );
		$input  = array( 'event' => '11', 'ticket_seller' => $seller, 'tickets_enabled' => true, 'ticket_price_minor' => 1500 );

		// Bandmate: an active member of artist 21 without finance access.
		$GLOBALS['ticket_artist_memberships'] = array( 1 => array( 21 ) );
		$GLOBALS['ticket_artist_bandmates']   = array( 1 => array( 21 ) );
		$this->assertTrue( ec_can_manage_artist( 1, 21 ), 'The bandmate is still a profile manager.' );
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( 1, 21 ) );
		$this->assertSame( array(), TicketAbilities::artist_sellers( 1 ), 'The artist is not offered as a seller.' );
		$this->assertFalse( TicketAbilities::can_set_up_as_artist( 1, 11 ) );
		$this->assertFalse( TicketAbilities::is_artist_ticket_update( 1, 11, $input ) );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, $input )->get_error_code(), 'The bandmate cannot sell as the artist.' );
		// Even as the show's manager, the bandmate cannot pick the artist or change its offer.
		$GLOBALS['ticket_event_manager'] = true;
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, $input )->get_error_code() );
		$GLOBALS['ticket_meta'][11][ TicketAbilities::META_KEY ] = array( 'tickets_enabled' => true, 'ticket_price_minor' => 1500, 'ticket_seller' => $seller );
		$this->assertSame( 'ticket_seller_forbidden', TicketAbilities::validate_settings( 11, array( 'ticket_price_minor' => 100 ) )->get_error_code(), 'The bandmate cannot change the artist-sold offer.' );
		$this->assertSame( array(), $GLOBALS['shop_calls'] );

		// Owner, or a member the owner gave finance access: may sell as and change the artist offer.
		$GLOBALS['ticket_artist_bandmates'] = array();
		$this->assertTrue( TicketAbilities::can_manage_artist_seller( 1, 21 ) );
		$this->assertTrue( TicketAbilities::can_set_up_as_artist( 1, 11 ) );
		$this->assertIsArray( TicketAbilities::validate_settings( 11, array( 'ticket_price_minor' => 100 ) ) );
		$this->assertIsArray( TicketAbilities::validate_settings( 11, $input ) );

		// An outsider, and nobody logged in, never qualify.
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( 2, 21 ) );
		$this->assertFalse( TicketAbilities::can_manage_artist_seller( 0, 21 ) );
	}

	private function off_sale(): array {
		$GLOBALS['ticket_meta'][10]['_extrachill_ticket_offer']['tickets_enabled'] = false;
		return array( 'tickets_enabled' => true );
	}
	public function test_enabling_with_ready_seller_asks_shop_and_succeeds(): void {
		$settings = TicketAbilities::validate_settings( 10, $this->off_sale() );
		$this->assertTrue( $settings['tickets_enabled'] );
		$this->assertSame( array(
			array(
				'shop',
				'GET',
				'/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run',
				array(
					'input' => array(
						'seller' => array(
							'type' => 'venue',
							'id'   => 2,
						),
					),
				),
			),
		), $GLOBALS['shop_calls'] );
	}
	public function test_seller_status_runs_the_shop_owned_ability_as_the_current_user(): void {
		$this->assertTrue( TicketAbilities::seller_can_receive_payments( array(
			'type' => 'promoter',
			'id'   => 9,
		) ) );
		// The Shop ability's run path, never the extrachill-api adapter route,
		// whose wrapped ability is not registered in an Events request.
		$this->assertSame( 'shop', $GLOBALS['shop_calls'][0][0] );
		$this->assertSame( 'GET', $GLOBALS['shop_calls'][0][1], 'The ability is readonly, so core requires GET.' );
		$this->assertSame( '/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run', $GLOBALS['shop_calls'][0][2] );
		$this->assertSame( array(
			'input' => array(
				'seller' => array(
					'type' => 'promoter',
					'id'   => 9,
				),
			),
		), $GLOBALS['shop_call_args'][0]['query'] );
		$this->assertSame( 1, $GLOBALS['shop_call_args'][0]['user_id'] );
		$this->assertArrayNotHasKey( 'body', $GLOBALS['shop_call_args'][0] );
	}
	public function test_enabling_with_unready_seller_is_refused(): void {
		$GLOBALS['shop_status'] = array( 'can_receive_payments' => false );
		$error                  = TicketAbilities::validate_settings( 10, $this->off_sale() );
		$this->assertSame( 'ticket_seller_payments_unavailable', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}
	public function test_lookup_failure_refuses(): void {
		$input = $this->off_sale();
		foreach ( array( new \WP_Error( 'http', 'down' ), array(), 'garbage' ) as $status ) {
			$GLOBALS['shop_status'] = $status;
			$this->assertSame( 'ticket_seller_payments_unknown', TicketAbilities::validate_settings( 10, $input )->get_error_code() );
		}
	}
	public function test_disabling_and_unrelated_saves_skip_shop(): void {
		$GLOBALS['shop_status'] = array( 'can_receive_payments' => false );
		$this->assertFalse( TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => false ) )['tickets_enabled'] );
		$this->assertTrue( TicketAbilities::validate_settings( 10, array( 'ticket_quantity' => 50 ) )['tickets_enabled'], 'Already on sale with the same seller.' );
		$this->off_sale();
		$this->assertFalse( TicketAbilities::validate_settings( 10, array( 'ticket_price_minor' => 2000 ) )['tickets_enabled'] );
		$this->assertSame( array(), $GLOBALS['shop_calls'] );
	}
	public function test_turning_sales_off_with_paid_tickets_needs_confirmation(): void {
		$this->issue();
		$error = TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => false ) );
		$this->assertSame( 'ticket_sales_outstanding', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 2, $error->get_error_data()['paid_tickets'] );
		foreach ( array( '2 paid tickets', 'keeps them valid', 'refunds nobody', 'stops new sales', 'refund buyers' ) as $copy ) {
			$this->assertStringContainsString( $copy, $error->get_error_message() );
		}

		$settings = TicketAbilities::validate_settings( 10, array(
			'tickets_enabled'                 => false,
			TicketAbilities::STOP_SALES_FLAG => true,
		) );
		$this->assertFalse( $settings['tickets_enabled'] );
		$this->assertArrayNotHasKey( TicketAbilities::STOP_SALES_FLAG, $settings, 'The confirmation is never stored.' );
		$this->assertTrue( TicketAbilities::validate_settings( 10, array( 'ticket_quantity' => 50 ) )['tickets_enabled'], 'Other edits with sales on need no confirmation.' );
		$this->off_sale();
		$this->assertFalse( TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => false ) )['tickets_enabled'], 'Already off: nothing to confirm.' );
	}
	public function test_refunded_tickets_do_not_need_confirmation_to_stop_sales(): void {
		$this->issue();
		foreach ( array_keys( $GLOBALS['wpdb']->rows ) as $i ) {
			$GLOBALS['wpdb']->rows[ $i ]['status'] = 'revoked';
		}
		$this->assertFalse( TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => false ) )['tickets_enabled'] );
	}
	public function test_replay_and_conflicting_key(): void {
		$first = $this->issue();
		$this->assertFalse( $first[0]['pre_existing'] );
		$replay = $this->issue();
		$this->assertTrue( $replay[0]['pre_existing'] );
		$this->assertSame( array_column( $first, 'code' ), array_column( $replay, 'code' ) );
		$this->assertCount( 2, $GLOBALS['wpdb']->rows );
		$this->assertSame( 'ticket_idempotency_conflict', $this->issue( 1 )->get_error_code() );
	}
	public function test_capacity_edge_is_all_or_nothing(): void {
		$this->issue();
		$this->assertNull( $this->issue( 2, 'second', 'cs_second' ) );
		$this->assertCount( 2, $GLOBALS['wpdb']->rows );
		$this->assertCount( 1, $this->issue( 1, 'third', 'cs_third' ) );
		$this->assertNull( $this->issue( 1, 'fourth', 'cs_fourth' ) );
	}
	public function test_ticket_quantity_is_separate_cap(): void {
		$this->assertNull( RsvpPassesTable::issue_tickets( 10, 2, 3, 1, 'Guest', 'key', 'cs_123', 'pi_123' ) );
		$this->assertCount( 0, $GLOBALS['wpdb']->rows );
	}
	public function test_partial_insert_rolls_back(): void {
		$GLOBALS['wpdb']->fail_insert = true;
		$this->assertSame( 'ticket_storage_failed', $this->issue()->get_error_code() );
		$this->assertCount( 0, $GLOBALS['wpdb']->rows );
	}
	public function test_revoke_is_idempotent_and_preserves_redeemed_order(): void {
		$this->issue();
		$GLOBALS['wpdb']->rows[1]['status'] = 'redeemed';
		$this->assertSame( 'ticket_already_redeemed', RsvpPassesTable::revoke_ticket_order( 'cs_123' )->get_error_code() );
		$this->assertSame( 'active', $GLOBALS['wpdb']->rows[0]['status'] );
		$GLOBALS['wpdb']->rows[1]['status'] = 'active';
		$this->assertSame( array( 'revoked' => 2 ), RsvpPassesTable::revoke_ticket_order( 'cs_123' ) );
		$this->assertSame( array( 'revoked' => 0 ), RsvpPassesTable::revoke_ticket_order( 'cs_123' ) );
	}
	private function service_context(): void {
		$GLOBALS['ticket_claims'] = array(
			'service_id'     => 'extrachill.events.tickets',
			'scope'          => 'extrachill/events:tickets',
			'source_site_id' => 8,
			'target_site_id' => 7,
			'target_host'    => 'events.test',
		);
		add_filter( 'extrachill_events_ticket_service_assertion_keys', static function () { return array( 'test-key' => 'test-secret' );
		} );
		$GLOBALS['ticket_request'] = array(
			'method' => 'POST',
			'route'  => '/wp-abilities/v1/abilities/extrachill/issue-ticket-passes/run',
		);
	}
	public function test_paid_issuance_subscribes_once_and_sold_out_does_not(): void {
		$this->service_context();
		$GLOBALS['ticket_subscriptions'] = array();
		$abilities                       = new TicketAbilities();
		$input                           = array(
			'event'              => 10,
			'quantity'           => 2,
			'name'               => 'Buyer',
			'email'              => 'buyer@example.com',
			'idempotency_key'    => 'consent',
			'order_reference'    => 'cs_consent',
			'payment_reference'  => 'pi_consent',
			'buyer_user_id'      => 9,
			'seller'             => array(
				'type' => 'venue',
				'id'   => 12,
			),
			'venue_show_updates' => true,
		);
		$this->assertSame( 'issued', $abilities->issue( $input )['status'] );
		$this->assertSame( 'issued', $abilities->issue( $input )['status'] );
		$this->assertSame( array( array( 9, 'venue_show_updates', 'venue', 'lofi' ) ), $GLOBALS['ticket_subscriptions'] );
		$input['idempotency_key'] = 'sold-out';
		$this->assertSame( 'sold_out', $abilities->issue( $input )['status'] );
		$this->assertCount( 1, $GLOBALS['ticket_subscriptions'] );
	}

	public function test_ability_issuance_email_replay_and_order_status(): void {
		$this->service_context();
		$abilities = new TicketAbilities();
		$input     = array(
			'event'             => 10,
			'quantity'          => 2,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
		$first     = $abilities->issue( $input );
		$this->assertSame( 'issued', $first['status'] );
		$this->assertCount( 2, $first['passes'] );
		$this->assertSame( 0, $first['emails_failed'] );
		$this->assertSame( $first, $abilities->issue( $input ) );
		$this->assertCount( 2, $GLOBALS['ticket_emails'] );
		$status = $abilities->order_status( array( 'order_reference' => 'cs_123' ) );
		$this->assertSame( 10, $status['event_id'] );
		$this->assertTrue( $status['refundable'] );
		$this->assertSame( 'https://events.test/10/guest-list/?pass=' . $status['passes'][0]['code'], $status['passes'][0]['url'], 'Order status carries the buyer pass link for My Account.' );
		$GLOBALS['wpdb']->rows[0]['status'] = 'redeemed';
		$status                             = $abilities->order_status( array( 'order_reference' => 'cs_123' ) );
		$this->assertTrue( $status['any_redeemed'] );
		$this->assertFalse( $status['refundable'] );
		$input['idempotency_key'] = 'second';
		$this->assertSame( array(
			'status'        => 'sold_out',
			'passes'        => array(),
			'emails_failed' => 0,
		), $abilities->issue( $input ) );
	}
	public function test_failed_pass_emails_are_reported_and_resent_for_active_passes_only(): void {
		$this->service_context();
		$abilities                    = new TicketAbilities();
		$input                        = array(
			'event'             => 10,
			'quantity'          => 2,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
		$GLOBALS['ticket_email_fail'] = true;
		$this->assertSame( 2, $abilities->issue( $input )['emails_failed'] );
		$this->assertSame( 0, $abilities->issue( $input )['emails_failed'], 'A replay sends nothing, so nothing fails.' );
		$this->assertSame( array(
			'emailed' => 0,
			'failed'  => 2,
		), $abilities->resend( array(
			'order_reference' => 'cs_123',
			'email'           => 'guest@example.com',
		) ) );
		$GLOBALS['ticket_email_fail']       = false;
		$GLOBALS['ticket_emails']           = array();
		$GLOBALS['wpdb']->rows[1]['status'] = 'revoked';
		$this->assertSame( array(
			'emailed' => 1,
			'failed'  => 0,
		), $abilities->resend( array(
			'order_reference' => 'cs_123',
			'email'           => 'guest@example.com',
		) ) );
		$this->assertSame( array( $GLOBALS['wpdb']->rows[0]['code'] ), $GLOBALS['ticket_emails'] );
	}
	public function test_recovery_queues_one_email_with_only_active_passes_from_requested_orders(): void {
		$this->service_context();
		$GLOBALS['ticket_request']['route'] = '/wp-abilities/v1/abilities/extrachill/email-recovered-ticket-passes/run';
		$this->issue( 3 );
		RsvpPassesTable::issue_tickets( 11, 1, 10, 0, 'Guest', 'other', 'cs_456', 'pi_456' );
		RsvpPassesTable::issue_tickets( 12, 1, 10, 0, 'Other buyer', 'third', 'cs_other', 'pi_other' );
		$GLOBALS['wpdb']->rows[1]['status'] = 'revoked';
		$GLOBALS['wpdb']->rows[2]['status'] = 'redeemed';

		$abilities = new TicketAbilities();
		$input     = array( 'email' => 'buyer@example.com', 'order_references' => array( 'cs_missing' ) );
		$this->assertSame( array( 'queued' => false ), $abilities->email_recovered_passes( $input ) );
		$this->assertSame( array(), $GLOBALS['dispute_mail'] );

		$input['order_references'] = array( 'cs_123', 'cs_456', 'cs_123' );
		$this->assertSame( array( 'queued' => true ), $abilities->email_recovered_passes( $input ) );
		$this->assertCount( 1, $GLOBALS['dispute_mail'] );
		$mail = $GLOBALS['dispute_mail'][0];
		$this->assertSame( 'buyer@example.com', $mail['to'] );
		$body = $mail['context']['body_html'];
		$this->assertSame( 2, substr_count( $body, '<h2>Test show</h2>' ) );
		foreach ( $GLOBALS['wpdb']->rows as $index => $row ) {
			$url = extrachill_events_guest_list_pass_link( $row['event_id'], $row['code'] );
			$this->assertSame( in_array( $index, array( 0, 3 ), true ) ? 1 : 0, substr_count( $body, $url ) );
		}
	}
	public function test_concurrent_duplicate_waiting_for_last_tickets_sends_no_second_email(): void {
		$this->service_context();
		$abilities                        = new TicketAbilities();
		$input                            = array(
			'event'             => 10,
			'quantity'          => 3,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
		$first                            = null;
		$GLOBALS['wpdb']->before_key_lock = function () use ( $abilities, $input, &$first ) {
			$first = $abilities->issue( $input );
		};
		$waiting                          = $abilities->issue( $input );
		$this->assertSame( 'issued', $waiting['status'] );
		$this->assertSame( $first, $waiting );
		$this->assertCount( 3, $GLOBALS['wpdb']->rows );
		$this->assertCount( 3, $GLOBALS['ticket_emails'] );
		$this->assertSame( $first, $abilities->issue( $input ) );
		$this->assertCount( 3, $GLOBALS['ticket_emails'] );
		$this->assertFalse( $GLOBALS['wpdb']->key_locked );
		$this->assertFalse( $GLOBALS['wpdb']->capacity_locked );
		$this->assertFalse( $GLOBALS['wpdb']->in_transaction );
	}
	public function test_paid_fulfilment_after_event_end(): void {
		$this->service_context();
		$GLOBALS['ticket_timing'][10] = 'past';
		$abilities = new TicketAbilities();
		$this->assertFalse( $abilities->offer( array( 'event' => 10 ) )['sale_open'] );
		$input = array(
			'event'             => 10,
			'quantity'          => 2,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
		$this->assertSame( 'issued', $abilities->issue( $input )['status'] );
		$this->assertSame( 'issued', $abilities->issue( $input )['status'] );
		$this->assertCount( 2, $GLOBALS['ticket_emails'] );
	}
	public function test_paid_fulfilment_rejects_cancelled_disabled_and_unpublished_shows(): void {
		$this->service_context();
		$abilities = new TicketAbilities();
		$input     = array(
			'event'             => 10,
			'quantity'          => 2,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'key',
			'order_reference'   => 'cs_123',
			'payment_reference' => 'pi_123',
		);
		$unavailable = array( 'status' => 'show_unavailable', 'passes' => array(), 'emails_failed' => 0 );

		$GLOBALS['ticket_meta'][10][TicketAbilities::META_KEY]['tickets_enabled'] = false;
		$this->assertSame( $unavailable, $abilities->issue( $input ) );

		$GLOBALS['ticket_meta'][10][TicketAbilities::META_KEY]['tickets_enabled'] = true;
		$GLOBALS['ticket_post_status']                                           = 'draft';
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		$this->assertSame( 'event_not_found', $abilities->offer( $input )->get_error_code() );
		$GLOBALS['ticket_request']['route'] = '/wp-abilities/v1/abilities/extrachill/get-event-ticket-seller/run';
		$this->assertSame( array( 'seller' => array( 'type' => 'venue', 'id' => 2 ) ), $abilities->order_seller( $input ) );

		$GLOBALS['ticket_request']['route'] = '/wp-abilities/v1/abilities/extrachill/issue-ticket-passes/run';
		$GLOBALS['ticket_post_status']      = 'publish';
		$GLOBALS['ticket_event_data'][10]   = array( 'eventStatus' => 'EventCancelled' );
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		unset( $GLOBALS['ticket_event_data'][10] );

		$GLOBALS['ticket_meta'][10][TicketAbilities::CANCELLED_META] = '1';
		$this->assertTrue( $abilities->offer( $input )['cancelled'] );
		$this->assertFalse( $abilities->offer( $input )['sale_open'] );
		$this->assertSame( 'ticket_show_cancelled', TicketAbilities::validate_settings( 10, array( 'tickets_enabled' => true ) )->get_error_code() );
		$this->assertSame( $unavailable, $abilities->issue( $input ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		$this->assertSame( array(), $GLOBALS['ticket_emails'] );
	}
	public function test_verified_claims_require_exact_service_and_scope(): void {
		$this->service_context();
		$this->assertTrue( ( new TicketAbilities() )->authorize() );
		$GLOBALS['ticket_claims']['scope'] = 'extrachill/events:priority-boost';
		$this->assertSame( 'ticket_service_required', ( new TicketAbilities() )->authorize()->get_error_code() );
	}
	public function test_service_grant_covers_every_ticket_route_and_nothing_else(): void {
		$this->service_context();
		$methods = array(
			'get-event-ticket-seller'      => 'POST',
			'issue-ticket-passes'          => 'POST',
			'get-ticket-order-status'      => 'GET',
			'revoke-ticket-passes'         => 'DELETE',
			'restore-ticket-passes'        => 'POST',
			'record-checkout-ticket-sales' => 'POST',
			'notify-commerce-seller'       => 'POST',
			'resend-ticket-pass-emails'    => 'POST',
			'email-recovered-ticket-passes' => 'POST',
		);
		foreach ( $methods as $ability => $method ) {
			$GLOBALS['ticket_request']['route']  = '/wp-abilities/v1/abilities/extrachill/' . $ability . '/run';
			$GLOBALS['ticket_request']['method'] = $method;
			$this->assertTrue( extrachill_events_ticket_has_service_authority(), $ability );
			if ( 'POST' !== $method ) {
				$GLOBALS['ticket_request']['method'] = 'POST';
				$this->assertFalse( extrachill_events_ticket_has_service_authority(), $ability . ' must not grant POST' );
			}
		}
		$GLOBALS['ticket_request']['route'] = '/wp-abilities/v1/abilities/extrachill/grant-event-priority-boost/run';
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'priority route' );
		$GLOBALS['ticket_request'] = array(
			'method' => 'GET',
			'route'  => '/wp-abilities/v1/abilities/extrachill/issue-ticket-passes/run',
		);
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'GET method' );
		$GLOBALS['ticket_request']                  = array(
			'method' => 'POST',
			'route'  => '/wp-abilities/v1/abilities/extrachill/issue-ticket-passes/run',
		);
		$GLOBALS['ticket_claims']['source_site_id'] = 3;
		$this->assertFalse( extrachill_events_ticket_has_service_authority(), 'wrong source site' );
	}
	public function test_normal_users_cannot_fulfill_or_read_orders(): void {
		$abilities = new TicketAbilities();
		$this->assertSame( 'ticket_service_required', $abilities->authorize()->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->order_status( array( 'order_reference' => 'cs_123' ) )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->issue( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->order_seller( array( 'event' => 10 ) )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->revoke( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->restore( array() )->get_error_code() );
		$this->assertSame( 'ticket_service_required', $abilities->email_recovered_passes( array() )->get_error_code() );
	}
	public function test_dispute_revokes_and_emails_the_seller(): void {
		$this->service_context();
		$this->issue();
		$result = ( new TicketAbilities() )->revoke( array(
			'order_reference' => 'cs_123',
			'reason'          => 'dispute',
		) );
		$this->assertSame( array( 'revoked' => 2 ), $result );
		$this->assertSame( array( 'venue', 2 ), $GLOBALS['dispute_seller'] );
		$this->assertCount( 1, $GLOBALS['dispute_mail'] );
		$this->assertSame( 'owner@example.com', $GLOBALS['dispute_mail'][0]['to'] );
		$this->assertStringContainsString( '2 tickets to Test show', $GLOBALS['dispute_mail'][0]['context']['body_html'] );
		$this->assertStringContainsString( 'passes are cancelled', $GLOBALS['dispute_mail'][0]['context']['body_html'] );
	}
	public function test_dispute_after_check_in_keeps_check_in_and_still_emails(): void {
		$this->service_context();
		$this->issue();
		$GLOBALS['wpdb']->rows[0]['status'] = 'redeemed';
		$result                             = ( new TicketAbilities() )->revoke( array(
			'order_reference' => 'cs_123',
			'reason'          => 'dispute',
		) );
		$this->assertSame( array( 'revoked' => 0 ), $result );
		$this->assertSame( 'redeemed', $GLOBALS['wpdb']->rows[0]['status'] );
		$this->assertStringContainsString( 'already checked in', $GLOBALS['dispute_mail'][0]['context']['body_html'] );
	}
	public function test_seller_refund_after_check_in_is_refused_without_email(): void {
		$this->service_context();
		$this->issue();
		$GLOBALS['wpdb']->rows[0]['status'] = 'redeemed';
		$result                             = ( new TicketAbilities() )->revoke( array(
			'order_reference' => 'cs_123',
			'reason'          => 'seller_refund',
		) );
		$this->assertSame( 'ticket_already_redeemed', $result->get_error_code() );
		$this->assertCount( 0, $GLOBALS['dispute_mail'] );
	}
	public function test_notify_seller_is_service_only_and_emails_finance_owners(): void {
		$input = array(
			'seller'    => array(
				'type' => 'promoter',
				'id'   => 5,
			),
			'subject'   => 'New Order #1 - Lo-Fi',
			'body_html' => '<p>Order</p>',
			'cta_url'   => 'https://shop.test/manage/',
		);
		$this->assertSame( 'ticket_service_required', ( new TicketAbilities() )->notify_seller( $input )->get_error_code() );
		$this->assertCount( 0, $GLOBALS['dispute_mail'] );
		$this->service_context();
		$this->assertSame( array( 'sent' => 1 ), ( new TicketAbilities() )->notify_seller( $input ) );
		$this->assertSame( array( 'promoter', 5 ), $GLOBALS['dispute_seller'] );
		$mail = $GLOBALS['dispute_mail'][0];
		$this->assertSame( 'owner@example.com', $mail['to'] );
		$this->assertSame( 'New Order #1 - Lo-Fi', $mail['subject'] );
		$this->assertSame( '<p>Order</p>', $mail['context']['body_html'] );
		$this->assertSame( 'https://shop.test/manage/', $mail['context']['cta_url'] );
		$this->assertArrayNotHasKey( 'preheader', $mail['context'] );
	}

	private function restore( string $email = 'buyer@example.com' ) {
		$input = array(
			'order_reference' => 'cs_123',
			'reason'          => 'dispute',
		);
		if ( '' !== $email ) {
			$input['email'] = $email;
		}
		return ( new TicketAbilities() )->restore( $input );
	}
	private function revoke( string $reason ) {
		return ( new TicketAbilities() )->revoke(
			array(
				'order_reference' => 'cs_123',
				'reason'          => $reason,
			)
		);
	}
	public function test_revoke_records_the_reason_on_each_pass(): void {
		$this->issue();
		RsvpPassesTable::revoke_ticket_order( 'cs_123', 'dispute' );
		$this->assertSame( array( 'dispute', 'dispute' ), array_column( $GLOBALS['wpdb']->rows, 'revoke_reason' ) );
	}
	public function test_won_dispute_restores_only_dispute_revoked_passes_and_keeps_codes(): void {
		$this->service_context();
		$this->issue( 3 );
		$codes = array_column( $GLOBALS['wpdb']->rows, 'code' );
		// A host removed the third pass by hand before the dispute.
		$GLOBALS['wpdb']->rows[2]['status'] = 'revoked';
		$this->revoke( 'dispute' );
		$this->assertSame( array( 'revoked', 'revoked', 'revoked' ), array_column( $GLOBALS['wpdb']->rows, 'status' ) );

		$this->assertSame( array( 'restored' => 2 ), $this->restore() );
		$this->assertSame( array( 'active', 'active', 'revoked' ), array_column( $GLOBALS['wpdb']->rows, 'status' ) );
		$this->assertSame( $codes, array_column( $GLOBALS['wpdb']->rows, 'code' ), 'Restored passes keep their codes.' );
		$this->assertNull( $GLOBALS['wpdb']->rows[0]['revoked_at'] );
		$this->assertNull( $GLOBALS['wpdb']->rows[0]['revoke_reason'] );
		$this->assertSame( array( $codes[0], $codes[1] ), $GLOBALS['ticket_emails'] );
		$this->assertSame( 'buyer@example.com', $GLOBALS['ticket_email_args'][0][0] );
		$this->assertStringContainsString( 'works again', $GLOBALS['ticket_email_args'][0][2] );

		// Replay: nothing left to restore, no second email.
		$this->assertSame( array( 'restored' => 0 ), $this->restore() );
		$this->assertCount( 2, $GLOBALS['ticket_emails'] );
	}
	public function test_restore_never_reverses_a_refund(): void {
		$this->service_context();
		$this->issue();
		$this->revoke( 'seller_refund' );
		$this->assertSame( array( 'restored' => 0 ), $this->restore() );
		$this->assertSame( array( 'revoked', 'revoked' ), array_column( $GLOBALS['wpdb']->rows, 'status' ) );
		$this->assertCount( 0, $GLOBALS['ticket_emails'] );
	}
	public function test_restore_after_check_in_dispute_leaves_the_check_in(): void {
		$this->service_context();
		$this->issue();
		$GLOBALS['wpdb']->rows[0]['status'] = 'redeemed';
		$this->revoke( 'dispute' );
		$this->assertSame( array( 'restored' => 0 ), $this->restore( '' ) );
		$this->assertSame( array( 'redeemed', 'active' ), array_column( $GLOBALS['wpdb']->rows, 'status' ) );
	}

	/** Offer settings for event 10 with two public types, a hidden one and codes. */
	private function tiered( array $extra = array() ): void {
		$GLOBALS['ticket_meta'][10]['_extrachill_ticket_offer'] = $extra + array(
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1000,
			'ticket_quantity'    => 0,
			'ticket_seller'      => array(
				'type' => 'venue',
				'id'   => 2,
			),
			'ticket_types'       => array(
				array(
					'id'          => 'early-bird',
					'name'        => 'Early bird',
					'price_minor' => 1000,
					'quantity'    => 1,
					'hidden'      => false,
				),
				array(
					'id'          => 'ga',
					'name'        => 'GA',
					'price_minor' => 1500,
					'quantity'    => 0,
					'hidden'      => false,
				),
				array(
					'id'          => 'industry',
					'name'        => 'Industry',
					'price_minor' => 500,
					'quantity'    => 0,
					'hidden'      => true,
				),
			),
			'ticket_codes'       => array(
				array(
					'code'             => 'FRIENDS',
					'percent_off'      => 20,
					'amount_off_minor' => 0,
					'max_uses'         => 5,
					'ticket_types'     => array(),
				),
				array(
					'code'             => 'FIVEOFF',
					'percent_off'      => 0,
					'amount_off_minor' => 500,
					'max_uses'         => 0,
					'ticket_types'     => array( 'ga' ),
				),
				array(
					'code'             => 'INDUSTRY',
					'percent_off'      => 0,
					'amount_off_minor' => 0,
					'max_uses'         => 0,
					'ticket_types'     => array( 'industry' ),
				),
			),
		);
	}

	public function test_legacy_offer_reads_as_one_default_type(): void {
		$offer = ( new TicketAbilities() )->offer( array( 'event' => 10 ) );
		$this->assertSame( array(
			array(
				'id'               => 'general',
				'name'             => 'General admission',
				'price_minor'      => 1500,
				'unit_price_minor' => 1500,
				'remaining'        => 3,
				'code_applies'     => false,
			),
		), $offer['ticket_types'] );
		$this->assertNull( $offer['code'] );
		$this->assertFalse( $offer['code_invalid'] );
	}

	public function test_offer_lists_public_types_and_hides_code_only_types(): void {
		$this->tiered();
		$offer = ( new TicketAbilities() )->offer( array( 'event' => 10 ) );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $offer['ticket_types'], 'id' ) );
		$this->assertSame( array( 1, 3 ), array_column( $offer['ticket_types'], 'remaining' ), 'A type cap is capped again by show capacity.' );
		$this->assertTrue( $offer['sale_open'] );
		$this->assertArrayNotHasKey( 'ticket_codes', $offer, 'The public offer never lists codes.' );
	}

	public function test_codes_discount_and_unlock(): void {
		$this->tiered();
		$offer = ( new TicketAbilities() )->offer( array(
			'event' => 10,
			'code'  => ' friends ',
		) );
		$this->assertSame( 'FRIENDS', $offer['code']['code'] );
		$this->assertSame( array( 800, 1200 ), array_column( $offer['ticket_types'], 'unit_price_minor' ), '20% off every public type.' );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => 10,
			'code'  => 'FIVEOFF',
		) );
		$this->assertSame( array( 1000, 1000 ), array_column( $offer['ticket_types'], 'unit_price_minor' ), '$5 off GA only.' );
		$this->assertSame( array( false, true ), array_column( $offer['ticket_types'], 'code_applies' ) );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => 10,
			'code'  => 'industry',
		) );
		$this->assertSame( array( 'early-bird', 'ga', 'industry' ), array_column( $offer['ticket_types'], 'id' ), 'An access code unlocks its hidden type.' );
		$this->assertSame( 500, $offer['ticket_types'][2]['unit_price_minor'] );

		$offer = ( new TicketAbilities() )->offer( array(
			'event' => 10,
			'code'  => 'NOPE',
		) );
		$this->assertTrue( $offer['code_invalid'] );
		$this->assertNull( $offer['code'] );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $offer['ticket_types'], 'id' ) );
	}

	public function test_type_sells_out_on_its_own_cap(): void {
		$this->tiered();
		$this->assertCount( 1, RsvpPassesTable::issue_tickets( 10, 1, 3, 0, 'Guest', 'k1', 'cs_1', 'pi_1', 'early-bird', 1 ) );
		$this->assertSame( 'early-bird', $GLOBALS['wpdb']->rows[0]['ticket_type'] );
		$this->assertNull( RsvpPassesTable::issue_tickets( 10, 1, 3, 0, 'Guest', 'k2', 'cs_2', 'pi_2', 'early-bird', 1 ), 'Early bird is gone.' );
		$offer = ( new TicketAbilities() )->offer( array( 'event' => 10 ) );
		$this->assertSame( array( 0, 2 ), array_column( $offer['ticket_types'], 'remaining' ) );
		$this->assertTrue( $offer['sale_open'], 'GA is still on sale.' );
		$this->assertSame( array( 'early-bird' => 1 ), RsvpPassesTable::paid_ticket_counts_by_type( 10 ) );
	}

	public function test_untyped_passes_count_as_the_default_type(): void {
		$this->issue( 1 );
		$this->assertSame( 'general', $GLOBALS['wpdb']->rows[0]['ticket_type'] );
		$GLOBALS['wpdb']->rows[0]['ticket_type'] = null;
		$this->assertSame( array( 'general' => 1 ), RsvpPassesTable::paid_ticket_counts_by_type( 10 ) );
	}

	public function test_issue_ability_records_the_paid_type(): void {
		$this->tiered();
		$this->service_context();
		$input = array(
			'event'             => 10,
			'quantity'          => 1,
			'name'              => 'Guest',
			'email'             => 'guest@example.com',
			'idempotency_key'   => 'cs_t',
			'order_reference'   => 'cs_t',
			'payment_reference' => 'pi_t',
			'ticket_type'       => 'early-bird',
		);
		$this->assertSame( 'issued', ( new TicketAbilities() )->issue( $input )['status'] );
		$this->assertSame( 'early-bird', $GLOBALS['wpdb']->rows[0]['ticket_type'] );
		$input['idempotency_key'] = 'cs_u';
		$input['order_reference'] = 'cs_u';
		$this->assertSame( 'sold_out', ( new TicketAbilities() )->issue( $input )['status'], 'The type cap holds at fulfilment.' );
	}

	public function test_types_validate_and_set_the_from_price(): void {
		$settings = TicketAbilities::validate_settings( 10, array(
			'ticket_types' => array(
				array(
					'name'        => 'VIP',
					'price_minor' => 4000,
				),
				array(
					'name'        => 'GA',
					'price_minor' => 2000,
					'quantity'    => 100,
				),
				array(
					'name'        => 'Comp-ish',
					'price_minor' => 100,
					'hidden'      => true,
				),
				array(
					'name'        => 'GA',
					'price_minor' => 2500,
				),
			),
		) );
		$this->assertSame( array( 'vip', 'ga', 'comp-ish', 'ga-2' ), array_column( $settings['ticket_types'], 'id' ) );
		$this->assertSame( 2000, $settings['ticket_price_minor'], 'The from price ignores hidden types.' );
		$this->assertSame( array(), $settings['ticket_codes'] );
		$this->assertSame( array(), $GLOBALS['shop_calls'], 'Already on sale: no Shop check.' );

		foreach ( array(
			array(
				array(
					'name'        => '',
					'price_minor' => 100,
				),
			),
			array(
				array(
					'name'        => 'Free',
					'price_minor' => 0,
				),
			),
			array(
				array(
					'id'          => 'a',
					'name'        => 'A',
					'price_minor' => 100,
				),
				array(
					'id'          => 'a',
					'name'        => 'B',
					'price_minor' => 100,
				),
			),
			array_fill( 0, 11, array(
				'name'        => 'X',
				'price_minor' => 100,
			) ),
		) as $types ) {
			$this->assertSame( 'invalid_ticket_types', TicketAbilities::validate_settings( 10, array( 'ticket_types' => $types ) )->get_error_code() );
		}
	}

	public function test_codes_validate_against_the_types(): void {
		$this->tiered();
		$settings = TicketAbilities::validate_settings( 10, array(
			'ticket_codes' => array(
				array(
					'code'        => 'half-off',
					'percent_off' => 50,
				),
				array(
					'code'         => 'VIPONLY',
					'ticket_types' => array( 'industry', 'industry' ),
				),
			),
		) );
		$this->assertSame( array( 'HALF-OFF', 'VIPONLY' ), array_column( $settings['ticket_codes'], 'code' ) );
		$this->assertSame( array( 'industry' ), $settings['ticket_codes'][1]['ticket_types'] );

		foreach ( array(
			array( array( 'code' => 'ab' ) ),
			array(
				array(
					'code'             => 'BOTH',
					'percent_off'      => 10,
					'amount_off_minor' => 100,
				),
			),
			array(
				array(
					'code'        => 'FREE',
					'percent_off' => 100,
				),
			),
			array( array( 'code' => 'DUP' ), array( 'code' => 'dup' ) ),
			array(
				array(
					'code'         => 'GHOST',
					'ticket_types' => array( 'nope' ),
				),
			),
		) as $codes ) {
			$this->assertSame( 'invalid_ticket_codes', TicketAbilities::validate_settings( 10, array( 'ticket_codes' => $codes ) )->get_error_code() );
		}
	}

	public function test_removing_a_type_a_code_names_is_refused(): void {
		$this->tiered();
		$error = TicketAbilities::validate_settings( 10, array(
			'ticket_types' => array(
				array(
					'id'          => 'early-bird',
					'name'        => 'Early bird',
					'price_minor' => 1000,
				),
			),
		) );
		$this->assertSame( 'invalid_ticket_codes', $error->get_error_code(), 'FIVEOFF must not widen to every type.' );
	}

	public function test_enabled_offer_needs_a_type_or_a_price(): void {
		$this->assertSame( 'invalid_ticket_offer', TicketAbilities::validate_settings( 10, array(
			'ticket_types'       => array(),
			'ticket_price_minor' => 0,
		) )->get_error_code() );
		$this->tiered( array( 'ticket_price_minor' => 0 ) );
		$this->assertTrue( TicketAbilities::validate_settings( 10, array( 'ticket_quantity' => 5 ) )['tickets_enabled'] );
	}

	public function test_zero_or_blank_prices_are_refused_in_plain_words(): void {
		// The ticket setup form posts a blank price as 0 (extrachill#2602).
		foreach ( array( 0, -100, null ) as $price ) {
			$error = TicketAbilities::validate_settings( 10, array(
				'ticket_types' => array(
					array(
						'name'        => 'GA',
						'price_minor' => $price,
					),
				),
			) );
			$this->assertSame( 'invalid_ticket_types', $error->get_error_code() );
			$this->assertSame( 'Give GA a price above zero. For free entry, use the guest list instead of tickets.', $error->get_error_message() );
		}
		$this->assertSame( 'Give each ticket type a name.', TicketAbilities::validate_settings( 10, array(
			'ticket_types' => array(
				array(
					'name'        => ' ',
					'price_minor' => 100,
				),
			),
		) )->get_error_message() );
		$this->assertStringContainsString( 'Add a ticket type with a price above zero', TicketAbilities::validate_settings( 10, array(
			'ticket_types'       => array(),
			'ticket_price_minor' => 0,
		) )->get_error_message() );
		$GLOBALS['ticket_meta'][10][ TicketAbilities::META_KEY ]['ticket_seller'] = array(
			'type' => 'venue',
			'id'   => 0,
		);
		$this->assertSame( 'Choose who sells the tickets before turning them on.', TicketAbilities::validate_settings( 10, array( 'ticket_quantity' => 5 ) )->get_error_message() );
	}

	public function test_public_settings_hide_codes_and_code_only_types(): void {
		$this->tiered();
		$public = TicketAbilities::public_settings( TicketAbilities::settings( 10 ) );
		$this->assertSame( array(), $public['ticket_codes'] );
		$this->assertSame( array( 'early-bird', 'ga' ), array_column( $public['ticket_types'], 'id' ) );
		$this->assertSame( 1000, $public['ticket_price_minor'] );
	}

	public function test_unit_price_rounds_and_never_goes_negative(): void {
		$type = array(
			'id'          => 'ga',
			'price_minor' => 999,
			'hidden'      => false,
		);
		$this->assertSame( 669, \ExtraChillEvents\Abilities\TicketTypes::unit_price( $type, array( 'percent_off' => 33 ) ) );
		$this->assertSame( 0, \ExtraChillEvents\Abilities\TicketTypes::unit_price( $type, array( 'amount_off_minor' => 5000 ) ) );
		$this->assertSame( 999, \ExtraChillEvents\Abilities\TicketTypes::unit_price( $type, null ) );
		$this->assertSame( 999, \ExtraChillEvents\Abilities\TicketTypes::unit_price( $type, array(
			'percent_off'  => 50,
			'ticket_types' => array( 'vip' ),
		) ), 'A code scoped elsewhere leaves the price.' );
	}
}
