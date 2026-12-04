<?php
/**
 * Guest List Party Abilities (extrachill#1128)
 *
 * A venue or promoter host invites a band or artist management to fill
 * guest list spots for one event; the party adds names through a private
 * link. Behavior lives in inc/core/guest-list-parties.php. Host abilities
 * reuse RsvpPassAbilities' door-list authority
 * (extrachill_events_user_can_manage_event()); party abilities are gated by
 * the invite token alone and are hidden from the generic REST runner: the
 * only public write surface is the token-gated invite page.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GuestListPartyAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	/**
	 * Shared input property: event post ID.
	 *
	 * @return array
	 */
	private static function event_id_property(): array {
		return array(
			'type'        => 'integer',
			'description' => __( 'Event post ID.', 'extrachill-events' ),
		);
	}

	/**
	 * Shared input property: party ID.
	 *
	 * @return array
	 */
	private static function party_id_property(): array {
		return array(
			'type'        => 'integer',
			'description' => __( 'Invited party ID, from extrachill/list-guest-list-parties.', 'extrachill-events' ),
		);
	}

	/**
	 * Shared input property: raw invite token.
	 *
	 * @return array
	 */
	private static function token_property(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Invite token from the party\'s private link.', 'extrachill-events' ),
		);
	}

	/**
	 * Output schema of one party summary.
	 *
	 * @return array
	 */
	private static function party_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'party_id'         => array( 'type' => 'integer' ),
				'name'             => array( 'type' => 'string' ),
				'email'            => array( 'type' => 'string' ),
				'status'           => array( 'type' => 'string' ),
				'allotment'        => array( 'type' => array( 'integer', 'null' ) ),
				'set_allotment'    => array( 'type' => array( 'integer', 'null' ) ),
				'member_count'     => array( 'type' => array( 'integer', 'null' ) ),
				'spots_per_member' => array( 'type' => array( 'integer', 'null' ) ),
				'used'             => array( 'type' => 'integer' ),
				'spots_left'       => array( 'type' => array( 'integer', 'null' ) ),
				'created_at'       => array( 'type' => 'string' ),
				'origin'           => array( 'type' => 'string' ),
				'requested_spots'  => array( 'type' => array( 'integer', 'null' ) ),
				'request_note'     => array( 'type' => 'string' ),
				'pending_names'    => array( 'type' => 'integer' ),
			),
		);
	}

	/**
	 * Shared input properties: per-member spot limits (extrachill#2177).
	 *
	 * @return array
	 */
	private static function per_member_properties(): array {
		return array(
			'member_count'     => array(
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
				'description' => __( 'Optional number of band members. With spots_per_member, the band gets members x spots per member, unless an explicit allotment is set. Null clears it.', 'extrachill-events' ),
			),
			'spots_per_member' => array(
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
				'description' => __( 'Optional spots each band member gets, e.g. 2. Null clears it.', 'extrachill-events' ),
			),
		);
	}

	/**
	 * Shared input property: which request on a party is being decided.
	 *
	 * @return array
	 */
	private static function kind_property(): array {
		return array(
			'type'        => 'string',
			'enum'        => array( '', 'party', 'spots', 'list' ),
			'description' => __( 'party = an uninvited band asking to be on the list; spots = an invited band asking for more spots; list = names a band submitted for approval. Omit when the party has only one request waiting.', 'extrachill-events' ),
		);
	}

	public function register(): void {
		if ( ! class_exists( RsvpPassAbilities::class, false ) ) {
			require_once __DIR__ . '/RsvpPassAbilities.php';
		}
		// Same host authority as the door list; the constructor only hooks once.
		$host = new RsvpPassAbilities();

		wp_register_ability(
			'extrachill/create-guest-list-party',
			array(
				'label'               => __( 'Invite Band To Guest List', 'extrachill-events' ),
				'description'         => __( 'Host-only: invite a band or artist management to fill guest list spots for an event. Emails them a private link where they add guest names with no password or account.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id'  => self::event_id_property(),
						'name'      => array(
							'type'        => 'string',
							'description' => __( 'Band or management name, shown on the door list next to each guest they add.', 'extrachill-events' ),
						),
						'email'     => array(
							'type'        => 'string',
							'description' => __( 'Where to send the private invite link.', 'extrachill-events' ),
						),
						'allotment' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Spots for this party; overrides members x spots per member. Required when the event has allotments on (unless member_count and spots_per_member are given); stored but unused while they are off.', 'extrachill-events' ),
						),
					) + self::per_member_properties(),
					'required'   => array( 'event_id', 'name', 'email' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'party_id'         => array( 'type' => 'integer' ),
						'name'             => array( 'type' => 'string' ),
						'email'            => array( 'type' => 'string' ),
						'allotment'        => array( 'type' => array( 'integer', 'null' ) ),
						'member_count'     => array( 'type' => array( 'integer', 'null' ) ),
						'spots_per_member' => array( 'type' => array( 'integer', 'null' ) ),
						'invite_url'       => array( 'type' => 'string' ),
						'emailed'          => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( $this, 'create_party' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'The invite_url carries the only copy of the token; it is never retrievable again. Needs the guest list turned on (perk enabled with a password).', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/list-guest-list-parties',
			array(
				'label'               => __( 'List Guest List Parties', 'extrachill-events' ),
				'description'         => __( 'Host-only: list the bands and management invited to an event\'s guest list, with spots used and allotted.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => self::event_id_property(),
					),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'allotments_enabled' => array( 'type' => 'boolean' ),
						'parties'            => array(
							'type'  => 'array',
							'items' => self::party_schema(),
						),
					),
				),
				'execute_callback'    => array( $this, 'list_parties' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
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
			'extrachill/revoke-guest-list-party',
			array(
				'label'               => __( 'Revoke Guest List Party Invite', 'extrachill-events' ),
				'description'         => __( 'Host-only: revoke a band or management invite. Their link stops working; guests they already added stay on the list and can be removed one by one.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => self::event_id_property(),
						'party_id' => self::party_id_property(),
					),
					'required'   => array( 'event_id', 'party_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'revoked'     => array( 'type' => 'boolean' ),
						'kept_guests' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'revoke_party' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => true,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/set-guest-list-party-allotment',
			array(
				'label'               => __( 'Set Guest List Party Allotment', 'extrachill-events' ),
				'description'         => __( 'Host-only: set how many guest list spots an invited band or management gets: a flat allotment, or members x spots per member. Applies while the event has allotments on.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id'  => self::event_id_property(),
						'party_id'  => self::party_id_property(),
						'allotment' => array(
							'type'        => array( 'integer', 'null' ),
							'minimum'     => 0,
							'description' => __( 'Spots for this party; overrides members x spots per member. Null clears it so the per-member math applies. Omit to leave it unchanged.', 'extrachill-events' ),
						),
					) + self::per_member_properties(),
					'required'   => array( 'event_id', 'party_id' ),
				),
				'output_schema'       => self::party_schema(),
				'execute_callback'    => array( $this, 'set_allotment' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => true,
						'destructive'  => false,
						'instructions' => __( 'Only the fields given change. Lowering an allotment below the names already added stops new adds; it never removes anyone.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/party-add-guest-list-name',
			array(
				'label'               => __( 'Invited Party Adds Guest List Name', 'extrachill-events' ),
				'description'         => __( 'An invited band or management adds a guest by name through its invite token. No account. Counts against the event\'s spots and, when allotments are on, the party\'s allotment.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'token' => self::token_property(),
						'name'  => array(
							'type'        => 'string',
							'description' => __( 'Guest name, shown to the door with the party name.', 'extrachill-events' ),
						),
						'email' => array(
							'type'        => 'string',
							'description' => __( 'Optional address to email the pass to.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'token', 'name' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'code'             => array( 'type' => 'string' ),
						'name'             => array( 'type' => 'string' ),
						'pass_url'         => array( 'type' => 'string' ),
						'qr_url'           => array( 'type' => 'string' ),
						'emailed'          => array( 'type' => 'boolean' ),
						'spots_left'       => array( 'type' => array( 'integer', 'null' ) ),
						'party_spots_left' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'execute_callback'    => array( $this, 'party_add_name' ),
				// Public by design: the 256-bit invite token is the gate, checked inside.
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'Unknown tokens return invalid_invite; revoked ones invite_revoked. A used-up allotment returns party_allotment_full; a full event guest_list_full.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/party-remove-guest-list-name',
			array(
				'label'               => __( 'Invited Party Removes Guest List Name', 'extrachill-events' ),
				'description'         => __( 'An invited band or management takes one of its own guests off the list by pass code, through its invite token. Frees the spot.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'token' => self::token_property(),
						'code'  => array(
							'type'        => 'string',
							'description' => __( 'Pass code of a guest this party added.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'token', 'code' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'removed' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( $this, 'party_remove_name' ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => true,
					),
				),
			)
		);

		$this->register_requests( $host );
	}

	/**
	 * Register the request abilities (extrachill#1129).
	 *
	 * @param RsvpPassAbilities $host Host authority.
	 */
	private function register_requests( RsvpPassAbilities $host ): void {
		wp_register_ability(
			'extrachill/party-request-more-spots',
			array(
				'label'               => __( 'Invited Party Requests More Spots', 'extrachill-events' ),
				'description'         => __( 'An invited band or management asks the venue for more guest list spots, through its invite token. Only while the event has allotments on. A host approves or denies it.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'token' => self::token_property(),
						'spots' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Extra spots asked for.', 'extrachill-events' ),
						),
						'note'  => array(
							'type'        => 'string',
							'description' => __( 'Optional note to the venue.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'token', 'spots' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'requested_spots' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'party_request_more_spots' ),
				// Public by design: the 256-bit invite token is the gate, checked inside.
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/party-submit-guest-list',
			array(
				'label'               => __( 'Invited Party Submits Guest List', 'extrachill-events' ),
				'description'         => __( 'An invited band or management sends a list of names for the venue to approve, through its invite token. The names are held pending: they take no spot and do not scan at the door until a host approves the list.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'token' => self::token_property(),
						'names' => array(
							'type'        => array( 'array', 'string' ),
							'items'       => array( 'type' => 'string' ),
							'description' => __( 'Guest names: an array, or one name per line.', 'extrachill-events' ),
						),
					),
					'required'   => array( 'token', 'names' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'submitted' => array( 'type' => 'integer' ),
						'pending'   => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'party_submit_list' ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/request-guest-list-party',
			array(
				'label'               => __( 'Request Guest List Spots', 'extrachill-events' ),
				'description'         => __( 'A band or manager asks for guest list spots on a show they were not invited to. Creates a pending request with no working link; nothing works at the door until the venue accepts it. Rate limited per IP and email.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id'  => self::event_id_property(),
						'name'      => array(
							'type'        => 'string',
							'description' => __( 'Band or management name.', 'extrachill-events' ),
						),
						'email'     => array(
							'type'        => 'string',
							'description' => __( 'Where the venue replies.', 'extrachill-events' ),
						),
						'spots'     => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Spots asked for (raised to the number of names given).', 'extrachill-events' ),
						),
						'names'     => array(
							'type'        => array( 'array', 'string' ),
							'items'       => array( 'type' => 'string' ),
							'description' => __( 'Optional guest names: an array, or one name per line.', 'extrachill-events' ),
						),
						'note'      => array(
							'type'        => 'string',
							'description' => __( 'Optional note to the venue.', 'extrachill-events' ),
						),
						'client_ip' => array(
							'type'        => 'string',
							'description' => __( 'Requester IP for the rate limit (set by the form handler).', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'name', 'email' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'requested'       => array( 'type' => 'boolean' ),
						'party_id'        => array( 'type' => 'integer' ),
						'requested_spots' => array( 'type' => 'integer' ),
						'names'           => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'request_party' ),
				// Public by design: the request is inert until a host accepts it.
				'permission_callback' => '__return_true',
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => false,
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/list-guest-list-requests',
			array(
				'label'               => __( 'List Guest List Requests', 'extrachill-events' ),
				'description'         => __( 'Host-only: list what is waiting for the venue on an event: uninvited bands asking to be on the list, invited bands asking for more spots, and submitted lists of names.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => self::event_id_property(),
					),
					'required'   => array( 'event_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'allotments_enabled' => array( 'type' => 'boolean' ),
						'requests'           => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'party_id'        => array( 'type' => 'integer' ),
									'kind'            => array( 'type' => 'string' ),
									'name'            => array( 'type' => 'string' ),
									'email'           => array( 'type' => 'string' ),
									'origin'          => array( 'type' => 'string' ),
									'requested_spots' => array( 'type' => array( 'integer', 'null' ) ),
									'note'            => array( 'type' => 'string' ),
									'names'           => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'allotment'       => array( 'type' => array( 'integer', 'null' ) ),
									'used'            => array( 'type' => 'integer' ),
									'requested_at'    => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'list_requests' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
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
			'extrachill/approve-guest-list-request',
			array(
				'label'               => __( 'Approve Guest List Request', 'extrachill-events' ),
				'description'         => __( 'Host-only: approve a waiting request. spots: the band\'s allotment grows. list: the submitted names go live. party: the uninvited band becomes a normal invited party and is emailed its private link.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => self::event_id_property(),
						'party_id' => self::party_id_property(),
						'kind'     => self::kind_property(),
						'spots'    => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Spots to grant instead of what was asked (spots and party requests).', 'extrachill-events' ),
						),
					),
					'required'   => array( 'event_id', 'party_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'approved'      => array( 'type' => 'boolean' ),
						'kind'          => array( 'type' => 'string' ),
						'activated'     => array( 'type' => 'integer' ),
						'invite_url'    => array( 'type' => 'string' ),
						'emailed'       => array( 'type' => 'boolean' ),
						'names_waiting' => array( 'type' => 'integer' ),
						'party'         => self::party_schema(),
					),
				),
				'execute_callback'    => array( $this, 'approve_request' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'     => false,
						'idempotent'   => false,
						'destructive'  => false,
						'instructions' => __( 'A list that does not fit the event\'s spots returns guest_list_full and stays pending. Accepting a party returns its invite_url once; it cannot be retrieved later.', 'extrachill-events' ),
					),
				),
			)
		);

		wp_register_ability(
			'extrachill/deny-guest-list-request',
			array(
				'label'               => __( 'Deny Guest List Request', 'extrachill-events' ),
				'description'         => __( 'Host-only: deny a waiting request and email the band. Denied names never scan at the door.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => self::event_id_property(),
						'party_id' => self::party_id_property(),
						'kind'     => self::kind_property(),
					),
					'required'   => array( 'event_id', 'party_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'denied'       => array( 'type' => 'boolean' ),
						'kind'         => array( 'type' => 'string' ),
						'denied_names' => array( 'type' => 'integer' ),
						'emailed'      => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( $this, 'deny_request' ),
				'permission_callback' => array( $host, 'can_manage_door_list' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => true,
					),
				),
			)
		);
	}

	/**
	 * Host invites a party.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function create_party( array $input ) {
		return extrachill_events_create_guest_list_party(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['name'] ?? '' ),
			(string) ( $input['email'] ?? '' ),
			isset( $input['allotment'] ) ? (int) $input['allotment'] : null,
			get_current_user_id(),
			self::per_member_input( $input )
		);
	}

	/**
	 * The per-member keys present in an ability input (extrachill#2177).
	 *
	 * @param array $input Validated ability input.
	 * @return array Keys given, each int or null.
	 */
	private static function per_member_input( array $input ): array {
		$limits = array();
		foreach ( array( 'member_count', 'spots_per_member' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$limits[ $key ] = null === $input[ $key ] ? null : (int) $input[ $key ];
			}
		}
		return $limits;
	}

	/**
	 * Host lists parties.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function list_parties( array $input ) {
		return extrachill_events_list_guest_list_parties( (int) ( $input['event_id'] ?? 0 ) );
	}

	/**
	 * Host revokes a party.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function revoke_party( array $input ) {
		return extrachill_events_revoke_guest_list_party( (int) ( $input['event_id'] ?? 0 ), (int) ( $input['party_id'] ?? 0 ) );
	}

	/**
	 * Host sets a party's allotment.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function set_allotment( array $input ) {
		$limits = self::per_member_input( $input );
		if ( array_key_exists( 'allotment', $input ) ) {
			$limits['allotment'] = null === $input['allotment'] ? null : (int) $input['allotment'];
		}

		return extrachill_events_set_guest_list_party_limits(
			(int) ( $input['event_id'] ?? 0 ),
			(int) ( $input['party_id'] ?? 0 ),
			$limits
		);
	}

	/**
	 * Party adds a guest through its token.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function party_add_name( array $input ) {
		return extrachill_events_party_add_guest_list_name(
			(string) ( $input['token'] ?? '' ),
			(string) ( $input['name'] ?? '' ),
			(string) ( $input['email'] ?? '' )
		);
	}

	/**
	 * Party removes one of its guests through its token.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function party_remove_name( array $input ) {
		return extrachill_events_party_remove_guest_list_name(
			(string) ( $input['token'] ?? '' ),
			(string) ( $input['code'] ?? '' )
		);
	}
	/**
	 * Party asks for more spots through its token.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function party_request_more_spots( array $input ) {
		return extrachill_events_party_request_more_spots(
			(string) ( $input['token'] ?? '' ),
			(int) ( $input['spots'] ?? 0 ),
			(string) ( $input['note'] ?? '' )
		);
	}

	/**
	 * Party submits a list for approval through its token.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function party_submit_list( array $input ) {
		return extrachill_events_party_submit_guest_list( (string) ( $input['token'] ?? '' ), $input['names'] ?? '' );
	}

	/**
	 * Anyone asks for spots on a show they weren't invited to.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function request_party( array $input ) {
		return extrachill_events_request_guest_list_party(
			(int) ( $input['event_id'] ?? 0 ),
			(string) ( $input['name'] ?? '' ),
			(string) ( $input['email'] ?? '' ),
			(int) ( $input['spots'] ?? 0 ),
			$input['names'] ?? '',
			(string) ( $input['note'] ?? '' ),
			(string) ( $input['client_ip'] ?? '' )
		);
	}

	/**
	 * Host lists waiting requests.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function list_requests( array $input ) {
		return extrachill_events_list_guest_list_requests( (int) ( $input['event_id'] ?? 0 ) );
	}

	/**
	 * Host approves a request.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function approve_request( array $input ) {
		return extrachill_events_approve_guest_list_request(
			(int) ( $input['event_id'] ?? 0 ),
			(int) ( $input['party_id'] ?? 0 ),
			(string) ( $input['kind'] ?? '' ),
			isset( $input['spots'] ) ? (int) $input['spots'] : null,
			get_current_user_id()
		);
	}

	/**
	 * Host denies a request.
	 *
	 * @param array $input Validated ability input.
	 * @return array|\WP_Error
	 */
	public function deny_request( array $input ) {
		return extrachill_events_deny_guest_list_request(
			(int) ( $input['event_id'] ?? 0 ),
			(int) ( $input['party_id'] ?? 0 ),
			(string) ( $input['kind'] ?? '' ),
			get_current_user_id()
		);
	}
}
