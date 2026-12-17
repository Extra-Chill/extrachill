<?php
/**
 * Stripe stand-ins for application fee refunds and ticket charge verification.
 *
 * `$GLOBALS['stripe_fee']` is the fee on the charge (`id`, `amount`,
 * `amount_refunded`); fee refunds add to `amount_refunded` like Stripe does.
 * Every call is recorded in `$GLOBALS['stripe_fee_calls']`.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles.
namespace Stripe;

if ( ! class_exists( '\Stripe\PaymentIntent', false ) ) {
	class PaymentIntent {
		public static function retrieve( $params, $options = null ) {
			if ( str_starts_with( $params['id'], 'pi_ticket' ) ) {
				$GLOBALS['ticket_payment_intent_calls'][] = array( $params, $options );
				if ( ! empty( $GLOBALS['ticket_payment_intent_fail'] ) ) {
					throw new \RuntimeException( 'Stripe unavailable' );
				}
				return (object) array(
					'id'            => $params['id'],
					'metadata'      => (object) ( $GLOBALS['ticket_session_request'][0]['payment_intent_data']['metadata'] ?? array( 'kind' => 'extrachill_ticket' ) ),
					'latest_charge' => $GLOBALS['ticket_latest_charge'] ?? (object) array(
						'id'       => 'ch_ticket',
						'refunded' => false,
						'disputed' => false,
					),
				);
			}
			if ( ! empty( $GLOBALS['stripe_fee_fail'] ) ) {
				throw new \RuntimeException( 'Stripe unavailable' );
			}
			$GLOBALS['stripe_fee_calls'][] = array( 'pi.retrieve', $params, $options );
			return (object) array(
				'id'            => $params['id'],
				'latest_charge' => (object) array(
					'id'              => 'ch_merch',
					'application_fee' => $GLOBALS['stripe_fee']['id'] ?? null,
				),
			);
		}
	}
}

if ( ! class_exists( '\Stripe\Dispute', false ) ) {
	class Dispute {
		public static function all( $params, $options = null ) {
			$GLOBALS['ticket_dispute_calls'][] = array( $params, $options );
			return (object) array( 'has_more' => false, 'data' => $GLOBALS['ticket_disputes'] ?? array() );
		}
	}
}

if ( ! class_exists( '\Stripe\ApplicationFee', false ) ) {
	class ApplicationFee {
		public static function retrieve( $id, $options = null ) {
			$GLOBALS['stripe_fee_calls'][] = array( 'fee.retrieve', $id, $options );
			return (object) $GLOBALS['stripe_fee'];
		}
		public static function createRefund( $id, $params = null, $options = null ) {
			if ( ! empty( $GLOBALS['stripe_fee_refund_fail'] ) ) {
				throw new \RuntimeException( 'Fee refund unavailable' );
			}
			$GLOBALS['stripe_fee_calls'][]          = array( 'fee.refund', $id, $params, $options );
			$GLOBALS['stripe_fee']['amount_refunded'] = ( $GLOBALS['stripe_fee']['amount_refunded'] ?? 0 ) + $params['amount'];
			return (object) array( 'id' => 'fr_1', 'amount' => $params['amount'] );
		}
	}
}
