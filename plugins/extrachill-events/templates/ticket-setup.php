<?php
/**
 * Ticket setup page on /guest-list/tickets/ (extrachill#2231).
 *
 * Ticket pricing, ticket types, discount and access codes, and the seller,
 * moved off the guest list screens: the door view is for checking people
 * in and the setup screen is for the guest list. This is where the Venue
 * Settings Tickets tab sends hosts. It saves through the same form handler
 * and extrachill/set-event-perk ability as before (TicketAbilities,
 * TicketTypes), sending only the ticket fields so the guest list settings
 * stay as they are.
 *
 * Rendered by extrachill_events_render_ticket_setup() for people who may
 * set the show up, and nothing else.
 *
 * @package ExtraChillEvents
 *
 * @var int    $event_id    Event post ID.
 * @var string $event_title Show title.
 * @var string $setup_url   The guest list setup screen, if allowed.
 * @var string $event_url   The published show.
 * @var bool   $saved       Whether the form was just saved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div id="ec-ticket-setup-page" class="ec-guest-list-setup ec-fields-success ec-narrow-column ec-surface-card ec-card-padding" data-event-id="<?php echo esc_attr( (string) $event_id ); ?>">
	<?php if ( '' !== $setup_url ) : ?>
		<p><a class="button-2 button-small" href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Back to setup', 'extrachill-events' ); ?></a></p>
	<?php else : ?>
		<p><a class="button-2 button-small" href="<?php echo esc_url( $event_url ); ?>"><?php esc_html_e( 'Back to show', 'extrachill-events' ); ?></a></p>
	<?php endif; ?>
	<h1 class="ec-guest-list__heading"><?php esc_html_e( 'Ticket setup', 'extrachill-events' ); ?></h1>
	<p class="ec-door-list__note"><?php echo esc_html( $event_title ); ?></p>
	<?php if ( $saved ) : ?>
		<p class="notice notice-success" role="status"><?php esc_html_e( 'Tickets saved.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<?php extrachill_events_render_guest_list_management( $event_id, true, 'tickets' ); ?>
</div>
