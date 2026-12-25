<?php
/**
 * Priority Boost orders for managed WordPress tests. Used beside ShopCommerceFixtures.
 *
 * @package ExtraChillShop\Tests\Support
 */

namespace ExtraChillShop\Tests\Support;

/** Creates real orders for the provisioned boost product and answers the Events grant ability. */
trait PriorityBoostFixtures {

	/** @var array<int,array{url:string,headers:array,input:array}> Grant requests sent to Events, as they leave WordPress. */
	private array $grants = array();

	/** Provision the boost product and let Events grant every boost. */
	private function open_priority_boost(): void {
		$this->assertNotWPError( extrachill_shop_provision_ensure_product( extrachill_shop_get_priority_boost_product_config() ) );
		$this->answer_grants( fn() => $this->granted() );
		add_filter( 'pre_http_request', array( $this, 'record_grant' ), 0, 3 );
	}

	/** Keep a grant request with its headers; the shop fixtures answer it. */
	public function record_grant( $pre, $args, $url ) {
		if ( str_contains( $url, 'grant-event-priority-boost' ) ) {
			$this->grants[] = array(
				'url'     => $url,
				'headers' => $args['headers'],
				'input'   => json_decode( $args['body'], true )['input'],
			);
		}
		return $pre;
	}

	/** Choose what Events answers to a grant. */
	private function answer_grants( callable $answer ): void {
		$this->owner_abilities['extrachill/grant-event-priority-boost'] = $answer;
	}

	/** Let Events refuse every grant. */
	private function refuse_grants( string $code, string $message = 'Refused.', int $status = 403 ): void {
		$this->answer_grants( static fn() => new \WP_Error( $code, $message, array( 'status' => $status ) ) );
	}

	/** What Events answers once a boost is granted. */
	private function granted( bool $replayed = false ): array {
		return array(
			'success'                     => true,
			'replayed'                    => $replayed,
			'existing_priority_preserved' => false,
			'event'                       => array(
				'post_id'  => 101,
				'title'    => 'Event title',
				'slug'     => 'event-slug',
				'priority' => true,
			),
			'receipt'                     => array(
				'operation_id' => 'safe-receipt',
				'actor_id'     => 0,
				'granted_at'   => '2026-08-08T12:00:00+00:00',
			),
		);
	}

	/** An order with boosts for one event. It has its status before its items, so nothing is granted yet. */
	private function boost_order( string $status = 'completed', int $boosts = 1, string $slug = 'event-slug', string $title = 'Event title' ): \WC_Order {
		$order   = wc_create_order( array( 'status' => $status ) );
		$product = wc_get_product( extrachill_shop_get_priority_boost_product_id() );
		for ( $i = 0; $i < $boosts; $i++ ) {
			$item = $order->get_item( $order->add_product( $product ) );
			$item->add_meta_data( 'priority_boost_event_id', 101, true );
			$item->add_meta_data( 'priority_boost_event_reference', $slug, true );
			$item->add_meta_data( 'priority_boost_event_title', $title, true );
			$item->save();
		}
		$order->calculate_totals( false );
		$order->save();
		return $this->reload( $order );
	}

	/** IDs of an order's items, in order. */
	private function item_ids( \WC_Order $order ): array {
		return array_values( array_map( static fn( $item ) => $item->get_id(), $order->get_items() ) );
	}

	/** The receipt stored for an order's nth boost, or ''. */
	private function receipt( \WC_Order $order, int $index = 0 ) {
		return $this->reload( $order )->get_meta( '_extrachill_priority_boost_receipt_' . $this->item_ids( $order )[ $index ] );
	}

	/** Order notes about boosts, oldest first. */
	private function boost_notes( \WC_Order $order ): array {
		return array_values( array_filter( $this->notes( $order ), static fn( $note ) => str_starts_with( $note, 'Priority boost' ) ) );
	}
}
