<?php
/**
 * Guest-list management parts (extrachill#1702, #2221, #2231).
 *
 * One template, rendered in parts:
 * - ''         The wp-admin RSVP Perk meta box: counts, share link and the
 *              Guest / Attendee Check-In button. No forms (the meta box sits
 *              inside the post form).
 * - 'settings' Guest list settings on /guest-list/setup/: mode, password,
 *              spots, allotments, pass image, and the counts.
 * - 'share'    Share link & QR on the setup screen.
 * - 'add'      Add a guest (with plus-ones), in Import list.
 * - 'bands'    Pending requests and Invite a band, in Bands.
 * - 'tickets'  The ticket setup page (/guest-list/tickets/): paid tickets,
 *              ticket types, codes and the seller. Never on the door view
 *              or the setup screen.
 *
 * @package ExtraChillEvents
 *
 * @var int        $event_id           Event post ID.
 * @var bool       $settings           Whether forms may render (false inside the wp-admin post form).
 * @var string     $part               Part to render; see above.
 * @var array      $counts             Claimed and checked-in counts.
 * @var bool       $allotments_enabled Whether party allotments are on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<?php if ( '' === $part ) : ?>
<section id="ec-guest-list-management" class="ec-surface-card ec-card-padding">
	<h3><?php esc_html_e( 'Manage guest list', 'extrachill-events' ); ?></h3>
	<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'hosting-a-guest-list' ) ); ?>" data-ec-track="docs-help-hosting-a-guest-list-admin"><?php esc_html_e( 'How does this work?', 'extrachill-events' ); ?></a></p>
<?php endif; ?>
	<?php if ( $settings && 'settings' === $part ) : ?>
	<form class="ec-form-stack" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="ec_guest_list_settings">
		<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
		<?php wp_nonce_field( 'ec_guest_list_settings_' . $event_id ); ?>
		<input type="hidden" name="ec_settings_form" value="guest_list">
		<?php extrachill_events_render_perk_mode_select( $event_id, 'mode', 'ec-guest-list-mode-' . $event_id ); ?>
		<label><?php esc_html_e( 'Guest list password (password mode; leave blank to keep)', 'extrachill-events' ); ?>
			<input type="password" name="password" autocomplete="new-password" maxlength="128">
		</label>
		<label><?php esc_html_e( 'Guest list spots (0 = unlimited)', 'extrachill-events' ); ?>
			<input type="number" name="capacity" min="0" max="100000" value="<?php echo esc_attr( (string) $counts['capacity'] ); ?>">
		</label>
		<label>
			<input type="checkbox" name="allotments_enabled" value="1" <?php checked( $allotments_enabled ); ?>>
			<?php esc_html_e( 'Give each invited band a set number of spots (allotments). Off: bands can add names until the list is full.', 'extrachill-events' ); ?>
		</label>
		<?php
		$pass_image_source = extrachill_events_get_pass_image_source( $event_id );
		$pass_image_url    = extrachill_events_get_pass_image_url( $event_id, 'medium' );
		?>
		<fieldset>
			<legend><?php esc_html_e( 'Pass image', 'extrachill-events' ); ?></legend>
			<?php if ( '' !== $pass_image_url ) : ?>
				<img class="ec-guest-list-management__art" src="<?php echo esc_url( $pass_image_url ); ?>" alt="<?php echo esc_attr( extrachill_events_get_pass_image_alt( $event_id ) ); ?>" loading="lazy">
			<?php endif; ?>
			<p>
			<?php
			if ( 'custom' === $pass_image_source ) {
				esc_html_e( 'Passes show your custom image.', 'extrachill-events' );
			} elseif ( 'poster' === $pass_image_source ) {
				esc_html_e( 'Passes show the event poster. Upload an image to use your own instead.', 'extrachill-events' );
			} else {
				esc_html_e( 'No pass image yet, so passes show an event card with the title and time. Upload an image, or add an event poster and passes will use it.', 'extrachill-events' );
			}
			?>
			</p>
			<label><?php echo esc_html( 'custom' === $pass_image_source ? __( 'Replace pass image', 'extrachill-events' ) : __( 'Upload pass image (optional)', 'extrachill-events' ) ); ?>
				<input type="file" name="pass_image" accept="image/jpeg,image/png,image/gif,image/webp">
			</label>
			<?php if ( 'custom' === $pass_image_source ) : ?>
				<label>
					<input type="checkbox" name="remove_pass_image" value="1">
					<?php esc_html_e( 'Remove custom image (use the event poster)', 'extrachill-events' ); ?>
				</label>
			<?php endif; ?>
		</fieldset>
		<button type="submit" class="button-primary button-small"><?php echo esc_html( extrachill_events_guest_list_settings_save_label( extrachill_events_perk_enabled( $event_id ) ) ); ?></button>
	</form>
	<?php endif; ?>
	<?php if ( $settings && 'tickets' === $part ) : ?>
	<form id="ec-ticket-setup" class="ec-form-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="ec_guest_list_settings">
		<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
		<?php wp_nonce_field( 'ec_guest_list_settings_' . $event_id ); ?>
		<input type="hidden" name="ec_settings_form" value="tickets">
		<?php
		$feedback        = extrachill_events_ticket_setup_feedback( $event_id );
		$ticket_settings = ( $feedback['input'] ?? array() ) + \ExtraChillEvents\Abilities\TicketAbilities::settings( $event_id );
		$seller_resolver = new \ExtraChillEvents\Abilities\CommerceSellerAbilities( null, false );
		$seller_types    = extrachill_events_user_can_set_up_event( get_current_user_id(), $event_id ) ? array( 'venue', 'promoter' ) : array();
		$selected_seller = $ticket_settings['ticket_seller']['type'] . ':' . $ticket_settings['ticket_seller']['id'];
		?>
		<?php if ( ! empty( $feedback['message'] ) ) : ?>
			<div class="notice notice-error" role="alert">
				<p><?php echo esc_html( $feedback['message'] ); ?></p>
				<?php if ( ! empty( $feedback['payments_url'] ) ) : ?>
					<p><a class="button-1 button-small" href="<?php echo esc_url( $feedback['payments_url'] ); ?>"><?php esc_html_e( 'Set up payouts', 'extrachill-events' ); ?></a></p>
				<?php endif; ?>
				<?php if ( ! empty( $feedback['stop_sales'] ) ) : ?>
					<ul>
						<?php foreach ( $feedback['stop_sales'] as $stop_sales_line ) : ?>
							<li><?php echo esc_html( $stop_sales_line ); ?></li>
						<?php endforeach; ?>
					</ul>
					<p><?php echo esc_html( $feedback['cancel_note'] ); ?></p>
					<?php if ( ! empty( $feedback['cancel_url'] ) ) : ?>
						<p><a class="button-2 button-small" href="<?php echo esc_url( $feedback['cancel_url'] ); ?>"><?php esc_html_e( 'Cancel the show and refund buyers', 'extrachill-events' ); ?></a></p>
					<?php elseif ( ! empty( $feedback['contact_url'] ) ) : ?>
						<p><a class="button-2 button-small" href="<?php echo esc_url( $feedback['contact_url'] ); ?>"><?php esc_html_e( 'Contact Extra Chill', 'extrachill-events' ); ?></a></p>
					<?php endif; ?>
					<?php // A checkbox, not a button: pressing Enter in a field must never confirm. ?>
					<p><label><input type="checkbox" name="<?php echo esc_attr( \ExtraChillEvents\Abilities\TicketAbilities::STOP_SALES_FLAG ); ?>" value="1"> <?php esc_html_e( 'Yes, only stop new sales. Sold tickets stay valid and nobody is refunded.', 'extrachill-events' ); ?></label></p>
					<p><?php esc_html_e( 'Tick this, then save tickets again.', 'extrachill-events' ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<fieldset>
			<legend><?php esc_html_e( 'Paid tickets (tax included; seller responsible for tax)', 'extrachill-events' ); ?></legend>
			<label><input type="checkbox" name="tickets_enabled" value="1" <?php checked( $ticket_settings['tickets_enabled'] ); ?>> <?php esc_html_e( 'Enable tickets', 'extrachill-events' ); ?></label>
			<label><?php esc_html_e( 'Total tickets for the show (0 uses guest list capacity)', 'extrachill-events' ); ?> <input type="number" name="ticket_quantity" min="0" step="1" value="<?php echo esc_attr( $ticket_settings['ticket_quantity'] ); ?>"></label>
			<?php
			$ticket_types = \ExtraChillEvents\Abilities\TicketTypes::effective( $ticket_settings );
			$type_rows    = array_merge( $ticket_types, array_fill( 0, max( 1, min( 3, \ExtraChillEvents\Abilities\TicketTypes::MAX_TYPES - count( $ticket_types ) ) ), null ) );
			$code_rows    = array_merge( (array) $ticket_settings['ticket_codes'], array_fill( 0, 2, null ) );
			// Prices are typed in whole currency units: dollars and cents, or whole yen.
			$currency   = (string) $ticket_settings['ticket_currency'];
			$exponent   = ec_currency_exponent( $currency );
			$money_step = 0 === $exponent ? '1' : '0.' . str_repeat( '0', $exponent - 1 ) . '1';
			$money      = static fn( $minor ) => $minor ? number_format( ec_currency_from_minor( (int) $minor, $currency ), $exponent, '.', '' ) : '';
			$money_unit = 'usd' === strtolower( $currency ) ? '$' : strtoupper( $currency );
			?>
			<fieldset>
				<legend><?php esc_html_e( 'Ticket types', 'extrachill-events' ); ?></legend>
				<p><?php esc_html_e( 'Sell one or more types, like early bird, general admission or VIP. Leave a row blank to skip it. A type limited to code holders only shows to buyers who enter a code for it.', 'extrachill-events' ); ?></p>
				<?php foreach ( $type_rows as $i => $ticket_type ) : ?>
					<div class="ec-form-stack">
						<?php if ( ! empty( $ticket_type['id'] ) ) : ?>
							<input type="hidden" name="ticket_types[<?php echo (int) $i; ?>][id]" value="<?php echo esc_attr( $ticket_type['id'] ); ?>">
						<?php endif; ?>
						<label><?php esc_html_e( 'Name', 'extrachill-events' ); ?> <input type="text" name="ticket_types[<?php echo (int) $i; ?>][name]" maxlength="60" value="<?php echo esc_attr( $ticket_type['name'] ?? '' ); ?>"></label>
						<label><?php /* translators: %s: currency, such as $ or JPY. */ echo esc_html( sprintf( __( 'Price (%s, tax included)', 'extrachill-events' ), $money_unit ) ); ?> <input type="number" name="ticket_types[<?php echo (int) $i; ?>][price]" min="0" step="<?php echo esc_attr( $money_step ); ?>" inputmode="<?php echo 0 === $exponent ? 'numeric' : 'decimal'; ?>" value="<?php echo esc_attr( $feedback['typed_prices'][ $i ] ?? $money( (int) ( $ticket_type['price_minor'] ?? 0 ) ) ); ?>"></label>
						<label><?php esc_html_e( 'Quantity (0 for no separate limit)', 'extrachill-events' ); ?> <input type="number" name="ticket_types[<?php echo (int) $i; ?>][quantity]" min="0" step="1" value="<?php echo esc_attr( (string) (int) ( $ticket_type['quantity'] ?? 0 ) ); ?>"></label>
						<label><input type="checkbox" name="ticket_types[<?php echo (int) $i; ?>][hidden]" value="1" <?php checked( ! empty( $ticket_type['hidden'] ) ); ?>> <?php esc_html_e( 'Only with a code', 'extrachill-events' ); ?></label>
					</div>
				<?php endforeach; ?>
			</fieldset>
			<fieldset>
				<legend><?php esc_html_e( 'Codes', 'extrachill-events' ); ?></legend>
				<p><?php esc_html_e( 'A discount code takes a percent or an amount off each ticket. An access code takes nothing off and unlocks the code-only types it is limited to. Leave the code blank to skip a row.', 'extrachill-events' ); ?></p>
				<?php foreach ( $code_rows as $i => $code ) : ?>
					<?php
					$kind = 'percent';
					if ( $code && $code['amount_off_minor'] > 0 ) {
						$kind = 'amount';
					} elseif ( $code && 0 === $code['percent_off'] ) {
						$kind = 'access';
					}
					$kind = $feedback['code_kinds'][ $i ] ?? $kind;
					?>
					<div class="ec-form-stack">
						<label><?php esc_html_e( 'Code', 'extrachill-events' ); ?> <input type="text" name="ticket_codes[<?php echo (int) $i; ?>][code]" maxlength="32" value="<?php echo esc_attr( $code['code'] ?? '' ); ?>"></label>
						<label><?php esc_html_e( 'Kind', 'extrachill-events' ); ?>
							<select name="ticket_codes[<?php echo (int) $i; ?>][kind]">
								<option value="percent" <?php selected( $kind, 'percent' ); ?>><?php esc_html_e( 'Percent off', 'extrachill-events' ); ?></option>
								<option value="amount" <?php selected( $kind, 'amount' ); ?>><?php /* translators: %s: currency, such as $ or JPY. */ echo esc_html( sprintf( __( 'Amount off each ticket (%s)', 'extrachill-events' ), $money_unit ) ); ?></option>
								<option value="access" <?php selected( $kind, 'access' ); ?>><?php esc_html_e( 'Access only (no discount)', 'extrachill-events' ); ?></option>
							</select>
						</label>
						<label><?php esc_html_e( 'Amount', 'extrachill-events' ); ?> <input type="number" name="ticket_codes[<?php echo (int) $i; ?>][value]" min="0" step="<?php echo esc_attr( $money_step ); ?>" inputmode="decimal" value="<?php echo esc_attr( 'amount' === $kind ? $money( (int) $code['amount_off_minor'] ) : ( 'percent' === $kind && $code ? (string) $code['percent_off'] : '' ) ); ?>"></label>
						<label><?php esc_html_e( 'Ticket limit (0 for none)', 'extrachill-events' ); ?> <input type="number" name="ticket_codes[<?php echo (int) $i; ?>][max_uses]" min="0" step="1" value="<?php echo esc_attr( (string) (int) ( $code['max_uses'] ?? 0 ) ); ?>"></label>
						<?php if ( $ticket_types ) : ?>
							<p><?php esc_html_e( 'Works on (none checked means every type not limited to code holders):', 'extrachill-events' ); ?></p>
							<?php foreach ( array_filter( $ticket_types, static fn( $type ) => ! empty( $type['id'] ) ) as $ticket_type ) : ?>
								<label><input type="checkbox" name="ticket_codes[<?php echo (int) $i; ?>][types][]" value="<?php echo esc_attr( $ticket_type['id'] ); ?>" <?php checked( in_array( $ticket_type['id'], (array) ( $code['ticket_types'] ?? array() ), true ) ); ?>> <?php echo esc_html( $ticket_type['name'] ); ?></label>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</fieldset>
			<label><?php esc_html_e( 'Seller', 'extrachill-events' ); ?>
			<select name="ticket_seller">
				<option value=""><?php esc_html_e( 'Choose a seller', 'extrachill-events' ); ?></option>
				<?php foreach ( $seller_types as $seller_type ) : ?>
					<?php
					$seller_terms = get_terms( array(
						'taxonomy'   => $seller_type,
						'hide_empty' => false,
					) );
					?>
					<?php foreach ( is_wp_error( $seller_terms ) ? array() : $seller_terms as $seller_term ) : ?>
						<?php
						$seller = $seller_resolver->execute( array(
							'type' => $seller_type,
							'id'   => (int) $seller_term->term_id,
						) );
						?>
						<?php if ( ! is_wp_error( $seller ) && $seller['can_manage_finances'] ) : ?>
							<option value="<?php echo esc_attr( $seller_type . ':' . $seller['id'] ); ?>" <?php selected( $selected_seller, $seller_type . ':' . $seller['id'] ); ?>><?php echo esc_html( $seller['name'] ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				<?php endforeach; ?>
				<?php foreach ( \ExtraChillEvents\Abilities\TicketAbilities::artist_sellers( get_current_user_id() ) as $seller ) : ?>
					<option value="<?php echo esc_attr( 'artist:' . $seller['id'] ); ?>" <?php selected( $selected_seller, 'artist:' . $seller['id'] ); ?>><?php echo esc_html( $seller['name'] ); ?></option>
				<?php endforeach; ?>
			</select></label>
		</fieldset>
		<button type="submit" class="button-1 button-small"><?php esc_html_e( 'Save tickets', 'extrachill-events' ); ?></button>
	</form>
	<?php endif; ?>
	<?php if ( in_array( $part, array( '', 'settings' ), true ) ) : ?>
		<p>
		<?php
		printf(
			/* translators: 1: claimed passes, 2: checked-in passes, 3: spots left or Unlimited. */
			esc_html__( 'Claimed: %1$d. Checked in: %2$d. Spots left: %3$s.', 'extrachill-events' ),
			(int) $counts['claimed'],
			(int) $counts['checked_in'],
			esc_html( null === $counts['spots_left'] ? __( 'Unlimited', 'extrachill-events' ) : (string) $counts['spots_left'] )
		);
		?>
		</p>
	<?php endif; ?>
	<?php if ( in_array( $part, array( '', 'share' ), true ) ) : ?>
		<?php
		if ( extrachill_events_has_guest_list_page( $event_id ) ) :
			$share_url = extrachill_events_guest_list_url( $event_id );
			$qr_url    = add_query_arg(
				array(
					'action'   => 'ec_guest_list_qr',
					'event_id' => $event_id,
				),
				admin_url( 'admin-post.php' )
			);
			?>
			<div<?php echo extrachill_events_guest_list_share_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
				<label><?php esc_html_e( 'Share link', 'extrachill-events' ); ?>
					<input type="url" readonly value="<?php echo esc_attr( $share_url ); ?>">
				</label>
				<button type="button" class="button-secondary button-small" data-copy-guest-list data-wp-on--click="actions.copyShareLink"><?php esc_html_e( 'Copy share link', 'extrachill-events' ); ?></button>
				<p role="status" aria-live="polite" data-copy-status data-wp-text="context.copyStatus"></p>
				<p><a href="<?php echo esc_url( $share_url ); ?>"><?php esc_html_e( 'Open guest list share page', 'extrachill-events' ); ?></a></p>
				<img src="<?php echo esc_url( $qr_url ); ?>" width="250" height="250" alt="<?php esc_attr_e( 'Guest list share QR code', 'extrachill-events' ); ?>">
				<p><a class="button-secondary button-small" href="<?php echo esc_url( add_query_arg( 'download', '1', $qr_url ) ); ?>"><?php esc_html_e( 'Download share QR', 'extrachill-events' ); ?></a></p>
			</div>
		<?php else : ?>
			<p><?php esc_html_e( 'Enable the perk and save to activate the share page and QR.', 'extrachill-events' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $settings && 'add' === $part && extrachill_events_has_guest_list_page( $event_id ) ) : ?>
		<?php
		// Front end only: the wp-admin meta box renders this panel inside the post form, where a nested form would break saving.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation after the add redirect; the code is checked against this event below.
		$added_code = isset( $_GET['ec_guest_added'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['ec_guest_added'] ) ) ) : '';
		$added_pass = ( '' !== $added_code && class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) ? \ExtraChillEvents\Core\RsvpPassesTable::find_by_code( $added_code ) : null;
		if ( $added_pass && (int) $added_pass['event_id'] === $event_id && empty( $added_pass['user_id'] ) ) :
			$added_name = (string) ( $added_pass['guest_name'] ?? '' );
			?>
			<div class="notice notice-success"<?php echo extrachill_events_guest_list_share_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
				<p>
				<?php
				/* translators: %s: guest name. */
				printf( esc_html__( '%s is on the list. Text them this link so they have their pass at the door:', 'extrachill-events' ), esc_html( $added_name ) );
				?>
				</p>
				<label><?php esc_html_e( 'Pass link', 'extrachill-events' ); ?>
					<input type="url" readonly value="<?php echo esc_attr( extrachill_events_guest_list_pass_link( $event_id, $added_code, $added_name ) ); ?>">
				</label>
				<button type="button" class="button-secondary button-small" data-copy-guest-list data-wp-on--click="actions.copyShareLink"><?php esc_html_e( 'Copy pass link', 'extrachill-events' ); ?></button>
				<p role="status" aria-live="polite" data-copy-status data-wp-text="context.copyStatus"></p>
			</div>
		<?php endif; ?>
		<form class="ec-form-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<h4><?php esc_html_e( 'Add a guest', 'extrachill-events' ); ?></h4>
			<p><?php esc_html_e( 'Comps and guest list spots: add a name and they get a pass that scans at the door. No password needed. If they are not on the list, they are not on the list.', 'extrachill-events' ); ?></p>
			<input type="hidden" name="action" value="ec_guest_list_add">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
			<?php wp_nonce_field( 'ec_guest_list_add_' . $event_id, '_wpnonce', false ); ?>
			<label><?php esc_html_e( 'Guest name', 'extrachill-events' ); ?>
				<input type="text" name="name" required maxlength="100" autocomplete="off">
			</label>
			<?php $max_plus_ones = function_exists( 'extrachill_events_guest_list_max_plus_ones' ) ? extrachill_events_guest_list_max_plus_ones( $event_id ) : 0; ?>
			<?php if ( $max_plus_ones > 0 ) : ?>
				<label><?php esc_html_e( 'Plus-ones', 'extrachill-events' ); ?>
					<select name="plus_ones">
						<option value="0"><?php esc_html_e( 'None', 'extrachill-events' ); ?></option>
						<?php for ( $plus = 1; $plus <= $max_plus_ones; $plus++ ) : ?>
							<option value="<?php echo esc_attr( (string) $plus ); ?>"><?php echo esc_html( '+' . $plus ); ?></option>
						<?php endfor; ?>
					</select>
				</label>
			<?php endif; ?>
			<label><?php esc_html_e( 'Email (optional, sends them the pass)', 'extrachill-events' ); ?>
				<input type="email" name="email" maxlength="200" autocomplete="off">
			</label>
			<button type="submit" class="button-primary button-small"><?php esc_html_e( 'Add to guest list', 'extrachill-events' ); ?></button>
		</form>
	<?php endif; ?>
	<?php if ( $settings && 'bands' === $part ) : ?>
		<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'inviting-bands-to-the-guest-list' ) ); ?>" data-ec-track="docs-help-inviting-bands-to-the-guest-list"><?php esc_html_e( 'How does this work?', 'extrachill-events' ); ?></a></p>
		<?php if ( ! extrachill_events_has_guest_list_page( $event_id ) ) : ?>
			<p><?php esc_html_e( 'Turn the guest list on in Guest list settings to invite bands.', 'extrachill-events' ); ?></p>
		<?php else : ?>
			<?php if ( ! empty( $requests ) ) : ?>
				<div id="ec-guest-list-requests">
					<h4><?php esc_html_e( 'Pending requests', 'extrachill-events' ); ?></h4>
					<p><?php esc_html_e( 'Nothing here works at the door until you accept it.', 'extrachill-events' ); ?></p>
					<ul>
						<?php foreach ( $requests as $request ) : ?>
							<?php
							$request_kind  = (string) $request['kind'];
							$request_names = (array) $request['names'];
							$request_spots = null !== $request['requested_spots'] ? (int) $request['requested_spots'] : count( $request_names );
							?>
							<li>
								<strong><?php echo esc_html( (string) $request['name'] ); ?></strong>
								(<?php echo esc_html( (string) $request['email'] ); ?>):
								<?php
								if ( 'party' === $request_kind ) {
									/* translators: %d: spots asked for. */
									printf( esc_html( _n( 'not invited, asks for %d spot', 'not invited, asks for %d spots', $request_spots, 'extrachill-events' ) ), (int) $request_spots );
								} elseif ( 'spots' === $request_kind ) {
									printf(
										/* translators: 1: extra spots asked for, 2: spots used, 3: spots allotted. */
										esc_html( _n( 'asks for %1$d more spot (%2$d of %3$d used)', 'asks for %1$d more spots (%2$d of %3$d used)', $request_spots, 'extrachill-events' ) ),
										(int) $request_spots,
										(int) $request['used'],
										(int) $request['allotment']
									);
								} else {
									/* translators: %d: names submitted. */
									printf( esc_html( _n( 'sent %d name for approval', 'sent %d names for approval', count( $request_names ), 'extrachill-events' ) ), count( $request_names ) );
								}
								?>
								<?php if ( '' !== (string) $request['note'] ) : ?>
									<br><em><?php echo esc_html( (string) $request['note'] ); ?></em>
								<?php endif; ?>
								<?php if ( $request_names ) : ?>
									<br><?php echo esc_html( implode( ', ', $request_names ) ); ?>
								<?php endif; ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="ec_guest_request_approve">
									<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
									<input type="hidden" name="party_id" value="<?php echo esc_attr( (string) $request['party_id'] ); ?>">
									<input type="hidden" name="kind" value="<?php echo esc_attr( $request_kind ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_party_manage_' . $event_id ) ); ?>">
									<?php if ( 'spots' === $request_kind || ( 'party' === $request_kind && $allotments_enabled ) ) : ?>
										<label><?php echo esc_html( 'spots' === $request_kind ? __( 'Extra spots', 'extrachill-events' ) : __( 'Spots for this band', 'extrachill-events' ) ); ?>
											<input type="number" name="spots" min="<?php echo 'spots' === $request_kind ? '1' : '0'; ?>" max="100000" value="<?php echo esc_attr( (string) $request_spots ); ?>">
										</label>
									<?php endif; ?>
									<button type="submit" class="button-primary button-small"><?php esc_html_e( 'Accept', 'extrachill-events' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo extrachill_events_confirm_form_attributes( sprintf( /* translators: %s: band or management name. */ __( 'Deny this request from %s? They will be emailed.', 'extrachill-events' ), (string) $request['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
									<input type="hidden" name="action" value="ec_guest_request_deny">
									<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
									<input type="hidden" name="party_id" value="<?php echo esc_attr( (string) $request['party_id'] ); ?>">
									<input type="hidden" name="kind" value="<?php echo esc_attr( $request_kind ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_party_manage_' . $event_id ) ); ?>">
									<button type="submit" class="button-danger button-small"><?php esc_html_e( 'Deny', 'extrachill-events' ); ?></button>
								</form>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		<div id="ec-guest-list-parties">
			<h4><?php esc_html_e( 'Invite a band', 'extrachill-events' ); ?></h4>
			<p><?php esc_html_e( 'Send a band or their management a private link. They add their own guest names, no account or password, and the door list shows who added each guest.', 'extrachill-events' ); ?></p>
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation after the invite redirect; the token is resolved against this event below.
			$invite_link  = isset( $_GET['ec_party_invite'] ) ? sanitize_text_field( wp_unslash( $_GET['ec_party_invite'] ) ) : '';
			$invite_token = preg_match( '#/' . EXTRACHILL_EVENTS_GUEST_INVITE_ENDPOINT . '/([a-f0-9]{64})/#', $invite_link, $invite_match ) ? $invite_match[1] : '';
			$invite_party = '' !== $invite_token ? extrachill_events_resolve_guest_list_party( $invite_token ) : null;
			if ( is_array( $invite_party ) && (int) $invite_party['event_id'] === $event_id ) :
				?>
				<div class="notice notice-success"<?php echo extrachill_events_guest_list_share_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
					<p>
					<?php
					/* translators: %s: band or management name. */
					printf( esc_html__( 'Invite sent to %s. You can also text them their private link:', 'extrachill-events' ), esc_html( (string) $invite_party['name'] ) );
					?>
					</p>
					<label><?php esc_html_e( 'Invite link', 'extrachill-events' ); ?>
						<input type="url" readonly value="<?php echo esc_attr( extrachill_events_guest_list_party_invite_url( $event_id, $invite_token ) ); ?>">
					</label>
					<button type="button" class="button-secondary button-small" data-copy-guest-list data-wp-on--click="actions.copyShareLink"><?php esc_html_e( 'Copy invite link', 'extrachill-events' ); ?></button>
					<p role="status" aria-live="polite" data-copy-status data-wp-text="context.copyStatus"></p>
				</div>
			<?php endif; ?>
			<form class="ec-form-stack" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ec_guest_party_invite">
				<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
				<?php wp_nonce_field( 'ec_guest_party_invite_' . $event_id, '_wpnonce', false ); ?>
				<label><?php esc_html_e( 'Band or management name', 'extrachill-events' ); ?>
					<input type="text" name="name" required maxlength="100" autocomplete="off">
				</label>
				<label><?php esc_html_e( 'Email for the invite link', 'extrachill-events' ); ?>
					<input type="email" name="email" required maxlength="200" autocomplete="off">
				</label>
				<?php if ( $allotments_enabled ) : ?>
					<?php // Spots per member (extrachill#2177): a flat number wins over members x spots per member. ?>
					<label><?php esc_html_e( 'Spots for this band (leave blank to use spots per member)', 'extrachill-events' ); ?>
						<input type="number" name="allotment" min="0" max="100000" value="2">
					</label>
					<label><?php esc_html_e( 'Band members', 'extrachill-events' ); ?>
						<input type="number" name="member_count" min="0" max="100000">
					</label>
					<label><?php esc_html_e( 'Spots per member', 'extrachill-events' ); ?>
						<input type="number" name="spots_per_member" min="0" max="100000">
					</label>
				<?php endif; ?>
				<button type="submit" class="button-primary button-small"><?php esc_html_e( 'Send invite', 'extrachill-events' ); ?></button>
			</form>
			<?php if ( ! empty( $parties ) ) : ?>
				<ul>
					<?php foreach ( $parties as $party ) : ?>
						<?php
						// Uninvited requests (extrachill#1129) show under Pending requests; denied ones never were parties.
						if ( in_array( $party['status'], array( 'pending', 'denied' ), true ) ) {
							continue;
						}
						$party_active = 'active' === $party['status'];
						?>
						<li>
							<strong><?php echo esc_html( (string) $party['name'] ); ?></strong>
							(<?php echo esc_html( (string) $party['email'] ); ?>):
							<?php
							if ( $allotments_enabled ) {
								printf(
									/* translators: 1: names added, 2: spots allotted. */
									esc_html__( '%1$d of %2$d spots used', 'extrachill-events' ),
									(int) $party['used'],
									(int) $party['allotment']
								);
								if ( null === $party['set_allotment'] && null !== $party['member_count'] && null !== $party['spots_per_member'] ) {
									echo ' (';
									printf(
										/* translators: 1: band members, 2: spots per member. */
										esc_html__( '%1$d members × %2$d each', 'extrachill-events' ),
										(int) $party['member_count'],
										(int) $party['spots_per_member']
									);
									echo ')';
								}
							} else {
								printf(
									/* translators: %d: names added. */
									esc_html( _n( '%d name added', '%d names added', (int) $party['used'], 'extrachill-events' ) ),
									(int) $party['used']
								);
							}
							if ( ! $party_active ) {
								echo ' · ' . esc_html__( 'Invite revoked', 'extrachill-events' );
							}
							?>
							<?php if ( $party_active && $allotments_enabled ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="ec_guest_party_allotment">
									<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
									<input type="hidden" name="party_id" value="<?php echo esc_attr( (string) $party['party_id'] ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_party_manage_' . $event_id ) ); ?>">
									<label><?php esc_html_e( 'Spots (blank: members × spots per member)', 'extrachill-events' ); ?>
										<input type="number" name="allotment" min="0" max="100000" value="<?php echo esc_attr( null === $party['set_allotment'] ? '' : (string) (int) $party['set_allotment'] ); ?>">
									</label>
									<label><?php esc_html_e( 'Band members', 'extrachill-events' ); ?>
										<input type="number" name="member_count" min="0" max="100000" value="<?php echo esc_attr( null === $party['member_count'] ? '' : (string) (int) $party['member_count'] ); ?>">
									</label>
									<label><?php esc_html_e( 'Spots per member', 'extrachill-events' ); ?>
										<input type="number" name="spots_per_member" min="0" max="100000" value="<?php echo esc_attr( null === $party['spots_per_member'] ? '' : (string) (int) $party['spots_per_member'] ); ?>">
									</label>
									<button type="submit" class="button-secondary button-small"><?php esc_html_e( 'Save spots', 'extrachill-events' ); ?></button>
								</form>
							<?php endif; ?>
							<?php if ( $party_active ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo extrachill_events_confirm_form_attributes( sprintf( /* translators: %s: band or management name. */ __( 'Revoke the invite for %s? Their link stops working. Guests they already added stay on the list.', 'extrachill-events' ), (string) $party['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the helper. ?>>
									<input type="hidden" name="action" value="ec_guest_party_revoke">
									<input type="hidden" name="event_id" value="<?php echo esc_attr( (string) $event_id ); ?>">
									<input type="hidden" name="party_id" value="<?php echo esc_attr( (string) $party['party_id'] ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'ec_guest_party_manage_' . $event_id ) ); ?>">
									<button type="submit" class="button-danger button-small"><?php esc_html_e( 'Revoke', 'extrachill-events' ); ?></button>
								</form>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	<?php endif; ?>
<?php if ( '' === $part ) : ?>
	<?php if ( ! $settings ) : ?>
		<?php // The wp-admin perk meta box: the host screen is where the door works. ?>
		<p><a class="button-secondary button-medium" href="<?php echo esc_url( extrachill_events_guest_list_url( $event_id ) . '#ec-guest-list-door' ); ?>"><?php esc_html_e( 'Guest / Attendee Check-In', 'extrachill-events' ); ?></a> <?php esc_html_e( 'Check people in, add names, and manage the guest list.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Door staff: log in on your phone before doors. Scan the attendee’s pass to open /rsvp-verify/, then tap Check in. You can also check people in by name on the Guest / Attendee Check-In list.', 'extrachill-events' ); ?></p>
</section>
<?php endif; ?>
