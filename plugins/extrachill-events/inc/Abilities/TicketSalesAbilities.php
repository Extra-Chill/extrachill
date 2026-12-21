<?php
/**
 * Ticket sales for a seller: shows, orders and refund eligibility.
 *
 * Read side of the venue/promoter Tickets tab and the artist ticket sales
 * page (extrachill#2671). Events owns passes and ticket
 * settings; money and refunds stay with Shop (`extrachill/refund-ticket-order`).
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\RsvpPassesTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/CommerceSellerAbilities.php';
require_once __DIR__ . '/TicketAbilities.php';

/** Registers `extrachill/list-seller-ticket-sales` and `extrachill/cancel-show-ticket-sales`. */
class TicketSalesAbilities {

	/** Most ticketed events read for one seller. */
	const EVENT_LIMIT = 200;

	/** Latest cancellation attempt whose refund sweep has not been confirmed. */
	const REFUND_RETRY_META = '_extrachill_ticket_refunds_incomplete';

	/**
	 * Seller identity and finance-authority resolver.
	 *
	 * @var CommerceSellerAbilities
	 */
	private $sellers;

	/**
	 * Data Machine Events' event update path, fn( array $update ): array|\WP_Error.
	 *
	 * @var callable
	 */
	private $updater;

	/**
	 * Construct the ability registrar.
	 *
	 * @param CommerceSellerAbilities|null $sellers  Seller resolver.
	 * @param bool                         $register Hook registration (false in tests).
	 * @param callable|null                $updater  Event update path; defaults to Data Machine Events.
	 */
	public function __construct( ?CommerceSellerAbilities $sellers = null, bool $register = true, ?callable $updater = null ) {
		$this->sellers = $sellers ? $sellers : new CommerceSellerAbilities( null, false );
		$this->updater = $updater ?? array( self::class, 'data_machine_update' );
		if ( $register ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
		}
	}

	/** Register the read-only ability. */
	public function register(): void {
		$count = array( 'type' => 'integer' );
		wp_register_ability(
			'extrachill/list-seller-ticket-sales',
			array(
				'label'               => __( 'List Seller Ticket Sales', 'extrachill-events' ),
				'description'         => __( 'Ticketed shows and orders for a venue, promoter or artist seller, with refund eligibility. Requires finance authority on the seller.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'type' => array(
							'type' => 'string',
							'enum' => TicketAbilities::SELLER_TYPES,
						),
						'id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'type', 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'shop_manager_url' => array( 'type' => 'string' ),
						'events'           => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'event_id'           => $count,
									'title'              => array( 'type' => 'string' ),
									'url'                => array( 'type' => 'string' ),
									'manage_url'         => array( 'type' => 'string' ),
									// The show's door list, to check buyers in.
									'door_url'           => array( 'type' => 'string' ),
									'start'              => array( 'type' => 'string' ),
									'timing'             => array( 'type' => 'string' ),
									'tickets_enabled'    => array( 'type' => 'boolean' ),
									'refunds_incomplete' => array( 'type' => 'boolean' ),
									'price_minor'        => $count,
									'currency'           => array( 'type' => 'string' ),
									// Decimal places in the minor unit: 2 for cents, 0 for yen.
									'currency_exponent'  => $count,
									'quantity'           => $count,
									'sold'               => $count,
									'checked_in'         => $count,
									'refunded'           => $count,
									// Live (sold, not refunded) passes per ticket type.
									'ticket_types'       => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'id'       => array( 'type' => 'string' ),
												'name'     => array( 'type' => 'string' ),
												'price_minor' => $count,
												'quantity' => $count,
												'sold'     => $count,
											),
										),
									),
									'orders'             => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'order_reference' => array( 'type' => 'string' ),
												'name'     => array( 'type' => 'string' ),
												'quantity' => $count,
												'ticket_type' => array( 'type' => 'string' ),
												'checked_in' => $count,
												'bought_at' => array( 'type' => 'string' ),
												'status'   => array(
													'type' => 'string',
													'enum' => array( 'paid', 'checked_in', 'refunded' ),
												),
												'refundable' => array( 'type' => 'boolean' ),
											),
										),
									),
								),
							),
						),
					),
					'required'   => array( 'events' ),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'permission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'   => true,
						'idempotent' => true,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/cancel-show-ticket-sales',
			array(
				'label'               => __( 'Cancel Show Ticket Sales', 'extrachill-events' ),
				'description'         => __( 'Stop selling tickets for a show, mark it cancelled, and refund every order nobody has checked in on. Requires finance authority on the show\'s ticket seller.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'event_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'event_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'refunded'   => $count,
						'checked_in' => $count,
						'failed'     => $count,
					),
					'required'   => array( 'refunded', 'checked_in', 'failed' ),
				),
				'execute_callback'    => array( $this, 'cancel_show' ),
				'permission_callback' => array( $this, 'cancel_permission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => true,
						'destructive' => true,
					),
				),
			)
		);
	}

	/**
	 * Require finance authority on the show's ticket seller.
	 *
	 * @param array $input Ability input.
	 * @return true|\WP_Error
	 */
	public function cancel_permission( $input = array() ) {
		$event_id = (int) ( $input['event_id'] ?? 0 );
		if ( 'data_machine_events' !== get_post_type( $event_id ) ) {
			return new \WP_Error( 'event_not_found', __( 'The show could not be found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}
		return $this->permission( TicketAbilities::settings( $event_id )['ticket_seller'] );
	}

	/**
	 * Stop sales, mark the show cancelled, then have Shop refund every order
	 * nobody checked in on.
	 *
	 * Sales close first so nobody buys into a cancelled show while refunds
	 * run. The show's own event status then becomes EventCancelled, which the
	 * calendar, partner feed, Event JSON-LD and share card all read, and its
	 * save purges the cached pages. Shop owns the money and repeats its own
	 * seller and check-in checks for each order, so running this again only
	 * picks up what's left.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function cancel_show( array $input ) {
		$event_id = (int) $input['event_id'];
		$attempt  = wp_generate_uuid4();
		// Save this before closing sales so even a lost response leaves a retry control.
		if ( ! update_post_meta( $event_id, self::REFUND_RETRY_META, $attempt ) ) {
			return new \WP_Error( 'ticket_cancel_failed', __( 'Could not start cancellation. Try again shortly.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		// Keep a separate marker so ordinary offer edits cannot undo cancellation.
		if ( ! update_post_meta( $event_id, TicketAbilities::CANCELLED_META, '1' ) && ! get_post_meta( $event_id, TicketAbilities::CANCELLED_META, true ) ) {
			return new \WP_Error( 'ticket_cancel_failed', __( 'Could not cancel ticket sales. Try again shortly.', 'extrachill-events' ), array( 'status' => 500 ) );
		}
		$settings = TicketAbilities::settings( $event_id );
		if ( ! empty( $settings['tickets_enabled'] ) ) {
			$settings['tickets_enabled'] = false;
			update_post_meta( $event_id, TicketAbilities::META_KEY, $settings );
		}
		$status = $this->mark_cancelled( $event_id );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		if ( ! function_exists( 'ec_cross_site_rest_request_http' ) ) {
			return self::unconfirmed_refunds();
		}
		$result = ec_cross_site_rest_request_http(
			'shop',
			'POST',
			'/wp-abilities/v1/abilities/extrachill/refund-event-ticket-orders/run',
			array(
				'user_id' => get_current_user_id(),
				'body'    => array( 'input' => array( 'event_id' => $event_id ) ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return self::unconfirmed_refunds( (string) $result->get_error_code() );
		}
		$counts = array();
		foreach ( array( 'refunded', 'checked_in', 'failed' ) as $key ) {
			if ( ! is_array( $result ) || ! isset( $result[ $key ] ) || ! is_int( $result[ $key ] ) || $result[ $key ] < 0 ) {
				return self::unconfirmed_refunds();
			}
			$counts[ $key ] = $result[ $key ];
		}
		if ( 0 === $counts['failed'] ) {
			// An older sweep must not dismiss a newer attempt's warning.
			delete_post_meta( $event_id, self::REFUND_RETRY_META, $attempt );
		}
		return $counts;
	}

	/**
	 * Report an unconfirmed sweep without inventing a failed-order count.
	 *
	 * @param string $upstream_code Diagnostic error code from Shop, if available.
	 */
	private static function unconfirmed_refunds( string $upstream_code = '' ): \WP_Error {
		return new \WP_Error(
			'ticket_refunds_unconfirmed',
			__( 'Ticket sales are off, but we could not confirm the refunds. Use Retry remaining refunds to try again safely.', 'extrachill-events' ),
			array(
				'status'        => 503,
				'upstream_code' => $upstream_code,
			)
		);
	}

	/**
	 * Set the show's event status to EventCancelled through Data Machine Events.
	 *
	 * @param int $event_id Event post ID.
	 * @return true|\WP_Error
	 */
	private function mark_cancelled( int $event_id ) {
		$failed = new \WP_Error( 'event_cancel_status_failed', __( 'Sales are off, but the show could not be marked cancelled. Try again shortly.', 'extrachill-events' ), array( 'status' => 500 ) );
		$result = ( $this->updater )(
			array(
				'event'       => $event_id,
				'eventStatus' => 'EventCancelled',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $failed;
		}
		$status = (string) ( $result['results'][0]['status'] ?? '' );
		return in_array( $status, array( 'updated', 'no_change' ), true ) ? true : $failed;
	}

	/**
	 * Data Machine Events' single-event update: the same block rewrite,
	 * dates sync and save hooks (including page-cache purges) as any edit.
	 * Authorization already happened in cancel_permission().
	 *
	 * @param array $update One event update.
	 * @return array|\WP_Error
	 */
	public static function data_machine_update( array $update ) {
		if ( ! class_exists( '\\DataMachineEvents\\Abilities\\EventUpdateAbilities' ) ) {
			return new \WP_Error( 'event_update_unavailable', __( 'Event editing is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
		}
		return ( new \DataMachineEvents\Abilities\EventUpdateAbilities() )->executeUpdateEvent( $update );
	}

	/**
	 * Require finance authority on the seller.
	 *
	 * @param array $input Ability input.
	 * @return true|\WP_Error
	 */
	public function permission( $input = array() ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_forbidden', __( 'Log in to see ticket sales.', 'extrachill-events' ), array( 'status' => 401 ) );
		}
		$denied = new \WP_Error( 'cannot_manage_seller_finances', __( 'Only people who manage this seller\'s money can see ticket sales.', 'extrachill-events' ), array( 'status' => 403 ) );
		// Artist sellers are not venue or promoter terms; use the same rule Shop uses for their payouts.
		if ( 'artist' === ( $input['type'] ?? '' ) ) {
			return $this->can_manage_artist_seller( get_current_user_id(), (int) ( $input['id'] ?? 0 ) ) ? true : $denied;
		}
		$seller = $this->sellers->execute(
			array(
				'type' => (string) ( $input['type'] ?? '' ),
				'id'   => (int) ( $input['id'] ?? 0 ),
			)
		);
		if ( is_wp_error( $seller ) ) {
			return $seller;
		}
		return empty( $seller['can_manage_finances'] ) ? $denied : true;
	}

	/**
	 * Whether the user manages an artist seller's payouts.
	 *
	 * @param int $user_id   User ID.
	 * @param int $artist_id Artist profile ID.
	 * @return bool
	 */
	protected function can_manage_artist_seller( int $user_id, int $artist_id ): bool {
		return TicketAbilities::can_manage_artist_seller( $user_id, $artist_id );
	}

	/**
	 * List the seller's ticketed shows and orders.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute( array $input ): array {
		$seller = array(
			'type' => (string) $input['type'],
			'id'   => (int) $input['id'],
		);

		$events = array();
		foreach ( $this->ticketed_event_ids() as $event_id ) {
			$settings = TicketAbilities::settings( $event_id );
			if ( (string) ( $settings['ticket_seller']['type'] ?? '' ) === $seller['type'] && (int) ( $settings['ticket_seller']['id'] ?? 0 ) === $seller['id'] ) {
				$events[ $event_id ] = $settings;
			}
		}

		$rows_by_event = array();
		foreach ( RsvpPassesTable::ticket_rows_for_events( array_keys( $events ) ) as $row ) {
			$rows_by_event[ (int) $row['event_id'] ][] = $row;
		}

		$out = array();
		foreach ( $events as $event_id => $settings ) {
			$dates = function_exists( 'datamachine_get_event_dates' ) ? datamachine_get_event_dates( $event_id ) : null;
			$url   = (string) get_permalink( $event_id );
			$out[] = self::summarize_event(
				array(
					'event_id'   => $event_id,
					'title'      => html_entity_decode( (string) get_the_title( $event_id ), ENT_QUOTES ),
					'url'        => $url,
					// Ticket prices, types and codes have their own page off the guest list screens (extrachill#2231).
					'manage_url' => '' === $url ? '' : ( function_exists( 'extrachill_events_ticket_setup_url' ) ? extrachill_events_ticket_setup_url( $event_id ) : $url . '#ec-ticket-setup' ),
					// Sellers work their show's door (extrachill#2671).
					'door_url'   => function_exists( 'extrachill_events_guest_list_url' ) ? (string) extrachill_events_guest_list_url( $event_id ) : '',
					'start'      => $dates && ! empty( $dates->start_datetime ) ? (string) $dates->start_datetime : '',
					'timing'     => function_exists( 'datamachine_get_event_timing' ) ? datamachine_get_event_timing( $event_id ) : 'past',
				) + array( 'refunds_incomplete' => (bool) get_post_meta( $event_id, self::REFUND_RETRY_META, true ) ),
				$settings,
				$rows_by_event[ $event_id ] ?? array()
			);
		}

		// Payout status is a cross-site Shop call; the tab loads it separately so
		// the sales list never waits on it.
		return array(
			'events'           => self::sort_events( $out ),
			'shop_manager_url' => $this->shop_manager_url( $seller['type'], $seller['id'] ),
		);
	}

	/**
	 * The seller's Shop manager link, for setting up payouts.
	 *
	 * Artists aren't venue or promoter terms, so their link comes straight
	 * from Shop; permission() already checked their finance access.
	 *
	 * @param string $type Seller type.
	 * @param int    $id   Seller ID.
	 * @return string
	 */
	protected function shop_manager_url( string $type, int $id ): string {
		if ( 'artist' !== $type ) {
			return $this->sellers->shop_manager_url( $type, $id );
		}
		return function_exists( 'ec_get_shop_manager_url' )
			? (string) ec_get_shop_manager_url(
				array(
					'type' => 'artist',
					'id'   => $id,
				)
			)
			: '';
	}

	/**
	 * Published events that carry a ticket offer.
	 *
	 * @return int[]
	 */
	private function ticketed_event_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'data_machine_events',
					'post_status'    => 'publish',
					'meta_key'       => TicketAbilities::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- Few events carry a ticket offer.
					'fields'         => 'ids',
					'posts_per_page' => self::EVENT_LIMIT,
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Summarize one show from its settings and paid pass rows.
	 *
	 * Orders group passes by order reference. An order is refunded when every
	 * pass is revoked, checked in when any pass is redeemed (and then never
	 * refundable), and paid otherwise.
	 *
	 * @param array $event    Event fields.
	 * @param array $settings Ticket settings.
	 * @param array $rows     Paid pass rows for the event.
	 * @return array
	 */
	public static function summarize_event( array $event, array $settings, array $rows ): array {
		$orders = array();
		$counts = array(
			'sold'       => 0,
			'checked_in' => 0,
			'refunded'   => 0,
		);
		// Every type the show sells, then any a sold pass names that was since removed.
		$types = array();
		foreach ( TicketTypes::effective( $settings ) as $type ) {
			$types[ $type['id'] ] = array(
				'id'          => $type['id'],
				'name'        => $type['name'],
				'price_minor' => (int) $type['price_minor'],
				'quantity'    => (int) $type['quantity'],
				'sold'        => 0,
			);
		}
		foreach ( $rows as $row ) {
			$reference = (string) $row['order_reference'];
			$type_id   = RsvpPassesTable::ticket_type_of( $row );
			if ( ! isset( $types[ $type_id ] ) ) {
				$types[ $type_id ] = array(
					'id'          => $type_id,
					'name'        => $type_id,
					'price_minor' => 0,
					'quantity'    => 0,
					'sold'        => 0,
				);
			}
			if ( RsvpPassesTable::STATUS_REVOKED !== $row['status'] ) {
				++$types[ $type_id ]['sold'];
			}
			if ( ! isset( $orders[ $reference ] ) ) {
				$orders[ $reference ] = array(
					'order_reference' => $reference,
					'name'            => (string) ( $row['guest_name'] ?? '' ),
					'ticket_type'     => $types[ $type_id ]['name'],
					'quantity'        => 0,
					'checked_in'      => 0,
					'revoked'         => 0,
					'bought_at'       => (string) ( $row['issued_at'] ?? '' ),
				);
			}
			++$orders[ $reference ]['quantity'];
			if ( RsvpPassesTable::STATUS_REDEEMED === $row['status'] ) {
				++$orders[ $reference ]['checked_in'];
				++$counts['checked_in'];
				++$counts['sold'];
			} elseif ( RsvpPassesTable::STATUS_REVOKED === $row['status'] ) {
				++$orders[ $reference ]['revoked'];
				++$counts['refunded'];
			} else {
				++$counts['sold'];
			}
			if ( (string) ( $row['issued_at'] ?? '' ) < $orders[ $reference ]['bought_at'] ) {
				$orders[ $reference ]['bought_at'] = (string) $row['issued_at'];
			}
		}

		$order_list = array();
		foreach ( $orders as $order ) {
			if ( $order['checked_in'] > 0 ) {
				$status = 'checked_in';
			} elseif ( $order['revoked'] === $order['quantity'] ) {
				$status = 'refunded';
			} else {
				$status = 'paid';
			}
			unset( $order['revoked'] );
			$order['status']     = $status;
			$order['refundable'] = 'paid' === $status;
			$order_list[]        = $order;
		}

		return $event + array(
			'tickets_enabled'   => (bool) $settings['tickets_enabled'],
			'price_minor'       => (int) $settings['ticket_price_minor'],
			'currency'          => (string) $settings['ticket_currency'],
			'currency_exponent' => ec_currency_exponent( (string) $settings['ticket_currency'] ),
			'quantity'          => (int) $settings['ticket_quantity'],
		) + $counts + array(
			'ticket_types' => array_values( $types ),
			'orders'       => $order_list,
		);
	}

	/**
	 * Upcoming and ongoing shows first (soonest first), then past shows
	 * (most recent first). Undated shows last.
	 *
	 * @param array $events Event summaries.
	 * @return array
	 */
	public static function sort_events( array $events ): array {
		usort(
			$events,
			static function ( $a, $b ) {
				$rank = static fn( $e ) => '' === $e['start'] ? 2 : ( 'past' === $e['timing'] ? 1 : 0 );
				if ( $rank( $a ) !== $rank( $b ) ) {
					return $rank( $a ) <=> $rank( $b );
				}
				return 0 === $rank( $a ) ? strcmp( $a['start'], $b['start'] ) : strcmp( $b['start'], $a['start'] );
			}
		);
		return $events;
	}
}
