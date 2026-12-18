<?php
/**
 * Paid ticket offers and service-only fulfillment.
 *
 * @package ExtraChillEvents
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\RsvpPassesTable;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/TicketTypes.php';

/**
 * Ticket offer settings plus the paid-pass abilities consumed by the Shop.
 */
class TicketAbilities {

	/** Post meta key holding the ticket offer. */
	const META_KEY       = '_extrachill_ticket_offer';
	const CANCELLED_META = '_extrachill_ticket_sales_cancelled';
	const SELLER_TYPES   = array( 'venue', 'promoter', 'artist' );
	/** Input flag confirming sales may stop while paid tickets are outstanding (extrachill#2613). */
	const STOP_SALES_FLAG = 'stop_sales_with_orders';

	/** Maximum number of events in one calendar ticket request. */
	public const CALENDAR_BATCH_SIZE = 30;

	/**
	 * Register on the Abilities API init hook.
	 */
	public function __construct() {
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	/**
	 * Ticket offer field schema, merged into the event perk settings.
	 *
	 * @return array
	 */
	public static function fields(): array {
		return array(
			'tickets_enabled'    => array( 'type' => 'boolean' ),
			'ticket_price_minor' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'ticket_currency'    => array(
				'type'    => 'string',
				'pattern' => '^[a-z]{3}$',
			),
			'ticket_quantity'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'ticket_seller'      => array(
				'type'                 => 'object',
				'properties'           => array(
					'type' => array(
						'type' => 'string',
						'enum' => self::SELLER_TYPES,
					),
					'id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'type', 'id' ),
				'additionalProperties' => false,
			),
			// Ticket types (tiers). Empty sells one type at ticket_price_minor.
			'ticket_types'       => TicketTypes::types_schema(),
			// Discount and access codes.
			'ticket_codes'       => TicketTypes::codes_schema(),
		);
	}

	/**
	 * Ticket fields a save accepts: the offer plus the one-time confirmation
	 * to stop sales while paid tickets are outstanding, which is never stored.
	 *
	 * @return array
	 */
	public static function input_fields(): array {
		return self::fields() + array(
			self::STOP_SALES_FLAG => array(
				'type'        => 'boolean',
				'description' => __( 'Confirm turning ticket sales off while paid tickets are outstanding. Those tickets stay valid and nobody is refunded; use extrachill/cancel-show-ticket-sales to cancel the show and refund buyers. Without it, that save is refused with ticket_sales_outstanding.', 'extrachill-events' ),
			),
		);
	}

	/**
	 * Ticket offer output schema: an event with no ticket seller reports null.
	 *
	 * The input schema stays strict (a chosen seller has a positive ID); only
	 * what abilities return may say "no seller".
	 *
	 * @return array
	 */
	public static function output_fields(): array {
		$fields                          = self::fields();
		$fields['ticket_seller']['type'] = array( 'object', 'null' );

		return $fields;
	}

	/**
	 * Shape stored ticket settings for ability output.
	 *
	 * Storage keeps the unconfigured seller as ID 0 for internal callers; the
	 * output contract reports it as null so it validates against output_fields().
	 *
	 * @param array $settings Ticket settings from settings() or validate_settings().
	 * @return array
	 */
	public static function output_settings( array $settings ): array {
		$seller = $settings['ticket_seller'] ?? null;
		$valid  = is_array( $seller )
			&& in_array( $seller['type'] ?? '', self::SELLER_TYPES, true )
			&& (int) ( $seller['id'] ?? 0 ) > 0;

		$settings['ticket_seller'] = $valid
			? array(
				'type' => (string) $seller['type'],
				'id'   => (int) $seller['id'],
			)
			: null;

		return $settings;
	}

	/**
	 * Ticket settings without what only the event's managers may see.
	 *
	 * Codes are secrets and code-only types are unlisted, so a public read
	 * gets neither.
	 *
	 * @param array $settings Ticket settings.
	 * @return array
	 */
	public static function public_settings( array $settings ): array {
		$settings['ticket_codes'] = array();
		$settings['ticket_types'] = array_values(
			array_filter( (array) ( $settings['ticket_types'] ?? array() ), static fn( $type ) => empty( $type['hidden'] ) )
		);
		return $settings;
	}

	/**
	 * Stored ticket offer with defaults applied.
	 *
	 * @param int $id Event post ID.
	 * @return array
	 */
	public static function settings( int $id ): array {
		$stored   = get_post_meta( $id, self::META_KEY, true );
		$defaults = array(
			'tickets_enabled'    => false,
			'ticket_price_minor' => 0,
			'ticket_currency'    => 'usd',
			'ticket_quantity'    => 0,
			'ticket_seller'      => array(
				'type' => 'venue',
				'id'   => 0,
			),
			'ticket_types'       => array(),
			'ticket_codes'       => array(),
		);

		return array_merge( $defaults, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Check the artist finance rule used by Shop, including its rollout.
	 *
	 * Selling as the artist, changing an artist-sold offer and reading its
	 * sales need finance access to the artist, not just membership: a bandmate
	 * without it can edit the show but not the money (extrachill#2672).
	 */
	public static function can_manage_artist_seller( int $user_id, int $artist_id ): bool {
		return $user_id > 0 && $artist_id > 0 && function_exists( 'ec_can_manage_artist_finances' )
			&& ( user_can( $user_id, 'manage_options' ) || ( function_exists( 'ec_feature_available' ) && ec_feature_available( 'shop', $user_id ) ) )
			&& ec_can_manage_artist_finances( $user_id, $artist_id );
	}

	/** Whether the actor's own published submission is eligible for artist-only ticket setup. */
	private static function is_artist_submitter( int $user_id, int $event_id ): bool {
		if ( $user_id < 1 || $event_id < 1 || ! function_exists( 'ec_get_artists_for_user' ) ) {
			return false;
		}

		$post = get_post( $event_id );
		if ( ! $post || 'data_machine_events' !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}
		// Both the author and the submission stamp must be the actor, so a
		// submission merged into an existing show never hands it over.
		$submitter = (int) get_post_meta( $event_id, '_datamachine_submitted_by', true );
		if ( $submitter !== $user_id || (int) $post->post_author !== $user_id ) {
			return false;
		}

		foreach ( ec_get_artists_for_user( $user_id ) as $id ) {
			if ( self::can_manage_artist_seller( $user_id, (int) $id ) ) {
				return true;
			}
		}
		return false;
	}

	/** List published artist profiles the actor may sell for. */
	public static function artist_sellers( int $user_id ): array {
		if ( $user_id < 1 || ! function_exists( 'ec_get_artists_for_user' ) || ! function_exists( 'ec_get_artist_identity' ) ) {
			return array();
		}

		$sellers = array();
		foreach ( ec_get_artists_for_user( $user_id, true ) as $id ) {
			$id = (int) $id;
			if ( self::can_manage_artist_seller( $user_id, $id ) ) {
				$artist = ec_get_artist_identity( array( 'profile_id' => $id ) );
				if ( is_array( $artist ) ) {
					$sellers[] = array(
						'type' => 'artist',
						'id'   => $id,
						'name' => $artist['name'],
					);
				}
			}
		}
		return $sellers;
	}

	/** Authorize the artist-only path for a ticket-only update, not guest list settings. */
	public static function is_artist_ticket_update( int $user_id, int $event_id, array $input ): bool {
		return 'artist' === ( $input['ticket_seller']['type'] ?? '' )
			&& ! array_diff_key( $input, array( 'event' => true ) + self::input_fields() )
			&& self::can_set_up_as_artist( $user_id, $event_id );
	}

	/** Check whether the artist-only setup path may use this show's existing offer. */
	public static function can_set_up_as_artist( int $user_id, int $event_id ): bool {
		if ( ! self::is_artist_submitter( $user_id, $event_id ) ) {
			return false;
		}

		$seller = self::settings( $event_id )['ticket_seller'];
		return empty( $seller['id'] ) || ( 'artist' === ( $seller['type'] ?? '' ) && self::can_manage_artist_seller( $user_id, (int) $seller['id'] ) );
	}

	/**
	 * Validate before any perk writes, including finance authority on seller changes.
	 *
	 * @param int   $id    Event post ID.
	 * @param array $input Submitted settings.
	 * @return array|\WP_Error Merged settings or an error.
	 */
	public static function validate_settings( int $id, array $input ) {
		if ( ! empty( $input['tickets_enabled'] ) && self::is_cancelled( $id ) ) {
			return new \WP_Error( 'ticket_show_cancelled', 'Ticket sales cannot reopen for a cancelled show.', array( 'status' => 409 ) );
		}

		$current  = self::settings( $id );
		$settings = array_merge( $current, array_intersect_key( $input, self::fields() ) );

		$actor         = get_current_user_id();
		$old_seller    = $current['ticket_seller'];
		$next_seller   = $settings['ticket_seller'];
		$finance_error = new \WP_Error( 'ticket_seller_forbidden', __( 'You can only manage tickets for a seller whose payouts you manage.', 'extrachill-events' ), array( 'status' => 403 ) );

		// Don't let a venue or another artist take over (or change prices on)
		// an artist's existing offer without authority over that seller.
		if ( array_intersect_key( $input, self::fields() ) && 'artist' === ( $old_seller['type'] ?? '' ) && ! self::can_manage_artist_seller( $actor, (int) ( $old_seller['id'] ?? 0 ) ) ) {
			return $finance_error;
		}

		if ( isset( $input['ticket_seller'] ) ) {
			$manages_event = extrachill_events_user_can_manage_event( $actor, $id );
			if ( ! $manages_event && ! self::is_artist_ticket_update( $actor, $id, $input ) ) {
				return new \WP_Error( 'ticket_seller_forbidden', __( 'You cannot set up tickets for this show.', 'extrachill-events' ), array( 'status' => 403 ) );
			}

			if ( 'artist' === $next_seller['type'] ) {
				if ( ! self::can_manage_artist_seller( $actor, (int) $next_seller['id'] ) ) {
					return $finance_error;
				}
			} else {
				$seller = ( new CommerceSellerAbilities( null, false ) )->execute( $next_seller );
				if ( is_wp_error( $seller ) ) {
					return $seller;
				}
				if ( empty( $seller['can_manage_finances'] ) ) {
					return $finance_error;
				}
			}
		}

		if ( array_key_exists( 'ticket_types', $input ) ) {
			$types = TicketTypes::validate_types( $input['ticket_types'] );
			if ( is_wp_error( $types ) ) {
				return $types;
			}
			$settings['ticket_types'] = $types;
		}
		// With types, the single price follows the cheapest public type, so
		// "from" prices and the structured-data offer stay right.
		if ( $settings['ticket_types'] ) {
			$public = array_filter( $settings['ticket_types'], static fn( $type ) => empty( $type['hidden'] ) );
			$prices = array_map( 'intval', array_column( $public ? $public : $settings['ticket_types'], 'price_minor' ) );
			if ( $prices ) {
				$settings['ticket_price_minor'] = min( $prices );
			}
		}
		// Codes are checked again whenever types change: a code must never
		// widen to every type because the one it named was removed.
		if ( array_key_exists( 'ticket_codes', $input ) || array_key_exists( 'ticket_types', $input ) ) {
			$codes = TicketTypes::validate_codes( $settings['ticket_codes'], TicketTypes::effective( $settings ) );
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			$settings['ticket_codes'] = $codes;
		}

		if ( $settings['ticket_price_minor'] < 0 || $settings['ticket_quantity'] < 0 ) {
			return new \WP_Error( 'invalid_ticket_offer', 'Ticket prices and totals can’t be below zero.', array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/^[a-z]{3}$/', (string) $settings['ticket_currency'] ) ) {
			return new \WP_Error( 'invalid_ticket_offer', 'The ticket currency must be a three-letter code, like usd.', array( 'status' => 400 ) );
		}
		// Turning sales on needs something to sell and someone to pay
		// (extrachill#2602): say which one is missing.
		if ( $settings['tickets_enabled'] && ! TicketTypes::effective( $settings ) ) {
			return new \WP_Error( 'invalid_ticket_offer', 'Add a ticket type with a price above zero before turning tickets on. For free entry, use the guest list instead of tickets.', array( 'status' => 400 ) );
		}
		if ( $settings['tickets_enabled'] && empty( $settings['ticket_seller']['id'] ) ) {
			return new \WP_Error( 'invalid_ticket_offer', 'Choose who sells the tickets before turning them on.', array( 'status' => 400 ) );
		}

		// Turning sales off never touches paid tickets: they stay valid and
		// nobody is refunded. Say so before it happens, and only stop sales
		// once the seller confirms (extrachill#2613). Cancelling the show and
		// refunding buyers is a separate action (cancel-show-ticket-sales).
		if ( ! empty( $current['tickets_enabled'] ) && empty( $settings['tickets_enabled'] ) && empty( $input[ self::STOP_SALES_FLAG ] ) ) {
			$paid = RsvpPassesTable::paid_ticket_count( $id );
			if ( $paid > 0 ) {
				return new \WP_Error(
					'ticket_sales_outstanding',
					sprintf(
						/* translators: %d: paid tickets for the show. */
						_n(
							'This show has %d paid ticket. Turning sales off keeps it valid and refunds nobody; it only stops new sales. If the show is cancelled, cancel it and refund buyers from your ticket sales instead. To only stop sales, confirm and save again.',
							'This show has %d paid tickets. Turning sales off keeps them valid and refunds nobody; it only stops new sales. If the show is cancelled, cancel it and refund buyers from your ticket sales instead. To only stop sales, confirm and save again.',
							$paid,
							'extrachill-events'
						),
						$paid
					),
					array(
						'status'       => 409,
						'paid_tickets' => $paid,
					)
				);
			}
		}

		// Only turning sales on, or moving them to another seller, asks Shop.
		// Unrelated saves on a show that is already on sale stay local.
		$seller_key = static function ( array $seller ): string {
			return (string) ( $seller['type'] ?? '' ) . ':' . (int) ( $seller['id'] ?? 0 );
		};
		$opening    = $settings['tickets_enabled']
			&& ( ! $current['tickets_enabled'] || $seller_key( $current['ticket_seller'] ) !== $seller_key( $settings['ticket_seller'] ) );
		if ( $opening ) {
			$ready = self::seller_can_receive_payments( $settings['ticket_seller'] );
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
		}

		return $settings;
	}

	/**
	 * Ask Shop, which owns Stripe Connect, whether a seller can take payments.
	 *
	 * Runs the Shop-owned `extrachill/shop-stripe-status` ability through its
	 * run path, so it executes in the Shop runtime: the ability is registered
	 * only where extrachill-shop is active, never in an Events request.
	 *
	 * Runs as the current user, who already holds finance authority for the
	 * seller. An unknown status refuses: tickets never open on a guess.
	 *
	 * @param array $seller Seller reference with type and id.
	 * @return true|\WP_Error
	 */
	public static function seller_can_receive_payments( array $seller ) {
		$unknown = new \WP_Error( 'ticket_seller_payments_unknown', 'Could not confirm the seller\'s payment setup. Try again in a moment.', array( 'status' => 503 ) );
		if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
			return $unknown;
		}

		// The ability is annotated readonly, so core's run route takes GET with
		// the input in the query string.
		$status = ec_cross_site_rest_request(
			'shop',
			'GET',
			'/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run',
			array(
				'user_id' => get_current_user_id(),
				'query'   => array(
					'input' => array(
						'seller' => array(
							'type' => (string) ( $seller['type'] ?? '' ),
							'id'   => (int) ( $seller['id'] ?? 0 ),
						),
					),
				),
			)
		);
		if ( is_wp_error( $status ) || ! is_array( $status ) || ! isset( $status['can_receive_payments'] ) ) {
			return $unknown;
		}
		if ( true !== $status['can_receive_payments'] ) {
			return new \WP_Error( 'ticket_seller_payments_unavailable', 'This seller has to finish payment setup before tickets can go on sale.', array( 'status' => 409 ) );
		}

		return true;
	}

	/**
	 * Register the ticket abilities.
	 */
	public function register(): void {
		$reference = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 191,
		);
		$event     = array( 'event' => array( 'type' => array( 'string', 'integer' ) ) );
		$type_id   = array(
			'type'    => 'string',
			'pattern' => TicketTypes::TYPE_ID_PATTERN,
		);

		$this->register_ability(
			'get-event-ticket-offer',
			'offer',
			$event + array(
				// A discount or access code the buyer entered. Unlocks hidden types and prices them.
				'code' => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
			),
			array( 'event' ),
			$this->offer_output(),
			true
		);

		$this->register_ability(
			'get-calendar-ticket-offers',
			'calendar_offers',
			array(
				'events' => array(
					'type'     => 'array',
					'maxItems' => self::CALENDAR_BATCH_SIZE,
					'items'    => array(
						'type'      => array( 'string', 'integer' ),
						'minLength' => 1,
						'maxLength' => 200,
						'minimum'   => 1,
					),
				),
			),
			array( 'events' ),
			array(
				'offers' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'url'   => array( 'type' => 'string' ),
							'state' => array(
								'type' => 'string',
								'enum' => array( 'open', 'sold_out', 'cancelled' ),
							),
							'label' => array( 'type' => 'string' ),
						),
					),
				),
			),
			true
		);

		$this->register_ability(
			'get-event-ticket-seller',
			'order_seller',
			array(
				'event' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			array( 'event' ),
			array( 'seller' => self::output_fields()['ticket_seller'] ),
			false
		);

		$this->register_ability(
			'issue-ticket-passes',
			'issue',
			$event + array(
				'quantity'           => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 10,
				),
				'name'               => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 100,
				),
				'email'              => array(
					'type'   => 'string',
					'format' => 'email',
				),
				'idempotency_key'    => $reference,
				'order_reference'    => $reference,
				'payment_reference'  => $reference,
				'buyer_user_id'      => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'venue_show_updates' => array( 'type' => 'boolean' ),
				'seller'             => self::fields()['ticket_seller'],
				// The type the buyer paid for. Omitted means the default type.
				'ticket_type'        => $type_id,
			),
			array( 'event', 'quantity', 'name', 'email', 'idempotency_key', 'order_reference', 'payment_reference' ),
			array(
				'status'        => array(
					'type' => 'string',
					'enum' => array( 'issued', 'sold_out', 'show_unavailable' ),
				),
				'passes'        => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'code' => array( 'type' => 'string' ),
							'url'  => array( 'type' => 'string' ),
						),
						'required'   => array( 'code', 'url' ),
					),
				),
				// Pass emails that could not be queued on this call. Shop
				// retries them with resend-ticket-pass-emails.
				'emails_failed' => array( 'type' => 'integer' ),
			),
			false
		);

		$this->register_ability(
			'resend-ticket-pass-emails',
			'resend',
			array(
				'order_reference' => $reference,
				'email'           => array(
					'type'   => 'string',
					'format' => 'email',
				),
			),
			array( 'order_reference', 'email' ),
			array(
				'emailed' => array( 'type' => 'integer' ),
				'failed'  => array( 'type' => 'integer' ),
			),
			false
		);

		$this->register_ability(
			'email-recovered-ticket-passes',
			'email_recovered_passes',
			array(
				'order_references' => array(
					'type'     => 'array',
					'items'    => $reference,
					'minItems' => 1,
				),
				'email'            => array(
					'type'   => 'string',
					'format' => 'email',
				),
			),
			array( 'order_references', 'email' ),
			array( 'queued' => array( 'type' => 'boolean' ) ),
			false
		);

		$this->register_ability(
			'get-ticket-order-status',
			'order_status',
			array( 'order_reference' => $reference ),
			array( 'order_reference' ),
			array(
				'event_id'     => array( 'type' => 'integer' ),
				'passes'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'code'   => array( 'type' => 'string' ),
							'status' => array(
								'type' => 'string',
								'enum' => array( 'active', 'redeemed', 'revoked' ),
							),
							// The buyer's pass link, shown in Shop's My Account > Tickets.
							'url'    => array( 'type' => 'string' ),
						),
						'required'   => array( 'code', 'status' ),
					),
				),
				'any_redeemed' => array( 'type' => 'boolean' ),
				'refundable'   => array( 'type' => 'boolean' ),
			),
			false
		);

		$this->register_ability(
			'revoke-ticket-passes',
			'revoke',
			array(
				'order_reference' => $reference,
				'reason'          => $reference,
			),
			array( 'order_reference', 'reason' ),
			array( 'revoked' => array( 'type' => 'integer' ) ),
			false
		);

		$this->register_ability(
			'restore-ticket-passes',
			'restore',
			array(
				'order_reference' => $reference,
				// Only a won dispute reverses a revocation today.
				'reason'          => array(
					'type' => 'string',
					'enum' => array( 'dispute' ),
				),
				'email'           => array(
					'type'   => 'string',
					'format' => 'email',
				),
			),
			array( 'order_reference', 'reason' ),
			array( 'restored' => array( 'type' => 'integer' ) ),
			false
		);

		$text = array(
			'type'      => 'string',
			'maxLength' => 300,
		);
		$this->register_ability(
			'notify-commerce-seller',
			'notify_seller',
			array(
				'seller'    => array(
					'type'                 => 'object',
					'properties'           => array(
						'type' => array(
							'type' => 'string',
							'enum' => array( 'venue', 'promoter' ),
						),
						'id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'type', 'id' ),
					'additionalProperties' => false,
				),
				'subject'   => $text,
				'preheader' => $text,
				'body_html' => array(
					'type'      => 'string',
					'maxLength' => 50000,
				),
				'cta_url'   => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'cta_label' => $text,
			),
			array( 'seller', 'subject', 'body_html' ),
			array( 'sent' => array( 'type' => 'integer' ) ),
			false
		);
	}

	/**
	 * Output schema for the public ticket offer.
	 *
	 * @return array
	 */
	private function offer_output(): array {
		$seller = self::fields()['ticket_seller'];
		// An unconfigured offer has seller ID zero, not a selectable seller.
		$seller['properties']['id']['minimum'] = 0;

		return array(
			'event_id'     => array( 'type' => 'integer' ),
			'title'        => array( 'type' => 'string' ),
			'url'          => array( 'type' => 'string' ),
			'enabled'      => array( 'type' => 'boolean' ),
			'cancelled'    => array( 'type' => 'boolean' ),
			'price_minor'  => array( 'type' => 'integer' ),
			'currency'     => array( 'type' => 'string' ),
			'remaining'    => array( 'type' => array( 'integer', 'null' ) ),
			'sale_open'    => array( 'type' => 'boolean' ),
			'seller'       => $seller,
			// Types the buyer can pick: public ones plus any the code unlocks.
			'ticket_types' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'id'               => array( 'type' => 'string' ),
						'name'             => array( 'type' => 'string' ),
						'price_minor'      => array( 'type' => 'integer' ),
						// Price with the entered code applied.
						'unit_price_minor' => array( 'type' => 'integer' ),
						'remaining'        => array( 'type' => array( 'integer', 'null' ) ),
						'code_applies'     => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'id', 'name', 'price_minor', 'unit_price_minor', 'remaining', 'code_applies' ),
				),
			),
			// The entered code, or null when none was entered or it did not match.
			// Never lists the show's other codes.
			'code'         => array(
				'type'       => array( 'object', 'null' ),
				'properties' => array(
					'code'             => array( 'type' => 'string' ),
					'percent_off'      => array( 'type' => 'integer' ),
					'amount_off_minor' => array( 'type' => 'integer' ),
					'max_uses'         => array( 'type' => 'integer' ),
					'ticket_types'     => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'code_invalid' => array( 'type' => 'boolean' ),
		);
	}

	/**
	 * Register one ticket ability.
	 *
	 * @param string $name     Ability name without namespace.
	 * @param string $callback Method on this class.
	 * @param array  $input    Input properties.
	 * @param array  $required Required input keys.
	 * @param array  $output   Output properties.
	 * @param bool   $is_public Whether anyone may execute it.
	 */
	private function register_ability( string $name, string $callback, array $input, array $required, array $output, bool $is_public ): void {
		// abilities-docs: extrachill/get-calendar-ticket-offers.
		// abilities-docs: extrachill/get-event-ticket-offer, extrachill/issue-ticket-passes, extrachill/get-ticket-order-status.
		// abilities-docs: extrachill/revoke-ticket-passes, extrachill/restore-ticket-passes, extrachill/notify-commerce-seller.
		// abilities-docs: extrachill/resend-ticket-pass-emails, extrachill/get-event-ticket-seller, extrachill/email-recovered-ticket-passes.
		$service_annotations = function_exists( 'ec_ticket_service_annotations' ) ? ec_ticket_service_annotations() : array();
		if ( ! $is_public && ! isset( $service_annotations[ $name ] ) ) {
			return;
		}

		wp_register_ability(
			'extrachill/' . $name,
			array(
				'label'               => $name,
				'description'         => $name,
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $input,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => $output,
					'required'   => array_keys( $output ),
				),
				'execute_callback'    => array( $this, $callback ),
				'permission_callback' => $is_public ? '__return_true' : array( $this, 'authorize' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => $is_public ? array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					) : $service_annotations[ $name ],
				),
			)
		);
	}

	/**
	 * Require the verified ticket service authority.
	 *
	 * @return true|\WP_Error
	 */
	public function authorize() {
		if ( extrachill_events_ticket_has_service_authority() ) {
			return true;
		}

		return new \WP_Error( 'ticket_service_required', 'Verified ticket service authority is required.', array( 'status' => 403 ) );
	}

	/**
	 * Resolve an event by ID or slug, independent of publication status.
	 *
	 * @param mixed $reference Event ID or slug.
	 * @return \WP_Post|null
	 */
	private function resolve( $reference ) {
		$post = is_numeric( $reference )
			? ( (int) $reference > 0 ? get_post( (int) $reference ) : null )
			: get_page_by_path( (string) $reference, OBJECT, 'data_machine_events' );

		if ( $post && 'data_machine_events' === $post->post_type ) {
			return $post;
		}

		return null;
	}

	/**
	 * Whether ticket sales are cancelled by the seller or the event details.
	 *
	 * @param int           $event_id Event post ID.
	 * @param \WP_Post|null $post     Resolved event, if already loaded.
	 * @return bool
	 */
	private static function is_cancelled( int $event_id, $post = null ): bool {
		if ( get_post_meta( $event_id, self::CANCELLED_META, true ) ) {
			return true;
		}

		$post = $post ?? get_post( $event_id );
		$data = $post && function_exists( 'data_machine_events_parse_event_data' ) ? data_machine_events_parse_event_data( $post ) : null;

		return 'EventCancelled' === basename( trim( (string) ( $data['eventStatus'] ?? '' ) ) );
	}

	/**
	 * Public ticket offer for an event.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function offer( array $input ) {
		$post = $this->resolve( $input['event'] ?? '' );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new \WP_Error( 'event_not_found', 'Event not found.', array( 'status' => 404 ) );
		}

		$settings  = self::settings( $post->ID );
		$cancelled = self::is_cancelled( (int) $post->ID, $post );
		$enabled   = $settings['tickets_enabled'] && ! $cancelled;
		$capacity  = extrachill_events_get_perk_capacity( $post->ID );
		$remaining = $capacity > 0 ? max( 0, $capacity - RsvpPassesTable::count_for_event( $post->ID )['claimed'] ) : null;

		if ( $settings['ticket_quantity'] > 0 ) {
			$ticket_remaining = max( 0, $settings['ticket_quantity'] - RsvpPassesTable::paid_ticket_count( $post->ID ) );
			$remaining        = null === $remaining ? $ticket_remaining : min( $remaining, $ticket_remaining );
		}

		// Event dates live in the Data Machine Events dates table, not post meta.
		// Sales stay open through an ongoing show for walk-ups.
		$not_over = function_exists( 'datamachine_get_event_timing' ) && 'past' !== datamachine_get_event_timing( (int) $post->ID );

		$entered = TicketTypes::normalize_code( $input['code'] ?? '' );
		$code    = TicketTypes::find_code( $settings, $entered );
		$types   = self::offer_types( $post->ID, $settings, $code, null === $remaining ? null : (int) $remaining );
		$buyable = array_filter( $types, static fn( $type ) => null === $type['remaining'] || $type['remaining'] > 0 );

		return array(
			'event_id'     => (int) $post->ID,
			'title'        => $post->post_title,
			'url'          => get_permalink( $post->ID ),
			'enabled'      => $enabled,
			'cancelled'    => $cancelled,
			'price_minor'  => (int) $settings['ticket_price_minor'],
			'currency'     => $settings['ticket_currency'],
			'remaining'    => $remaining,
			'sale_open'    => $enabled && $not_over && ( null === $remaining || $remaining > 0 ) && ! empty( $buyable ),
			'seller'       => $settings['ticket_seller'],
			'ticket_types' => $types,
			'code'         => $code,
			'code_invalid' => '' !== $entered && null === $code,
		);
	}

	/**
	 * Read current, public ticket summaries for a bounded batch of calendar cards.
	 * No code-only types, seller details or advisory checkout holds are returned.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function calendar_offers( array $input ): array {
		$offers = array();
		foreach ( array_unique( array_slice( $input['events'], 0, self::CALENDAR_BATCH_SIZE ), SORT_REGULAR ) as $reference ) {
			$post = $this->resolve( $reference );
			if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
				continue;
			}
			$id = (int) $post->ID;
			if ( isset( $offers[ $id ] ) ) {
				continue;
			}
			// Past shows carry no listing offer, whatever their ticket state.
			if ( ! function_exists( 'datamachine_get_event_timing' ) || 'past' === datamachine_get_event_timing( $id ) ) {
				continue;
			}
			$tickets_enabled = self::settings( $id )['tickets_enabled'];
			// Seller-cancelled sales, or an imported EventCancelled status on a ticketed show.
			if ( get_post_meta( $id, self::CANCELLED_META, true ) || ( $tickets_enabled && self::is_cancelled( $id, $post ) ) ) {
				$offers[ $id ] = array(
					'url'   => get_permalink( $id ),
					'state' => 'cancelled',
					'label' => __( 'Cancelled', 'extrachill-events' ),
				);
				continue;
			}
			if ( ! $tickets_enabled ) {
				continue;
			}
			$offer = $this->offer( array( 'event' => $id ) );
			if ( ! is_array( $offer ) || ! $offer['enabled'] ) {
				continue;
			}
			$types     = $offer['ticket_types'];
			$available = array_filter( $types, static fn( $type ) => 0 !== $type['remaining'] );
			$prices    = array_column( $available, 'unit_price_minor' );
			if ( $offer['sale_open'] && $prices ) {
				$price = TicketTypes::format_price( min( $prices ), $offer['currency'] );
				$label = min( $prices ) !== max( $prices )
					/* translators: %s: lowest available ticket price. */
					? sprintf( __( 'Buy tickets from %s', 'extrachill-events' ), $price )
					/* translators: %s: ticket price. */
					: sprintf( __( 'Buy tickets — %s', 'extrachill-events' ), $price );
				$offers[ $id ] = array(
					'url'   => $offer['url'],
					'state' => 'open',
					'label' => $label,
				);
			} elseif ( $types ) {
				$offers[ $id ] = array(
					'url'   => $offer['url'],
					'state' => 'sold_out',
					'label' => __( 'Sold out', 'extrachill-events' ),
				);
			}
		}
		return array( 'offers' => array_values( $offers ) );
	}

	/**
	 * Buyer-facing types with their own remaining counts.
	 *
	 * A type's remaining is the smaller of its own quantity left and the
	 * show's remaining. Null means neither is capped.
	 *
	 * @param int        $event_id  Event post ID.
	 * @param array      $settings  Ticket settings.
	 * @param array|null $code      Matched code, or null.
	 * @param int|null   $remaining Show-wide remaining.
	 * @return array[]
	 */
	private static function offer_types( int $event_id, array $settings, ?array $code, ?int $remaining ): array {
		$visible = TicketTypes::visible( $settings, $code );
		$sold    = array_filter( array_column( $visible, 'quantity' ) ) ? RsvpPassesTable::paid_ticket_counts_by_type( $event_id ) : array();
		$out     = array();
		foreach ( $visible as $type ) {
			$left = null;
			if ( $type['quantity'] > 0 ) {
				$left = max( 0, $type['quantity'] - (int) ( $sold[ $type['id'] ] ?? 0 ) );
			}
			if ( null !== $remaining ) {
				$left = null === $left ? $remaining : min( $left, $remaining );
			}
			$out[] = array(
				'id'               => $type['id'],
				'name'             => $type['name'],
				'price_minor'      => (int) $type['price_minor'],
				'unit_price_minor' => TicketTypes::unit_price( $type, $code ),
				'remaining'        => $left,
				'code_applies'     => $code ? TicketTypes::code_applies( $code, $type ) : false,
			);
		}
		return $out;
	}

	/**
	 * Read only the seller reference for Shop's refund and report authorization.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function order_seller( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$post = $this->resolve( (int) ( $input['event'] ?? 0 ) );
		if ( ! $post ) {
			return new \WP_Error( 'event_not_found', 'Event not found.', array( 'status' => 404 ) );
		}
		$settings = self::output_settings( self::settings( $post->ID ) );
		return array( 'seller' => $settings['ticket_seller'] );
	}

	/**
	 * Issue paid passes for a completed checkout. Idempotent per key.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function issue( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$post     = $this->resolve( $input['event'] ?? '' );
		$event_id = $post ? (int) $post->ID : 0;
		$settings = $post ? self::settings( $event_id ) : array();
		if ( ! $post || 'publish' !== $post->post_status || ! $settings['tickets_enabled'] || self::is_cancelled( $event_id, $post ) ) {
			return array(
				'status'        => 'show_unavailable',
				'passes'        => array(),
				'emails_failed' => 0,
			);
		}

		// The scheduled end gates checkout start, not fulfilment of a paid session.
		// A paid type that was since removed still issues, without its own cap.
		$type_id = (string) ( $input['ticket_type'] ?? '' );
		$type_id = '' === $type_id ? RsvpPassesTable::DEFAULT_TICKET_TYPE : $type_id;
		$type    = TicketTypes::find( $settings, $type_id );
		$rows    = RsvpPassesTable::issue_tickets(
			$event_id,
			$input['quantity'],
			extrachill_events_get_perk_capacity( $event_id ),
			$settings['ticket_quantity'],
			sanitize_text_field( $input['name'] ),
			$input['idempotency_key'],
			$input['order_reference'],
			$input['payment_reference'],
			$type_id,
			$type ? (int) $type['quantity'] : 0
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		// Only the delivery that created the passes subscribes, so replays never re-subscribe.
		$created = null !== $rows && ! empty( $rows ) && empty( $rows[0]['pre_existing'] );
		if ( $created && true === ( $input['venue_show_updates'] ?? false ) ) {
			require_once dirname( __DIR__ ) . '/core/ticket-checkout.php';
			extrachill_events_ticket_subscribe_venue( (array) ( $input['seller'] ?? array() ), (int) ( $input['buyer_user_id'] ?? 0 ), true, $input['email'] );
		}
		$passes = array();
		$failed = 0;
		foreach ( (array) $rows as $row ) {
			$passes[] = array(
				'code' => $row['code'],
				'url'  => extrachill_events_guest_list_pass_link( $event_id, $row['code'], $row['guest_name'] ),
			);
			// A replay never emails again; Shop retries failed emails explicitly.
			if ( ! $row['pre_existing'] && ! extrachill_events_send_guest_list_pass_email( $event_id, $input['email'], $row['code'], $row['guest_name'] ) ) {
				++$failed;
			}
		}

		return array(
			'status'        => null === $rows ? 'sold_out' : 'issued',
			'passes'        => $passes,
			'emails_failed' => $failed,
		);
	}

	/**
	 * Email an order's active passes to the buyer again.
	 *
	 * Shop calls it when issuance reported pass emails that could not be
	 * queued. Revoked and checked-in passes are skipped, so a refunded order
	 * emails nothing. Every call sends again: Shop stops once nothing fails.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error `{ emailed, failed }`.
	 */
	public function resend( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$emailed = 0;
		$failed  = 0;
		foreach ( RsvpPassesTable::ticket_rows( (string) $input['order_reference'] ) as $row ) {
			if ( 'active' !== ( $row['status'] ?? '' ) ) {
				continue;
			}
			$sent = extrachill_events_send_guest_list_pass_email( (int) $row['event_id'], (string) $input['email'], (string) $row['code'], (string) ( $row['guest_name'] ?? '' ) );
			if ( $sent ) {
				++$emailed;
			} else {
				++$failed;
			}
		}

		return array(
			'emailed' => $emailed,
			'failed'  => $failed,
		);
	}

	/**
	 * Queue one recovery email using the same pass URLs and branded mail as issuance.
	 * Shop verifies billing emails and supplies only matching order references.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function email_recovered_passes( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$shows = array();
		foreach ( array_unique( $input['order_references'] ) as $reference ) {
			foreach ( RsvpPassesTable::ticket_rows( $reference ) as $row ) {
				if ( 'active' === $row['status'] ) {
					$event_id                           = (int) $row['event_id'];
					$shows[ $event_id ][ $row['code'] ] = extrachill_events_guest_list_pass_link( $event_id, $row['code'], $row['guest_name'] ?? '' );
				}
			}
		}
		if ( ! $shows || ! function_exists( 'ec_send_email_queued' ) ) {
			return array( 'queued' => false );
		}

		$html = '';
		foreach ( $shows as $event_id => $passes ) {
			$post  = get_post( $event_id );
			$title = $post ? extrachill_events_rsvp_pass_event_title( $post ) : __( 'Event tickets', 'extrachill-events' );
			$html .= '<h2>' . esc_html( $title ) . '</h2><ul>';
			foreach ( $passes as $code => $url ) {
				$html .= '<li><a href="' . esc_url( $url ) . '">' . esc_html(
					sprintf(
						/* translators: %s: Ticket pass code. */
						__( 'Open pass %s', 'extrachill-events' ),
						$code
					)
				) . '</a></li>';
			}
			$html .= '</ul>';
		}

		$result = extrachill_events_queue_guest_pass_email(
			$input['email'],
			__( 'Your Extra Chill tickets', 'extrachill-events' ),
			array( 'body_html' => $html )
		);
		return array( 'queued' => extrachill_events_rsvp_pass_email_queued( $result ) );
	}

	/**
	 * Pass status for a paid order.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function order_status( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$rows     = RsvpPassesTable::ticket_rows( $input['order_reference'] );
		$redeemed = in_array( 'redeemed', array_column( $rows, 'status' ), true );
		$passes   = array_map(
			static function ( $row ) {
				return array(
					'code'   => $row['code'],
					'status' => $row['status'],
					'url'    => extrachill_events_guest_list_pass_link( (int) $row['event_id'], (string) $row['code'], (string) ( $row['guest_name'] ?? '' ) ),
				);
			},
			$rows
		);

		return array(
			'event_id'     => (int) ( $rows[0]['event_id'] ?? 0 ),
			'passes'       => $passes,
			'any_redeemed' => $redeemed,
			'refundable'   => ! $redeemed,
		);
	}

	/**
	 * Revoke every active pass on an order unless one is checked in.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function revoke( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$result = RsvpPassesTable::revoke_ticket_order( $input['order_reference'], (string) $input['reason'] );
		if ( 'dispute' === $input['reason'] ) {
			$checked_in = is_wp_error( $result ) && 'ticket_already_redeemed' === $result->get_error_code();
			if ( ! is_wp_error( $result ) || $checked_in ) {
				self::notify_seller_of_dispute( RsvpPassesTable::ticket_rows( $input['order_reference'] ), $checked_in );
			}
			// A buyer who already got in keeps their check-in; the seller
			// answers the dispute with it, so the webhook still succeeds.
			if ( $checked_in ) {
				return array( 'revoked' => 0 );
			}
		}
		return $result;
	}

	/**
	 * Reactivate the passes a revocation for `reason` cancelled on an order.
	 *
	 * Used when Shop's dispute is settled in the seller's favor. Passes keep
	 * their codes, so the buyer's existing pass works at the door again; if
	 * an email is given, each restored pass is emailed again with the normal
	 * pass email. Restoring again finds nothing and emails nothing.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function restore( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$result = RsvpPassesTable::restore_ticket_order( (string) $input['order_reference'], (string) $input['reason'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$email = (string) ( $input['email'] ?? '' );
		foreach ( $result['rows'] as $row ) {
			if ( '' === $email ) {
				break;
			}
			$event_id = (int) $row['event_id'];
			$show     = html_entity_decode( (string) get_the_title( $event_id ), ENT_QUOTES );
			extrachill_events_send_guest_list_pass_email(
				$event_id,
				$email,
				(string) $row['code'],
				(string) ( $row['guest_name'] ?? '' ),
				/* translators: %s: show title. */
				sprintf( __( 'Your ticket for %s works again', 'extrachill-events' ), $show )
			);
		}

		return array( 'restored' => (int) $result['restored'] );
	}

	/**
	 * Tell the seller's finance owners that a buyer disputed a ticket payment.
	 *
	 * Events owns the seller's recipients, so the email goes from here when
	 * Shop revokes an order for a Stripe dispute.
	 *
	 * @param array $rows       The order's pass rows.
	 * @param bool  $checked_in Whether someone on the order already checked in.
	 */
	public static function notify_seller_of_dispute( array $rows, bool $checked_in ): void {
		$event_id = (int) ( $rows[0]['event_id'] ?? 0 );
		$seller   = self::settings( $event_id )['ticket_seller'];
		if ( ! $event_id || empty( $seller['id'] ) ) {
			return;
		}

		$show    = html_entity_decode( (string) get_the_title( $event_id ), ENT_QUOTES );
		$buyer   = (string) ( $rows[0]['guest_name'] ?? '' );
		$tickets = count( $rows );
		/* translators: 1: buyer name, 2: ticket count, 3: show title. */
		$what = sprintf( _n( '%1$s disputed their payment for %2$d ticket to %3$s with their bank.', '%1$s disputed their payment for %2$d tickets to %3$s with their bank.', $tickets, 'extrachill-events' ), $buyer, $tickets, $show );
		$then = $checked_in
			? __( 'They already checked in at the door. Tell Stripe that when you respond: a check-in is strong evidence they got what they paid for.', 'extrachill-events' )
			: __( 'Their passes are cancelled, so they won\'t get in with them.', 'extrachill-events' );
		$body = '<p>' . esc_html( $what ) . '</p><p>' . esc_html( $then ) . '</p><p>'
			. esc_html__( 'Stripe has held the payment and a dispute fee from your account. Respond in your Stripe dashboard under Payments, then Disputes, before the deadline shown there, or the bank keeps the money with the buyer.', 'extrachill-events' )
			. '</p>';

		self::email_seller_owners(
			$seller,
			array(
				/* translators: %s: show title. */
				'subject'   => sprintf( __( 'A ticket payment for %s was disputed', 'extrachill-events' ), $show ),
				'body_html' => $body,
				'cta_url'   => 'https://connect.stripe.com/express_login',
				'cta_label' => __( 'Open Stripe', 'extrachill-events' ),
			)
		);
	}

	/**
	 * Email a venue's or promoter's finance owners.
	 *
	 * Events owns who those people are, so other sites (Shop) ask through
	 * `extrachill/notify-commerce-seller` instead of reading them directly.
	 *
	 * @param array $seller  `{ type, id }` venue or promoter.
	 * @param array $message `subject`, `body_html`, optional `preheader`, `cta_url`, `cta_label`.
	 * @return int Emails queued.
	 */
	public static function email_seller_owners( array $seller, array $message ): int {
		if ( ! function_exists( 'ec_send_email_queued' ) ) {
			return 0;
		}
		$data = CommerceSellerNotifications::get_data( (string) ( $seller['type'] ?? '' ), (int) ( $seller['id'] ?? 0 ) );
		$sent = 0;
		foreach ( $data['recipients'] as $email ) {
			$result = ec_send_email_queued(
				array(
					'to'       => $email,
					'subject'  => (string) $message['subject'],
					'template' => 'extrachill/branded',
					'context'  => array_filter(
						array(
							'subject_html'   => esc_html( (string) $message['subject'] ),
							'preheader'      => (string) ( $message['preheader'] ?? '' ),
							'recipient_name' => $data['name'],
							'body_html'      => (string) $message['body_html'],
							'cta_url'        => (string) ( $message['cta_url'] ?? '' ),
							'cta_label'      => (string) ( $message['cta_label'] ?? '' ),
						)
					),
				)
			);
			if ( ! empty( $result['success'] ) ) {
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * Service-only: email a seller's finance owners on Shop's behalf.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function notify_seller( array $input ) {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		return array( 'sent' => self::email_seller_owners( $input['seller'], $input ) );
	}
}
