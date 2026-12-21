<?php
/**
 * Venue booking console routes and network menu integration.
 *
 * @package ExtraChillEvents
 */

use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\VenueSchema;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build the canonical venue workspace URL with deterministic booking context.
 *
 * @param int $venue_term_id Venue term ID, or zero for the default workspace.
 * @param int $booking_id    Optional booking ID.
 */
function ec_events_get_booking_console_url( int $venue_term_id, int $booking_id = 0 ): string {
	$url = ec_events_get_venue_settings_url( $venue_term_id );
	if ( $booking_id > 0 ) {
		$url = add_query_arg( array( 'booking_id' => $booking_id ), $url );
	}
	return $url . '#tab-calendar';
}

/**
 * Resolve a notification destination only when every recipient remains an
 * active member in both the transaction-locked rows and canonical policy.
 *
 * @param array $booking       Locked booking row.
 * @param array $recipient_ids Exact notification recipients.
 * @param array $locked_rows   Transaction-locked venue membership rows.
 * @return string|WP_Error
 */
function ec_events_resolve_booking_console_destination( array $booking, array $recipient_ids, array $locked_rows ) {
	$venue_term_id = absint( $booking['venue_term_id'] ?? 0 );
	$booking_id    = absint( $booking['id'] ?? 0 );
	if ( $venue_term_id < 1 || $booking_id < 1 || empty( $recipient_ids ) ) {
		return new WP_Error( 'booking_notification_destination_uncertain', __( 'The booking management destination could not be authorized.', 'extrachill-booking' ) );
	}

	$locked_active = array();
	foreach ( $locked_rows as $row ) {
		if ( absint( $row['venue_term_id'] ?? 0 ) === $venue_term_id && TeamAuthorization::STATUS_ACTIVE === ( $row['status'] ?? '' ) ) {
			$locked_active[ absint( $row['user_id'] ?? 0 ) ] = true;
		}
	}

	foreach ( array_unique( array_map( 'absint', $recipient_ids ) ) as $recipient_id ) {
		if ( $recipient_id < 1 || empty( $locked_active[ $recipient_id ] ) || ! user_can( $recipient_id, 'ec_access_venue', $venue_term_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Term-scoped meta-capability mapped by TeamCapabilities.
			return new WP_Error( 'booking_notification_destination_forbidden', __( 'A booking notification recipient no longer has venue access.', 'extrachill-booking' ) );
		}
	}

	return ec_events_get_booking_console_url( $venue_term_id, $booking_id );
}

/**
 * Test whether a user has any active venue membership on the Events site.
 *
 * @param int $user_id User ID.
 */
function ec_events_user_has_active_venue_membership( int $user_id ): bool {
	if ( $user_id < 1 ) {
		return false;
	}
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id < 1 ) {
		return false;
	}

	if ( ! BookingSchema::is_ready() ) {
		return false;
	}
	return true === ( new VenueMembershipRepository() )->has_active_membership_for_user( $user_id );
}

/**
 * Test whether a user has any currently authorized Events managed identity.
 *
 * @param int $user_id User ID.
 */
function ec_events_user_has_managed_identity( int $user_id ): bool {
	if ( $user_id < 1 ) {
		return false;
	}
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id < 1 ) {
		return false;
	}

	if ( get_current_blog_id() !== $events_blog_id ) {
		if ( $user_id !== get_current_user_id() || ! function_exists( 'ec_cross_site_rest_request' ) ) {
			return false;
		}
		$result = ec_cross_site_rest_request( 'events', 'GET', '/events/booking-workspace-access', array( 'target_runtime' => true ) );
		return is_array( $result ) && true === ( $result['allowed'] ?? false );
	}

	if ( ! class_exists( BookingSchema::class ) || ! class_exists( TeamAuthorization::class ) || ! class_exists( VenueMembershipRepository::class ) || ! class_exists( PromoterAuthorityRepository::class ) ) {
		return false;
	}
	if ( ! ( new TeamAuthorization() )->has_feature_access( $user_id ) ) {
		return false;
	}
	if ( BookingSchema::is_ready() && true === ( new VenueMembershipRepository() )->has_active_venue_for_user( $user_id ) ) {
		return true;
	}
	return true === ( new PromoterAuthorityRepository() )->has_active_organization_for_user( $user_id );
}

/** Register the current user's workspace access check on Events. */
function ec_booking_register_workspace_access_route(): void {
	if ( get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) ) {
		return;
	}
	register_rest_route(
		'extrachill/v1',
		'/events/booking-workspace-access',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'is_user_logged_in',
			'callback'            => static fn() => array( 'allowed' => ec_events_user_has_managed_identity( get_current_user_id() ) ),
		)
	);
}
add_action( 'rest_api_init', 'ec_booking_register_workspace_access_route' );

/**
 * Add one Events workspace to the shared avatar menu for active identities.
 *
 * @param array $items   Existing custom menu items.
 * @param int   $user_id User ID.
 */
function ec_events_add_manage_events_avatar_item( array $items, int $user_id ): array {
	foreach ( $items as $item ) {
		if ( 'manage_events' === ( $item['id'] ?? '' ) ) {
			return $items;
		}
	}
	if ( ! ec_events_user_has_managed_identity( $user_id ) ) {
		return $items;
	}
	$items[] = array(
		'id'       => 'manage_events',
		'label'    => __( 'Manage Events', 'extrachill-booking' ),
		'url'      => ec_events_get_booking_console_url( 0 ),
		'priority' => 45,
	);
	return $items;
}
add_filter( 'ec_avatar_menu_items', 'ec_events_add_manage_events_avatar_item', 10, 2 );

/**
 * Add role-aware Events workspace access to the Events secondary header.
 *
 * @param array $items Existing secondary header items.
 */
function ec_events_add_events_workspace_header_item( array $items ): array {
	if ( ! ec_is_events_site() || ! is_user_logged_in() ) {
		return $items;
	}

	$workspace_url = ec_events_get_booking_console_url( 0 );
	foreach ( $items as $item ) {
		if ( ( $item['url'] ?? '' ) === $workspace_url ) {
			return $items;
		}
	}

	$user_id = get_current_user_id();
	if ( current_user_can( 'manage_options' ) || ec_events_user_has_managed_identity( $user_id ) ) {
		$items[] = array(
			'url'      => $workspace_url,
			'label'    => __( 'Manage Events', 'extrachill-booking' ),
			'priority' => 8,
		);
	}

	return $items;
}
add_filter( 'extrachill_secondary_header_items', 'ec_events_add_events_workspace_header_item' );

/**
 * Resolve one contextual workspace action from an authorization state.
 *
 * @param int    $venue_term_id Venue term ID.
 * @param string $state         Authorization state.
 * @return array{url:string,label:string}|null
 */
function ec_events_get_venue_workspace_action_for_state( int $venue_term_id, string $state ): ?array {
	if ( $venue_term_id < 1 ) {
		return null;
	}

	$workspace_url = ec_events_get_booking_console_url( $venue_term_id );
	if ( 'logged_out' === $state ) {
		return array(
			'url'   => wp_login_url( $workspace_url ),
			'label' => __( 'Sign in to claim or manage', 'extrachill-booking' ),
		);
	}
	if ( 'administrator' === $state ) {
		return array(
			'url'   => ec_events_get_venue_claim_review_url( $venue_term_id ),
			'label' => __( 'Review venue claims', 'extrachill-booking' ),
		);
	}
	if ( 'member' === $state ) {
		return array(
			'url'   => $workspace_url,
			'label' => __( 'Manage Venue', 'extrachill-booking' ),
		);
	}
	if ( 'non_member' === $state ) {
		return array(
			'url'   => $workspace_url,
			'label' => __( 'Claim or request access', 'extrachill-booking' ),
		);
	}

	return null;
}

/**
 * Resolve the contextual workspace action for one canonical venue archive.
 *
 * @param int $venue_term_id Venue term ID.
 * @param int $user_id       Optional user ID. Defaults to the current user.
 * @return array{url:string,label:string}|null
 */
function ec_events_get_venue_archive_workspace_action( int $venue_term_id, int $user_id = 0 ): ?array {
	if ( ! is_user_logged_in() ) {
		return ec_events_get_venue_workspace_action_for_state( $venue_term_id, 'logged_out' );
	}

	$user_id = $user_id > 0 ? $user_id : get_current_user_id();
	if ( ( new TeamAuthorization() )->is_administrator( $user_id ) ) {
		return ec_events_get_venue_workspace_action_for_state( $venue_term_id, 'administrator' );
	}
	if ( user_can( $user_id, 'ec_access_venue', $venue_term_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Term-scoped meta-capability mapped by TeamCapabilities.
		return ec_events_get_venue_workspace_action_for_state( $venue_term_id, 'member' );
	}

	return ec_events_get_venue_workspace_action_for_state( $venue_term_id, 'non_member' );
}

/**
 * Render the venue claim and management CTA above the calendar.
 *
 * The venue archive is the entry point for operators to claim their venue.
 * Keep the action visible alongside the archive description.
 */
function ec_events_render_venue_archive_workspace_action(): void {
	$term = is_tax( 'venue' ) ? get_queried_object() : null;
	if ( ! $term instanceof WP_Term ) {
		return;
	}

	$action = ec_events_get_venue_archive_workspace_action( (int) $term->term_id );
	if ( null === $action ) {
		return;
	}
	?>
	<div class="notice notice-info" data-venue-workspace-action>
		<h2><?php esc_html_e( 'Own or manage this venue?', 'extrachill-booking' ); ?></h2>
		<p><?php esc_html_e( 'Claim your venue page to publish events and manage bookings.', 'extrachill-booking' ); ?></p>
		<p><?php esc_html_e( 'For venue owners and staff. Playing here? Claim your artist page instead.', 'extrachill-booking' ); ?></p>
		<a class="button-1 button-large button-block" href="<?php echo esc_url( $action['url'] ); ?>"><?php echo esc_html( $action['label'] ); ?></a>
	</div>
	<?php
}
add_action( 'extrachill_archive_below_description', 'ec_events_render_venue_archive_workspace_action', 8 );
