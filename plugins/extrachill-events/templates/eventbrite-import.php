<?php
/**
 * Eventbrite import controls in the show's Host tools.
 *
 * @package ExtraChillEvents
 * @var int $event_id Event post ID (already authorized by the panel renderer).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$eventbrite_venues = wp_get_post_terms( $event_id, 'venue' );
$eventbrite_venue  = is_array( $eventbrite_venues ) && 1 === count( $eventbrite_venues ) ? reset( $eventbrite_venues ) : null;
$eventbrite_door   = extrachill_events_has_guest_list_page( $event_id );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only counts after the import redirect.
$eventbrite_summary = isset( $_GET['ec_eventbrite_imported'] ) ? sanitize_text_field( wp_unslash( $_GET['ec_eventbrite_imported'] ) ) : '';
?>
<div id="ec-eventbrite-import">
	<h4><?php esc_html_e( 'Bring your Eventbrite list', 'extrachill-events' ); ?></h4>
	<?php if ( preg_match( '/^(\d+)\.(\d+)\.(\d+)\.(\d+)\.(\d+)\.(\d+)$/D', $eventbrite_summary, $eventbrite_counts ) ) : ?>
		<div class="notice notice-info" role="status">
			<p>
			<?php
			printf(
				/* translators: 1: confirmation requests, 2: rows without consent, 3: unsubscribed rows, 4: already subscribed, 5: duplicate rows, 6: failed rows. */
				esc_html__( 'Venue show-updates import — confirmation requests: %1$d; skipped without consent: %2$d; skipped as unsubscribed: %3$d; already subscribed: %4$d; skipped as duplicates: %5$d; failed: %6$d. Nobody is added until they confirm.', 'extrachill-events' ),
				(int) $eventbrite_counts[1],
				(int) $eventbrite_counts[2],
				(int) $eventbrite_counts[3],
				(int) $eventbrite_counts[4],
				(int) $eventbrite_counts[5],
				(int) $eventbrite_counts[6]
			);
			?>
			</p>
		</div>
	<?php elseif ( preg_match( '/^(\d+)\.(\d+)\.(\d+)$/D', $eventbrite_summary, $eventbrite_counts ) ) : ?>
		<div class="notice notice-success" role="status">
			<p>
			<?php
			printf(
				/* translators: 1: names added, 2: names already on the list, 3: rows skipped. */
				esc_html__( 'Eventbrite import: %1$d added to the door list, %2$d already there, %3$d skipped (refunded, cancelled, or no name).', 'extrachill-events' ),
				(int) $eventbrite_counts[1],
				(int) $eventbrite_counts[2],
				(int) $eventbrite_counts[3]
			);
			?>
			</p>
		</div>
	<?php endif; ?>
	<?php if ( $eventbrite_door ) : ?>
		<p><?php esc_html_e( 'Door list: In Eventbrite, open the event, go to Reports, then Attendee summary, and export the spreadsheet file. This adds names for check-in only. Nobody gets emailed and no email addresses are kept.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<?php if ( $eventbrite_venue ) : ?>
		<p>
		<?php
		printf(
			/* translators: %s: venue name. */
			esc_html__( 'Venue show-updates list for %s: Use an Eventbrite report with Email, Wants Organizer Email (or Email Opt-In), and Unsubscribed columns. Only buyers who opted in and haven’t unsubscribed get a confirmation email. Nobody joins the list until they confirm.', 'extrachill-events' ),
			esc_html( $eventbrite_venue->name )
		);
		?>
		</p>
	<?php else : ?>
		<p><?php esc_html_e( 'This show must have exactly one venue to import to a venue show-updates list.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<?php if ( $eventbrite_door || $eventbrite_venue ) : ?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_eventbrite_import">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php wp_nonce_field( 'ec_eventbrite_import_' . $event_id, '_wpnonce', false ); ?>
			<p><label><?php esc_html_e( 'Import to', 'extrachill-events' ); ?>
				<select name="mode" required>
					<option value=""><?php esc_html_e( 'Choose a list', 'extrachill-events' ); ?></option>
					<?php if ( $eventbrite_door ) : ?>
						<option value="door_list"><?php esc_html_e( 'Door list', 'extrachill-events' ); ?></option>
					<?php endif; ?>
					<?php if ( $eventbrite_venue ) : ?>
						<option value="venue_list"><?php esc_html_e( 'Venue show-updates list', 'extrachill-events' ); ?></option>
					<?php endif; ?>
				</select>
			</label></p>
			<p><label><?php esc_html_e( 'Eventbrite attendee spreadsheet file', 'extrachill-events' ); ?>
				<input type="file" name="eventbrite_csv" accept=".csv,text/csv" required>
			</label></p>
			<button type="submit" class="button-2"><?php esc_html_e( 'Import list', 'extrachill-events' ); ?></button>
		</form>
	<?php endif; ?>
</div>
