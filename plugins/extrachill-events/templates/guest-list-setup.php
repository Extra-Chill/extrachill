<?php
/**
 * Setup screen on /guest-list/setup/ (extrachill#2231).
 *
 * Rendered by extrachill_events_render_guest_list_setup() for people who
 * may set the show up (extrachill_events_user_can_set_up_event()), and
 * nothing else. Door staff never reach it; the door view
 * (templates/guest-list-door.php) is check-in only.
 *
 * One collapsible per job, all closed unless a form just sent the host
 * back to it (`ec_open`):
 *
 * - Import list: one box to type or paste names ("Jake +2" adds Jake with
 *   2 guests) and one Add a file. A photo goes to the photo flow
 *   (extrachill#2204), a buyer spreadsheet to the ticket list import with
 *   its vendor detected (extrachill#2207), a text file is a list of names.
 *   Adding one guest with a pass link, and the Eventbrite options, each sit
 *   behind one line.
 * - Team: each member's access switch and Add team member, only for people
 *   who may manage the venue's or promoter's team.
 * - Bands: pending requests and Invite a band.
 * - Guest list settings: the on/off switch, mode, spots, password,
 *   allotments and the pass image.
 * - Share link & QR, with the Buy tickets QR while sales are open.
 * - Owner's list.
 * - Sales report and door list download (templates/show-ticket-report.php).
 *
 * Ticket pricing, types and discount codes are not here: they have their
 * own page (templates/ticket-setup.php), one link away.
 *
 * Theme classes plus the setup rules in assets/css/single-event.css,
 * allow-listed in RsvpPassDesignSystemTest.php.
 *
 * @package ExtraChillEvents
 *
 * @var int        $event_id            Event post ID.
 * @var string     $event_title         Show title.
 * @var array      $heading             extrachill_events_host_screen_heading(): back_url, when, doors.
 * @var string     $door_url            The door view.
 * @var bool       $guest_list_on       Whether the guest list perk is on.
 * @var bool       $has_guest_list      Whether the event has a guest list page for guests.
 * @var string     $open_section        Section a redirect reopened, or ''.
 * @var array|null $team                extrachill_events_host_screen_team(), or null.
 * @var string     $staff_notice        "added" or "access" after a Team form, else ''.
 * @var string[]   $door_bands          extrachill_events_host_screen_bands() lines.
 * @var string[]   $door_lists          The host's named lists, suggested in "Add to list".
 * @var array[]    $going_rows          extrachill_events_guest_list_going_rows() result.
 * @var string     $settings_html       Guest list settings form and counts.
 * @var string     $share_html          Share link and QR.
 * @var string     $bands_html          Pending requests and Invite a band.
 * @var string     $add_html            Add one guest with a pass link.
 * @var string     $owners_html         Owner's list panels.
 * @var string     $import_html         Eventbrite / venue show-updates import (templates/eventbrite-import.php).
 * @var bool       $vendor_imported     Whether a ticket list import just ran.
 * @var bool       $settings_saved      Whether Guest list settings were just saved (extrachill#2393).
 * @var int[]|null $added_counts        [ added, already listed, not added ] after an add, else null.
 * @var array|null $image_review        `{ names, count }` read from a photo, awaiting the host's check, else null.
 * @var string     $buy_tickets_url     Event ticket page while the sale is open, else ''.
 * @var string     $buy_tickets_qr      Buy tickets QR image URL, '' while the sale is closed.
 * @var array|null $ticket_report       Sales report, or null.
 * @var string     $door_list_csv_url   Nonced door list spreadsheet download, or ''.
 * @var string     $door_list_print_url Nonced printable door list download, or ''.
 * @var string     $ticket_setup_url    The ticket setup page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$photo_names = null !== $image_review && $image_review['count'] > 0;
?>
<div id="ec-guest-list-setup" class="ec-guest-list-setup ec-fields-success ec-narrow-column" data-event-id="<?php echo esc_attr( (string) $event_id ); ?>">
	<p><a class="button-secondary button-small" href="<?php echo esc_url( $door_url ); ?>"><?php esc_html_e( 'Back to the door', 'extrachill-events' ); ?></a></p>
	<h1 class="ec-guest-list__heading"><?php esc_html_e( 'Setup', 'extrachill-events' ); ?></h1>
	<p class="ec-door-list__note">
		<?php echo esc_html( $event_title ); ?>
		<?php if ( '' !== $heading['when'] ) : ?>
			· <?php echo esc_html( $heading['when'] ); ?>
		<?php endif; ?>
	</p>

	<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'hosting-a-guest-list' ) ); ?>" data-ec-track="docs-help-hosting-a-guest-list"><?php esc_html_e( 'How does this work?', 'extrachill-events' ); ?></a></p>

	<details id="ec-import-list" class="ec-surface-card ec-card-padding"<?php echo 'import-list' === $open_section || null !== $image_review ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Import list', 'extrachill-events' ); ?></summary>
		<?php if ( null !== $added_counts ) : ?>
			<p class="notice notice-success" role="status">
				<?php
				printf(
					/* translators: 1: names added, 2: names already on the list, 3: names not added because the list is full. */
					esc_html__( 'Added %1$d. Already on the list: %2$d. Not added (list full): %3$d.', 'extrachill-events' ),
					(int) $added_counts[0],
					(int) $added_counts[1],
					(int) $added_counts[2]
				);
				?>
			</p>
		<?php endif; ?>
		<?php if ( $has_guest_list ) : ?>
			<form class="ec-form-stack" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ec_guest_list_bulk_add">
				<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
				<?php if ( $photo_names ) : ?>
					<input type="hidden" name="names_source" value="photo">
				<?php endif; ?>
				<?php wp_nonce_field( 'ec_guest_list_bulk_add_' . $event_id, '_wpnonce', false ); ?>
				<?php if ( null !== $image_review ) : ?>
					<?php if ( $photo_names ) : ?>
						<p class="notice notice-info" role="status">
							<?php
							printf(
								/* translators: %d: number of names read from the photo. */
								esc_html( _n( 'We read %d name from your photo. Nothing is added yet: check the list below, fix any mistakes, then tap Add names.', 'We read %d names from your photo. Nothing is added yet: check the list below, fix any mistakes, then tap Add names.', (int) $image_review['count'], 'extrachill-events' ) ),
								(int) $image_review['count']
							);
							?>
						</p>
					<?php else : ?>
						<p class="notice notice-error" role="status"><?php esc_html_e( 'We couldn\'t read any names from that photo. Try a clearer photo, or type the names.', 'extrachill-events' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<label for="ec-import-names"><?php esc_html_e( 'Type or paste names, one per line. "Jake +2" adds Jake with 2 guests.', 'extrachill-events' ); ?></label>
				<textarea id="ec-import-names" name="names" rows="<?php echo esc_attr( (string) ( $photo_names ? min( 20, max( 5, $image_review['count'] + 1 ) ) : 5 ) ); ?>" autocomplete="off"><?php echo null !== $image_review ? esc_textarea( $image_review['names'] ) : ''; ?></textarea>
				<label for="ec-import-file"><?php esc_html_e( 'Add a file: a photo or screenshot of a list, a ticket buyer spreadsheet, or a text file of names. Photos are read for you to check before anything is added.', 'extrachill-events' ); ?></label>
				<input type="file" id="ec-import-file" name="names_file" accept=".csv,.txt,text/csv,text/plain,image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif">
				<label for="ec-import-list-name"><?php esc_html_e( 'Add to list (leave blank for the guest list)', 'extrachill-events' ); ?></label>
				<input type="text" id="ec-import-list-name" name="list" maxlength="<?php echo esc_attr( (string) EXTRACHILL_EVENTS_DOOR_LIST_NAME_MAX ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Guest list', 'extrachill-events' ); ?>" list="ec-import-lists">
				<datalist id="ec-import-lists">
					<?php foreach ( $door_lists as $door_list_name ) : ?>
						<option value="<?php echo esc_attr( $door_list_name ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<button type="submit" class="button-primary button-medium"><?php esc_html_e( 'Add names', 'extrachill-events' ); ?></button>
			</form>
			<?php if ( '' !== trim( $add_html ) ) : ?>
				<details id="ec-guest-list-add"<?php echo isset( $_GET['ec_guest_added'] ) ? ' open' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after our own redirect. ?>>
					<summary><?php esc_html_e( 'Add one guest and send them a pass link', 'extrachill-events' ); ?></summary>
					<?php echo $add_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/guest-list-management.php. ?>
				</details>
			<?php endif; ?>
		<?php else : ?>
			<p><?php esc_html_e( 'Turn the guest list on in Guest list settings to add names.', 'extrachill-events' ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== trim( $import_html ) ) : ?>
			<details id="ec-eventbrite-options"<?php echo $vendor_imported ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Eventbrite and venue show-updates options', 'extrachill-events' ); ?></summary>
				<?php echo $import_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/eventbrite-import.php. ?>
			</details>
		<?php endif; ?>
	</details>

	<?php if ( null !== $team ) : ?>
	<details id="ec-team" class="ec-surface-card ec-card-padding"<?php echo 'team' === $open_section ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Team', 'extrachill-events' ); ?></summary>
		<?php if ( 'added' === $staff_notice ) : ?>
			<p class="notice notice-success" role="status"><?php esc_html_e( 'Added to your team. They can check people in once they log in with that email.', 'extrachill-events' ); ?></p>
		<?php elseif ( 'access' === $staff_notice ) : ?>
			<p class="notice notice-success" role="status"><?php esc_html_e( 'Access saved.', 'extrachill-events' ); ?></p>
		<?php endif; ?>
		<p>
			<?php
			/* translators: %s: venue or promoter name. */
			printf( esc_html__( 'Your team at %s. Switch someone off to take away their access for now; switch them back on any time, no new invite needed.', 'extrachill-events' ), esc_html( $team['name'] ) );
			?>
		</p>
		<?php if ( $team['members'] ) : ?>
			<ul class="ec-door-list__rows">
				<?php foreach ( $team['members'] as $member ) : ?>
					<li class="ec-door-list__row" data-team-member="<?php echo esc_attr( (string) $member['user_id'] ); ?>">
						<span class="ec-door-list__name"><?php echo esc_html( $member['name'] ); ?></span>
						<?php if ( $member['is_owner'] ) : ?>
							<span class="ec-door-list__status"><?php esc_html_e( 'Owner', 'extrachill-events' ); ?></span>
						<?php elseif ( 'invited' === $member['status'] ) : ?>
							<span class="ec-door-list__status"><?php esc_html_e( 'Invited', 'extrachill-events' ); ?></span>
						<?php endif; ?>
						<?php if ( $member['can_switch'] ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="ec_team_member_access">
								<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
								<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $member['user_id'] ); ?>">
								<input type="hidden" name="enabled" value="<?php echo $member['on'] ? '0' : '1'; ?>">
								<input type="hidden" name="expected_version" value="<?php echo esc_attr( (string) $member['version'] ); ?>">
								<?php wp_nonce_field( 'ec_team_member_access_' . $event_id, '_wpnonce', false ); ?>
								<?php if ( $member['on'] ) : ?>
									<button type="submit" class="button-primary button-small" role="switch" aria-checked="true" aria-label="<?php /* translators: %s: team member name. */ echo esc_attr( sprintf( __( 'Access for %s', 'extrachill-events' ), $member['name'] ) ); ?>"><?php esc_html_e( 'Access: On', 'extrachill-events' ); ?></button>
								<?php else : ?>
									<button type="submit" class="button-secondary button-small" role="switch" aria-checked="false" aria-label="<?php /* translators: %s: team member name. */ echo esc_attr( sprintf( __( 'Access for %s', 'extrachill-events' ), $member['name'] ) ); ?>"><?php esc_html_e( 'Access: Off', 'extrachill-events' ); ?></button>
								<?php endif; ?>
							</form>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<form class="ec-form-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_team_member_add">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php wp_nonce_field( 'ec_team_member_add_' . $event_id, '_wpnonce', false ); ?>
			<label for="ec-team-member-email"><?php esc_html_e( 'Add team member: their email', 'extrachill-events' ); ?></label>
			<input type="email" id="ec-team-member-email" name="email" required autocomplete="off">
			<button type="submit" class="button-primary button-medium"><?php esc_html_e( 'Add team member', 'extrachill-events' ); ?></button>
		</form>
	</details>
	<?php endif; ?>

	<details id="ec-bands" class="ec-surface-card ec-card-padding"<?php echo 'bands' === $open_section ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Bands', 'extrachill-events' ); ?></summary>
		<?php if ( $door_bands ) : ?>
			<p class="ec-door-list__note" data-host-screen-bands><?php echo esc_html( implode( ' · ', $door_bands ) ); ?></p>
		<?php endif; ?>
		<?php echo $bands_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/guest-list-management.php. ?>
	</details>

	<details id="ec-guest-list-settings" class="ec-surface-card ec-card-padding"<?php echo 'guest-list-settings' === $open_section || $settings_saved ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Guest list settings', 'extrachill-events' ); ?></summary>
		<?php if ( $settings_saved ) : ?>
			<p class="notice notice-success" role="status"><?php esc_html_e( 'Guest list settings saved.', 'extrachill-events' ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_guest_list_toggle">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<input type="hidden" name="enabled" value="<?php echo $guest_list_on ? '0' : '1'; ?>">
			<?php wp_nonce_field( 'ec_guest_list_toggle_' . $event_id, '_wpnonce', false ); ?>
			<p>
				<?php echo esc_html( $guest_list_on ? __( 'The guest list is on. Turning it off closes it to new names; everyone already on it stays on the door.', 'extrachill-events' ) : __( 'The guest list is closed to new names. Everyone already on it stays on the door.', 'extrachill-events' ) ); ?>
				<?php if ( $guest_list_on ) : ?>
					<button type="submit" class="button-secondary button-small" role="switch" aria-checked="true"><?php esc_html_e( 'Turn off', 'extrachill-events' ); ?></button>
				<?php else : ?>
					<button type="submit" class="button-primary button-small" role="switch" aria-checked="false"><?php esc_html_e( 'Turn on', 'extrachill-events' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<div id="ec-guest-list-management">
			<?php echo $settings_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/guest-list-management.php. ?>
		</div>
		<?php if ( $going_rows ) : ?>
			<details id="ec-going-no-pass">
				<summary><?php esc_html_e( 'Going, no pass', 'extrachill-events' ); ?></summary>
				<p><?php esc_html_e( 'Marked Going on the event page. They have no pass to check in.', 'extrachill-events' ); ?></p>
				<ul>
					<?php foreach ( $going_rows as $going_row ) : ?>
						<li>
							<?php echo esc_html( (string) $going_row['display_name'] ); ?>
							<?php if ( '' !== (string) ( $going_row['marked_at'] ?? '' ) ) : ?>
								(<?php echo esc_html( (string) $going_row['marked_at'] ); ?>)
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<p class="ec-door-list__note"><?php esc_html_e( 'Ticket prices, types and codes have their own page.', 'extrachill-events' ); ?> <a href="<?php echo esc_url( $ticket_setup_url ); ?>" data-ticket-setup-link><?php esc_html_e( 'Ticket setup', 'extrachill-events' ); ?></a></p>
	</details>

	<details id="ec-share-link" class="ec-surface-card ec-card-padding"<?php echo 'share-link' === $open_section ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Share link & QR', 'extrachill-events' ); ?></summary>
		<?php echo $share_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/guest-list-management.php. ?>
		<?php if ( '' !== $buy_tickets_qr ) : ?>
			<div id="ec-door-buy-tickets">
				<h3><?php esc_html_e( 'Buy tickets', 'extrachill-events' ); ?></h3>
				<p><?php esc_html_e( 'Walk-ups can scan this to buy on their phone. Sales stay open through the show.', 'extrachill-events' ); ?></p>
				<img src="<?php echo esc_url( $buy_tickets_qr ); ?>" width="250" height="250" alt="<?php esc_attr_e( 'Buy tickets QR code', 'extrachill-events' ); ?>">
				<p><a href="<?php echo esc_url( $buy_tickets_url ); ?>"><?php esc_html_e( 'Open the ticket page', 'extrachill-events' ); ?></a></p>
				<p><a class="button-secondary button-small" href="<?php echo esc_url( add_query_arg( 'download', '1', $buy_tickets_qr ) ); ?>"><?php esc_html_e( 'Download Buy tickets QR', 'extrachill-events' ); ?></a></p>
			</div>
		<?php endif; ?>
	</details>

	<?php if ( '' !== trim( $owners_html ) ) : ?>
	<details id="ec-owners-list" class="ec-surface-card ec-card-padding"<?php echo 'owners-list' === $open_section ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Owner\'s list', 'extrachill-events' ); ?></summary>
		<?php echo $owners_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/owner-guest-list.php. ?>
	</details>
	<?php endif; ?>

	<?php
	if ( '' !== $door_list_csv_url ) {
		include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/show-ticket-report.php';
	}
	?>
</div>
