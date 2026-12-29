<?php
/**
 * Contextual single-event exploration bridge.
 *
 * The reverse bridge on the single-event page: events.extrachill.com is a large
 * attention pool whose single-event template otherwise dead-ends with zero
 * outbound links to the rest of the network. This bridge gives the reader a
 * contextual path OUTWARD — an artist profile, nearby shows, editorial
 * coverage, or a real community discussion — driven by the event's own terms.
 *
 * Network resolves and caches the cross-site destinations and provides the
 * shared stylesheet and UTM tagging. Events owns placement, labels, and the
 * discovery button order.
 *
 * Full same-site event cards remain in inc/single-event/related-events.php;
 * this compact module adds canonical venue- and location-archive paths.
 *
 * @package ExtraChillEvents
 * @since 0.28.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build shared bridge arguments for an event.
 *
 * Upcoming and ongoing events lead with the artist profile. Past events lead
 * with venue and location discovery. Both paths remain bounded to three real
 * destinations.
 *
 * @param int    $post_id Event post ID.
 * @param string $timing  Event timing state.
 * @return array
 */
function ec_events_network_bridge_args( $post_id, $timing ) {
	$is_past = 'past' === $timing;

	return array(
		'post_id'           => (int) $post_id,
		'taxonomies'        => array( 'artist', 'festival' ),
		'allowed_site_keys' => array( 'artist', 'community' ),
		'slot_order'        => $is_past
			? array( 'venue', 'events', 'artist', 'community' )
			: array( 'artist', 'events', 'community' ),
		'utm_source'        => 'extrachill_events',
		'cache_prefix'      => 'ec_events_network_bridge_v3_' . ( $is_past ? 'past_' : 'current_' ),
		'heading_id'        => 'events-network-bridge-header-' . (int) $post_id,
		'heading_text'      => __( 'Keep Exploring', 'extrachill-events' ),
	);
}

/**
 * Build at most three contextual cards from canonical destinations.
 *
 * Cross-site resolution and caching stay in the shared network primitive. This
 * consumer changes labels only on the returned copies, avoiding pollution of
 * the shared term-link cache. Both paths add the canonical location archive;
 * past events also add the venue archive as a same-site discovery path.
 *
 * @param array $args Bridge arguments from ec_events_network_bridge_args().
 * @return array
 */
function ec_events_network_bridge_cards( $args ) {
	$cards = extrachill_network_bridge_get_cards(
		$args['post_id'],
		$args['taxonomies'],
		$args['allowed_site_keys'],
		$args['allowed_site_keys'],
		$args['utm_source'],
		$args['cache_prefix']
	);

	return ec_events_network_bridge_order_cards( $args, $cards );
}

/**
 * Apply event-specific labels and slot ordering to resolved network cards.
 *
 * @param array $args  Bridge arguments from ec_events_network_bridge_args().
 * @param array $cards Cards resolved by the shared network bridge.
 * @return array
 */
function ec_events_network_bridge_order_cards( $args, $cards ) {

	$labels  = array(
		'artist'    => __( 'Profile', 'extrachill-events' ),
		'community' => __( 'Discussions', 'extrachill-events' ),
	);
	$by_site = array();

	foreach ( $cards as $card ) {
		$site_key = isset( $card['site_key'] ) ? $card['site_key'] : '';
		if ( ! isset( $labels[ $site_key ] ) ) {
			continue;
		}

		$card['label']        = $labels[ $site_key ];
		$by_site[ $site_key ] = $card;
	}

	// Same-site discovery is explicit in the slot keys, independent of position.
	$same_site_slots = array(
		'venue'  => array( 'venue', __( 'Upcoming Shows', 'extrachill-events' ) ),
		'events' => array( 'location', __( 'More Shows', 'extrachill-events' ) ),
	);
	foreach ( $same_site_slots as $site_key => $slot ) {
		if ( ! in_array( $site_key, $args['slot_order'], true ) ) {
			continue;
		}

		$terms = get_the_terms( $args['post_id'], $slot[0] );
		if ( ! $terms || is_wp_error( $terms ) ) {
			continue;
		}

		$term = reset( $terms );
		if ( empty( $term->name ) ) {
			continue;
		}
		$url = get_term_link( $term );
		if ( ! $url || is_wp_error( $url ) ) {
			continue;
		}

		$by_site[ $site_key ] = array(
			'site_key'     => $site_key,
			'url'          => $url,
			'label'        => $slot[1],
			'term_name'    => $term->name,
			'is_same_site' => true,
		);
	}

	$ordered = array();
	foreach ( $args['slot_order'] as $site_key ) {
		if ( isset( $by_site[ $site_key ] ) ) {
			$ordered[] = $by_site[ $site_key ];
		}

		if ( 3 === count( $ordered ) ) {
			break;
		}
	}

	return $ordered;
}

/**
 * Render contextual exploration links beneath the event's primary actions.
 *
 * Hooked inside the Event Details action composition after tickets,
 * attendance, calendar, and sharing. The CSS gives the bridge its own full
 * row, so the primary conversion actions remain visually distinct.
 *
 * @param int    $post_id    Event post ID.
 * @param string $ticket_url Ticket URL (unused).
 * @param string $timing     Event timing state.
 */
function ec_events_network_bridge( $post_id, $ticket_url = '', $timing = '' ) {
	static $rendered_post_ids = array();

	unset( $ticket_url );

	if ( ! is_singular( 'data_machine_events' ) ) {
		return;
	}

	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() ) {
		return;
	}

	if ( isset( $rendered_post_ids[ $post_id ] ) ) {
		return;
	}
	$rendered_post_ids[ $post_id ] = true;

	ec_events_render_lineup_articles( $post_id );

	$args  = ec_events_network_bridge_args( $post_id, $timing );
	$cards = ec_events_network_bridge_cards( $args );
	if ( ! $cards ) {
		return;
	}

	wp_enqueue_style( 'extrachill-network-bridge' );
	?>
	<div class="network-bridge-section related-tax-section" aria-labelledby="<?php echo esc_attr( $args['heading_id'] ); ?>">
		<h3 class="network-bridge-header related-tax-header" id="<?php echo esc_attr( $args['heading_id'] ); ?>"><?php echo esc_html( $args['heading_text'] ); ?></h3>
		<div class="network-bridge-links ec-cross-site-links">
			<?php foreach ( $cards as $card ) : ?>
				<?php if ( ! empty( $card['is_same_site'] ) ) : ?>
					<a href="<?php echo esc_url( $card['url'] ); ?>" class="button-tertiary button-small event-exploration-link"><?php echo esc_html( $card['term_name'] . ' ' . $card['label'] ); ?></a>
				<?php else : ?>
					<?php extrachill_cross_site_link_button( $card, 'network-bridge-link event-exploration-link' ); ?>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
	</div>
	<?php
}
add_action( 'data_machine_events_action_buttons', 'ec_events_network_bridge', 30, 3 );

/** Render matching headlines even if there are no exploration buttons. */
function ec_events_render_lineup_articles( int $post_id ): void {
	if ( ! function_exists( 'extrachill_network_related_articles' ) ) {
		return;
	}

	$terms = array(
		'festival' => extrachill_network_bridge_terms( $post_id, 'festival' ),
		'artist'   => extrachill_network_bridge_terms( $post_id, 'artist' ),
	);
	if ( ! array_filter( $terms ) ) {
		return;
	}

	$articles = extrachill_network_related_articles(
		$terms,
		array(
			'wire' => extrachill_network_wire_article_types(),
			'main' => array( 'post' => null ),
		)
	);
	if ( ! $articles ) {
		return;
	}

	wp_enqueue_style( 'extrachill-network-bridge' );
	$heading_id = 'event-lineup-heading-' . $post_id;
	?>
	<section class="network-bridge-section related-tax-section event-lineup-articles" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>">
		<h3 class="network-bridge-header related-tax-header" id="<?php echo esc_attr( $heading_id ); ?>"><?php esc_html_e( 'Read up on the lineup', 'extrachill-events' ); ?></h3>
		<ul>
			<?php foreach ( $articles as $article ) : ?>
				<?php $url = extrachill_network_bridge_tag_url( $article['url'], $article['site_key'], 'extrachill_events', 'event_lineup' ); ?>
				<li><strong><?php echo esc_html( $article['label'] ); ?></strong> — <a class="ec-cross-site-link" data-bridge-term="<?php echo esc_attr( $article['label'] ); ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $article['title'] ); ?></a></li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php
}
