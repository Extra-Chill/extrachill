<?php
/**
 * Seller ticket sales (Tickets tab) tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Test doubles and WordPress stubs.

namespace {
	foreach ( array(
		'is_user_logged_in' => static fn() => ! empty( $GLOBALS['ts_logged_in'] ),
		'__'                => static fn( $text ) => $text,
		'get_post_type'     => static fn( $id ) => $GLOBALS['ts_post_types'][ $id ] ?? false,
		'get_post_meta'     => static fn( $id, $key, $single = false ) => $GLOBALS['ts_meta'][ $id ][ $key ] ?? '',
		'update_post_meta'  => static function ( $id, $key, $value ) { $GLOBALS['ts_meta'][ $id ][ $key ] = $value; return true; },
		'delete_post_meta'  => static function ( $id, $key, $value ) {
			if ( ( $GLOBALS['ts_meta'][ $id ][ $key ] ?? null ) === $value ) {
				unset( $GLOBALS['ts_meta'][ $id ][ $key ] );
			}
		},
		'wp_generate_uuid4' => static fn() => 'test-attempt',
		'get_current_user_id' => static fn() => 7,
		'ec_cross_site_rest_request_http' => static function ( ...$args ) { $GLOBALS['ts_shop_calls'][] = $args; return $GLOBALS['ts_shop_result']; },
	) as $name => $impl ) {
		if ( ! function_exists( $name ) ) {
			$GLOBALS['ts_impl'][ $name ] = $impl;
			eval( "function {$name}( ...\$a ) { return ( \$GLOBALS['ts_impl']['{$name}'] )( ...\$a ); }" );
		}
	}
}

namespace ExtraChillEvents\Tests\Unit\Abilities {
	use ExtraChillEvents\Abilities\CommerceSellerAbilities;
	use ExtraChillEvents\Abilities\TicketSalesAbilities;
	use PHPUnit\Framework\TestCase;

	require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/TicketSalesAbilities.php';

	/** Seller resolver double. */
	class FakeSellers extends CommerceSellerAbilities {
		public $result;
		public function __construct() {}
		public function execute( array $input ) {
			return $this->result;
		}
	}

	final class TicketSalesAbilitiesTest extends TestCase {
		private function pass( $reference, $status, $issued = '2026-11-08 12:00:00', $name = 'Ada' ) {
			return array(
				'event_id'        => 9,
				'order_reference' => $reference,
				'guest_name'      => $name,
				'status'          => $status,
				'issued_at'       => $issued,
			);
		}

		private function settings() {
			return array(
				'tickets_enabled'    => true,
				'ticket_price_minor' => 1500,
				'ticket_currency'    => 'usd',
				'ticket_quantity'    => 100,
			);
		}

		public function test_orders_group_passes_and_refund_stops_at_check_in() {
			$summary = TicketSalesAbilities::summarize_event(
				array( 'event_id' => 9 ),
				$this->settings(),
				array(
					$this->pass( 'cs_paid', 'active' ),
					$this->pass( 'cs_paid', 'active', '2026-11-08 11:00:00' ),
					$this->pass( 'cs_mixed', 'redeemed', '2026-11-08 13:00:00', 'Bo' ),
					$this->pass( 'cs_mixed', 'active', '2026-11-08 13:00:00', 'Bo' ),
					$this->pass( 'cs_gone', 'revoked', '2026-11-08 14:00:00', 'Cy' ),
				)
			);

			$this->assertSame( 4, $summary['sold'] );
			$this->assertSame( 1, $summary['checked_in'] );
			$this->assertSame( 1, $summary['refunded'] );
			$this->assertSame( 1500, $summary['price_minor'] );
			$this->assertSame( 100, $summary['quantity'] );

			$orders = array_column( $summary['orders'], null, 'order_reference' );
			$this->assertSame( 2, $orders['cs_paid']['quantity'] );
			$this->assertSame( '2026-11-08 11:00:00', $orders['cs_paid']['bought_at'] );
			$this->assertSame( 'paid', $orders['cs_paid']['status'] );
			$this->assertTrue( $orders['cs_paid']['refundable'] );
			$this->assertSame( 'checked_in', $orders['cs_mixed']['status'] );
			$this->assertFalse( $orders['cs_mixed']['refundable'] );
			$this->assertSame( 'refunded', $orders['cs_gone']['status'] );
			$this->assertFalse( $orders['cs_gone']['refundable'] );
			$this->assertArrayNotHasKey( 'revoked', $orders['cs_paid'] );
		}

		public function test_sales_break_down_by_ticket_type() {
			$settings                 = $this->settings();
			$settings['ticket_types'] = array(
				array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 1500, 'quantity' => 0, 'hidden' => false ),
				array( 'id' => 'vip', 'name' => 'VIP', 'price_minor' => 4000, 'quantity' => 20, 'hidden' => false ),
			);
			$vip                      = $this->pass( 'cs_vip', 'active' ) + array( 'ticket_type' => 'vip' );
			$summary                  = TicketSalesAbilities::summarize_event(
				array( 'event_id' => 9 ),
				$settings,
				array(
					$vip,
					array( 'status' => 'redeemed' ) + $vip,
					$this->pass( 'cs_ga', 'active' ) + array( 'ticket_type' => 'ga' ),
					$this->pass( 'cs_gone', 'revoked' ) + array( 'ticket_type' => 'ga' ),
					// Sold before ticket types existed.
					$this->pass( 'cs_old', 'active' ),
				)
			);

			$types = array_column( $summary['ticket_types'], null, 'id' );
			$this->assertSame( array( 'ga', 'vip', 'general' ), array_keys( $types ) );
			$this->assertSame( 1, $types['ga']['sold'], 'Refunded passes are not sold.' );
			$this->assertSame( 2, $types['vip']['sold'] );
			$this->assertSame( 20, $types['vip']['quantity'] );
			$this->assertSame( 1, $types['general']['sold'], 'A removed or legacy type still reports by ID.' );
			$orders = array_column( $summary['orders'], 'ticket_type', 'order_reference' );
			$this->assertSame( 'VIP', $orders['cs_vip'] );
			$this->assertSame( 'general', $orders['cs_old'] );
		}

		public function test_single_price_show_reports_one_type() {
			$summary = TicketSalesAbilities::summarize_event( array( 'event_id' => 9 ), $this->settings(), array( $this->pass( 'cs_paid', 'active' ) ) );
			$this->assertSame( array( array( 'id' => 'general', 'name' => 'General admission', 'price_minor' => 1500, 'quantity' => 0, 'sold' => 1 ) ), $summary['ticket_types'] );
			$this->assertSame( 'General admission', $summary['orders'][0]['ticket_type'] );
		}

		public function test_upcoming_shows_first_then_recent_past_then_undated() {
			$sorted = TicketSalesAbilities::sort_events(
				array(
					array( 'event_id' => 1, 'start' => '2026-10-01 20:00:00', 'timing' => 'past' ),
					array( 'event_id' => 2, 'start' => '', 'timing' => 'past' ),
					array( 'event_id' => 3, 'start' => '2026-12-01 20:00:00', 'timing' => 'upcoming' ),
					array( 'event_id' => 4, 'start' => '2026-11-10 20:00:00', 'timing' => 'ongoing' ),
					array( 'event_id' => 5, 'start' => '2026-10-20 20:00:00', 'timing' => 'past' ),
				)
			);
			$this->assertSame( array( 4, 3, 5, 1, 2 ), array_column( $sorted, 'event_id' ) );
		}

		public function test_permission_requires_login_and_finance_authority() {
			$sellers = new FakeSellers();
			$ability = new TicketSalesAbilities( $sellers, false );
			$input   = array( 'type' => 'venue', 'id' => 1524 );

			$GLOBALS['ts_logged_in'] = false;
			$this->assertSame( 401, $ability->permission( $input )->get_error_data()['status'] );

			$GLOBALS['ts_logged_in'] = true;
			$sellers->result         = array( 'can_manage_finances' => false );
			$this->assertSame( 'cannot_manage_seller_finances', $ability->permission( $input )->get_error_code() );

			$sellers->result = new \WP_Error( 'commerce_seller_not_found', 'Missing', array( 'status' => 404 ) );
			$this->assertSame( 'commerce_seller_not_found', $ability->permission( $input )->get_error_code() );

			$sellers->result = array( 'can_manage_finances' => true );
			$this->assertTrue( $ability->permission( $input ) );
		}
			private function cancel_setup( FakeSellers $sellers ) {
			$GLOBALS['ts_logged_in']   = true;
			$GLOBALS['ts_post_types']  = array( 9 => 'data_machine_events', 10 => 'post' );
			$GLOBALS['ts_meta']        = array( 9 => array( '_extrachill_ticket_offer' => $this->settings() + array( 'ticket_seller' => array( 'type' => 'venue', 'id' => 1524 ) ) ) );
			$GLOBALS['ts_shop_calls']  = array();
			$GLOBALS['ts_shop_result'] = array( 'refunded' => 3, 'checked_in' => 1, 'failed' => 0 );
			$GLOBALS['ts_updates']     = array();
			$GLOBALS['ts_update_result'] = array( 'results' => array( array( 'status' => 'updated' ) ) );
			$sellers->result           = array( 'can_manage_finances' => true );
			return new TicketSalesAbilities(
				$sellers,
				false,
				static function ( array $update ) {
					$GLOBALS['ts_updates'][] = array( 'update' => $update, 'shop_calls' => count( $GLOBALS['ts_shop_calls'] ) );
					return $GLOBALS['ts_update_result'];
				}
			);
		}

		public function test_artist_seller_uses_artist_payout_authority_not_the_venue_resolver() {
			$sellers         = new FakeSellers();
			$sellers->result = array( 'can_manage_finances' => true );
			$ability         = new class( $sellers, false ) extends TicketSalesAbilities {
				public $artists = array();
				protected function can_manage_artist_seller( int $user_id, int $artist_id ): bool {
					return in_array( $artist_id, $this->artists[ $user_id ] ?? array(), true );
				}
			};
			$GLOBALS['ts_logged_in']  = true;
			$GLOBALS['ts_post_types'] = array( 9 => 'data_machine_events' );
			$GLOBALS['ts_meta']       = array( 9 => array( '_extrachill_ticket_offer' => $this->settings() + array( 'ticket_seller' => array( 'type' => 'artist', 'id' => 21 ) ) ) );

			// The venue/promoter resolver saying yes must not grant an artist's money.
			$this->assertSame( 'cannot_manage_seller_finances', $ability->permission( array( 'type' => 'artist', 'id' => 21 ) )->get_error_code() );
			$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => 9 ) )->get_error_code() );

			$ability->artists = array( 7 => array( 22 ) );
			$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => 9 ) )->get_error_code() );

			$ability->artists = array( 7 => array( 21 ) );
			$this->assertTrue( $ability->permission( array( 'type' => 'artist', 'id' => 21 ) ) );
			$this->assertTrue( $ability->cancel_permission( array( 'event_id' => 9 ) ) );
		}

		public function test_artist_sales_link_payouts_to_the_artists_shop_manager() {
			$GLOBALS['ts_impl']['ec_get_shop_manager_url'] = static fn( $seller ) => 'https://shop.test/manage/?seller=' . $seller['type'] . ':' . $seller['id'];
			if ( ! function_exists( 'ec_get_shop_manager_url' ) ) {
				eval( "function ec_get_shop_manager_url( ...\$a ) { return ( \$GLOBALS['ts_impl']['ec_get_shop_manager_url'] )( ...\$a ); }" );
			}
			$sellers = new class() extends FakeSellers {
				public $asked = array();
				public function shop_manager_url( string $type, int $id ): string {
					$this->asked[] = array( $type, $id );
					return 'venue-link';
				}
			};
			$ability = new class( $sellers, false ) extends TicketSalesAbilities {
				public function link( string $type, int $id ): string {
					return $this->shop_manager_url( $type, $id );
				}
			};

			$this->assertSame( 'https://shop.test/manage/?seller=artist:21', $ability->link( 'artist', 21 ) );
			$this->assertSame( array(), $sellers->asked, 'Artists are not venue or promoter terms.' );
			$this->assertSame( 'venue-link', $ability->link( 'venue', 5 ) );
		}

		public function test_cancel_permission_checks_the_shows_seller() {
			$sellers = new FakeSellers();
			$ability = $this->cancel_setup( $sellers );
			$this->assertTrue( $ability->cancel_permission( array( 'event_id' => 9 ) ) );
			$this->assertSame( 'event_not_found', $ability->cancel_permission( array( 'event_id' => 10 ) )->get_error_code() );
			$sellers->result = array( 'can_manage_finances' => false );
			$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => 9 ) )->get_error_code() );
		}

		public function test_cancel_stops_sales_then_asks_shop_to_refund_as_the_user() {
			$ability = $this->cancel_setup( new FakeSellers() );
			$this->assertSame( array( 'refunded' => 3, 'checked_in' => 1, 'failed' => 0 ), $ability->cancel_show( array( 'event_id' => 9 ) ) );
			$this->assertFalse( $GLOBALS['ts_meta'][9]['_extrachill_ticket_offer']['tickets_enabled'] );
			$this->assertSame( 1500, $GLOBALS['ts_meta'][9]['_extrachill_ticket_offer']['ticket_price_minor'] );
			$this->assertSame( '1', $GLOBALS['ts_meta'][9]['_extrachill_ticket_sales_cancelled'] );
			list( $site, $method, $route, $args ) = $GLOBALS['ts_shop_calls'][0];
			$this->assertSame( array( 'shop', 'POST' ), array( $site, $method ) );
			$this->assertStringEndsWith( 'extrachill/refund-event-ticket-orders/run', $route );
			$this->assertSame( 7, $args['user_id'] );
			$this->assertSame( array( 'event_id' => 9 ), $args['body']['input'] );
		}

		public function test_cancel_marks_the_show_cancelled_before_refunds() {
			$ability = $this->cancel_setup( new FakeSellers() );
			$ability->cancel_show( array( 'event_id' => 9 ) );
			$this->assertSame(
				array(
					array(
						'update'     => array( 'event' => 9, 'eventStatus' => 'EventCancelled' ),
						'shop_calls' => 0,
					),
				),
				$GLOBALS['ts_updates']
			);
		}

		public function test_cancel_again_accepts_an_already_cancelled_status() {
			$ability                     = $this->cancel_setup( new FakeSellers() );
			$GLOBALS['ts_update_result'] = array( 'results' => array( array( 'status' => 'no_change' ) ) );
			$this->assertSame( array( 'refunded' => 3, 'checked_in' => 1, 'failed' => 0 ), $ability->cancel_show( array( 'event_id' => 9 ) ) );
		}

		public function test_cancel_reports_a_failed_status_write_and_keeps_sales_off() {
			foreach ( array( new \WP_Error( 'managed_event_update_unavailable', 'Down' ), array( 'results' => array( array( 'status' => 'failed' ) ) ) ) as $result ) {
				$ability                     = $this->cancel_setup( new FakeSellers() );
				$GLOBALS['ts_update_result'] = $result;
				$this->assertSame( 'event_cancel_status_failed', $ability->cancel_show( array( 'event_id' => 9 ) )->get_error_code() );
				$this->assertSame( '1', $GLOBALS['ts_meta'][9]['_extrachill_ticket_sales_cancelled'] );
				$this->assertFalse( $GLOBALS['ts_meta'][9]['_extrachill_ticket_offer']['tickets_enabled'] );
				$this->assertSame( array(), $GLOBALS['ts_shop_calls'], 'Refunds wait until the show is marked cancelled; a retry picks them up.' );
			}
		}

		public function test_cancel_keeps_retry_visible_until_shop_confirms_all_refunds() {
			$ability = $this->cancel_setup( new FakeSellers() );
			$input   = array( 'event_id' => 9 );
			foreach ( array( 'owner_runtime_unavailable' => new \WP_Error( 'owner_runtime_unavailable', 'Down' ), '' => array( 'refunded' => 0 ) ) as $upstream => $result ) {
				$GLOBALS['ts_shop_result'] = $result;
				$error                     = $ability->cancel_show( $input );
				$this->assertSame( 'ticket_refunds_unconfirmed', $error->get_error_code() );
				$this->assertSame( (string) $upstream, $error->get_error_data()['upstream_code'] );
				$this->assertSame( '1', $GLOBALS['ts_meta'][9]['_extrachill_ticket_sales_cancelled'] );
				$this->assertFalse( $GLOBALS['ts_meta'][9]['_extrachill_ticket_offer']['tickets_enabled'] );
				$this->assertArrayHasKey( TicketSalesAbilities::REFUND_RETRY_META, $GLOBALS['ts_meta'][9] );
			}

			$GLOBALS['ts_shop_result'] = array( 'refunded' => 2, 'checked_in' => 0, 'failed' => 1 );
			$this->assertSame( $GLOBALS['ts_shop_result'], $ability->cancel_show( $input ) );
			$this->assertArrayHasKey( TicketSalesAbilities::REFUND_RETRY_META, $GLOBALS['ts_meta'][9] );

			$GLOBALS['ts_shop_result'] = array( 'refunded' => 1, 'checked_in' => 0, 'failed' => 0 );
			$this->assertSame( $GLOBALS['ts_shop_result'], $ability->cancel_show( $input ) );
			$this->assertArrayNotHasKey( TicketSalesAbilities::REFUND_RETRY_META, $GLOBALS['ts_meta'][9] );
		}
	}
}
