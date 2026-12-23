<?php
/**
 * Shared guest-list host controls and authorized form/QR endpoints.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interactivity-rsvp-pass.php';

/**
 * Render one part of the host guest-list panel (extrachill#1702, #2231).
 *
 * The /guest-list/setup/ screen renders each part in its own collapsible
 * (settings, share, add, bands), the ticket setup page renders 'tickets',
 * and the wp-admin perk meta box renders the formless '' part. The event
 * page no longer shows it.
 *
 * Ticket setup has its own access check; other parts require event management.
 *
 * @param int    $event_id Event post ID.
 * @param bool   $settings Whether forms may render (read by the template).
 * @param string $part     '' (meta box), 'settings', 'share', 'add', 'bands' or 'tickets' (read by the template).
 */
function extrachill_events_render_guest_list_management( int $event_id, bool $settings = false, string $part = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $settings and $part are read by the included template.
	if ( 'data_machine_events' !== get_post_type( $event_id ) ) {
		return;
	}
	if ( 'tickets' === $part ) {
		if ( ! extrachill_events_user_can_set_up_tickets( get_current_user_id(), $event_id ) ) {
			return;
		}
		include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-management.php';
		return;
	}
	if ( ! extrachill_events_user_can_manage_event( get_current_user_id(), $event_id ) ) {
		return;
	}
	// Copy buttons and Remove confirms: the guest-list-management piece.
	extrachill_events_guest_list_management_interactivity( __( 'Share link copied.', 'extrachill-events' ) );
	$counts             = extrachill_events_get_guest_list_counts( $event_id );
	$allotments_enabled = extrachill_events_guest_list_allotments_enabled( $event_id );
	$parties            = function_exists( 'extrachill_events_list_guest_list_parties' ) ? extrachill_events_list_guest_list_parties( $event_id ) : array();
	$parties            = is_wp_error( $parties ) ? array() : (array) ( $parties['parties'] ?? array() );
	$requests           = function_exists( 'extrachill_events_list_guest_list_requests' ) ? extrachill_events_list_guest_list_requests( $event_id ) : array();
	$requests           = is_wp_error( $requests ) ? array() : (array) ( $requests['requests'] ?? array() );
	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-management.php';
	echo extrachill_events_interactivity_render( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the template.
}

/**
 * Save the host panel form through the extrachill/set-event-perk ability.
 */
function extrachill_events_save_guest_list_management(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_settings_' . $event_id );
	if ( ! ec_is_events_site() || 'data_machine_events' !== get_post_type( $event_id ) ) {
		wp_die( esc_html__( 'You cannot manage this event.', 'extrachill-events' ), '', array( 'response' => 403 ) );
	}

	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/set-event-perk' ) : null;
	if ( ! $ability ) {
		wp_die( esc_html__( 'Guest list settings are unavailable.', 'extrachill-events' ), '', array( 'response' => 503 ) );
	}

	// Which form posted (extrachill#2231): Guest list settings on the setup
	// screen ('guest_list') or the ticket setup page ('tickets'). Each sends
	// only its own fields, so saving one never resets the other; the
	// ability keeps every omitted field as it is.
	$form = isset( $_POST['ec_settings_form'] ) ? sanitize_key( wp_unslash( $_POST['ec_settings_form'] ) ) : '';
	$form = in_array( $form, array( 'guest_list', 'tickets' ), true ) ? $form : 'guest_list';

	$input = array( 'event' => (string) $event_id );
	if ( 'tickets' === $form ) {
		if ( ! extrachill_events_user_can_set_up_tickets( get_current_user_id(), $event_id ) ) {
			wp_die( esc_html__( 'You cannot set up tickets for this show.', 'extrachill-events' ), '', array( 'response' => 403 ) );
		}
		extrachill_events_save_ticket_setup( $ability, $input );
		return;
	}

	$input['enabled']  = true;
	$input['capacity'] = isset( $_POST['capacity'] ) ? absint( $_POST['capacity'] ) : 0;
	// Unchecked box = off: the checkbox always renders with this form.
	$input['allotments_enabled'] = ! empty( $_POST['allotments_enabled'] );

	$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords are hashed, not sanitized.
	if ( '' !== $password ) {
		$input['password'] = $password;
	}
	$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
	if ( '' !== $mode ) {
		$input['mode'] = $mode;
	}

	if ( ! empty( $_POST['remove_pass_image'] ) ) {
		$input['image_id'] = 0;
	}
	if ( ! empty( $_FILES['pass_image']['name'] ) ) {
		$image_id = extrachill_events_handle_pass_image_upload( $event_id, get_current_user_id() );
		if ( is_wp_error( $image_id ) ) {
			wp_die( esc_html( $image_id->get_error_message() ), '', array( 'response' => (int) ( $image_id->get_error_data()['status'] ?? 400 ) ) );
		}
		$input['image_id'] = $image_id;
	}

	// The ability owns validation, authorization, and persistence.
	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
	}

	// Back to Setup with Guest list settings open and a saved notice (extrachill#2393).
	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-management', array( 'ec_guest_list_saved' => '1' ) ) );
	exit;
}
add_action( 'admin_post_ec_guest_list_settings', 'extrachill_events_save_guest_list_management' );

/**
 * Save the ticket setup page (extrachill#2231): ticket on/off, total,
 * types, codes and the seller, through extrachill/set-event-perk. The
 * guest list's own settings are not sent, so they stay as they are.
 *
 * @param \WP_Ability $ability The extrachill/set-event-perk ability.
 * @param array       $input   Ability input with `event` set.
 */
function extrachill_events_save_ticket_setup( \WP_Ability $ability, array $input ): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by extrachill_events_save_guest_list_management().
	$event_id                 = (int) $input['event'];
	$input['tickets_enabled'] = ! empty( $_POST['tickets_enabled'] );
	$input['ticket_quantity'] = isset( $_POST['ticket_quantity'] ) ? (int) $_POST['ticket_quantity'] : 0;
	$currency                 = (string) \ExtraChillEvents\Abilities\TicketAbilities::settings( $event_id )['ticket_currency'];
	$typed_prices             = array();
	$input['ticket_types']    = extrachill_events_guest_list_posted_ticket_types( isset( $_POST['ticket_types'] ) ? wp_unslash( $_POST['ticket_types'] ) : array(), $currency, $typed_prices ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized in the parser; the ability validates.
	$code_kinds               = array();
	$input['ticket_codes']    = extrachill_events_guest_list_posted_ticket_codes( isset( $_POST['ticket_codes'] ) ? wp_unslash( $_POST['ticket_codes'] ) : array(), $code_kinds, $currency ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized in the parser; the ability validates.
	if ( ! $input['ticket_types'] ) {
		// No types left: there is nothing to sell.
		$input['ticket_price_minor'] = 0;
	}
	if ( ! empty( $_POST['ticket_seller'] ) && is_string( $_POST['ticket_seller'] ) ) {
		$seller_parts           = explode( ':', sanitize_text_field( wp_unslash( $_POST['ticket_seller'] ) ), 2 );
		$input['ticket_seller'] = array(
			'type' => $seller_parts[0],
			'id'   => (int) ( $seller_parts[1] ?? 0 ),
		);
	}
	// The seller confirmed turning sales off with paid tickets outstanding (extrachill#2613).
	if ( ! empty( $_POST[ \ExtraChillEvents\Abilities\TicketAbilities::STOP_SALES_FLAG ] ) ) {
		$input[ \ExtraChillEvents\Abilities\TicketAbilities::STOP_SALES_FLAG ] = true;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$result = $ability->execute( $input );
	$key    = extrachill_events_ticket_setup_draft_key( $event_id );
	if ( is_wp_error( $result ) ) {
		$code = sanitize_key( (string) $result->get_error_code() );
		$code = '' === $code ? 'ticket_setup_failed' : $code;
		if ( extrachill_events_user_can_set_up_tickets( get_current_user_id(), $event_id ) ) {
			set_transient(
				$key,
				array(
					'code'         => $code,
					'message'      => $result->get_error_message(),
					'data'         => (array) $result->get_error_data(),
					'input'        => array_diff_key( $input, array( \ExtraChillEvents\Abilities\TicketAbilities::STOP_SALES_FLAG => true ) ),
					'code_kinds'   => $code_kinds,
					'typed_prices' => $typed_prices,
				),
				30 * MINUTE_IN_SECONDS
			);
		}
		wp_safe_redirect( extrachill_events_ticket_setup_url( $event_id, array( 'ec_ticket_error' => $code ) ), 303 );
		exit;
	}

	delete_transient( $key );
	wp_safe_redirect( extrachill_events_ticket_setup_url( $event_id, array( 'ec_tickets_saved' => '1' ) ) );
	exit;
}

/**
 * Key for an unsaved ticket form, private to its submitting host and show.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_ticket_setup_draft_key( int $event_id ): string {
	return 'ec_ticket_draft_' . get_current_user_id() . '_' . $event_id;
}

/**
 * Read a failed submission, keeping it available if the host visits Stripe.
 * Called only inside the authorized ticket form.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_ticket_setup_feedback( int $event_id ): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only feedback for this host's draft.
	$code = isset( $_GET['ec_ticket_error'] ) ? sanitize_key( wp_unslash( $_GET['ec_ticket_error'] ) ) : '';
	if ( '' === $code ) {
		return array();
	}

	$draft = get_transient( extrachill_events_ticket_setup_draft_key( $event_id ) );
	if ( ! is_array( $draft ) || $code !== $draft['code'] ) {
		return array( 'message' => __( 'Tickets were not saved. Please review the settings and try again.', 'extrachill-events' ) );
	}
	if ( 'ticket_seller_payments_unavailable' === $code ) {
		$draft['message'] = __( 'Payouts aren’t set up yet. Set up payouts before putting tickets on sale, then return here and save again.', 'extrachill-events' );
		$seller           = $draft['input']['ticket_seller'] ?? \ExtraChillEvents\Abilities\TicketAbilities::settings( $event_id )['ticket_seller'];
		$manager_url      = '';
		if ( 'artist' === $seller['type'] ) {
			if ( function_exists( 'ec_get_shop_manager_url' ) && \ExtraChillEvents\Abilities\TicketAbilities::can_manage_artist_seller( get_current_user_id(), (int) $seller['id'] ) ) {
				$manager_url = ec_get_shop_manager_url( $seller );
			}
		} else {
			$resolver    = new \ExtraChillEvents\Abilities\CommerceSellerAbilities( null, false );
			$manager_url = $resolver->shop_manager_url( $seller['type'], $seller['id'] );
		}
		if ( '' !== $manager_url ) {
			$draft['payments_url'] = add_query_arg(
				array(
					'tab'       => 'payments',
					'return_to' => rawurlencode( extrachill_events_ticket_setup_url( $event_id, array( 'ec_ticket_error' => $code ) ) ),
				),
				$manager_url
			);
		}
	}
	if ( 'ticket_sales_outstanding' === $code ) {
		$draft = extrachill_events_ticket_setup_stop_sales_feedback( $event_id, $draft );
	}
	return $draft;
}

/**
 * Explain what turning sales off does to paid tickets (extrachill#2613).
 *
 * The form keeps the seller's values; they confirm to only stop sales, or
 * go to their ticket sales to cancel the show and refund buyers.
 *
 * @param int   $event_id Event post ID.
 * @param array $draft    The refused submission.
 * @return array Draft with the plain explanation and next steps.
 */
function extrachill_events_ticket_setup_stop_sales_feedback( int $event_id, array $draft ): array {
	$paid = (int) ( $draft['data']['paid_tickets'] ?? 0 );
	if ( $paid > 0 ) {
		$draft['message'] = sprintf(
			/* translators: %d: paid tickets for the show. */
			_n( 'This show has %d paid ticket. If you turn sales off:', 'This show has %d paid tickets. If you turn sales off:', $paid, 'extrachill-events' ),
			$paid
		);
	} else {
		$draft['message'] = __( 'This show has paid tickets. If you turn sales off:', 'extrachill-events' );
	}
	$draft['stop_sales'] = array(
		__( 'Tickets already sold stay valid and still get in at the door.', 'extrachill-events' ),
		__( 'Nobody is refunded automatically.', 'extrachill-events' ),
		__( 'No new tickets are sold.', 'extrachill-events' ),
	);

	// Cancelling and refunding lives in the seller's ticket sales, for
	// people who manage that seller's money.
	$seller = $draft['input']['ticket_seller'] ?? \ExtraChillEvents\Abilities\TicketAbilities::settings( $event_id )['ticket_seller'];
	$type   = (string) ( $seller['type'] ?? '' );
	$id     = (int) ( $seller['id'] ?? 0 );
	$url    = '';
	if ( $id > 0 && in_array( $type, array( 'venue', 'promoter' ), true ) ) {
		$resolved = ( new \ExtraChillEvents\Abilities\CommerceSellerAbilities( null, false ) )->execute(
			array(
				'type' => $type,
				'id'   => $id,
			)
		);
		if ( ! is_wp_error( $resolved ) && ! empty( $resolved['can_manage_finances'] ) ) {
			$url = \ExtraChillEvents\Abilities\CommerceSellerAbilities::settings_url( $type, $id );
			$url = '' === $url || 'promoter' === $type ? $url : $url . '#tab-tickets';
		}
	}
	if ( '' !== $url ) {
		$draft['cancel_note'] = __( 'If the show is cancelled, don’t just turn sales off: cancel it from your ticket sales, which refunds every buyer who hasn’t checked in.', 'extrachill-events' );
		$draft['cancel_url']  = $url;
	} else {
		$draft['cancel_note'] = __( 'If the show is cancelled, don’t just turn sales off: contact Extra Chill so every buyer is refunded.', 'extrachill-events' );
		$main                 = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'main' ) : '';
		$draft['contact_url'] = '' === $main ? '' : untrailingslashit( $main ) . '/contact-us/?subject=ticket-refunds';
	}
	return $draft;
}

/**
 * An amount typed into the host form (dollars, or whole yen), in minor units. Blank is null.
 *
 * @param mixed  $value    Posted value.
 * @param string $currency The show's ticket currency.
 * @return int|null
 */
function extrachill_events_guest_list_posted_minor( $value, string $currency = 'usd' ): ?int {
	$value = is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	return '' === $value ? null : ec_currency_to_minor( $value, $currency );
}

/**
 * Ticket type rows from the host form. Fully blank rows are spare rows.
 *
 * @param mixed      $rows     Posted `ticket_types` rows.
 * @param string     $currency The show's ticket currency.
 * @param array|null $typed    Collects each kept row's price as typed, so a refused form shows it unchanged.
 * @return array[] Types for the set-event-perk ability.
 */
function extrachill_events_guest_list_posted_ticket_types( $rows, string $currency = 'usd', ?array &$typed = null ): array {
	$types = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$name  = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		$price = extrachill_events_guest_list_posted_minor( $row['price'] ?? '', $currency );
		if ( '' === trim( $name ) && null === $price ) {
			continue;
		}
		$type = array(
			'name'        => $name,
			'price_minor' => (int) $price,
			'quantity'    => max( 0, (int) ( $row['quantity'] ?? 0 ) ),
			'hidden'      => ! empty( $row['hidden'] ),
		);
		$id   = sanitize_key( (string) ( $row['id'] ?? '' ) );
		if ( '' !== $id ) {
			$type['id'] = $id;
		}
		$typed[ count( $types ) ] = is_scalar( $row['price'] ?? '' ) ? trim( sanitize_text_field( (string) ( $row['price'] ?? '' ) ) ) : '';
		$types[]                  = $type;
	}
	return $types;
}

/**
 * Code rows from the host form. Rows without a code are spare rows.
 *
 * Each row picks a kind: `percent` or `amount` off, or `access` (no discount,
 * only unlocks the hidden types it is limited to).
 *
 * @param mixed      $rows     Posted `ticket_codes` rows.
 * @param array|null $kinds    Collects the chosen kinds for redisplaying invalid codes.
 * @param string     $currency The show's ticket currency.
 * @return array[] Codes for the set-event-perk ability.
 */
function extrachill_events_guest_list_posted_ticket_codes( $rows, ?array &$kinds = null, string $currency = 'usd' ): array {
	$codes = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$text = sanitize_text_field( (string) ( $row['code'] ?? '' ) );
		if ( '' === trim( $text ) ) {
			continue;
		}
		$kind  = sanitize_key( (string) ( $row['kind'] ?? 'percent' ) );
		$value = is_scalar( $row['value'] ?? '' ) ? trim( sanitize_text_field( (string) ( $row['value'] ?? '' ) ) ) : '';
		$code  = array(
			'code'             => $text,
			'percent_off'      => 'percent' === $kind ? (int) round( (float) $value ) : 0,
			'amount_off_minor' => 'amount' === $kind ? (int) extrachill_events_guest_list_posted_minor( $value, $currency ) : 0,
			'max_uses'         => max( 0, (int) ( $row['max_uses'] ?? 0 ) ),
			'ticket_types'     => array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', is_array( $row['types'] ?? null ) ? $row['types'] : array() ) ) ) ),
		);
		if ( null !== $kinds ) {
			$kinds[] = $kind;
		}
		$codes[] = $code;
	}
	return $codes;
}

/** Largest pass image a host may upload from the panel, in bytes. */
const EXTRACHILL_EVENTS_PASS_IMAGE_MAX_BYTES = 10 * MB_IN_BYTES;

/**
 * Upload a pass image from the host panel into the media library.
 *
 * Venue and promoter team members manage events without holding
 * upload_files, so authorization is the event-management check, not the
 * media capability. Only raster images within the size cap are accepted.
 * The new attachment is attached to the event.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  Uploading user.
 * @return int|WP_Error Attachment ID.
 */
function extrachill_events_handle_pass_image_upload( int $event_id, int $user_id ) {
	if ( ! extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		return new WP_Error( 'forbidden', __( 'You cannot manage this event.', 'extrachill-events' ), array( 'status' => 403 ) );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nonce checked by the caller; the file array is validated below and handled by core.
	$file = isset( $_FILES['pass_image'] ) && is_array( $_FILES['pass_image'] ) ? $_FILES['pass_image'] : array();
	if ( empty( $file['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
		return new WP_Error( 'invalid_pass_image', __( 'The pass image did not upload. Try again.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	if ( (int) ( $file['size'] ?? 0 ) > EXTRACHILL_EVENTS_PASS_IMAGE_MAX_BYTES ) {
		return new WP_Error( 'invalid_pass_image', __( 'The pass image must be 10 MB or smaller.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$allowed = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
	);
	$check   = wp_check_filetype_and_ext( (string) $file['tmp_name'], (string) $file['name'], $allowed );
	if ( empty( $check['type'] ) || ! in_array( $check['type'], $allowed, true ) ) {
		return new WP_Error( 'invalid_pass_image', __( 'The pass image must be a JPG, PNG, GIF, or WebP image.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	// admin-post.php already loads these through wp-admin/includes/admin.php.
	if ( ! function_exists( 'media_handle_upload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$attachment_id = media_handle_upload(
		'pass_image',
		$event_id,
		array( 'post_author' => $user_id ),
		array(
			'test_form' => false,
			'mimes'     => $allowed,
		)
	);
	if ( is_wp_error( $attachment_id ) ) {
		return new WP_Error( 'invalid_pass_image', $attachment_id->get_error_message(), array( 'status' => 400 ) );
	}
	if ( ! wp_attachment_is_image( $attachment_id ) ) {
		wp_delete_attachment( $attachment_id, true );
		return new WP_Error( 'invalid_pass_image', __( 'The pass image must be an image.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	return (int) $attachment_id;
}

/**
 * Run a host guest-list ability from a host screen form; the caller then
 * returns to the host screen on /guest-list. The ability owns validation and authorization.
 *
 * @param string $ability_name Ability to execute.
 * @param array  $input        Ability input.
 * @return array Ability result. Dies on error.
 */
function extrachill_events_run_guest_list_form_ability( string $ability_name, array $input ): array {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $ability_name ) : null;
	if ( ! $ability ) {
		wp_die( esc_html__( 'The guest list is unavailable.', 'extrachill-events' ), '', array( 'response' => 503 ) );
	}

	// execute() replaces a refusal's own message and status with a generic one.
	$allowed = $ability->check_permissions( $input );
	$result  = is_wp_error( $allowed ) ? $allowed : $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		wp_die(
			esc_html( $result->get_error_message() ),
			'',
			array(
				'response'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400,
				'back_link' => true,
			)
		);
	}

	return (array) $result;
}

/**
 * Host panel "Add a guest" form, through extrachill/add-guest-list-name.
 */
function extrachill_events_add_guest_list_name_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_add_' . $event_id );

	$result = extrachill_events_run_guest_list_form_ability(
		'extrachill/add-guest-list-name',
		array(
			'event_id'  => $event_id,
			'name'      => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'email'     => isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '',
			'plus_ones' => isset( $_POST['plus_ones'] ) ? absint( $_POST['plus_ones'] ) : 0,
		)
	);

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-add', array( 'ec_guest_added' => rawurlencode( (string) ( $result['code'] ?? '' ) ) ) ) );
	exit;
}
add_action( 'admin_post_ec_guest_list_add', 'extrachill_events_add_guest_list_name_from_panel' );

/**
 * Setup screen Import list form (extrachill#1246, #2231): one box to type
 * or paste names and one Add a file, through the handlers that already
 * existed. The file goes where its kind belongs:
 *
 * - a photo or screenshot (JPG, PNG, WebP, HEIC) is read for review first
 *   (extrachill#2175, #2204): nothing is added until the host checks the
 *   names and taps Add names, and those names are marked "Photo import";
 * - a ticket vendor's buyer spreadsheet (extrachill#2207) goes to the
 *   ticket list import, with the vendor detected from its headers
 *   (extrachill_events_detect_ticket_import_vendor());
 * - any other .csv or .txt is a list of names, one per line.
 *
 * Uploads are read once and never stored.
 */
function extrachill_events_bulk_add_guest_list_names_from_door(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_bulk_add_' . $event_id );

	$totals  = array(
		'added'          => 0,
		'already_listed' => 0,
		'not_added'      => 0,
	);
	$batches = array();
	$args    = array();

	// Named door list (extrachill#1143); blank is the guest list.
	$list = isset( $_POST['list'] ) ? sanitize_text_field( wp_unslash( $_POST['list'] ) ) : '';

	$pasted = isset( $_POST['names'] ) ? sanitize_textarea_field( wp_unslash( $_POST['names'] ) ) : '';
	// Names the host checked after a photo was read (extrachill#2231).
	$source = isset( $_POST['names_source'] ) && 'photo' === sanitize_key( wp_unslash( $_POST['names_source'] ) ) ? 'photo' : '';

	$file = $_FILES['names_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload metadata; validated below, read once, never stored.
	$file = is_array( $file ) && UPLOAD_ERR_NO_FILE !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ? $file : null;
	// The photo field from before #2231 still works.
	$image = $_FILES['names_image'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload metadata; validated by the ability, read once, then deleted.
	$image = is_array( $image ) && UPLOAD_ERR_NO_FILE !== (int) ( $image['error'] ?? UPLOAD_ERR_NO_FILE ) ? $image : null;
	$kind  = null !== $file ? extrachill_events_guest_list_import_file_kind( (string) ( $file['name'] ?? '' ) ) : '';
	if ( 'image' === $kind ) {
		$image = $file;
		$file  = null;
	}

	// A photo or screenshot is read for review first (extrachill#2175).
	if ( null !== $image ) {
		extrachill_events_review_guest_list_image_names( $event_id, $image, $pasted );
	}

	if ( '' !== trim( $pasted ) ) {
		$batches[] = array( $pasted, 'text', $source );
	}

	$vendor_csv = '';
	$vendor     = '';
	if ( null !== $file ) {
		if ( '' === $kind || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			wp_die(
				esc_html__( 'Add a photo of a list, a spreadsheet, or a text file with one name per line.', 'extrachill-events' ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}
		if ( (int) $file['size'] > ( defined( 'EXTRACHILL_EVENTS_EVENTBRITE_MAX_BYTES' ) ? EXTRACHILL_EVENTS_EVENTBRITE_MAX_BYTES : 2097152 ) ) {
			wp_die(
				esc_html__( 'That file is too large. Export only this show\'s list.', 'extrachill-events' ),
				'',
				array(
					'response'  => 413,
					'back_link' => true,
				)
			);
		}
		$contents = (string) file_get_contents( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the PHP upload temp file.
		$vendor   = 'csv' === $kind && function_exists( 'extrachill_events_detect_ticket_import_vendor' ) ? extrachill_events_detect_ticket_import_vendor( $contents ) : '';
		if ( '' !== $vendor ) {
			$vendor_csv = $contents;
		} elseif ( (int) $file['size'] > EXTRACHILL_EVENTS_GUEST_LIST_BULK_MAX_BYTES ) {
			wp_die(
				esc_html__( 'That file is too large. Upload a list of names only.', 'extrachill-events' ),
				'',
				array(
					'response'  => 413,
					'back_link' => true,
				)
			);
		} else {
			$batches[] = array( $contents, 'csv' === $kind ? 'csv' : 'text', '' );
		}
	}

	if ( ! $batches && '' === $vendor_csv ) {
		wp_die(
			esc_html__( 'Type names or add a file.', 'extrachill-events' ),
			'',
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}

	foreach ( $batches as $batch ) {
		$result = extrachill_events_run_guest_list_form_ability(
			'extrachill/add-guest-list-names',
			array(
				'event_id' => $event_id,
				'names'    => $batch[0],
				'format'   => $batch[1],
				'list'     => $list,
				'source'   => $batch[2],
			)
		);
		foreach ( array_keys( $totals ) as $key ) {
			$totals[ $key ] += (int) ( $result[ $key ] ?? 0 );
		}
	}
	if ( $batches ) {
		$args['ec_names_added'] = implode( '.', $totals );
	}
	// A buyer spreadsheet: the ticket list import, on the detected vendor's list.
	if ( '' !== $vendor_csv ) {
		$args += extrachill_events_eventbrite_import_summary( $event_id, $vendor_csv, 'door_list', $vendor );

		$args['ec_import_vendor'] = $vendor;
	}

	wp_safe_redirect( extrachill_events_guest_list_setup_url( $event_id, 'import-list', $args ) );
	exit;
}

/**
 * What an Import list file is, from its name (extrachill#2231).
 *
 * @param string $filename Uploaded file name.
 * @return string 'image', 'csv', 'text', or '' when it is none of these.
 */
function extrachill_events_guest_list_import_file_kind( string $filename ): string {
	$extension = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
	if ( in_array( $extension, array( 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif' ), true ) ) {
		return 'image';
	}
	if ( 'csv' === $extension ) {
		return 'csv';
	}

	return 'txt' === $extension ? 'text' : '';
}
add_action( 'admin_post_ec_guest_list_bulk_add', 'extrachill_events_bulk_add_guest_list_names_from_door' );

/**
 * Read names from a door-form photo and send the host back to check them.
 *
 * The cleaned names (never phone numbers or other text, and never the
 * image) are held for the host for a few minutes and shown once in the
 * Add names box, after any names already pasted.
 *
 * @param int    $event_id Event post ID.
 * @param array  $image    Upload data from $_FILES.
 * @param string $pasted   Names already typed in the box.
 */
function extrachill_events_review_guest_list_image_names( int $event_id, array $image, string $pasted ): void {
	$result = extrachill_events_run_guest_list_form_ability(
		'extrachill/add-guest-list-names-from-image',
		array(
			'event_id' => $event_id,
			'image'    => $image,
		)
	);

	$names = trim( trim( $pasted ) . "\n" . (string) ( $result['names'] ?? '' ) );
	set_transient(
		extrachill_events_guest_list_image_review_key( $event_id ),
		array(
			'names' => $names,
			'count' => (int) ( $result['count'] ?? 0 ),
		),
		15 * MINUTE_IN_SECONDS
	);

	wp_safe_redirect( extrachill_events_guest_list_setup_url( $event_id, 'import-list', array( 'ec_image_names' => '1' ), 'ec-import-names' ) );
	exit;
}

/**
 * Per-host, per-show key for names read from a photo awaiting review.
 *
 * @param int $event_id Event post ID.
 * @return string
 */
function extrachill_events_guest_list_image_review_key( int $event_id ): string {
	return 'ec_gl_image_names_' . get_current_user_id() . '_' . $event_id;
}

/**
 * Take the names read from a photo for review, once.
 *
 * @param int $event_id Event post ID.
 * @return array{names: string, count: int}|null
 */
function extrachill_events_take_guest_list_image_review( int $event_id ): ?array {
	$key    = extrachill_events_guest_list_image_review_key( $event_id );
	$review = get_transient( $key );
	delete_transient( $key );

	return is_array( $review ) ? array(
		'names' => (string) ( $review['names'] ?? '' ),
		'count' => (int) ( $review['count'] ?? 0 ),
	) : null;
}

/**
 * Host panel "Import a ticket list" upload (Eventbrite, Wholly Ticket, or any
 * buyer spreadsheet), through extrachill/import-ticket-spreadsheet.
 */
function extrachill_events_import_eventbrite_attendees_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_eventbrite_import_' . $event_id );

	$file = $_FILES['eventbrite_csv'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload metadata; contents are parsed as CSV, never stored as a file.
	if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
		wp_die(
			esc_html__( 'Choose the buyer spreadsheet to upload.', 'extrachill-events' ),
			'',
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}
	if ( (int) $file['size'] > 2097152 ) {
		wp_die(
			esc_html__( 'That file is too large. Export only this show\'s attendees.', 'extrachill-events' ),
			'',
			array(
				'response'  => 413,
				'back_link' => true,
			)
		);
	}

	$mode        = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'door_list';
	$vendor      = isset( $_POST['vendor'] ) ? sanitize_key( wp_unslash( $_POST['vendor'] ) ) : 'eventbrite';
	$name_column = isset( $_POST['name_column'] ) ? sanitize_text_field( wp_unslash( $_POST['name_column'] ) ) : '';
	$csv         = (string) file_get_contents( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the PHP upload temp file.
	$args        = extrachill_events_eventbrite_import_summary( $event_id, $csv, $mode, $vendor, $name_column );

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-eventbrite-import', $args ) );
	exit;
}
add_action( 'admin_post_ec_eventbrite_import', 'extrachill_events_import_eventbrite_attendees_from_panel' );

/**
 * Run the panel import and return counts for the Import list redirect.
 * The ability checks permission and mode; its errors use the form's error page.
 *
 * @param int    $event_id    Event post ID.
 * @param string $csv         Uploaded spreadsheet contents.
 * @param string $mode        Import destination.
 * @param string $vendor      Ticket vendor the spreadsheet came from.
 * @param string $name_column Optional header of the buyer-name column.
 * @return array<string, string> Display-only redirect arguments, without CSV data.
 */
function extrachill_events_eventbrite_import_summary( int $event_id, string $csv, string $mode, string $vendor = 'eventbrite', string $name_column = '' ): array {
	$result = extrachill_events_run_guest_list_form_ability(
		'extrachill/import-ticket-spreadsheet',
		array(
			'event_id'    => $event_id,
			'csv'         => $csv,
			'mode'        => $mode,
			'vendor'      => $vendor,
			'name_column' => $name_column,
		)
	);

	$keys   = 'venue_list' === $mode
		? array( 'imported', 'skipped_no_consent', 'skipped_unsubscribed', 'already_subscribed', 'skipped_duplicate', 'failed' )
		: array( 'added', 'already_listed', 'skipped' );
	$counts = array_map( static fn( $key ) => (int) ( $result[ $key ] ?? 0 ), $keys );

	return array( 'ec_eventbrite_imported' => implode( '.', $counts ) );
}

/**
 * Door list "Remove" button, through extrachill/remove-guest-list-name.
 */
function extrachill_events_remove_guest_list_name_from_door_list(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_remove_' . $event_id );

	extrachill_events_run_guest_list_form_ability(
		'extrachill/remove-guest-list-name',
		array(
			'event_id' => $event_id,
			'code'     => isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '',
		)
	);

	wp_safe_redirect( extrachill_events_guest_list_url( $event_id ) . '#ec-guest-list-door' );
	exit;
}
add_action( 'admin_post_ec_guest_list_remove', 'extrachill_events_remove_guest_list_name_from_door_list' );

/**
 * Door list "Name the rest" form (extrachill#2178), through
 * extrachill/rename-guest-list-passes. Posts `names[CODE] = name` for the
 * group's passes that have not checked in; blank fields stay as they were.
 */
function extrachill_events_name_rest_of_group_from_door_list(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_name_rest_' . $event_id );

	$posted = isset( $_POST['names'] ) && is_array( $_POST['names'] ) ? wp_unslash( $_POST['names'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each code and name is sanitized below.
	$names  = array();
	foreach ( $posted as $code => $name ) {
		$names[] = array(
			'code' => sanitize_text_field( (string) $code ),
			'name' => sanitize_text_field( (string) $name ),
		);
	}

	extrachill_events_run_guest_list_form_ability(
		'extrachill/rename-guest-list-passes',
		array(
			'event_id' => $event_id,
			'names'    => $names,
		)
	);

	wp_safe_redirect( extrachill_events_guest_list_url( $event_id ) . '#ec-guest-list-door' );
	exit;
}
add_action( 'admin_post_ec_guest_list_name_rest', 'extrachill_events_name_rest_of_group_from_door_list' );

/**
 * Host panel "Invite a band" form, through extrachill/create-guest-list-party.
 *
 * Returns to the panel with the new link so the host can also text it; the
 * raw token exists only in this redirect and the invite email.
 */
function extrachill_events_invite_guest_list_party_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_party_invite_' . $event_id );

	$input = array(
		'event_id' => $event_id,
		'name'     => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
		'email'    => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
	);
	foreach ( array( 'allotment', 'member_count', 'spots_per_member' ) as $key ) {
		if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) {
			$input[ $key ] = absint( $_POST[ $key ] );
		}
	}

	$result = extrachill_events_run_guest_list_form_ability( 'extrachill/create-guest-list-party', $input );

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-parties', array( 'ec_party_invite' => rawurlencode( (string) ( $result['invite_url'] ?? '' ) ) ) ) );
	exit;
}
add_action( 'admin_post_ec_guest_party_invite', 'extrachill_events_invite_guest_list_party_from_panel' );

/**
 * Host panel "Revoke" button, through extrachill/revoke-guest-list-party.
 */
function extrachill_events_revoke_guest_list_party_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_party_manage_' . $event_id );

	extrachill_events_run_guest_list_form_ability(
		'extrachill/revoke-guest-list-party',
		array(
			'event_id' => $event_id,
			'party_id' => isset( $_POST['party_id'] ) ? absint( $_POST['party_id'] ) : 0,
		)
	);

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-parties' ) );
	exit;
}
add_action( 'admin_post_ec_guest_party_revoke', 'extrachill_events_revoke_guest_list_party_from_panel' );

/**
 * Host panel per-party spots form, through extrachill/set-guest-list-party-allotment.
 */
function extrachill_events_set_guest_list_party_allotment_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_party_manage_' . $event_id );

	$input = array(
		'event_id' => $event_id,
		'party_id' => isset( $_POST['party_id'] ) ? absint( $_POST['party_id'] ) : 0,
	);
	// A blank field clears it: blank spots means members x spots per member (extrachill#2177).
	foreach ( array( 'allotment', 'member_count', 'spots_per_member' ) as $key ) {
		if ( isset( $_POST[ $key ] ) ) {
			$input[ $key ] = '' === $_POST[ $key ] ? null : absint( $_POST[ $key ] );
		}
	}

	extrachill_events_run_guest_list_form_ability( 'extrachill/set-guest-list-party-allotment', $input );

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-parties' ) );
	exit;
}
add_action( 'admin_post_ec_guest_party_allotment', 'extrachill_events_set_guest_list_party_allotment_from_panel' );

/**
 * Host panel "Pending requests" Accept button, through
 * extrachill/approve-guest-list-request (extrachill#1129).
 */
function extrachill_events_approve_guest_list_request_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_party_manage_' . $event_id );

	$input = array(
		'event_id' => $event_id,
		'party_id' => isset( $_POST['party_id'] ) ? absint( $_POST['party_id'] ) : 0,
		'kind'     => isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '',
	);
	if ( isset( $_POST['spots'] ) && '' !== $_POST['spots'] ) {
		$input['spots'] = absint( $_POST['spots'] );
	}

	$result = extrachill_events_run_guest_list_form_ability( 'extrachill/approve-guest-list-request', $input );

	// An accepted uninvited band: show its new link once, like a fresh invite.
	$args = ! empty( $result['invite_url'] ) ? array( 'ec_party_invite' => rawurlencode( (string) $result['invite_url'] ) ) : array();
	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-parties', $args ) );
	exit;
}
add_action( 'admin_post_ec_guest_request_approve', 'extrachill_events_approve_guest_list_request_from_panel' );

/**
 * Host panel "Pending requests" Deny button, through
 * extrachill/deny-guest-list-request (extrachill#1129).
 */
function extrachill_events_deny_guest_list_request_from_panel(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_party_manage_' . $event_id );

	extrachill_events_run_guest_list_form_ability(
		'extrachill/deny-guest-list-request',
		array(
			'event_id' => $event_id,
			'party_id' => isset( $_POST['party_id'] ) ? absint( $_POST['party_id'] ) : 0,
			'kind'     => isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '',
		)
	);

	wp_safe_redirect( extrachill_events_guest_list_host_tools_url( $event_id, 'ec-guest-list-requests' ) );
	exit;
}
add_action( 'admin_post_ec_guest_request_deny', 'extrachill_events_deny_guest_list_request_from_panel' );

/**
 * Serve the guest-list share QR (PNG) to event managers.
 */
function extrachill_events_serve_guest_list_qr(): void {
	// Read-only image for a logged-in manager; authorization below, no state change.
	$event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! ec_is_events_site() || ! extrachill_events_user_can_manage_event( get_current_user_id(), $event_id ) || ! extrachill_events_has_guest_list_page( $event_id ) ) {
		status_header( 403 );
		exit;
	}
	extrachill_events_output_qr_png( extrachill_events_guest_list_url( $event_id ), 'guest-list-' . $event_id . '.png' );
}
add_action( 'admin_post_ec_guest_list_qr', 'extrachill_events_serve_guest_list_qr' );

/**
 * Send a QR code PNG for a URL the caller already authorized, then exit.
 * `?download` makes it an attachment named $filename. Shared by the guest
 * list share QR and the Buy tickets door QR (extrachill#1746).
 *
 * @param string $url      URL the QR opens.
 * @param string $filename Download file name.
 */
function extrachill_events_output_qr_png( string $url, string $filename ): void {
	$grant  = extrachill_events_rsvp_pass_qr_permission_grant( $url );
	$result = null;
	if ( function_exists( 'wp_has_ability' ) && wp_has_ability( 'extrachill/generate-qr-code' ) ) {
		add_filter( 'wp_ability_permission_result', $grant, 10, 3 );
		try {
			$result = wp_get_ability( 'extrachill/generate-qr-code' )->execute(
				array(
					'url'  => $url,
					'size' => 500,
				)
			);
		} finally {
			remove_filter( 'wp_ability_permission_result', $grant, 10 );
		}
	}
	if ( ! is_array( $result ) || empty( $result['image'] ) ) {
		status_header( 503 );
		exit;
	}
	nocache_headers();
	header( 'Content-Type: image/png' );
	if ( isset( $_GET['download'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	}
	echo base64_decode( (string) $result['image'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary image from the existing QR ability.
	exit;
}
