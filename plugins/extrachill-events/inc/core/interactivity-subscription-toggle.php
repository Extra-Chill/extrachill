<?php
/**
 * `extrachill/events` piece: progressive entity-subscription toggle.
 *
 * Server half of assets/js/interactivity/subscription-toggle.js, shared by
 * the city Local Scene digest control (archive scene prompt) and the venue
 * show-updates control (extrachill#1724). A caller prints the root
 * attributes on its container, the button, and a status element anywhere
 * inside that container, then passes the container markup through
 * extrachill_events_interactivity_render().
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interactivity.php';

/**
 * Root attributes (store, context, init) for a subscription toggle container.
 *
 * Enqueues the piece, so call it only where the control renders.
 *
 * @param array<string, string> $args {
 *     Toggle definition.
 *
 *     @type string $slug        Term slug. Required.
 *     @type string $entity_type Consent identity. Default `local_scene_digest`.
 *     @type string $taxonomy    Term taxonomy. Default `location`.
 *     @type string $label_on    Button label while subscribed.
 *     @type string $label_off   Button label while not subscribed.
 *     @type string $status_on   Status line while subscribed.
 *     @type string $status_off  Status line while not subscribed.
 *     @type string $status      Status line before the first check. Default ''.
 * }
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_subscription_toggle_attributes( array $args ): string {
	$args = array_merge(
		array(
			'slug'        => '',
			'entity_type' => 'local_scene_digest',
			'taxonomy'    => 'location',
			'label_on'    => __( 'Subscribed to email + updates', 'extrachill-events' ),
			'label_off'   => __( 'Subscribe to email + updates', 'extrachill-events' ),
			'status_on'   => __( 'Weekly email and in-app updates are on.', 'extrachill-events' ),
			'status_off'  => __( 'Weekly email and in-app updates are off.', 'extrachill-events' ),
			'status'      => '',
		),
		$args
	);

	extrachill_events_interactivity_enqueue( 'subscription-toggle' );

	$context = array(
		'endpoint'   => esc_url_raw( rest_url( 'wp-abilities/v1/abilities/' ) ),
		'nonce'      => wp_create_nonce( 'wp_rest' ),
		'input'      => array(
			'entity_type' => (string) $args['entity_type'],
			'taxonomy'    => (string) $args['taxonomy'],
			'slug'        => (string) $args['slug'],
		),
		'subscribed' => false,
		'busy'       => true,
		'label'      => (string) $args['label_off'],
		'status'     => (string) $args['status'],
		'labels'     => array(
			'on'  => (string) $args['label_on'],
			'off' => (string) $args['label_off'],
		),
		'messages'   => array(
			'on'          => (string) $args['status_on'],
			'off'         => (string) $args['status_off'],
			'unavailable' => __( 'Subscription status is unavailable. Please try again.', 'extrachill-events' ),
			'failed'      => __( 'Unable to update your subscription. Please try again.', 'extrachill-events' ),
		),
	);

	return sprintf(
		' data-wp-interactive="%1$s" %2$s data-wp-init="callbacks.initSubscriptionToggle"',
		esc_attr( EXTRACHILL_EVENTS_STORE ),
		extrachill_events_interactivity_context( $context )
	);
}

/**
 * Toggle button: disabled with the "off" label until the status check lands.
 *
 * @param string $label_off  Initial (not subscribed) label.
 * @param string $classes    Button classes.
 * @param string $attributes Extra pre-escaped attributes (e.g. analytics).
 * @return string Button markup.
 */
function extrachill_events_subscription_toggle_button( string $label_off, string $classes, string $attributes = '' ): string {
	return sprintf(
		'<button class="%1$s" type="button" disabled aria-pressed="false" data-local-scene-digest%2$s data-wp-bind--disabled="context.busy" data-wp-bind--aria-pressed="context.subscribed" data-wp-text="context.label" data-wp-on--click="actions.toggleSubscription">%3$s</button>',
		esc_attr( $classes ),
		'' !== $attributes ? ' ' . trim( $attributes ) : '',
		esc_html( $label_off )
	);
}

/**
 * Status element directive: announces the toggle's current state.
 *
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_subscription_toggle_status_attribute(): string {
	return ' data-local-scene-digest-status data-wp-text="context.status"';
}
