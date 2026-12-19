<?php
/**
 * Door view on /guest-list (extrachill#1246, #1702, #2185, #2231).
 *
 * Rendered by extrachill_events_render_guest_list_door() for people who
 * manage the event (hosts and door staff), and nothing else. It is for
 * checking people in and nothing more; everything a host sets up lives on
 * /guest-list/setup/ (templates/guest-list-setup.php). Mobile first, top to
 * bottom:
 *
 * 1. One compact Back to event link (button-secondary button-small).
 * 2. A sticky header: the show's name and time, "N of M in" counted in
 *    people (every ticket of a multi-ticket order and every plus-one is one
 *    person), the guest list's on/off as small status text ("Guest list
 *    closed to new names" when off: every name already on the list stays
 *    here and checks in, extrachill#2386), and one Find a
 *    name box that filters as you type, with the Scan button beside it. One Setup link, only for people who
 *    may set the show up (extrachill_events_user_can_set_up_event()); door
 *    staff never see it.
 * 3. The named sections (extrachill#1143): the guest list first, then
 *    each named list, tickets, ticket vendors and standing lists, each A to
 *    Z with its own "X of Y in" in people. Checked-in names
 *    (`data-door-in`) sort to the end of their section, and Find a name
 *    still finds them. They are not faded (extrachill#2387): each reads
 *    ALREADY IN in large, high-contrast text with its time and source
 *    ("Checked in 10:42 pm · Wholly Ticket", `data-door-already-in`, a
 *    theme notice), and a tap on a name another phone already checked in
 *    shows the same. A search with no match reads "Not on the list" the
 *    same way, never small grey text. Each row gives the name the whole first
 *    line, then one small source line (extrachill_events_door_row_meta():
 *    the vendor, the band, "Photo import", or "Added by X"), a compact green
 *    Check in, and Remove tucked in a small More menu. A checked-in row
 *    shows Undo (extrachill#2391, `actions.undoDoorRow` and
 *    `actions.undoDoorGroupLast`): one tap, no dialog, through
 *    extrachill/redeem-event-pass with `undo`, for whoever made the
 *    check-in, anyone at the door within two minutes of it, and owners and
 *    managers always (extrachill_events_user_can_undo_check_in()). The
 *    counts drop by one and the row can check in again.
 *
 * "I'm with the band" (extrachill#2389): a band guest's row carries its
 * band (`data-door-band`), so Find a name matches the band's name and
 * shows all of its guests, and its source line reads "Door Test Band ·
 * N of M in" (extrachill_events_door_band_counts(): people in out of the
 * band's spots). Each check-in bumps every counter of that band
 * (`[data-door-count="band"]`).
 *
 * A name holding several passes (a primary with its "+N" rows, or one
 * ticket order) is one row (extrachill#2178): "X of N in", a Check in one
 * more button (`actions.redeemDoorGroupNext`, one pass per tap, primary
 * first), and a Name the rest form for the companion passes still out,
 * posting to extrachill/rename-guest-list-passes so each named person
 * gets their own row and checks in on their own.
 *
 * Scan (extrachill#2409): one compact Scan button (`data-door-scan-toggle`,
 * `actions.toggleDoorScan`) sits beside Find a name on the same row
 * (`.ec-door-header__find`). Closed, nothing else scan-related takes room,
 * so a search's answer (a matching row, ALREADY IN, Not on the list, the
 * walk-up add) renders right under the box, above the fold at 390x844. The
 * Scan a ticket form (`form[data-door-scan]`) is display: contents, so its
 * button joins that row and its panel (`data-door-scan-panel`, open while
 * `context.scanOpen`) wraps to a full-width line under it. Tapping Scan
 * opens the panel and starts the camera; tapping it again (it reads Close)
 * stops the camera and closes the panel.
 *
 * Scan a ticket (extrachill#2355), inside the open panel: a pass code or an
 * imported buyer's Eventbrite / Wholly Ticket barcode, typed in the Ticket
 * code field or sent by a scanner, checks that ticket in
 * (`actions.scanDoorTicket`). A second scan says when they checked in; a
 * scan matching nothing on this show says "Not on this list. Search by
 * name."
 *
 * Camera (extrachill#2360): the rear camera opens inline in the panel,
 * decodes QR and common 1D barcodes, and submits each code through the same
 * form (door-camera piece, assets/js/interactivity/door-camera.js). Stop
 * camera stops it and leaves the panel open with Scan with camera to start
 * again and the Ticket code field for typing and wedge scanners; if the
 * camera cannot start, the panel says why and focuses that field. The scan
 * result notices (the form's one role=alert / role=status live region) come
 * before the camera in the markup, and while the camera is on
 * (`ec-door-camera--on` on the form) they show in large text right above a
 * height-capped video, with Stop camera under it and the Ticket code field
 * below that, so at 390x844 door staff see "Checked in: Name" and Stop
 * camera without scrolling (extrachill#2370). While the panel is open the
 * header scrolls with the page instead of sticking.
 *
 * Walk-ups (extrachill#2392): when Find a name matches nobody, owners and
 * managers get one button reading Add "Name" and check in
 * (`actions.addDoorWalkUp`, from guest-list-management.js). One tap posts
 * the typed name to extrachill/add-guest-list-name with `walk_up`, which
 * adds it as "Walk-up, added by <name>" and checks them in, then says
 * "Checked in: Name" and counts them in. No dialog, no Setup. Door staff
 * (`$can_walk_up` false, extrachill#2408) get only "Not on the list": the
 * button and its notices are left out of the markup.
 *
 * No setup forms: no ticket, price, discount, import or team inputs.
 *
 * Interactive through the `extrachill/events` store (extrachill#2030):
 * Check in (`actions.redeemDoorRow`, assets/js/interactivity/rsvp-pass.js)
 * posts to extrachill/redeem-event-pass and counts the person in
 * (`countDoorCheckIn`, `[data-door-count]`) only once the server confirms.
 * A tap that does not save (no connection, or a refusal) leaves Check in
 * in place and shows a high-contrast inline error on the row
 * (`[data-door-row-error]`, "Didn't save, no connection. Tap to try
 * again.") until the next tap (extrachill#2390). Find a name and Remove
 * confirms come from assets/js/interactivity/guest-list-management.js.
 *
 * Theme classes plus the door rules in assets/css/single-event.css,
 * allow-listed in RsvpPassDesignSystemTest.php.
 *
 * @package ExtraChillEvents
 *
 * @var int      $event_id       Event post ID.
 * @var string   $event_title    Show title.
 * @var array    $heading        extrachill_events_host_screen_heading(): back_url, when, doors.
 * @var bool     $guest_list_on  Whether the guest list perk is on.
 * @var array[]  $door_rows      extrachill_events_guest_list_door_rows() result.
 * @var array{in: int, total: int} $door_count extrachill_events_door_headcount() for every row.
 * @var bool     $has_guest_list Whether the event has a guest list page for guests (perk on or tickets).
 * @var string   $setup_url      /guest-list/setup/ for people who may set the show up, else ''.
 * @var array    $door_context   Door list root context (event, find-a-name state).
 * @var array[]  $door_sections  extrachill_events_door_list_sections() result.
 * @var array<string, array{name: string, in: int, total: int}> $door_bands extrachill_events_door_band_counts() result.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * The row's band attribute and its "· N of M in" counter (extrachill#2389).
 *
 * @param array $row Door row.
 * @return array{0: string, 1: string} [ data-door-band attribute, counter markup ], both '' for non-band rows.
 */
$door_band_bits  = static function ( array $row ) use ( $door_bands ): array {
	$key = extrachill_events_door_row_band( $row );
	if ( '' === $key || ! isset( $door_bands[ $key ] ) ) {
		return array( '', '' );
	}
	$count = $door_bands[ $key ];
	return array(
		' data-door-band="' . esc_attr( $key ) . '"',
		' · <span data-door-count="band" data-door-band="' . esc_attr( $key ) . '" data-in="' . esc_attr( (string) $count['in'] ) . '" data-total="' . esc_attr( (string) $count['total'] ) . '">' . esc_html( extrachill_events_door_headcount_text( $count ) ) . '</span>',
	);
};
$door_check_icon = '<svg class="ec-door-list__check-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 12.5l5 5L20 6.5"/></svg>';
?>
<div id="ec-guest-list-door" class="ec-guest-list-door ec-door-list ec-fields-success ec-narrow-column" data-event-id="<?php echo esc_attr( (string) $event_id ); ?>"<?php echo extrachill_events_rsvp_pass_root_attributes( $door_context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
	<?php if ( '' !== $heading['back_url'] ) : ?>
		<p class="ec-door-list__back"><a class="button-secondary button-small" href="<?php echo esc_url( $heading['back_url'] ); ?>"><?php esc_html_e( 'Back to event', 'extrachill-events' ); ?></a></p>
	<?php endif; ?>

	<header class="ec-door-header" data-door-header>
		<h1 class="ec-door-header__title"><?php echo esc_html( $event_title ); ?></h1>
		<p class="ec-door-header__meta">
			<?php
			$door_when = array_filter(
				array(
					/* translators: %s: door time, e.g. "7:00 pm". */
					'' !== $heading['doors'] ? sprintf( __( 'Doors %s', 'extrachill-events' ), $heading['doors'] ) : '',
					(string) $heading['when'],
				)
			);
			?>
			<?php if ( $door_when ) : ?>
				<span data-host-screen-when><?php echo esc_html( implode( ' · ', $door_when ) ); ?></span>
			<?php endif; ?>
			<span class="ec-door-header__status" data-guest-list-status><?php echo esc_html( $guest_list_on ? __( 'Guest list on', 'extrachill-events' ) : __( 'Guest list closed to new names', 'extrachill-events' ) ); ?></span>
		</p>
		<p class="ec-door-header__count">
			<strong role="status" aria-live="polite" data-door-count="all" data-in="<?php echo esc_attr( (string) $door_count['in'] ); ?>" data-total="<?php echo esc_attr( (string) $door_count['total'] ); ?>"><?php echo esc_html( extrachill_events_door_headcount_text( $door_count ) ); ?></strong>
			<?php if ( '' !== $setup_url ) : ?>
				<a class="button-secondary button-small" href="<?php echo esc_url( $setup_url ); ?>" data-door-setup-link><?php esc_html_e( 'Setup', 'extrachill-events' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
		// Find a name and one Scan button share a row (extrachill#2409). Closed,
		// scanning takes no more room than that button, so a search's answer
		// renders right under the box. Find a name is always there, even on an
		// empty list, so door staff can find a name and owners can add a walk-up
		// (extrachill#2392, #2408).
		?>
		<div class="ec-door-header__find">
			<input type="search" class="ec-door-header__search" autocomplete="off" placeholder="<?php esc_attr_e( 'Find a name', 'extrachill-events' ); ?>" aria-label="<?php esc_attr_e( 'Find a name', 'extrachill-events' ); ?>" data-door-list-filter data-wp-on--input="actions.filterDoorList" data-no-match="<?php esc_attr_e( 'Not on the list', 'extrachill-events' ); ?>" data-close-name="<?php /* translators: %s: names on the list spelled one or two letters differently from the search. */ esc_attr_e( 'Not on the list. Close name: %s (different spelling)', 'extrachill-events' ); ?>" aria-controls="ec-guest-list-door-rows">
			<?php if ( ! empty( $door_rows ) ) : ?>
				<form class="ec-door-scan" data-door-scan <?php echo extrachill_events_interactivity_context( extrachill_events_door_scan_context() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?> data-wp-on--submit="actions.scanDoorTicket" data-wp-class--ec-door-camera--on="context.cameraOn" data-wp-class--ec-door-scan--open="context.scanOpen">
					<button type="button" class="button-primary button-small ec-door-scan__toggle" aria-expanded="false" aria-controls="ec-door-scan-panel" data-door-scan-toggle data-wp-bind--aria-expanded="context.scanOpen" data-wp-on--click="actions.toggleDoorScan"><span data-wp-bind--hidden="context.scanOpen"><?php esc_html_e( 'Scan', 'extrachill-events' ); ?></span><span hidden data-wp-bind--hidden="!context.scanOpen"><?php esc_html_e( 'Close', 'extrachill-events' ); ?></span></button>
					<div id="ec-door-scan-panel" class="ec-form-stack ec-door-scan__panel" hidden data-door-scan-panel data-wp-bind--hidden="!context.scanOpen">
						<p class="notice notice-error" role="alert" hidden data-door-camera-error data-wp-bind--hidden="!context.cameraError" data-wp-text="context.cameraMessage"></p>
						<?php // The one scan result live region sits above the camera so it stays in view while scanning (extrachill#2370). ?>
						<p class="notice notice-error ec-door-camera__result" role="alert" hidden data-door-scan-result data-wp-bind--hidden="!context.scanError" data-wp-text="context.scanMessage"></p>
						<p class="notice notice-success ec-door-camera__result" role="status" hidden data-door-scan-result data-wp-bind--hidden="!context.scanSuccess" data-wp-text="context.scanMessage"></p>
						<div class="ec-door-camera" hidden data-door-camera data-wp-bind--hidden="!context.cameraOn">
							<video class="ec-door-camera__video" data-door-camera-video playsinline muted aria-label="<?php esc_attr_e( 'Camera view. Hold a ticket code in the frame.', 'extrachill-events' ); ?>"></video>
							<button type="button" class="button-secondary button-large ec-door-camera__stop" data-door-camera-stop data-wp-on--click="actions.stopDoorCamera"><?php esc_html_e( 'Stop camera', 'extrachill-events' ); ?></button>
						</div>
						<button type="button" class="button-primary button-large ec-door-camera__start" data-door-camera-start data-wp-on--click="actions.startDoorCamera" data-wp-bind--hidden="context.cameraOn" data-wp-bind--disabled="context.cameraStarting"><?php esc_html_e( 'Scan with camera', 'extrachill-events' ); ?></button>
						<?php // Typed codes and wedge scanners (extrachill#2355). ?>
						<label for="ec-door-scan"><?php esc_html_e( 'Ticket code', 'extrachill-events' ); ?></label>
						<input type="text" id="ec-door-scan" name="scan_code" maxlength="191" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="go" placeholder="<?php esc_attr_e( 'Pass code or ticket barcode', 'extrachill-events' ); ?>">
						<button type="submit" class="button-success button-medium" data-wp-bind--disabled="context.scanBusy"><?php esc_html_e( 'Check in ticket', 'extrachill-events' ); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php // A clear answer at arm's length: large, high-contrast, not small grey text (extrachill#2387). ?>
		<p class="notice notice-error" role="status" aria-live="polite" hidden data-door-list-filter-status data-wp-bind--hidden="!context.doorFilterStatus" data-wp-text="context.doorFilterStatus"></p>
		<?php if ( ! empty( $can_walk_up ) ) : ?>
			<?php // No match: one tap adds the typed name as a walk-up and checks them in (extrachill#2392); owners and managers only (extrachill#2408). ?>
			<button type="button" class="button-success button-large" hidden data-door-walk-up data-walk-up-label="<?php /* translators: %s: name typed in Find a name. */ esc_attr_e( 'Add "%s" and check in', 'extrachill-events' ); ?>" data-wp-bind--hidden="!context.doorWalkUpName" data-wp-bind--disabled="context.doorWalkUpBusy" data-wp-on--click="actions.addDoorWalkUp" data-wp-text="context.doorWalkUpLabel"></button>
			<p class="notice notice-success" role="status" hidden data-door-walk-up-result data-wp-bind--hidden="!context.doorWalkUpDone" data-wp-text="context.doorWalkUpMessage"></p>
			<p class="notice notice-error" role="alert" hidden data-door-walk-up-result data-wp-bind--hidden="!context.doorWalkUpError" data-wp-text="context.doorWalkUpMessage"></p>
		<?php endif; ?>
	</header>
	<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'working-the-door' ) ); ?>" data-ec-track="docs-help-working-the-door"><?php esc_html_e( 'How does this work?', 'extrachill-events' ); ?></a></p>

	<?php if ( empty( $door_rows ) ) : ?>
		<?php if ( $has_guest_list ) : ?>
			<p class="notice notice-info"><?php echo esc_html( '' !== $setup_url ? __( 'No one is on the list yet. Add names in Setup.', 'extrachill-events' ) : __( 'No one is on the list yet.', 'extrachill-events' ) ); ?></p>
		<?php endif; ?>
		<?php // Find a name controls this (empty) list, so a typed name offers the walk-up add to owners and managers. ?>
		<div id="ec-guest-list-door-rows"></div>
	<?php else : ?>
		<div id="ec-guest-list-door-rows">
			<?php $door_index = 0; ?>
			<?php foreach ( $door_sections as $door_section ) : ?>
				<?php
				$section_count = extrachill_events_door_headcount( $door_section['rows'] );
				$section_title = extrachill_events_door_section_title( $door_section );
				?>
				<details open class="ec-door-section" data-door-section="<?php echo esc_attr( (string) $door_section['key'] ); ?>">
					<summary class="ec-door-section__heading">
						<span class="ec-door-section__name"><?php echo esc_html( $section_title ); ?></span>
						<span class="ec-door-section__count" data-door-count="section" data-in="<?php echo esc_attr( (string) $section_count['in'] ); ?>" data-total="<?php echo esc_attr( (string) $section_count['total'] ); ?>"><?php echo esc_html( extrachill_events_door_headcount_text( $section_count ) ); ?></span>
					</summary>
					<ul class="ec-door-list__rows">
						<?php foreach ( extrachill_events_door_section_groups( $door_section['rows'] ) as $door_party ) : ?>
							<?php $door_row_in = extrachill_events_door_group_is_in( $door_party ) ? ' data-door-in' : ''; ?>
							<?php if ( count( $door_party ) > 1 ) : ?>
								<?php
								$door_group_ctx = extrachill_events_door_group_context( $door_party, $door_index++ );
								$door_rest      = extrachill_events_door_group_renamable_rows( $door_party );
								$door_all_in    = ! empty( $door_group_ctx['checkedIn'] );
								$door_name      = (string) $door_party[0]['name'];
								$door_meta      = extrachill_events_door_row_meta( $door_party[0] );
								$door_band      = $door_band_bits( $door_party[0] );
								?>
								<li class="ec-door-list__row"<?php echo $door_row_in . $door_band[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute; band key escaped by $door_band_bits. ?> data-door-group="<?php echo esc_attr( $door_group_ctx['doorGroup'] ); ?>" <?php echo extrachill_events_interactivity_context( $door_group_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?> data-wp-style--display="state.doorRowDisplay">
									<span class="ec-door-list__name">
										<span class="ec-door-list__check" aria-hidden="true"<?php echo $door_all_in ? '' : ' style="display:none"'; ?> data-wp-style--display="context.checkedDisplay"><?php echo $door_check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?></span>
										<?php echo esc_html( $door_name ); ?>
									</span>
									<span class="ec-door-list__status">
										<span class="ec-door-list__count" role="status" aria-live="polite" data-wp-text="context.groupStatus"><?php echo esc_html( (string) $door_group_ctx['groupStatus'] ); ?></span>
										<?php if ( '' !== $door_meta ) : ?>
											· <?php echo esc_html( $door_meta ); ?><?php echo $door_band[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by $door_band_bits. ?>
										<?php endif; ?>
									</span>
									<span class="ec-door-list__actions">
										<button type="button" class="button-success button-medium ec-door-list__redeem"<?php echo $door_all_in ? ' style="display:none"' : ''; ?> data-wp-on--click="actions.redeemDoorGroupNext" data-wp-bind--disabled="context.busy" data-wp-style--display="context.redeemDisplay"><?php esc_html_e( 'Check in one more', 'extrachill-events' ); ?></button>
										<button type="button" class="button-success button-medium ec-door-list__checked-in" disabled<?php echo $door_all_in ? '' : ' style="display:none"'; ?> data-wp-style--display="context.checkedDisplay"><?php esc_html_e( 'All checked in', 'extrachill-events' ); ?></button>
										<button type="button" class="button-secondary button-medium" data-door-undo<?php echo empty( $door_group_ctx['groupUndo'] ) ? ' style="display:none"' : ''; ?> data-wp-on--click="actions.undoDoorGroupLast" data-wp-bind--disabled="context.busy" data-wp-style--display="context.undoDisplay"><?php esc_html_e( 'Undo', 'extrachill-events' ); ?></button>
									</span>
									<?php if ( $door_all_in ) : ?>
										<?php // ALREADY IN, big and high-contrast, with the time and source (extrachill#2387); Undo hides it. ?>
										<p class="notice notice-success" data-door-already-in data-wp-style--display="context.checkedDisplay"><strong><?php esc_html_e( 'ALREADY IN', 'extrachill-events' ); ?></strong> <span><?php echo esc_html( extrachill_events_door_rows_checked_in_text( $door_party, $section_title ) ); ?></span></p>
									<?php endif; ?>
									<p class="notice notice-error" role="alert" hidden data-door-row-error data-wp-bind--hidden="!context.rowError" data-wp-text="context.rowMessage"></p>
									<?php if ( $door_rest ) : ?>
										<details class="ec-door-list__rest">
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
												<button type="submit" class="button-primary button-small"><?php esc_html_e( 'Save names', 'extrachill-events' ); ?></button>
											</form>
										</details>
									<?php endif; ?>
								</li>
								<?php continue; ?>
							<?php endif; ?>
							<?php $door_row = $door_party[0]; ?>
							<?php
							$is_attendee  = 'attendee' === $door_row['kind'];
							$door_source  = extrachill_events_door_row_source( $door_row, $section_title );
							$door_row_ctx = extrachill_events_door_row_context( $door_row, $door_index++, $door_source );
							$door_band    = $door_band_bits( $door_row );
							?>
							<li class="ec-door-list__row"<?php echo $door_row_in . $door_band[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute; band key escaped by $door_band_bits. ?> data-door-group="<?php echo esc_attr( $door_row_ctx['doorGroup'] ); ?>" <?php echo extrachill_events_interactivity_context( $door_row_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?> data-wp-style--display="state.doorRowDisplay">
								<span class="ec-door-list__name">
									<span class="ec-door-list__check" aria-hidden="true"<?php echo $door_row['checked_in'] ? '' : ' style="display:none"'; ?> data-wp-style--display="context.checkedDisplay"><?php echo $door_check_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?></span>
									<?php echo esc_html( (string) $door_row['name'] ); ?>
								</span>
								<?php $door_meta = extrachill_events_door_row_meta( $door_row ); ?>
								<?php if ( '' !== $door_meta ) : ?>
									<span class="ec-door-list__status"><?php echo esc_html( $door_meta ); ?><?php echo $door_band[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by $door_band_bits. ?></span>
								<?php endif; ?>
								<?php if ( $door_row['checked_in'] ) : ?>
									<?php // ALREADY IN, big and high-contrast, with the time and source (extrachill#2387); Undo hides it. ?>
									<p class="notice notice-success" data-door-already-in data-wp-style--display="context.checkedDisplay"><strong><?php esc_html_e( 'ALREADY IN', 'extrachill-events' ); ?></strong> <span><?php echo esc_html( extrachill_events_door_rows_checked_in_text( array( $door_row ), $section_title ) ); ?></span></p>
								<?php endif; ?>
								<span class="ec-door-list__actions">
									<?php
									// Check in, Checked in and Undo are all bound to the row, so a mis-tap
									// is one tap from undone and the row can check in again (extrachill#2391).
									$door_target    = $is_attendee
										? 'data-user-id="' . esc_attr( (string) $door_row['user_id'] ) . '"'
										: 'data-pass-code="' . esc_attr( (string) $door_row['code'] ) . '"';
									$door_in_style  = $door_row['checked_in'] ? ' style="display:none"' : '';
									$door_out_style = $door_row['checked_in'] ? '' : ' style="display:none"';
									?>
									<button type="button" class="button-success button-medium ec-door-list__redeem" <?php echo $door_target; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?><?php echo $door_in_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?> data-wp-on--click="actions.redeemDoorRow" data-wp-bind--disabled="context.busy" data-wp-style--display="context.redeemDisplay"><?php esc_html_e( 'Check in', 'extrachill-events' ); ?></button>
									<button type="button" class="button-success button-medium ec-door-list__checked-in" disabled<?php echo $door_out_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?> data-wp-style--display="context.checkedDisplay" data-wp-bind--title="context.checkedTitle"><?php esc_html_e( 'Checked in', 'extrachill-events' ); ?></button>
									<button type="button" class="button-secondary button-medium" data-door-undo<?php echo empty( $door_row_ctx['undoDisplay'] ) ? '' : ' style="display:none"'; ?> data-wp-on--click="actions.undoDoorRow" data-wp-bind--disabled="context.busy" data-wp-style--display="context.undoDisplay"><?php esc_html_e( 'Undo', 'extrachill-events' ); ?></button>
									<?php if ( ! $door_row['checked_in'] && ! $is_attendee && empty( $door_row['owner_list'] ) && ! isset( $door_row['order_reference'] ) ) : ?>
										<?php $guest_name = (string) ( $door_row['guest_name'] ?? '' ); ?>
										<details class="ec-door-list__menu">
											<summary aria-label="<?php /* translators: %s: guest name. */ echo esc_attr( sprintf( __( 'More for %s', 'extrachill-events' ), '' !== $guest_name ? $guest_name : __( 'this guest', 'extrachill-events' ) ) ); ?>"><?php esc_html_e( 'More', 'extrachill-events' ); ?></summary>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo extrachill_events_confirm_form_attributes( sprintf( /* translators: %s: guest name. */ __( 'Take %s off the guest list?', 'extrachill-events' ), '' !== $guest_name ? $guest_name : __( 'this guest', 'extrachill-events' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
												<input type="hidden" name="action" value="ec_guest_list_remove">
												<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
												<input type="hidden" name="code" value="<?php echo esc_attr( (string) $door_row['code'] ); ?>">
												<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_list_remove_' . $event_id ) ); ?>">
												<button type="submit" class="button-danger button-small"><?php esc_html_e( 'Remove', 'extrachill-events' ); ?></button>
											</form>
										</details>
									<?php endif; ?>
								</span>
								<?php if ( ! $door_row['checked_in'] ) : ?>
									<?php // Another phone checked this name in after this page loaded: the tap says so (extrachill#2387). ?>
									<p class="notice notice-success" role="status" hidden data-door-already-in data-wp-bind--hidden="!context.alreadyIn"><strong><?php esc_html_e( 'ALREADY IN', 'extrachill-events' ); ?></strong> <span data-wp-text="context.alreadyInText"></span></p>
									<p class="notice notice-error" role="alert" hidden data-door-row-error data-wp-bind--hidden="!context.rowError" data-wp-text="context.rowMessage"></p>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
