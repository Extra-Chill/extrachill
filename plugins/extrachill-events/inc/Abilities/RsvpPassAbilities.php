<?php
/**
 * RSVP Pass Abilities
 *
 * Attendee-facing pass lookup and host-facing door list / redemption.
 * Authorization for the door list and redemption both reuse
 * extrachill_events_user_can_manage_event() (see
 * inc/core/event-management-authority.php) — the single place that knows
 * what "manage this event" means, shared with EventPerkAbilities and with
 * the extrachill-users-owned `extrachill_users_can_manage_event_attendance`
 * filter.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\RsvpPassesTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RsvpPassAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	public function register(): void {
		wp_register_ability(
			'extrachill/get-my-event-pass',
			array(
				'label'               => __( 'Get My Event RSVP Pass', 'extrachill-events' ),
				'description'         => __( 'Get the current user\'s RSVP perk pass for an event, if any.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'issued'    => array( 'type' => 'boolean' ),
						'code'      => array( 'type' => 'string' ),
						'perk_text' => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
					),
					'required'   => array( 'issued' ),
				),
				'execute_callback'    => array( $this, 'get_my_event_pass' ),
				'permission_callback' => 'is_user_logged_in',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => true,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Read-only: never issues a pass. Passes are issued only by marking Going on a perk-enabled event.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/get-event-door-list',
			array(
				'label'               => __( 'Get Event Door List', 'extrachill-events' ),
				'description'         => __( 'Get the web door screen check-in rows, including tickets, guests and standing owner lists.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array( 'event_id' => array( 'type' => 'integer' ) ),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'rows'       => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'pass_id'       => array( 'type' => 'integer' ),
									'kind'          => array(
										'type' => 'string',
										'enum' => array( 'attendee', 'guest', 'owner_list' ),
									),
									'label'         => array( 'type' => 'string' ),
									'guest_name'    => array( 'type' => 'string' ),
									'display_name'  => array( 'type' => 'string' ),
									'source'        => array( 'type' => 'string' ),
									'source_kind'   => array( 'type' => 'string' ),
									'ticket_type'   => array( 'type' => 'string' ),
									'status'        => array( 'type' => 'string' ),
									'checked_in'    => array( 'type' => 'boolean' ),
									'checked_in_at' => array( 'type' => 'string' ),
									'code'          => array( 'type' => 'string' ),
								),
							),
						),
						'total'      => array( 'type' => 'integer' ),
						'checked_in' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'rows', 'total', 'checked_in' ),
				),
				'execute_callback'    => array( $this, 'get_event_door_list' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/list-venue-door-shows',
			array(
				'label'               => __( 'List Venue Door Shows', 'extrachill-events' ),
				'description'         => __( 'Venue team only: the venue\'s published shows from the start of today (venue time) through today + 14 days, tonight first, each with check-in counts and the /guest-list host screen link. Powers the Door tab in Venue Settings.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'venue_id' => array(
							'type'        => 'integer',
							'description' => __( 'Venue term ID.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'venue_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'venue_id' => array( 'type' => 'integer' ),
						'timezone' => array( 'type' => 'string' ),
						'today'    => array( 'type' => 'string' ),
						'shows'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'event_id'           => array( 'type' => 'integer' ),
									'title'              => array( 'type' => 'string' ),
									'start'              => array( 'type' => 'string' ),
									'start_date'         => array( 'type' => 'string' ),
									'start_time'         => array( 'type' => 'string' ),
									'door_time'          => array( 'type' => 'string' ),
									'is_today'           => array( 'type' => 'boolean' ),
									'guest_list_enabled' => array( 'type' => 'boolean' ),
									'on_list'            => array( 'type' => 'integer' ),
									'checked_in'         => array( 'type' => 'integer' ),
									'door_url'           => array( 'type' => 'string' ),
								),
							),
						),
					),
					'required'   => array( 'venue_id', 'shows' ),
				),
				'execute_callback'    => array( $this, 'list_venue_door_shows' ),
				'permission_callback' => array( $this, 'can_work_venue_door' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/list-event-door-attendees',
			array(
				'label'               => __( 'List Event Door Attendees', 'extrachill-events' ),
				'description'         => __( 'List every attendee of any event the caller manages, including private ones. Host/organizer only. Includes RSVP pass redemption state when the event has a perk enabled.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'perk_enabled' => array( 'type' => 'boolean' ),
						'perk_text'    => array( 'type' => 'string' ),
						'attendees'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'user_id'      => array( 'type' => 'integer' ),
									'display_name' => array( 'type' => 'string' ),
									'marked_at'    => array( 'type' => 'string' ),
									'pass_status'  => array( 'type' => 'string' ),
									'redeemed_at'  => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'list_event_door_attendees' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/redeem-event-pass',
			array(
				'label'               => __( 'Redeem Event RSVP Pass', 'extrachill-events' ),
				'description'         => __( 'Atomically redeem an attendee\'s RSVP perk pass at the door. Safe against a double-tap or two hosts redeeming at once.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'user_id'  => array(
							'type'        => 'integer',
							'description' => __( 'Attendee user ID. Give this or code.', 'extrachill-events' ),
						),
						'code'     => array(
							'type'        => 'string',
							'description' => __( 'Pass code, for guest list passes that belong to no account (including a venue\'s or promoter\'s standing owner\'s list pass, checked in once per event), or the Eventbrite / Wholly Ticket barcode of a buyer imported onto this event. Give this or user_id.', 'extrachill-events' ),
						),
						'undo'     => array(
							'type'        => 'boolean',
							'description' => __( 'Undo this pass\'s check-in at this event instead (a mis-tap at the door). Allowed for whoever made the check-in, for anyone working the door within two minutes of it, and for people who may set the show up. Give the exact pass code or user_id.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'already_redeemed'    => array( 'type' => 'boolean' ),
						'redeemed_at'         => array( 'type' => 'string' ),
						'redeemed_by_user_id' => array( 'type' => 'integer' ),
						'name'                => array(
							'type'        => 'string',
							'description' => __( 'Name on the pass, when redeemed by code or vendor barcode.', 'extrachill-events' ),
						),
						'code'                => array(
							'type'        => 'string',
							'description' => __( 'The redeemed pass code, when redeemed by code or vendor barcode.', 'extrachill-events' ),
						),
						'redeemed_time'       => array(
							'type'        => 'string',
							'description' => __( 'Check-in time in the site time zone and time format.', 'extrachill-events' ),
						),
						'undone'              => array(
							'type'        => 'boolean',
							'description' => __( 'With undo: whether this call removed the check-in. False when the pass was not checked in.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'already_redeemed' ),
				),
				'execute_callback'    => array( $this, 'redeem_event_pass' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Idempotent: redeeming an already-redeemed pass returns its existing redemption record rather than erroring. With undo, the check-in is removed and the pass counts as not in; undoing a pass that is not checked in returns undone false.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/guest-rsvp-event',
			array(
				'label'               => __( 'Guest RSVP To Event', 'extrachill-events' ),
				'description'         => __( 'RSVP a logged-out guest to a perk-enabled event by email. Resolves or creates a claimable account, marks Going, and emails the pass with a set-password link when the account is unclaimed.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'email'    => array(
							'type'        => 'string',
							'description' => __( 'Guest email address.', 'extrachill-events' ),
						),
						'referrer' => array(
							'type'        => 'string',
							'description' => __( 'Optional external referrer URL for attribution.', 'extrachill-events' ),
						),
						'utm'      => array(
							'type'        => 'object',
							'description' => __( 'Optional UTM parameters for attribution.', 'extrachill-events' ),
						),
						'password' => array(
							'type'        => 'string',
							'description' => __( 'Guest list password, required when the event has one.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'email' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => array( 'type' => 'string' ),
					),
					'required'   => array( 'status' ),
				),
				'execute_callback'    => array( $this, 'guest_rsvp_event' ),
				// Public write boundary (Turnstile) is the dedicated extrachill-api
				// route; this ability is hidden from the generic REST runner.
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Never returns the pass code, user ID, or whether the email already had an account. The pass and any set-password link are delivered only by email.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/issue-guest-list-pass',
			array(
				'label'               => __( 'Issue Guest List Pass', 'extrachill-events' ),
				'description'         => __( 'Issue a guest list pass for the guest list password alone, with no account. Optionally emails a copy. Used by the event\'s /guest-list page.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'password' => array(
							'type'        => 'string',
							'description' => __( 'Guest list password.', 'extrachill-events' ),
						),
						'name'     => array(
							'type'        => 'string',
							'description' => __( 'Guest name, shown to the door at check-in.', 'extrachill-events' ),
						),
						'email'    => array(
							'type'        => 'string',
							'description' => __( 'Optional address to email a copy of the pass to.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'password', 'name' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'code'       => array( 'type' => 'string' ),
						'name'       => array( 'type' => 'string' ),
						'qr_url'     => array( 'type' => 'string' ),
						'perk_text'  => array( 'type' => 'string' ),
						'emailed'    => array( 'type' => 'boolean' ),
						'spots_left' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'execute_callback'    => array( $this, 'issue_guest_list_pass' ),
				// Public by design: the guest list password is the gate, checked
				// inside. The only public write boundary is extrachill-api's
				// guest-list-pass route (Turnstile + shared rate limit).
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'Each call issues a new pass and uses a spot. Wrong passwords return invalid_password; a full list returns guest_list_full.', 'extrachill-events' ),
					),
				),
			)
		);
		wp_register_ability(
			'extrachill/import-eventbrite-attendees',
			array(
				'label'               => __( 'Import Eventbrite Attendees', 'extrachill-events' ),
				'description'         => __( 'Host-only CSV import. Default door_list adds names without email. Explicit venue_list sends venue double opt-in confirmations only to organizer-consenting, non-unsubscribed rows; no subscription until confirmation.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'csv'      => array(
							'type'        => 'string',
							'description' => __( 'Contents of the Eventbrite attendee report CSV.', 'extrachill-events' ),
						),
						'mode'     => array(
							'type'    => 'string',
							'enum'    => array( 'door_list', 'venue_list' ),
							'default' => 'door_list',
						),
					),
					'required'   => array( 'event_id', 'csv' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'added'                => array( 'type' => 'integer' ),
						'already_listed'       => array( 'type' => 'integer' ),
						'skipped'              => array( 'type' => 'integer' ),
						'imported'             => array( 'type' => 'integer' ),
						'skipped_no_consent'   => array( 'type' => 'integer' ),
						'skipped_unsubscribed' => array( 'type' => 'integer' ),
						'already_subscribed'   => array( 'type' => 'integer' ),
						'skipped_duplicate'    => array( 'type' => 'integer' ),
						'failed'               => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'import_eventbrite_attendees' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
		wp_register_ability(
			'extrachill/import-ticket-spreadsheet',
			array(
				'label'               => __( 'Import Ticket Spreadsheet', 'extrachill-events' ),
				'description'         => __( 'Host-only CSV import of another ticket vendor\'s buyer spreadsheet (Eventbrite, Wholly Ticket, or any export with a name column). Default door_list adds one account-less pass per ticket, labeled with the vendor; quantities above 1 become grouped "+N" companion passes. Re-imports only add new tickets. No email is sent and no email or phone number is stored. If the name column is not detected, the error lists the columns; pass name_column to choose one. venue_list sends venue double opt-in confirmations only to organizer-consenting, non-unsubscribed rows.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id'    => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'csv'         => array(
							'type'        => 'string',
							'description' => __( 'Contents of the buyer spreadsheet, saved as CSV.', 'extrachill-events' ),
						),
						'vendor'      => array(
							'type'        => 'string',
							'enum'        => array( 'eventbrite', 'wholly_ticket', 'spreadsheet' ),
							'default'     => 'spreadsheet',
							'description' => __( 'Where the spreadsheet came from; sets the door list source label.', 'extrachill-events' ),
						),
						'name_column' => array(
							'type'        => 'string',
							'description' => __( 'Header of the column holding buyer names, when it is not detected automatically.', 'extrachill-events' ),
						),
						'mode'        => array(
							'type'    => 'string',
							'enum'    => array( 'door_list', 'venue_list' ),
							'default' => 'door_list',
						),
					),
					'required'   => array( 'event_id', 'csv' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'added'                => array( 'type' => 'integer' ),
						'already_listed'       => array( 'type' => 'integer' ),
						'skipped'              => array( 'type' => 'integer' ),
						'imported'             => array( 'type' => 'integer' ),
						'skipped_no_consent'   => array( 'type' => 'integer' ),
						'skipped_unsubscribed' => array( 'type' => 'integer' ),
						'already_subscribed'   => array( 'type' => 'integer' ),
						'skipped_duplicate'    => array( 'type' => 'integer' ),
						'failed'               => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'import_ticket_spreadsheet' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
		wp_register_ability(
			'extrachill/add-guest-list-name',
			array(
				'label'               => __( 'Add Guest List Name', 'extrachill-events' ),
				'description'         => __( 'Host-only: put a guest on the event guest list by name, with no password. Issues an account-less pass that counts against the guest list spots and shows on the door list. Optionally emails the pass.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id'  => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'name'      => array(
							'type'        => 'string',
							'description' => __( 'Guest name, shown to the door at check-in. Either pass plus_ones, or include a plus-one in the name ("Jake +1"); each name is one spot.', 'extrachill-events' ),
						),
						'email'     => array(
							'type'        => 'string',
							'description' => __( 'Optional address to email the pass to.', 'extrachill-events' ),
						),
						'plus_ones' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'maximum'     => defined( 'EXTRACHILL_EVENTS_PLUS_ONES_CEILING' ) ? EXTRACHILL_EVENTS_PLUS_ONES_CEILING : 25,
							'default'     => 0,
							'description' => __( 'Plus-ones coming with this guest. Each adds a companion pass named "<name> +1", "<name> +2", ... grouped under the guest at the door, and uses a spot. Capped by the venue (default 10).', 'extrachill-events' ),
						),
						'walk_up'   => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Door walk-up (extrachill#2392, #2408): add the name and check them in at once, recorded as "Walk-up, added by <name>". Owners and managers only; door staff get a 403. Skips the guest list switch and the spot cap; email and plus_ones are ignored.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'name' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'code'        => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'pass_url'    => array( 'type' => 'string' ),
						'qr_url'      => array( 'type' => 'string' ),
						'emailed'     => array( 'type' => 'boolean' ),
						'spots_left'  => array( 'type' => array( 'integer', 'null' ) ),
						'walk_up'     => array( 'type' => 'boolean' ),
						'checked_in'  => array( 'type' => 'boolean' ),
						'redeemed_at' => array( 'type' => 'string' ),
						'plus_ones'   => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'code'     => array( 'type' => 'string' ),
									'name'     => array( 'type' => 'string' ),
									'pass_url' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'add_guest_list_name' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'Each call adds a new guest and uses a spot, plus one spot per plus-one; a party the list cannot hold is refused whole. Works in every guest list mode (host_list, password, going); needs the perk turned on, otherwise returns guest_list_unavailable. A full list returns guest_list_full.', 'extrachill-events' ),
					),
				),
			)
		);
		wp_register_ability(
			'extrachill/add-guest-list-names',
			array(
				'label'               => __( 'Add Guest List Names', 'extrachill-events' ),
				'description'         => __( 'Host-only: put many guests on the event guest list at once from pasted text or a CSV/TXT file, one name per line. Blank lines are skipped, and names already on the list or repeated in the batch are added once. Each name gets an account-less pass, the same as a single add.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'names'    => array(
							'type'        => 'string',
							'description' => __( 'Names, one per line.', 'extrachill-events' ),
						),
						'format'   => array(
							'type'        => 'string',
							'enum'        => array( 'text', 'csv' ),
							'default'     => 'text',
							'description' => __( 'text: each whole line is a name. csv: the first cell of each line is the name, and a "Name" header row is skipped.', 'extrachill-events' ),
						),
						'list'     => array(
							'type'        => 'string',
							'default'     => '',
							'maxLength'   => 60,
							'description' => __( 'Named door list to put the names on, e.g. "WholyTickets" for another ticketing app\'s buyers. The host screen shows each named list in its own section. Leave empty (or "Guest list") for the event guest list.', 'extrachill-events' ),
						),
						'source'   => array(
							'type'        => 'string',
							'enum'        => array( '', 'photo' ),
							'default'     => '',
							'description' => __( 'photo: the names were read from a photo of a list and checked by the host, so the door shows "Photo import" as their source. Empty for typed or uploaded names.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'names' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'added'          => array( 'type' => 'integer' ),
						'already_listed' => array( 'type' => 'integer' ),
						'not_added'      => array( 'type' => 'integer' ),
						'names'          => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'list'           => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'add_guest_list_names' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Re-sending the same list adds nothing new. Once the list is full, the remaining names are counted in not_added.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/remove-guest-list-name',
			array(
				'label'               => __( 'Remove Guest List Name', 'extrachill-events' ),
				'description'         => __( 'Host-only: take a guest off the event guest list by pass code. Frees the spot. A guest who already checked in stays checked in.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'code'     => array(
							'type'        => 'string',
							'description' => __( 'Guest list pass code.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'code' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'removed'    => array( 'type' => 'boolean' ),
						'spots_left' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'execute_callback'    => array( $this, 'remove_guest_list_name' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => true,
						'instructions' => __( 'Only active or pending guest list passes without an account or ticket order can be removed. For paid tickets, use the refund flow in Ticket sales.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/rename-guest-list-passes',
			array(
				'label'               => __( 'Rename Guest List Passes', 'extrachill-events' ),
				'description'         => __( 'Host-only: name the rest of a multi-ticket name ("Mike +1", or one ticket order) so each person can check in on their own. Renames passes that have not checked in yet, by code.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => __( 'Event post ID.', 'extrachill-events' ),
						),
						'names'    => array(
							'type'        => 'array',
							'description' => __( 'Passes to rename: each a pass code and the new name.', 'extrachill-events' ),
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'code' => array( 'type' => 'string' ),
									'name' => array( 'type' => 'string' ),
								),
								'required'   => array( 'code', 'name' ),
							),
						),
					),
					'required'   => array( 'event_id', 'names' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'renamed' => array( 'type' => 'integer' ),
						'skipped' => array( 'type' => 'integer' ),
						'names'   => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'rename_guest_list_passes' ),
				'permission_callback' => array( $this, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Only active, account-less passes on this event are renamed. Checked-in, removed, account, or unknown codes and blank names are counted in skipped. The pass code and its spot stay the same.', 'extrachill-events' ),
					),
				),
			)
		);
	}

	/**
	 * Host imports an Eventbrite attendee report onto the door list.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function import_eventbrite_attendees( array $input ) {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/eventbrite-attendee-import.php';
		return extrachill_events_import_eventbrite_attendees(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['csv'] ?? '' ),
			get_current_user_id(),
			(string) ( $input['mode'] ?? 'door_list' )
		);
	}

	/**
	 * Host imports a ticket vendor's buyer spreadsheet onto the door list.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function import_ticket_spreadsheet( array $input ) {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/eventbrite-attendee-import.php';
		return extrachill_events_import_ticket_spreadsheet(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['csv'] ?? '' ),
			get_current_user_id(),
			(string) ( $input['vendor'] ?? 'spreadsheet' ),
			(string) ( $input['mode'] ?? 'door_list' ),
			(string) ( $input['name_column'] ?? '' )
		);
	}

	/**
	 * Host adds a guest by name.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function add_guest_list_name( array $input ) {
		if ( ! empty( $input['walk_up'] ) ) {
			return extrachill_events_add_door_walk_up(
				(int) ( $input['event_id'] ?? 0 ),
				(string) ( $input['name'] ?? '' ),
				get_current_user_id()
			);
		}

		return extrachill_events_add_guest_list_name_with_plus_ones(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['name'] ?? '' ),
			(int) ( $input['plus_ones'] ?? 0 ),
			(string) ( $input['email'] ?? '' ),
			get_current_user_id()
		);
	}

	/**
	 * Host adds many guests from pasted or uploaded text.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function add_guest_list_names( array $input ) {
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-bulk-add.php';
		return extrachill_events_add_guest_list_names(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['names'] ?? '' ),
			(string) ( $input['format'] ?? 'text' ),
			get_current_user_id(),
			(string) ( $input['list'] ?? '' ),
			'photo' === ( $input['source'] ?? '' ) ? 'photo' : ''
		);
	}

	/**
	 * Host removes a guest by pass code.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function remove_guest_list_name( array $input ) {
		return extrachill_events_remove_guest_list_name(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['code'] ?? '' )
		);
	}

	/**
	 * Name the rest of a multi-ticket name (extrachill#2178).
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function rename_guest_list_passes( array $input ) {
		return extrachill_events_rename_guest_list_passes(
			(int) ( $input['event_id'] ?? 0 ),
			is_array( $input['names'] ?? null ) ? $input['names'] : array()
		);
	}

	/**
	 * Issue an account-less guest list pass.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function issue_guest_list_pass( array $input ) {
		return extrachill_events_issue_guest_list_pass(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['password'] ?? '' ),
			(string) ( $input['name'] ?? '' ),
			(string) ( $input['email'] ?? '' )
		);
	}

	/**
	 * RSVP a guest by email. Response is deliberately opaque.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function guest_rsvp_event( array $input ) {
		return extrachill_events_guest_rsvp(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['email'] ?? '' ),
			array(
				'referrer' => (string) ( $input['referrer'] ?? '' ),
				'utm'      => is_array( $input['utm'] ?? null ) ? $input['utm'] : array(),
			),
			(string) ( $input['password'] ?? '' )
		);
	}

	/**
	 * Authorize door-list read/redeem: the event's host, or a network admin.
	 *
	 * @param array $input Ability input.
	 * @return bool|\WP_Error
	 */
	public function can_manage_door_list( array $input ) {
		$event_id = (int) ( $input['event_id'] ?? 0 );
		$post     = get_post( $event_id );
		if ( ! $post || 'data_machine_events' !== $post->post_type ) {
			return new \WP_Error( 'event_not_found', __( 'The event could not be found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		// Non-enumerating denial: an unauthorized caller learns nothing
		// beyond "forbidden," never whether the event has an attendee list,
		// a perk, or any attendees at all.
		return extrachill_events_user_can_manage_event( get_current_user_id(), $event_id )
			? true
			: new \WP_Error( 'event_door_list_forbidden', __( 'You are not authorized to manage this event\'s door list.', 'extrachill-events' ), array( 'status' => 403 ) );
	}

	/**
	 * Authorize the venue Door tab: the venue's active team, or an admin.
	 *
	 * Routed through the existing venue membership check
	 * (extrachill_events_user_can_manage_owner_list() ->
	 * VenueMembershipRepository::get_active()), the same one that lets a
	 * venue team run a show's door, so a deactivated member is denied here
	 * once the per-member on/off switch (extrachill#2173) lands there.
	 *
	 * @param array $input Ability input.
	 * @return bool|\WP_Error
	 */
	public function can_work_venue_door( array $input ) {
		$venue_id = (int) ( $input['venue_id'] ?? 0 );
		$term     = $venue_id > 0 ? get_term( $venue_id, 'venue' ) : null;
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'venue_not_found', __( 'That venue could not be found.', 'extrachill-events' ), array( 'status' => 404 ) );
		}

		if ( ! function_exists( 'extrachill_events_user_can_manage_owner_list' ) ) {
			require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/owner-guest-list.php';
		}

		return extrachill_events_user_can_manage_owner_list( get_current_user_id(), RsvpPassesTable::OWNER_VENUE, $venue_id )
			? true
			: new \WP_Error( 'venue_door_forbidden', __( 'Only this venue\'s team can see its door list.', 'extrachill-events' ), array( 'status' => 403 ) );
	}

	/**
	 * The venue's shows for the Door tab (extrachill#2174).
	 *
	 * @param array $input Validated ability input.
	 * @return array
	 */
	public function list_venue_door_shows( array $input ): array {
		if ( ! function_exists( 'extrachill_events_list_venue_door_shows' ) ) {
			require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/venue-door-shows.php';
		}

		return extrachill_events_list_venue_door_shows( (int) $input['venue_id'] );
	}

	/**
	 * Get the current user's pass for an event. Read-only; never issues.
	 *
	 * @param array $input Validated ability input.
	 * @return array
	 */
	public function get_my_event_pass( array $input ): array {
		$event_id = (int) $input['event_id'];
		$user_id  = get_current_user_id();

		$pass = RsvpPassesTable::find_for_user_event( $event_id, $user_id );
		if ( ! $pass || RsvpPassesTable::STATUS_ACTIVE !== $pass['status'] ) {
			return array( 'issued' => false );
		}

		return array(
			'issued'    => true,
			'code'      => (string) $pass['code'],
			'perk_text' => function_exists( 'extrachill_events_get_perk_text' ) ? extrachill_events_get_perk_text( $event_id ) : '',
			'status'    => (string) $pass['status'],
		);
	}

	/**
	 * Return exactly the check-in rows used by the web door screen.
	 *
	 * @param array $input Validated ability input.
	 * @return array
	 */
	public function get_event_door_list( array $input ): array {
		$door_list = extrachill_events_get_door_list_rows( (int) $input['event_id'] );
		$rows      = extrachill_events_guest_list_door_rows( $door_list['door_rows'] );

		return array(
			'rows'       => $rows,
			'total'      => count( $rows ),
			'checked_in' => count( array_filter( $rows, static fn( array $row ): bool => $row['checked_in'] ) ),
		);
	}

	/**
	 * List every attendee of an event (including private) with pass state.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function list_event_door_attendees( array $input ) {
		$event_id = (int) $input['event_id'];

		if ( ! function_exists( 'ec_users_get_event_attendees_full' ) ) {
			return new \WP_Error( 'door_list_unavailable', __( 'The attendee list is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
		}

		$attendees = ec_users_get_event_attendees_full( $event_id );
		$passes    = RsvpPassesTable::list_for_event( $event_id );

		$rows = array();
		foreach ( $attendees as $attendee ) {
			$user_id = (int) $attendee['user_id'];
			$pass    = $passes[ $user_id ] ?? null;
			$rows[]  = array(
				'user_id'      => $user_id,
				'display_name' => (string) $attendee['display_name'],
				// ec_users_get_event_attendees_full() always returns marked_at
				// (non-nullable) — no ?? fallback needed here.
				'marked_at'    => (string) $attendee['marked_at'],
				'pass_status'  => $pass ? (string) $pass['status'] : '',
				'redeemed_at'  => $pass && ! empty( $pass['redeemed_at'] ) ? (string) $pass['redeemed_at'] : '',
			);
		}

		return array(
			'perk_enabled' => function_exists( 'extrachill_events_perk_enabled' ) ? extrachill_events_perk_enabled( $event_id ) : false,
			'perk_text'    => function_exists( 'extrachill_events_get_perk_text' ) ? extrachill_events_get_perk_text( $event_id ) : '',
			'attendees'    => $rows,
		);
	}

	/**
	 * Redeem an attendee's pass.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function redeem_event_pass( array $input ) {
		$event_id = (int) $input['event_id'];
		$code     = trim( (string) ( $input['code'] ?? '' ) );

		if ( ! empty( $input['undo'] ) ) {
			return self::undo_check_in( $event_id, $code, (int) ( $input['user_id'] ?? 0 ) );
		}

		if ( '' !== $code ) {
			// One code namespace: a venue's or promoter's standing list pass
			// (extrachill#1130) checks in once per show; any other pass
			// redeems at its own event.
			//
			// A camera reads a QR as its whole payload (our verify URL, a
			// vendor ticket URL, `TICKET:123`), so each candidate code the
			// scan may stand for is tried in order (extrachill#2360); the
			// first match wins.
			$pass     = null;
			$fallback = null;
			foreach ( RsvpPassesTable::scan_code_candidates( $code ) as $candidate ) {
				$by_code = RsvpPassesTable::find_by_code( strtoupper( $candidate ) );
				if ( $by_code && RsvpPassesTable::is_owner_pass( $by_code ) && function_exists( 'extrachill_events_owner_list_check_in' ) ) {
					return extrachill_events_owner_list_check_in( $event_id, $by_code, get_current_user_id() );
				}
				if ( $by_code && (int) ( $by_code['event_id'] ?? $event_id ) === $event_id ) {
					$pass = $by_code;
					break;
				}

				// Not one of this show's pass codes: a scanned Eventbrite or
				// Wholly Ticket barcode an imported buyer carries
				// (extrachill#2355), looked up on this event only.
				$pass = RsvpPassesTable::find_by_vendor_barcode( $event_id, $candidate );
				if ( $pass ) {
					break;
				}
				$fallback = $fallback ?? $by_code;
			}

			// No match on any candidate keeps the pass code's own
			// rsvp_pass_not_found (another show's pass never redeems here).
			$pass = $pass ?? $fallback;

			$result = RsvpPassesTable::redeem_for_event( $pass, $event_id, get_current_user_id() );
			if ( is_array( $result ) ) {
				$result += array(
					'name'          => (string) ( $pass['guest_name'] ?? '' ),
					'code'          => (string) ( $pass['code'] ?? '' ),
					'redeemed_time' => self::door_time( (string) ( $result['redeemed_at'] ?? '' ) ),
				);
			}
			return $result;
		}

		$user_id = (int) ( $input['user_id'] ?? 0 );
		if ( $user_id <= 0 ) {
			return new \WP_Error( 'rsvp_pass_not_found', __( 'Give a user_id or a pass code.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$result = RsvpPassesTable::redeem( $event_id, $user_id, get_current_user_id() );
		if ( is_array( $result ) ) {
			// The door's ALREADY IN line reads the time (extrachill#2387).
			$result += array( 'redeemed_time' => self::door_time( (string) ( $result['redeemed_at'] ?? '' ) ) );
		}
		return $result;
	}

	/**
	 * Undo one check-in at this event (extrachill#2391): a mis-tapped name
	 * goes back to not in, and the door counts drop by one. The caller
	 * already passed can_manage_door_list(); who may undo which check-in is
	 * extrachill_events_user_can_undo_check_in().
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $code     Exact pass code, or ''.
	 * @param int    $user_id  Attendee user ID when no code.
	 * @return array|\WP_Error `{ already_redeemed: false, undone, name, code }`.
	 */
	private static function undo_check_in( int $event_id, string $code, int $user_id ) {
		$not_found = new \WP_Error( 'rsvp_pass_not_found', __( 'No pass found for this code.', 'extrachill-events' ), array( 'status' => 404 ) );
		$pass      = '' !== $code ? RsvpPassesTable::find_by_code( strtoupper( $code ) ) : ( $user_id > 0 ? RsvpPassesTable::find_for_user_event( $event_id, $user_id ) : null );
		if ( ! $pass ) {
			return $not_found;
		}

		$owner_pass = RsvpPassesTable::is_owner_pass( $pass );
		if ( $owner_pass ) {
			$checkin       = RsvpPassesTable::find_checkin( (int) $pass['id'], $event_id );
			$checked_in_at = $checkin ? (string) $checkin['checked_in_at'] : '';
			$checked_in_by = $checkin ? (int) ( $checkin['checked_in_by_user_id'] ?? 0 ) : 0;
		} elseif ( (int) ( $pass['event_id'] ?? 0 ) !== $event_id ) {
			return $not_found;
		} else {
			$checkin       = RsvpPassesTable::STATUS_REDEEMED === (string) $pass['status'];
			$checked_in_at = (string) ( $pass['redeemed_at'] ?? '' );
			$checked_in_by = (int) ( $pass['redeemed_by_user_id'] ?? 0 );
		}

		$result = array(
			'already_redeemed' => false,
			'undone'           => false,
			'name'             => (string) ( $pass['guest_name'] ?? '' ),
			'code'             => (string) ( $pass['code'] ?? '' ),
		);
		if ( ! $checkin ) {
			return $result;
		}

		if ( ! function_exists( 'extrachill_events_user_can_undo_check_in' ) || ! extrachill_events_user_can_undo_check_in( get_current_user_id(), $event_id, $checked_in_at, $checked_in_by ) ) {
			return new \WP_Error( 'check_in_undo_forbidden', __( 'Only a manager can undo this check-in now.', 'extrachill-events' ), array( 'status' => 403 ) );
		}

		$result['undone'] = $owner_pass
			? RsvpPassesTable::undo_check_in( (int) $pass['id'], $event_id )
			: RsvpPassesTable::undo_redeem( $pass );
		if ( $result['undone'] && function_exists( 'extrachill_cache_purge_post' ) ) {
			extrachill_cache_purge_post( $event_id );
		}

		return $result;
	}

	/**
	 * A check-in time as the door reads it ("9:41 pm"), in the site's time
	 * zone and time format.
	 *
	 * @param string $redeemed_at MySQL UTC datetime.
	 * @return string '' when there is no time.
	 */
	private static function door_time( string $redeemed_at ): string {
		if ( '' === $redeemed_at || ! function_exists( 'mysql2date' ) || ! function_exists( 'get_date_from_gmt' ) ) {
			return '';
		}

		$format = (string) get_option( 'time_format' );
		return (string) mysql2date( '' !== $format ? $format : 'g:i a', get_date_from_gmt( $redeemed_at ) );
	}
}
