<?php
/**
 * WordPress request and canonical routing for shared guest-list passes.
 *
 * @package ExtraChillEvents\Tests
 */

/** Exercise WordPress rewrites, the main query, and canonical routing together. */
final class GuestListPassRoutingTest extends WP_UnitTestCase {

	/** Both link formats reach the same event and keep the guest list endpoint. */
	public function test_named_pass_links_stay_on_the_guest_list(): void {
		global $wp_rewrite;
		$original_rewrite = clone $wp_rewrite;
		$event_type       = get_post_type_object( 'data_machine_events' );

		try {
			$wp_rewrite->set_permalink_structure( '/%postname%/' );
			if ( $event_type ) {
				// A post type registered with plain permalinks has no endpoint mask.
				// Rebuild it now so the attachment rule does not catch /guest-list.
				$pretty_event_type = new WP_Post_Type( 'data_machine_events', get_object_vars( $event_type ) );
				$pretty_event_type->add_rewrite_rules();
			} else {
				register_post_type(
					'data_machine_events',
					array(
						'public'  => true,
						'rewrite' => array( 'slug' => 'events' ),
					)
				);
			}

			add_rewrite_endpoint( EXTRACHILL_EVENTS_GUEST_LIST_ENDPOINT, EP_PERMALINK );
			flush_rewrite_rules( false );

			$event_id = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
			$code     = 'ABCDE-FGH2J-K3LMN';
			$urls     = array(
				'legacy' => extrachill_events_guest_list_url( $event_id ) . '?pass=' . $code . '&name=Phone%20Buyer',
				'new'    => extrachill_events_guest_list_pass_link( $event_id, $code, 'Phone Buyer' ),
			);

			foreach ( $urls as $format => $url ) {
				$this->go_to( $url );

				$this->assertEmpty( redirect_canonical( $url, false ), "Canonical routing must not redirect a {$format} pass link away from the guest list." );
				$this->assertFalse( is_404(), "A {$format} pass link must resolve without a 404." );
				$this->assertSame( $event_id, get_queried_object_id() );
				$this->assertTrue( extrachill_events_is_guest_list_request() );
			}
		} finally {
			if ( ! $event_type ) {
				unregister_post_type( 'data_machine_events' );
			}
			$wp_rewrite = $original_rewrite;
		}
	}
}
