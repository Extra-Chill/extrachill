<?php
/**
 * Host screen on /guest-list (extrachill#1246, #1702).
 *
 * Rendered by extrachill_events_render_guest_list_door() for people who
 * manage the event, and nothing else. Check-in comes first: the show
 * title, then one find-a-name box over every list, then the lists, each a
 * collapsible A to Z section (extrachill#1143): the guest list first, then
 * the host's named lists, Extra Chill tickets, Eventbrite imports and the
 * venue's or promoter's standing lists. Big green Check in buttons. Checked-in names show a green check mark and a green "Checked in" state.
 * Below the list: paste/upload names, the pass image, and the host tools
 * (guest list settings, counts, share link and QR, band invites and
 * requests, owner's lists) in a collapsible section. No directions, map,
 * related events, or other listing chrome.
 *
 * A name holding several passes (a primary with its "+N" rows, or one
 * ticket order) is one row (extrachill#2178): "X of N in", a Check in one
 * more button (`actions.redeemDoorGroupNext`, one pass per tap, primary
 * first), and a Name the rest form for the companion passes still out,
 * posting to extrachill/rename-guest-list-passes so each named person
 * gets their own row and checks in on their own.
 *
 * Interactive through the `extrachill/events` store (extrachill#2030):
 * Check in (`actions.redeemDoorRow`, assets/js/interactivity/rsvp-pass.js)
 * posts to extrachill/redeem-event-pass; find a name, Remove confirms, and
 * copy buttons come from assets/js/interactivity/guest-list-management.js.
 * The root carries the door context, each row its own
 * (extrachill_events_door_row_context()).
 *
 * Ships no CSS of its own: theme classes, allow-listed in
 * RsvpPassDesignSystemTest.php.
 *
 * @package ExtraChillEvents
 *
 * @var int        $event_id        Event post ID.
 * @var string     $event_title     Show title.
 * @var string     $pass_image_url  The host's pass image, or ''.
 * @var string     $pass_image_alt  Its alt text.
 * @var array[]    $door_rows       extrachill_events_guest_list_door_rows() result.
 * @var array[]    $going_rows      extrachill_events_guest_list_going_rows() result.
 * @var bool       $has_guest_list  Whether the event has a guest list page for guests (perk on or tickets).
 * @var string     $host_tools_html extrachill_events_guest_list_host_tools_html() result.
 * @var bool       $host_tools_open Whether the host tools section starts open.
 * @var int[]|null $added_counts    [ added, already listed, not added ] after an add, else null.
 * @var array|null $image_review    `{ names, count }` read from a photo, awaiting the host's check, else null.
 * @var string     $buy_tickets_url   Event ticket page while the sale is open, else ''.
 * @var string     $buy_tickets_qr    Buy tickets QR image URL, '' while the sale is closed.
 * @var array|null $ticket_report     Sales report (extrachill/get-show-ticket-report), or null.
 * @var string     $door_list_csv_url Nonced door list CSV download, or ''.
 * @var array      $door_context    Door list root context (event, find-a-name state).
 * @var array[]    $door_sections   extrachill_events_door_list_sections() result: one collapsible, A to Z section per list (extrachill#1143).
 * @var string[]   $door_lists      The host's named lists, suggested in "Add to list".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div id="ec-guest-list-door" class="ec-guest-list-door ec-door-list ec-surface-card ec-card-padding ec-narrow-column" data-event-id="<?php echo esc_attr( (string) $event_id ); ?>"<?php echo extrachill_events_rsvp_pass_root_attributes( $door_context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
	<h1 class="ec-guest-list__heading"><?php echo esc_html( $event_title ); ?></h1>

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

	<?php if ( empty( $door_rows ) ) : ?>
		<p class="notice notice-info">
			<?php
			if ( $has_guest_list ) {
				esc_html_e( 'No one is on the list yet.', 'extrachill-events' );
			} else {
				esc_html_e( 'The guest list is off for this show. Turn it on under Host tools below.', 'extrachill-events' );
			}
			?>
		</p>
	<?php else : ?>
		<?php if ( count( $door_rows ) > 1 ) : ?>
			<label><?php esc_html_e( 'Find a name', 'extrachill-events' ); ?>
				<input type="search" autocomplete="off" data-door-list-filter data-wp-on--input="actions.filterDoorList" data-no-match="<?php esc_attr_e( 'No names match.', 'extrachill-events' ); ?>" aria-controls="ec-guest-list-door-rows">
			</label>
			<p role="status" aria-live="polite" data-door-list-filter-status data-wp-text="context.doorFilterStatus"></p>
		<?php endif; ?>
		<div id="ec-guest-list-door-rows">
			<?php $door_index = 0; ?>
			<?php foreach ( $door_sections as $door_section ) : ?>
				<details open data-door-section="<?php echo esc_attr( (string) $door_section['key'] ); ?>">
					<summary>
						<?php
						printf(
							/* translators: 1: list name, e.g. "Guest list" or "WholyTickets", 2: names on it. */
							esc_html__( '%1$s (%2$d)', 'extrachill-events' ),
							esc_html( extrachill_events_door_section_title( $door_section ) ),
							count( $door_section['rows'] )
						);
						?>
					</summary>
					<ul class="ec-door-list__rows">
						<?php foreach ( extrachill_events_guest_list_door_groups( $door_section['rows'] ) as $door_party ) : ?>
							<?php if ( count( $door_party ) > 1 ) : ?>
								<?php
								$door_group_ctx = extrachill_events_door_group_context( $door_party, $door_index++ );
								$door_rest      = extrachill_events_door_group_renamable_rows( $door_party );
								$door_all_in    = ! empty( $door_group_ctx['checkedIn'] );
								$door_name      = (string) $door_party[0]['name'];
								?>
								<li class="ec-door-list__row" data-door-group="<?php echo esc_attr( $door_group_ctx['doorGroup'] ); ?>" <?php echo extrachill_events_interactivity_context( $door_group_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?> data-wp-style--display="state.doorRowDisplay">
									<span class="ec-door-list__name">
										<span class="ec-door-list__check" aria-hidden="true"<?php echo $door_all_in ? '' : ' style="display:none"'; ?> data-wp-style--display="context.checkedDisplay"><svg class="ec-door-list__check-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="color:var(--success-color);vertical-align:-0.125em" aria-hidden="true" focusable="false"><path d="M4 12.5l5 5L20 6.5"/></svg></span>
										<?php echo esc_html( $door_name ); ?>
									</span>
									<span class="ec-door-list__count" role="status" aria-live="polite" data-wp-text="context.groupStatus"><?php echo esc_html( (string) $door_group_ctx['groupStatus'] ); ?></span>
									<button type="button" class="button-success button-large ec-door-list__redeem"<?php echo $door_all_in ? ' style="display:none"' : ''; ?> data-wp-on--click="actions.redeemDoorGroupNext" data-wp-bind--disabled="context.busy" data-wp-style--display="context.redeemDisplay"><?php esc_html_e( 'Check in one more', 'extrachill-events' ); ?></button>
									<button type="button" class="button-success button-large ec-door-list__checked-in" disabled<?php echo $door_all_in ? '' : ' style="display:none"'; ?> data-wp-style--display="context.checkedDisplay"><?php esc_html_e( 'All checked in', 'extrachill-events' ); ?></button>
									<?php if ( $door_rest ) : ?>
										<details>
											<summary><?php esc_html_e( 'Name the rest', 'extrachill-events' ); ?></summary>
											<form class="ec-form-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="ec_guest_list_name_rest">
												<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
												<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_list_name_rest_' . $event_id ) ); ?>">
												<p>
													<?php
													/* translators: %s: name the passes are listed under. */
													printf( esc_html__( 'Type a name for anyone who will come in on their own. Leave a line blank to keep it under %s.', 'extrachill-events' ), esc_html( $door_name ) );
													?>
												</p>
												<?php foreach ( $door_rest as $door_rest_row ) : ?>
													<?php $door_rest_name = '' !== (string) ( $door_rest_row['guest_name'] ?? '' ) ? (string) $door_rest_row['guest_name'] : (string) $door_rest_row['name']; ?>
													<label><?php echo esc_html( $door_rest_name ); ?>
														<input type="text" name="names[<?php echo esc_attr( (string) $door_rest_row['code'] ); ?>]" data-pass-code="<?php echo esc_attr( (string) $door_rest_row['code'] ); ?>" maxlength="100" autocomplete="off">
													</label>
												<?php endforeach; ?>
												<button type="submit" class="button-secondary button-small"><?php esc_html_e( 'Save names', 'extrachill-events' ); ?></button>
											</form>
										</details>
									<?php endif; ?>
								</li>
								<?php continue; ?>
							<?php endif; ?>
							<?php $door_row = $door_party[0]; ?>
							<?php
							$is_attendee  = 'attendee' === $door_row['kind'];
							$door_row_ctx = extrachill_events_door_row_context( $door_row, $door_index++ );
							?>
							<li class="ec-door-list__row" data-door-group="<?php echo esc_attr( $door_row_ctx['doorGroup'] ); ?>" <?php echo extrachill_events_interactivity_context( $door_row_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?> data-wp-style--display="state.doorRowDisplay">
								<span class="ec-door-list__name">
									<?php if ( $door_row['checked_in'] ) : ?>
										<span class="ec-door-list__check" aria-hidden="true"><svg class="ec-door-list__check-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="color:var(--success-color);vertical-align:-0.125em" aria-hidden="true" focusable="false"><path d="M4 12.5l5 5L20 6.5"/></svg></span>
									<?php else : ?>
										<span class="ec-door-list__check" aria-hidden="true" style="display:none" data-wp-style--display="context.checkedDisplay"><svg class="ec-door-list__check-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="color:var(--success-color);vertical-align:-0.125em" aria-hidden="true" focusable="false"><path d="M4 12.5l5 5L20 6.5"/></svg></span>
									<?php endif; ?>
									<?php echo esc_html( (string) $door_row['name'] ); ?>
								</span>
								<?php if ( '' !== (string) ( $door_row['added_by'] ?? '' ) ) : ?>
									<span class="ec-door-list__status">
										<?php
										/* translators: %s: name of the host who added the guest. */
										printf( esc_html__( 'Added by %s', 'extrachill-events' ), esc_html( (string) $door_row['added_by'] ) );
										?>
									</span>
								<?php endif; ?>
								<?php if ( $door_row['checked_in'] ) : ?>
									<button type="button" class="button-success button-large ec-door-list__checked-in" disabled><?php esc_html_e( 'Checked in', 'extrachill-events' ); ?></button>
								<?php else : ?>
									<?php if ( $is_attendee ) : ?>
										<button type="button" class="button-success button-large ec-door-list__redeem" data-user-id="<?php echo esc_attr( (string) $door_row['user_id'] ); ?>" data-wp-on--click="actions.redeemDoorRow" data-wp-bind--disabled="context.busy" data-wp-style--display="context.redeemDisplay"><?php esc_html_e( 'Check in', 'extrachill-events' ); ?></button>
									<?php else : ?>
										<button type="button" class="button-success button-large ec-door-list__redeem" data-pass-code="<?php echo esc_attr( (string) $door_row['code'] ); ?>" data-wp-on--click="actions.redeemDoorRow" data-wp-bind--disabled="context.busy" data-wp-style--display="context.redeemDisplay"><?php esc_html_e( 'Check in', 'extrachill-events' ); ?></button>
									<?php endif; ?>
									<button type="button" class="button-success button-large ec-door-list__checked-in" disabled style="display:none" data-wp-style--display="context.checkedDisplay" data-wp-bind--title="context.checkedTitle"><?php esc_html_e( 'Checked in', 'extrachill-events' ); ?></button>
								<?php endif; ?>
								<?php if ( ! $door_row['checked_in'] && ! $is_attendee ) : ?>
									<?php if ( empty( $door_row['owner_list'] ) ) : ?>
										<?php $guest_name = (string) ( $door_row['guest_name'] ?? '' ); ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo extrachill_events_confirm_form_attributes( sprintf( /* translators: %s: guest name. */ __( 'Take %s off the guest list?', 'extrachill-events' ), '' !== $guest_name ? $guest_name : __( 'this guest', 'extrachill-events' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
											<input type="hidden" name="action" value="ec_guest_list_remove">
											<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
											<input type="hidden" name="code" value="<?php echo esc_attr( (string) $door_row['code'] ); ?>">
											<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_list_remove_' . $event_id ) ); ?>">
											<button type="submit" class="button-danger button-small"><?php esc_html_e( 'Remove', 'extrachill-events' ); ?></button>
										</form>
									<?php endif; ?>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $buy_tickets_qr ) : ?>
		<section id="ec-door-buy-tickets" class="ec-surface-card ec-card-padding">
			<h2><?php esc_html_e( 'Buy tickets', 'extrachill-events' ); ?></h2>
			<p><?php esc_html_e( 'Walk-ups can scan this to buy on their phone. Sales stay open through the show.', 'extrachill-events' ); ?></p>
			<img src="<?php echo esc_url( $buy_tickets_qr ); ?>" width="250" height="250" alt="<?php esc_attr_e( 'Buy tickets QR code', 'extrachill-events' ); ?>">
			<p><a href="<?php echo esc_url( $buy_tickets_url ); ?>"><?php esc_html_e( 'Open the ticket page', 'extrachill-events' ); ?></a></p>
			<p><a class="button-secondary button-small" href="<?php echo esc_url( add_query_arg( 'download', '1', $buy_tickets_qr ) ); ?>"><?php esc_html_e( 'Download Buy tickets QR', 'extrachill-events' ); ?></a></p>
		</section>
	<?php endif; ?>

	<?php if ( $has_guest_list ) : ?>
		<form class="ec-form-stack" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_guest_list_bulk_add">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php wp_nonce_field( 'ec_guest_list_bulk_add_' . $event_id, '_wpnonce', false ); ?>
			<?php if ( null !== $image_review ) : ?>
				<?php if ( $image_review['count'] > 0 ) : ?>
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
			<label for="ec-guest-list-door-names"><?php esc_html_e( 'Paste names, one per line', 'extrachill-events' ); ?></label>
			<textarea id="ec-guest-list-door-names" name="names" rows="<?php echo esc_attr( (string) ( null !== $image_review && $image_review['count'] > 0 ? min( 20, max( 5, $image_review['count'] + 1 ) ) : 5 ) ); ?>" autocomplete="off"><?php echo null !== $image_review ? esc_textarea( $image_review['names'] ) : ''; ?></textarea>
			<label for="ec-guest-list-door-file"><?php esc_html_e( 'Or upload a CSV or TXT file, one name per line', 'extrachill-events' ); ?></label>
			<input type="file" id="ec-guest-list-door-file" name="names_file" accept=".csv,.txt,text/csv,text/plain">
			<label for="ec-guest-list-door-image"><?php esc_html_e( 'Or a photo or screenshot of a list (JPG, PNG, HEIC, or WebP, up to 10 MB). We\'ll show you the names to check before anything is added.', 'extrachill-events' ); ?></label>
			<input type="file" id="ec-guest-list-door-image" name="names_image" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif">
			<label for="ec-guest-list-door-list"><?php esc_html_e( 'Add to list (leave blank for the guest list, or type a list name like WholyTickets)', 'extrachill-events' ); ?></label>
			<input type="text" id="ec-guest-list-door-list" name="list" maxlength="<?php echo esc_attr( (string) EXTRACHILL_EVENTS_DOOR_LIST_NAME_MAX ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Guest list', 'extrachill-events' ); ?>" list="ec-guest-list-door-lists">
			<datalist id="ec-guest-list-door-lists">
				<?php foreach ( $door_lists as $door_list_name ) : ?>
					<option value="<?php echo esc_attr( $door_list_name ); ?>"></option>
				<?php endforeach; ?>
			</datalist>
			<button type="submit" class="button-primary button-medium"><?php esc_html_e( 'Add names', 'extrachill-events' ); ?></button>
		</form>
	<?php endif; ?>

	<?php if ( '' !== $pass_image_url ) : ?>
		<img class="ec-rsvp-pass__art" src="<?php echo esc_url( $pass_image_url ); ?>" alt="<?php echo esc_attr( $pass_image_alt ); ?>" decoding="async">
	<?php endif; ?>
</div>

<details id="ec-host-tools" class="ec-narrow-column" <?php echo $host_tools_open ? 'open' : ''; ?>>
	<summary><?php esc_html_e( 'Host tools: sales report, door list download, guest list settings, share link and QR, owner\'s lists', 'extrachill-events' ); ?></summary>
	<?php if ( $going_rows ) : ?>
		<section class="ec-surface-card ec-card-padding">
			<h3><?php esc_html_e( 'Going, no pass', 'extrachill-events' ); ?></h3>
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
		</section>
	<?php endif; ?>
	<?php
	if ( '' !== $door_list_csv_url ) {
		include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/show-ticket-report.php';
	}
	?>
	<?php echo $host_tools_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the guest list and owner's list templates. ?>
</details>
