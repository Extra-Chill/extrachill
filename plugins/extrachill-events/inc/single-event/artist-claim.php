<?php
/**
 * "Are you <artist>? Claim this artist" on single event pages (extrachill#2497).
 *
 * A performer who finds their own show lands on the event page first. Until
 * now the only claim entry point they could reach from there was the venue
 * page's operator CTA. This renders the existing artist claim CTA
 * (inc/core/artist-claim-cta.php) for every linked artist term that is still
 * claimable, so the artist claim sits in the event's own action buttons.
 *
 * Event pages are page-cached, so the markup depends only on the event and
 * its artists, never on the visitor. A click goes through the same
 * admin-post handler as the artist page and returns to the artist page's
 * claim form, tagged `source=event` for the funnel.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/core/artist-claim-cta.php';

/**
 * Most artist CTAs one event page renders. Each one is a claim-state lookup,
 * and a festival-sized lineup should not turn the actions into a wall.
 */
const EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT = 6;

/**
 * Claimable artist terms linked to an event, in term order.
 *
 * @param int $post_id Event post ID.
 * @return WP_Term[] Empty for non-event posts, no artists, or no claimable artist.
 */
function extrachill_events_event_claimable_artists( int $post_id ): array {
	if ( $post_id <= 0 || 'data_machine_events' !== get_post_type( $post_id ) ) {
		return array();
	}
	$terms = get_the_terms( $post_id, 'artist' );
	if ( ! is_array( $terms ) ) {
		return array();
	}

	$claimable = array();
	foreach ( $terms as $term ) {
		if ( count( $claimable ) >= EXTRACHILL_EVENTS_EVENT_ARTIST_CLAIM_LIMIT ) {
			break;
		}
		if ( extrachill_events_artist_claim_available( $term ) ) {
			$claimable[] = $term;
		}
	}
	return $claimable;
}

/**
 * Render one claim CTA per claimable linked artist.
 *
 * Priority 20: after the share button (10), ahead of the recurring hub link
 * (25), the digest offer (27) and the network bridge (30).
 *
 * @hook data_machine_events_action_buttons
 * @param int    $post_id    Event post ID.
 * @param string $ticket_url Ticket URL (unused).
 * @param string $timing     Event timing (unused; claiming is not time-bound).
 */
function extrachill_events_render_event_artist_claims( $post_id, $ticket_url = '', $timing = '' ): void {
	unset( $ticket_url, $timing );

	$artists = extrachill_events_event_claimable_artists( (int) $post_id );
	if ( array() === $artists ) {
		return;
	}

	extrachill_events_enqueue_artist_claim_script();
	foreach ( $artists as $term ) {
		echo extrachill_events_artist_claim_cta_markup( $term, 'event' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
	}
}
add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_event_artist_claims', 20, 3 );
