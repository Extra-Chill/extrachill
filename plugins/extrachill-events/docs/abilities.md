# Event abilities

The plugin exposes calendar discovery, event ingestion, venue operations, guest lists, ticketing and reporting in the `extrachill-events` category. Abilities are the domain layer: REST, CLI and other transports call the same callbacks.

Fields below come from registration schemas; “optional” means absent from `required`, not that every combination is valid. Outputs describe successful results; callbacks can also return `WP_Error`. Exposure lists direct transport references found in the API route docs and registered CLI adapters.

The issue’s `extrachill/`, `extrachill/list-priority-` and `extrachill/set-priority-` are dynamic registration prefixes, not executable names: their concrete ticket and venue/promoter priority abilities are listed below.

## Artist Coverage

Registration: [`ArtistCoverageAbilities.php`](../inc/Abilities/ArtistCoverageAbilities.php).

### `extrachill/add-artist-coverage`

- **Purpose:** Add an act to the Ticketmaster artist import by name (exact match) or explicit attraction ID.
- **Input:** `name` (string, required); `attraction_id` (string, optional).
- **Output:** `object {attraction_id: string, name: string}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: false`; `wp extrachill events artist-coverage` adapter.
- **Side effects:** Looks up Ticketmaster unless an attraction ID is supplied; adds a manual entry and removes its exclusion in stored configuration.

### `extrachill/configure-artist-coverage`

- **Purpose:** Set the Ticketmaster flow step that artist coverage maintains, the post threshold, and the ID cap.
- **Input:** `flow_step_id` (string, optional); `min_posts` (integer, optional); `max_ids` (integer, optional).
- **Output:** `object {flow_step_id: string, min_posts: integer, max_ids: integer, manual: object, excluded: array<string>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: false`; `wp extrachill events artist-coverage` adapter.
- **Side effects:** Updates the supplied configuration fields and ensures the coverage sync is scheduled.

### `extrachill/exclude-artist-coverage`

- **Purpose:** Exclude an act (by name or attraction ID) from the Ticketmaster artist import, e.g. a different act sharing the name.
- **Input:** `name` (string, required).
- **Output:** `object {attraction_id: string}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: false`; `wp extrachill events artist-coverage` adapter.
- **Side effects:** Removes the known act from manual coverage and persists its exclusion.

### `extrachill/get-artist-coverage`

- **Purpose:** Show the Artists We Cover configuration and each covered artist's Ticketmaster match.
- **Input:** No fields.
- **Output:** `object {config: object, artists: array<{term_id, name, attraction_id, attraction_name, upcoming, excluded, checked}>, attraction_ids: array<string>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events artist-coverage` adapter.

### `extrachill/sync-artist-coverage`

- **Purpose:** Match covered artists to Ticketmaster and write the attraction list to the import flow.
- **Input:** `dry_run` (boolean, optional, default true); `limit` (integer, optional).
- **Output:** `object {dry_run: boolean, covered_artists: integer, checked: integer, still_due: integer, matched: integer, manual: integer, excluded: integer, attraction_ids: integer, written: boolean, errors: array}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: false`; `wp extrachill events artist-coverage` adapter.
- **Side effects:** Calls Ticketmaster for due artists. Unless dry-run, persists matches and writes selected attraction IDs to the configured import flow.

## City

Registration: [`CityAbilities.php`](../inc/Abilities/CityAbilities.php).

### `extrachill/add-city`

- **Purpose:** Add a city to the events calendar. Geocodes the location, creates a pipeline, and sets up Ticketmaster and Dice.fm flows.
- **Input:** `city` (string, required); `radius` (string, optional); `interval` (string, optional); `skip_dice` (boolean, optional); `force` (boolean, optional); `dry_run` (boolean, optional).
- **Output:** `object {message: string, city: string, coordinates: string, pipeline_id: integer, flows: array<any>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events add-city` adapter.
- **Side effects:** Geocodes and creates location/pipeline/import flows unless dry-run.
- **Behavior:** The `upsert_event` config only carries fields the handler declares (read from `datamachine/get-handler-config-fields`, with a known-accepted fallback list). If the Ticketmaster flow fails, the pipeline just created is deleted (`flow_creation_failed` reports `rolled_back`). Metro aliases (Manhattan, New York, NYC in NY) resolve to the existing New York City pipeline and return `city_exists`.

## Rsvp Pass

Registration: [`RsvpPassAbilities.php`](../inc/Abilities/RsvpPassAbilities.php).

### `extrachill/add-guest-list-name`

- **Purpose:** Host-only: put a guest on the event guest list by name, with no password. Issues an account-less pass that counts against the guest list spots and shows on the door list. Optionally emails the pass.
- **Input:** `event_id` (integer, required); `name` (string, required); `email` (string, optional); `plus_ones` (integer 0..venue cap, optional, default 0). Each plus-one adds a companion pass named `<name> +N`, grouped under the guest on the door list, and uses a spot. The cap is the venue term meta `_extrachill_events_max_plus_ones` (default 10, 0 turns plus-ones off, hard ceiling 25; filter `extrachill_events_guest_list_max_plus_ones`). A party the list can't hold is refused whole (`guest_list_full`); over the cap returns `too_many_plus_ones`; a `+N` in the name together with `plus_ones` returns `plus_one_in_name`.
- **Output:** `object {code: string, name: string, pass_url: string, qr_url: string, emailed: boolean, spots_left: integer | null, plus_ones: [{code, name, pass_url}]}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Issues a host-added guest pass and optionally emails it.

### `extrachill/add-guest-list-names`

- **Purpose:** Host-only: put many guests on the event guest list at once from pasted text or a CSV/TXT file, one name per line. Blank lines are skipped, and names already on the list or repeated in the batch are added once. Each name gets an account-less pass, the same as a single add.
- **Input:** `event_id` (integer, required); `names` (string, required); `format` (string, optional, default "text"); `list` (string, optional, max 60 characters): a named door list such as "WholyTickets". Empty or "Guest list" means the event guest list. The host screen shows each named list in its own section (extrachill#1143).
- **Output:** `object {added: integer, already_listed: integer, not_added: integer, names: array<string>, list: string}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Bulk adds named guest passes, preserving already-listed entries.

### `extrachill/get-my-event-pass`

- **Purpose:** Get the current user's RSVP perk pass for an event, if any.
- **Input:** `event_id` (integer, required).
- **Output:** `object {issued: boolean, code: string, perk_text: string, status: string}`.
- **Permission:** Must be logged in.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/guest-rsvp-event`

- **Purpose:** RSVP a logged-out guest to a perk-enabled event by email. Resolves or creates a claimable account, marks Going, and emails the pass with a set-password link when the account is unclaimed.
- **Input:** `event_id` (integer, required); `email` (string, required); `referrer` (string, optional); `utm` (object, optional); `password` (string, optional).
- **Output:** `object {status: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; [API: guest-rsvp](../../extrachill-api/docs/routes/events/guest-rsvp.md).
- **Side effects:** Resolves or creates a claimable account, marks Going and emails the pass (and claim link when applicable).

### `extrachill/import-eventbrite-attendees`

- **Purpose:** Host-only import from an Eventbrite CSV to a show's door list or its venue's show-updates list.
- **Input:** `event_id` (integer, required); `csv` (string, required); `mode` (`door_list` by default, or `venue_list`). `venue_list` requires exactly one venue on the event and the CSV columns `Email`, `Wants Organizer Email` (or `Email Opt-In`), and `Unsubscribed`.
- **Output:** Integer counts. `door_list`: `added`, `already_listed`, `skipped`. `venue_list`: `imported` (confirmation requests processed), `skipped_no_consent`, `skipped_unsubscribed`, `already_subscribed`, `skipped_duplicate`, `failed`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`. Eventbrite preset of `extrachill/import-ticket-spreadsheet` (same keys, so earlier imports stay idempotent).
- **Side effects:** `door_list` adds new tickets by name without storing emails or emailing attendees. `venue_list` requests confirmation for opted-in, non-unsubscribed buyers and does not subscribe anyone until they confirm. It does not add door passes.

### `extrachill/import-ticket-spreadsheet`

- **Purpose:** Host-only import of another ticket vendor's buyer spreadsheet (Eventbrite, Wholly Ticket, or any CSV with a name column) onto a show's door list, or its venue's show-updates list.
- **Input:** `event_id` (integer, required); `csv` (string, required; comma, semicolon or tab separated); `vendor` (`eventbrite`, `wholly_ticket`, or `spreadsheet` by default) sets the door source label; `name_column` (string, optional) names the buyer-name column when it is not detected; `mode` (`door_list` by default, or `venue_list` as above).
- **Detection:** Names come from `First Name` + `Last Name` or a single `Name` / `Buyer` / `Purchaser` / `Customer` / `Ticket Holder` column. Quantity comes from `Quantity` / `Qty` / `Tickets` / `Number of Tickets`; a per-ticket `Attendee #` / `Ticket ID` column makes each row one ticket. Refunded, cancelled, transferred or voided rows are skipped. When no name column is found the error (`ticket_import_name_column_required`, status 400) lists the file's columns in its message and `columns` data.
- **Output:** Same counts as `extrachill/import-eventbrite-attendees`.
- **Permission:** Same as `extrachill/import-eventbrite-attendees`.
- **Exposure:** `show_in_rest: true`; also used by **Import list** (Add a file, vendor detected) on the show's `/guest-list/setup/` screen (extrachill#2231).
- **Side effects:** `door_list` adds one account-less pass per ticket labeled with the vendor ("Mike (Wholly Ticket)"). A quantity above 1 adds grouped companion passes ("Mike +1", "Mike +2") that sort under the buyer. Re-importing only adds new tickets. No email is sent and no email address or phone number is stored.

### `extrachill/issue-guest-list-pass`

- **Purpose:** Issue a guest list pass for the guest list password alone, with no account. Optionally emails a copy. Used by the event's /guest-list page.
- **Input:** `event_id` (integer, required); `password` (string, required); `name` (string, required); `email` (string, optional).
- **Output:** `object {code: string, name: string, qr_url: string, perk_text: string, emailed: boolean, spots_left: integer | null}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; [API: guest-list-pass](../../extrachill-api/docs/routes/events/guest-list-pass.md).
- **Side effects:** Verifies the guest-list password, issues a pass without an account and optionally emails a copy.

### `extrachill/get-event-door-list`

- **Purpose:** Read the same sorted, check-in-ready rows as the web door screen. Includes RSVP passes, paid tickets, host names, band names, ticket spreadsheet imports (Eventbrite, Wholly Ticket) and venue/promoter standing lists. Accounts marked Going without a pass are excluded, just as on the web check-in list.
- **Input:** `event_id` (integer, required).
- **Output:** `object {rows: array<object>, total: integer, checked_in: integer}`. Rows contain `pass_id`, `kind` (`attendee`, `guest`, `owner_list`), `label`, `display_name` or `guest_name`, `source`, `source_kind`, `ticket_type`, `status`, `checked_in`, `checked_in_at` (raw timestamp, empty before check-in), and `code`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`, including venue/promoter door staff granted team access via `extrachill/grant-door-access`; otherwise 404/403. Same gate as the web door screen.
- **Exposure:** `show_in_rest: true`; readonly, idempotent, non-destructive.
- **Check-in:** Send the row's `code` and `event_id` to `extrachill/redeem-event-pass`.

### `extrachill/list-event-door-attendees`

- **Purpose:** List every attendee of any event the caller manages, including private ones. Host/organizer only. Includes RSVP pass redemption state when the event has a perk enabled.
- **Input:** `event_id` (integer, required).
- **Output:** `object {perk_enabled: boolean, perk_text: string, attendees: array<object {user_id: integer, display_name: string, marked_at: string, pass_status: string, redeemed_at: string}>}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/list-venue-door-shows`

- **Purpose:** Power the **Door** tab in Venue Settings: one tap from a venue's upcoming shows to a show's check-in list.
- **Input:** `venue_id` (integer, required; venue term ID).
- **Output:** `object {venue_id: integer, timezone: string, today: string, shows: array<object>}`. Each show has `event_id`, `title`, `start` (wall-clock `Y-m-d H:i:s`), `start_date`, `start_time` (`HH:MM`), `door_time` (empty unless a `extrachill_events_venue_door_show_door_time` filter supplies one; events store no door time today), `is_today`, `guest_list_enabled`, `on_list`, `checked_in` and `door_url` (the show's `/events/<slug>/guest-list/` host screen). Tonight's shows come first, then the rest soonest first.
- **Window:** Published shows tagged with the venue from the start of today through the end of today + 14 days. "Today" is the venue's day: the venue timezone, falling back to the site timezone. A show that started before midnight stays listed until its stored end, or for 6 hours after its start when no end is stored, and counts as today. The query shares `extrachill_events_owner_event_ids_in_window()` with the owner's-list door lookup.
- **Counts:** `on_list` and `checked_in` are the same rows and count as `extrachill/get-event-door-list` (`extrachill_events_get_door_list_rows()` filtered by `extrachill_events_guest_list_door_rows()`). A show with the guest list off is still listed; its `door_url` is where the guest list gets turned on.
- **Permission:** Valid venue term and the venue's active team or an admin, through `extrachill_events_user_can_manage_owner_list()` (`VenueMembershipRepository::get_active()`); otherwise 404/403. A deactivated member is denied once the per-member switch (extrachill#2173) lands in that membership check.
- **Exposure:** `show_in_rest: true`; readonly, idempotent, non-destructive. Called with GET through `/wp-abilities/v1` by the Venue Settings block (`blocks/venue-settings/src/door-tab.js`).

### `extrachill/redeem-event-pass`

- **Purpose:** Atomically redeem an attendee's RSVP perk pass at the door. Safe against a double-tap or two hosts redeeming at once.
- **Input:** `event_id` (integer, required); `user_id` (integer, optional); `code` (string, optional); `undo` (boolean, optional).
- **Output:** `object {already_redeemed: boolean, redeemed_at: string, redeemed_by_user_id: integer}`; with `undo`, `object {already_redeemed: false, undone: boolean, name: string, code: string}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Records atomic pass redemption for attendee and guest rows (including tickets, band/host names and imports). Standing owner-list codes route to `extrachill_events_owner_list_check_in()` for an atomic per-event check-in without consuming the standing pass. A double tap returns `already_redeemed: true` with the original `redeemed_at` and actor. This existing code-based path serves every door row; no separate check-in ability is needed.
- **Undo (extrachill#2391):** With `undo: true` and the exact pass `code` (or `user_id`), the check-in is taken back: a per-event pass goes from `redeemed` back to `active` with no redemption (compare-and-set on status), and a standing owner-list check-in row for this event is deleted. The door counts drop by one and the pass checks in fresh later. `undone: false` when it was not checked in. Allowed by `extrachill_events_user_can_undo_check_in()`: whoever made the check-in, anyone who manages the event within 120 seconds of it (`extrachill_events_undo_check_in_window` filter), and people who may set the show up (owners and managers) for any check-in; anyone else gets 403 `check_in_undo_forbidden`. The door row's Undo button (one tap, no dialog) is the client.

### `extrachill/remove-guest-list-name`

- **Purpose:** Host-only: take a guest off the event guest list by pass code. Frees the spot. A guest who already checked in stays checked in.
- **Input:** `event_id` (integer, required); `code` (string, required).
- **Output:** `object {removed: boolean, spots_left: integer | null}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Removes the specified guest pass and releases its capacity.

### `extrachill/rename-guest-list-passes`

- **Purpose:** Host-only: name the rest of a multi-ticket name ("Mike +1" and so on, or one ticket order) so each person can check in on their own later (extrachill#2178).
- **Input:** `event_id` (integer, required); `names` (array of `{code: string, name: string}`, required).
- **Output:** `object {renamed: integer, skipped: integer, names: object<code, name>}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; the door list "Name the rest" form (`admin_post_ec_guest_list_name_rest`).
- **Side effects:** Changes `guest_name` on active, account-less passes of this event. Code, spot, and ticket order stay the same. Checked-in, removed, account, owner-list, and unknown codes, and blank names, are skipped and counted. A renamed pass leaves its group on the door list and checks in as its own row.

## Guest List Image

Registration: [`GuestListImageAbilities.php`](../inc/Abilities/GuestListImageAbilities.php).

### `extrachill/add-guest-list-names-from-image`

- **Purpose:** Host-only: read guest names from a photo or screenshot of a list (JPG, PNG, HEIC or WebP, up to 10 MB) for review, or add them with `add: true`.
- **Input:** `event_id` (integer, required); `image` (object, required, `$_FILES` upload data); `add` (boolean, optional, default false).
- **Output:** `object {names: string, count: integer}`; with `add: true` also `added`, `already_listed`, `not_added` from `extrachill/add-guest-list-names`.
- **Permission:** Same as `extrachill/add-guest-list-names` (`RsvpPassAbilities::can_manage_door_list()`); otherwise 404/403.
- **Exposure:** `show_in_rest: false`; the setup screen's **Import list** form (`admin_post_ec_guest_list_bulk_add`, `names_file` field; `names_image` still accepted) reads for review only.
- **Side effects:** One synchronous Data Machine AI request with the image as a file message. Phone numbers, emails, links and non-name lines are dropped; "Name +N" becomes the name plus N plus-one names. The uploaded image is deleted after the read. The door form keeps the cleaned names in a 15-minute per-host transient until the review screen shows them once. With `add: true`, names go through `extrachill_events_add_guest_list_names()`.

## Owner Guest List

Registration: [`OwnerGuestListAbilities.php`](../inc/Abilities/OwnerGuestListAbilities.php).

### `extrachill/add-owner-guest-list-name`

- **Purpose:** Venue team or promoter members only: put someone on the permanent guest list. They get one pass that checks in at every published show tagged with that venue or promoter, without using the show's guest list spots. Emails the pass when an email is given.
- **Input:** `owner_type` (string, required); `owner_id` (integer, required); `name` (string, required); `email` (string, optional).
- **Output:** `object {owner_type: string, owner_id: integer, owner_name: string, label: string, member_id: integer, name: string, email: string, code: string, status: string, pass_url: string, qr_url: string, added_by: string, created_at: string, emailed: boolean}`.
- **Permission:** `extrachill_events_user_can_manage_owner_list` for the current user and requested venue/promoter.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Creates a standing owner-list member/pass and optionally emails it.

### `extrachill/list-owner-guest-list`

- **Purpose:** Venue team or promoter members only: list the people on a venue's or promoter's permanent guest list, with their pass links.
- **Input:** `owner_type` (string, required); `owner_id` (integer, required).
- **Output:** `object {owner_type: string, owner_id: integer, owner_name: string, label: string, members: array<object {member_id: integer, name: string, email: string, code: string, status: string, pass_url: string, qr_url: string, added_by: string, created_at: string}>}`.
- **Permission:** `extrachill_events_user_can_manage_owner_list` for the current user and requested venue/promoter.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.

### `extrachill/remove-owner-guest-list-name`

- **Purpose:** Venue team or promoter members only: take someone off the permanent guest list. Their pass stops working at once; past check-ins stay on record.
- **Input:** `owner_type` (string, required); `owner_id` (integer, required); `member_id` (integer, required).
- **Output:** `object {removed: boolean, member_id: integer}`.
- **Permission:** `extrachill_events_user_can_manage_owner_list` for the current user and requested venue/promoter.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Removes the standing owner-list member.

## Venue Add

Registration: [`VenueAddAbilities.php`](../inc/Abilities/VenueAddAbilities.php).

### `extrachill/add-venue`

- **Purpose:** Add a venue event import flow to an existing city pipeline. Creates or reuses the venue taxonomy term and configures the source handler.
- **Venue-owned Instagram:** New flows give the AI the bound term's canonical name, street address, and city. At upsert, a missing venue without conflicting geography or a matching street address with the same city or no city stated uses the bound term; a distinct off-site venue follows ordinary venue resolution. The flow's `upsert_event` handler config stores the default as `extrachill_default_venue` (venue term ID), not as a forced taxonomy selection.
- **Input:** `name` (string, required); `url` (string, required); one of `pipeline_id` (integer) or `location` (location term ID, slug, or exact name); `venue_term_id` (integer, optional); `address` (string, optional); `city` (string, optional); `state` (string, optional); `zip` (string, optional); `website` (string, optional); `interval` (string, optional); `dry_run` (boolean, optional).
- **City resolution:** with `location` alone, the city pipeline is the one whose flows bind that location term (the canonical binding `validateCityPipeline()` reads), never a pipeline name. No match returns `no_city_pipeline`. Several matches return `ambiguous_city_pipeline` with `pipeline_ids`; pass `pipeline_id` to choose one. A `pipeline_id` bound to a different location than `location` returns `pipeline_location_mismatch`.
- **Output:** `object {message: string, flow_id: integer, venue_term_id: integer, pipeline_id: integer}`.
- **Permission:** events staff through `TeamAuthorization::current_user_is_events_staff()`: `access_events_admin` (the events team capability) or `manage_options`. `extrachill/add-city` stays administrator-only.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues add` adapter (`--pipeline` or `--location`).
- **Side effects:** Creates or reuses a venue term, creates a Data Machine flow and configures its steps (`datamachine/update-flow-step`) unless dry-run. This ability is the authorization boundary: once its permission passes, every Data Machine call runs as the system through `DataMachineFlowGateway`, so events staff without Data Machine caps complete the flow end to end. A failed step write returns `flow_step_update_failed` with the created `flow_id` and `venue_term_id`.

## Guest List Party

Registration: [`GuestListPartyAbilities.php`](../inc/Abilities/GuestListPartyAbilities.php).

### `extrachill/approve-guest-list-request`

- **Purpose:** Host-only: approve a waiting request. spots: the band's allotment grows. list: the submitted names go live. party: the uninvited band becomes a normal invited party and is emailed its private link.
- **Input:** `event_id` (integer, required); `party_id` (integer, required); `kind` (string, optional); `spots` (integer, optional).
- **Output:** `object {approved: boolean, kind: string, activated: integer, invite_url: string, emailed: boolean, names_waiting: integer, party: object {party_id: integer, name: string, email: string, status: string, allotment: integer | null, set_allotment: integer | null, member_count: integer | null, spots_per_member: integer | null, used: integer, spots_left: integer | null, created_at: string, origin: string, requested_spots: integer | null, request_note: string, pending_names: integer}}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Approves the request, activates waiting names and can send an invitation/approval email.

### `extrachill/create-guest-list-party`

- **Purpose:** Host-only: invite a band or artist management to fill guest list spots for an event. Emails them a private link where they add guest names with no password or account.
- **Input:** `event_id` (integer, required); `name` (string, required); `email` (string, required); `allotment` (integer, optional); `member_count` (integer | null, optional); `spots_per_member` (integer | null, optional). Without `allotment`, the band gets `member_count` × `spots_per_member`.
- **Output:** `object {party_id: integer, name: string, email: string, allotment: integer | null, member_count: integer | null, spots_per_member: integer | null, invite_url: string, emailed: boolean}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Creates a party/allotment and invitation token; can email its invitation.

### `extrachill/deny-guest-list-request`

- **Purpose:** Host-only: deny a waiting request and email the band. Denied names never scan at the door.
- **Input:** `event_id` (integer, required); `party_id` (integer, required); `kind` (string, optional).
- **Output:** `object {denied: boolean, kind: string, denied_names: integer, emailed: boolean}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Denies the request and pending names; can email the requester.

### `extrachill/list-guest-list-parties`

- **Purpose:** Host-only: list the bands and management invited to an event's guest list, with spots used and allotted.
- **Input:** `event_id` (integer, required).
- **Output:** `object {allotments_enabled: boolean, parties: array<object {party_id: integer, name: string, email: string, status: string, allotment: integer | null, set_allotment: integer | null, member_count: integer | null, spots_per_member: integer | null, used: integer, spots_left: integer | null, created_at: string, origin: string, requested_spots: integer | null, request_note: string, pending_names: integer}>}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.

### `extrachill/list-guest-list-requests`

- **Purpose:** Host-only: list what is waiting for the venue on an event: uninvited bands asking to be on the list, invited bands asking for more spots, and submitted lists of names.
- **Input:** `event_id` (integer, required).
- **Output:** `object {allotments_enabled: boolean, requests: array<object {party_id: integer, kind: string, name: string, email: string, origin: string, requested_spots: integer | null, note: string, names: array<string>, allotment: integer | null, used: integer, requested_at: string}>}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.

### `extrachill/party-add-guest-list-name`

- **Purpose:** An invited band or management adds a guest by name through its invite token. No account. Counts against the event's spots and, when allotments are on, the party's allotment.
- **Input:** `token` (string, required); `name` (string, required); `email` (string, optional).
- **Output:** `object {code: string, name: string, pass_url: string, qr_url: string, emailed: boolean, spots_left: integer | null, party_spots_left: integer | null}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Validates the invitation token and adds a guest within the party allotment; can email the pass.

### `extrachill/party-remove-guest-list-name`

- **Purpose:** An invited band or management takes one of its own guests off the list by pass code, through its invite token. Frees the spot.
- **Input:** `token` (string, required); `code` (string, required).
- **Output:** `object {removed: boolean}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Validates the invitation token and removes a party guest.

### `extrachill/party-request-more-spots`

- **Purpose:** An invited band or management asks the venue for more guest list spots, through its invite token. Only while the event has allotments on. A host approves or denies it.
- **Input:** `token` (string, required); `spots` (integer, required); `note` (string, optional).
- **Output:** `object {requested_spots: integer}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Validates the invitation token and stores the requested allotment increase.

### `extrachill/party-submit-guest-list`

- **Purpose:** An invited band or management sends a list of names for the venue to approve, through its invite token. The names are held pending: they take no spot and do not scan at the door until a host approves the list.
- **Input:** `token` (string, required); `names` (array | string, required).
- **Output:** `object {submitted: integer, pending: integer}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Validates the invitation token and submits names for approval.

### `extrachill/request-guest-list-party`

- **Purpose:** A band or manager asks for guest list spots on a show they were not invited to. Creates a pending request with no working link; nothing works at the door until the venue accepts it. Rate limited per IP and email.
- **Input:** `event_id` (integer, required); `name` (string, required); `email` (string, required); `spots` (integer, optional); `names` (array | string, optional); `note` (string, optional); `client_ip` (string, optional).
- **Output:** `object {requested: boolean, party_id: integer, requested_spots: integer, names: integer}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Creates a pending party request with requested spots/names; domain helper applies public-request validation.

### `extrachill/revoke-guest-list-party`

- **Purpose:** Host-only: revoke a band or management invite. Their link stops working; guests they already added stay on the list and can be removed one by one.
- **Input:** `event_id` (integer, required); `party_id` (integer, required).
- **Output:** `object {revoked: boolean, kept_guests: integer}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Revokes party access while retaining existing guests.

### `extrachill/set-guest-list-party-allotment`

- **Purpose:** Host-only: set how many guest list spots an invited band or management gets: a flat allotment, or members x spots per member. Applies while the event has allotments on.
- **Input:** `event_id` (integer, required); `party_id` (integer, required); `allotment` (integer | null, optional; overrides the per-member math, null clears it); `member_count` (integer | null, optional); `spots_per_member` (integer | null, optional). Only the fields given change.
- **Output:** `object {party_id: integer, name: string, email: string, status: string, allotment: integer | null, set_allotment: integer | null, member_count: integer | null, spots_per_member: integer | null, used: integer, spots_left: integer | null, created_at: string, origin: string, requested_spots: integer | null, request_note: string, pending_names: integer}`.
- **Permission:** Valid event post and `extrachill_events_user_can_manage_event(get_current_user_id(), event_id)`; otherwise 404/403.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Updates the party allotment.

## Event Time Audit

Registration: [`EventTimeAuditAbilities.php`](../inc/Abilities/EventTimeAuditAbilities.php).

### `extrachill/audit-event-times`

- **Purpose:** Scan events for timezone mismatches and suspicious times (e.g. UTC timezone on US venues, shows at 1-6 AM).
- **Input:** `flow_id` (integer, optional); `location` (string, optional); `venue` (string, optional); `limit` (integer, optional, default 500); `offset` (integer, optional, default 0).
- **Output:** `object {checked_count: integer, flagged_count: integer, results: array<object>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events` adapter.

### `extrachill/fix-event-times`

- **Purpose:** Bulk-fix event times by converting between timezones. Updates block attributes in post content.
- **Input:** `from` (string, required); `to` (string, required); `flow_id` (integer, optional); `dry_run` (boolean, optional, default true); `limit` (integer, optional, default 500).
- **Output:** `object {checked_count: integer, fixed_count: integer, dry_run: boolean, results: array<object>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events` adapter.
- **Side effects:** Updates flagged event times unless dry-run.

## Ticket Sales

Registration: [`TicketSalesAbilities.php`](../inc/Abilities/TicketSalesAbilities.php).

### `extrachill/cancel-show-ticket-sales`

- **Purpose:** Stop selling tickets for a show and refund every order nobody has checked in on. Requires finance authority on the show's ticket seller.
- **Input:** `event_id` (integer, required).
- **Output:** `object {refunded: integer, checked_in: integer, failed: integer}`.
- **Permission:** Logged-in user with `can_manage_finances` for the seller; cancellation first validates the event and resolves its configured seller.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Records cancellation and disables ticket sales before calling the Shop refund ability over authenticated cross-site HTTP. Cancellation remains in effect if refunds fail; Shop refunds payments from sessions that complete after cancellation.

### `extrachill/list-seller-ticket-sales`

- **Purpose:** Ticketed shows and orders for a venue or promoter seller, with refund eligibility. Requires finance authority on the seller.
- **Input:** `type` (string, required); `id` (integer, required).
- **Output:** `object {events: array<object {event_id: integer, title: string, url: string, manage_url: string, start: string, timing: string, tickets_enabled: boolean, price_minor: integer, currency: string, currency_exponent: integer, quantity: integer, sold: integer, checked_in: integer, refunded: integer, ticket_types: array<object {id: string, name: string, price_minor: integer, quantity: integer, sold: integer}>, orders: array<object {order_reference: string, name: string, ticket_type: string, quantity: integer, checked_in: integer, bought_at: string, status: string, refundable: boolean}>}>, shop_manager_url: string}`. The tab reads payout status from Shop's `/extrachill/v1/shop/stripe-connect/status` separately. It also reads each show's money totals (buyers paid, Extra Chill fees, refunds, what the seller keeps) separately from Shop's `/extrachill/v1/shop/tickets/sales-totals` (`extrachill/get-seller-ticket-sales-totals`), so a slow Shop never holds up the list. The Shop Manager URL is empty if the seller’s manager is unavailable to the caller. `currency_exponent` is the number of decimal places in the currency's minor unit (2 for cents, 0 for yen), so the tab formats `price_minor` without assuming cents.
- **Permission:** Logged-in user with `can_manage_finances` for the seller; cancellation first validates the event and resolves its configured seller.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Show Ticket Report

Registration: [`ShowTicketReportAbilities.php`](../inc/Abilities/ShowTicketReportAbilities.php).

### `extrachill/get-show-ticket-report`

- **Purpose:** Sales report for one show (extrachill#1746): tickets sold, gross, fees, refunds and net, a breakdown by ticket type and by code, and the check-in rate. Shown in **Sales report and door list download** on the host's `/guest-list/setup/` screen.
- **Input:** `event_id` (integer, required, minimum 1). No other properties.
- **Output:** `object {event_id: integer, tickets_enabled: boolean, currency: string, sold: integer, refunded: integer, checked_in: integer, check_in_rate: integer, money_available: boolean, gross_minor: integer, fees_minor: integer, refunds_minor: integer, net_minor: integer, ticket_types: array<object {id: string, name: string, sold: integer, quantity: integer, revenue_minor: integer}>, codes: array<object {code: string, uses: integer, max_uses: integer, discount_minor: integer}>}`.
  - `sold` counts live paid passes (active or checked in) via `RsvpPassesTable::paid_ticket_counts_by_type()`, the same count capacity uses; `refunded` counts revoked paid passes; `check_in_rate` is checked-in paid passes over `sold`, as a whole percent.
  - Money comes from Shop's `extrachill/get-event-ticket-order-report`, read as the current user. `gross_minor` is what buyers paid, `refunds_minor` what went back, `fees_minor` Extra Chill's application fee on orders that kept it, and `net_minor = gross - refunds - fees`. A type's `revenue_minor` and a code's `uses` / `discount_minor` count orders that weren't refunded.
  - A show with no ticket types reads as one `general` type at the single price. Types and codes since removed still report by ID.
  - When Shop refuses (the user can't manage the seller) or is unreachable, `money_available` is false and the money fields are 0.
- **Permission:** Logged-in user who manages the event (`extrachill_events_user_can_manage_event()`), the same rule as the door list; the event must be a `data_machine_events` post.
- **Exposure:** `show_in_rest: true`, read-only and idempotent. Rendered by `templates/show-ticket-report.php` through `extrachill_events_door_ticket_report()`; API/CLI: none.
- **Side effects:** None.

The same file holds the door list CSV export helpers. `admin-post.php?action=ec_door_list_csv&event_id=N` (nonce `ec_door_list_csv_{N}`, see `inc/core/door-list-export.php`) downloads everyone on the door list with Name, Email, Source, Ticket type, Code, Order reference and Checked in, using the door list's authorization. Ticket buyer emails and codes fill in from the Shop order report when the user can manage the seller. Cells that start like a spreadsheet formula get a leading `'`. The host screen's **Buy tickets** QR (`action=ec_buy_tickets_qr`) links to the event page and renders only while `extrachill/get-event-ticket-offer` reports `sale_open`.

## Venue Discovery

Registration: [`VenueDiscoveryAbilities.php`](../inc/Abilities/VenueDiscoveryAbilities.php).

### `extrachill/discover-venues`

- **Purpose:** Discover music venues in a city using Google Places, optionally supplemented by web search. Returns venues not already in the calendar, with website URLs for qualification.
- **Input:** `city` (string, required); `query` (string, optional); `preset` (string, optional, `small-room` or `small-town`); `location` (string, optional, location hint for generated queries, defaults to `city`); `include_known` (boolean, optional); `max_requests` (integer, optional, base default 12, or three pages per query for small-room; max 30); `radius` (integer, optional, small-town radius in miles, default 50).
- **Output:** `object {city: string, query: string, queries: array<string>, preset: string, requests: integer, web_search_requests: integer, web_search_errors: array<{code: string, message: string, upstream_status?: integer}>, web_search_unavailable: boolean, total_found: integer, new_venues: integer, known_venues: integer, venues: array<any>}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues` adapter.
- **Side effects:** Calls Google Places using a Google access token.
- **Search budget:** With no `query`, runs several small-venue query variants ("music venues", "live music venue", "live music bar", "jazz club", "concert venue"); a custom `query` runs alone. Each query follows `nextPageToken` for up to three pages, and every Places request counts against `max_requests`. Results are deduplicated by place ID.
- **Small-room preset:** `preset: small-room` runs the base query set (the custom `query`, or the default variants) PLUS "live music bar", "dive bar live music", "small concert venue", and "listening room" in the city, then merges and deduplicates by place ID. It is purely additive: everything the base queries return is kept, arenas and amphitheaters included. Preset runs go breadth-first, so every query gets its first page before any query pages deeper.
- **Small-town preset:** `preset: small-town` is off by default. It keeps the base Places queries and calls `datamachine/web-search` up to three times per city. Venue names from titles and snippets must resolve in Places and fall within `radius` miles of the city center. The preset adds up to nine Places requests to the default budget (one city-center lookup and eight name lookups); an explicit `max_requests` still caps total Places calls. The merged list is deduplicated by place ID and puts verified web leads before the remaining base Places results so they can reach qualification under the per-city cap. If web search is unavailable, the base Places results are still returned. `web_search_errors` keeps the first failure per code, and quota or other non-retryable errors stop the remaining web queries. `web_search_unavailable` is true when discovery records a web-search failure and no web query succeeds; a successful empty response or a search skipped for lack of Places budget does not set it.
- **Room size:** each venue carries an informational `room_size` (`small`, `large`, or `unknown`) derived from Places types and name tokens. It never filters results or affects qualification.
- **Location matching:** The city part of `city` may match the result's locality, postal town (UK), or sublocality (Brooklyn and Queens report locality "New York"). Each comma-separated qualifier after the city must match the state/region (short or long) or country (code, name, or alias such as `UK`/`USA`). So `London, United Kingdom` accepts results whose region is "England", and `Brooklyn, NY` rejects Manhattan results.

## Event Source Ramp

Registration: [`EventSourceRampAbilities.php`](../inc/Abilities/EventSourceRampAbilities.php).

### `extrachill/evaluate-event-source-ramp`

- **Purpose:** Evaluate timestamped source-class ramp evidence and return a reversible, non-executed plan.
- **Input:** `source_class` (string, required); `current_max_items` (integer, required); `phase` (string, required); `scope` (string, required); `scope_id` (integer, required); `evidence` (object {schema_version: string, observed_at: string, window_start: string, window_end: string, provenance: object, metrics: object {queue_depth: number, oldest_queue_age_seconds: number, jobs_without_scheduler_path: number, failed_rate: number, deferred_rate: number, ai_defer_budget_used_rate: number, ai_defer_exhausted: number, action_scheduler_pending_growth: number, source_rejection_rate: number, eligible_events: number, duplicate_rate: number, event_yield: number}, cadence_status: object | null}, required).
- **Output:** `object {schema_version: string, generated_at: string, phase: string, source_class: string, profile: object, scope: object, current_stage: integer, proposed_stage: integer | null, decision: string, can_advance: boolean, failed_gates: array<string>, gates: array<object>, evidence: object, apply_plan: object}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Event Roundup

Registration: [`EventRoundupAbilities.php`](../inc/Abilities/EventRoundupAbilities.php).

### `extrachill/event-roundup-build`

- **Purpose:** One-shot: query events for a date range and location, then render the carousel slides. Returns image paths plus event metadata. See [existing guide](roundup-sharing.md).
- **Input:** `background` (string | integer | array, optional); `date_start` (string, optional); `date_end` (string, optional); `scope` (string, optional); `location` (string, optional); `tax_filters` (object, optional); `venue_tier` (string | array, optional); `title` (string, optional); `cta_text` (string, optional); `cover` (boolean, optional); `closing` (boolean, optional); `closing_text` (string, optional); `layout` (string, optional); `partner_logo_path` (string, optional).
- **Output:** `object {success: boolean, image_paths: array<string>, slide_count: integer, slides: array<object>, date_start: string, date_end: string, location_name: string, total_events: integer, event_summary: string, message: string}`.
- **Permission:** `current_user_can('upload_files')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events` adapter.
- **Side effects:** Render/build generates image files and may upload slides when requested.

### `extrachill/event-roundup-query`

- **Purpose:** Query events for a roundup by date range and location. Accepts arbitrary date ranges or weekday-name shortcuts. See [existing guide](roundup-sharing.md).
- **Input:** `date_start` (string, optional); `date_end` (string, optional); `week_start_day` (string, optional); `week_end_day` (string, optional); `scope` (string, optional); `location` (string, optional); `location_term_id` (integer, optional); `tax_filters` (object, optional); `venue_tier` (string | array, optional).
- **Output:** `object {date_start: string, date_end: string, location_name: string, total_events: integer, day_groups: object, event_summary: string}`.
- **Permission:** `current_user_can('upload_files')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/event-roundup-render`

- **Purpose:** Render Instagram carousel images from day-grouped event data via the event_roundup template. See [existing guide](roundup-sharing.md).
- **Input:** `background` (string | integer | array, optional); `location` (string, optional); `day_groups` (object, required); `title` (string, optional); `cta_text` (string, optional); `cover` (boolean, optional); `closing` (boolean, optional); `closing_text` (string, optional); `layout` (string, optional); `partner_logo_path` (string, optional); `storage_context` (object, optional).
- **Output:** `object {success: boolean, image_paths: array<string>, slide_count: integer, slides: array<object>, message: string}`.
- **Permission:** `current_user_can('upload_files')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Render/build generates image files and may upload slides when requested.

## Submission Review Report

Registration: [`EventSubmissionReviewReportAbility.php`](../inc/Abilities/EventSubmissionReviewReportAbility.php).

### `extrachill/event-submission-review-report`

- **Purpose:** Summarize Events Bot submission verdicts, resolutions, failing checks, human agreement and corrected fields from `event_submission_review` analytics rows.
- **Input:** `days` (integer, optional, 1–365, default 30).
- **Output:** `object` with verdict counts, resolution counts, `autonomous_resolution_rate`, `human_agreement_rate`, top failing checks and `top_corrected_fields`.
- **Permission:** `edit_others_posts`.
- **Exposure:** `show_in_rest: false`; CLI: `wp extrachill events submissions report`.
- **Side effects:** None (read-only).

## Artist Url Import

Registration: [`ArtistUrlImportAbilities.php`](../inc/Abilities/ArtistUrlImportAbilities.php).

### `extrachill-events/approve-event-source-submission`

- **Purpose:** Approve a moderated artist, venue, or regional listings source through its existing owner flow primitive.
- **Input:** `submission_id` (integer, required); `source_kind` (string, optional); `entity_term_id` (integer, optional); `entity_name` (string, optional); `artist_term_id` (integer, optional); `artist_name` (string, optional); `venue_term_id` (integer, optional); `venue_name` (string, optional); `pipeline_id` (integer, optional); `schedule_interval` (string, optional).
- **Output:** `object {success: boolean, pipeline_id: integer, flow_id: integer, source_kind: string, artist_term_id: integer, events_imported_immediately: integer | null} or object {success: boolean, pipeline_id: integer, flow_id: integer, source_kind: string, venue_term_id: integer} or object {success: boolean, pipeline_id: integer, flow_id: integer, source_kind: string, linked_existing_flow: boolean}`.
- **Permission:** WP-CLI execution or `manage_options`.
- **Exposure:** `show_in_rest: true`; [API: event-source](../../extrachill-api/docs/routes/events/event-source.md).
- **Side effects:** Creates import infrastructure for the approved source and may import events immediately.

### `extrachill-events/preview-event-source`

- **Purpose:** Preview a qualified recurring event source.
- **Input:** `url` (string, required).
- **Output:** `object {success: boolean, qualified: boolean, canonical_events_url: string, source_identity_url: string, verdict: string, events_found: integer, events_preview: array<object {title: string, startDate: string, startTime: string, venue: string, ticketUrl: string}>, extraction_method: string, source_kind: string, classification_confidence: string, entity_candidates: array<object {taxonomy: string, term_id: integer | null, name: string}>, existing_coverage: object {covered: boolean, type: string, flow_id: integer, flow_name: string}, warnings: array<string>, recommended_route: string, recommended_binding: object {taxonomy: string, term_id: integer | null, name: string}, recurring_eligible: boolean, scope_evidence: object {bounded: boolean, type: string, host: string, official_host: string, event_page_shape: string}, detected_format: string, source_metadata: object, suggested_artist_name: string, suggested_artist_term_id: integer | null}`.
- **Permission:** WP-CLI execution or a logged-in user.
- **Exposure:** `show_in_rest: true`; [API: event-source](../../extrachill-api/docs/routes/events/event-source.md).
- **Side effects:** Fetches remote pages, runs source qualification/extraction, and records the [preview outcome](blocks/event-submission.md#url-import-preview) in first-party analytics when available.

### `extrachill-events/record-event-source-preview-timeout`

- **Purpose:** Record when a browser aborts an event source preview at its deadline.
- **Input:** `url` (string, required); `duration_ms` (integer, required).
- **Output:** `object {recorded: boolean}`.
- **Permission:** WP-CLI execution or a logged-in user.
- **Exposure:** `show_in_rest: true`; uses the native WordPress Abilities REST endpoint.
- **Side effects:** Records a browser timeout in first-party analytics when available. Does not fetch or qualify the URL.

### `extrachill-events/reject-event-source-submission`

- **Purpose:** Reject a moderated event source.
- **Input:** `submission_id` (integer, required); `reason` (string, optional).
- **Output:** `object {success: boolean}`.
- **Permission:** WP-CLI execution or `manage_options`.
- **Exposure:** `show_in_rest: true`; [API: event-source](../../extrachill-api/docs/routes/events/event-source.md).
- **Side effects:** Updates the submission to rejected.

### `extrachill-events/submit-event-source`

- **Purpose:** Server-side requalify and persist an event source. Events staff submissions are approved immediately; others go to moderation.
- **Input:** `url` (string, required); `contact_email` (string, optional); `contact_name` (string, optional); `pipeline_id` (integer, optional).
- **Pipeline:** `pipeline_id` applies only when an events staff submission of a venue source is auto-approved. The venue's own city pipeline is used when it resolves; `pipeline_id` is used when that lookup returns `venue_city_unknown` (no events with a city yet) or `no_city_pipeline`. It must be a valid city pipeline, or the submission stays in review. Submissions from anyone else ignore it.
- **Output:** `object {success: boolean, submission_id: integer, status: string, message: string, events_found: integer, source_kind: string, auto_approved: boolean, flow_id: integer}`.
- **Permission:** WP-CLI execution or a logged-in user.
- **Exposure:** `show_in_rest: true`; [API: event-source](../../extrachill-api/docs/routes/events/event-source.md).
- **Side effects:** Persists a source submission and may auto-approve eligible submissions.

### `extrachill/qualify-event-source`

- **Purpose:** Discover and test a canonical recurring event source, classify its bounded domain identity, and recommend moderation routing.
- **Input:** `url` (string, required).
- **Output:** `object {success: boolean, qualified: boolean, canonical_events_url: string, source_identity_url: string, verdict: string, events_found: integer, events_preview: array<object {title: string, startDate: string, startTime: string, venue: string, ticketUrl: string}>, extraction_method: string, source_kind: string, classification_confidence: string, entity_candidates: array<object {taxonomy: string, term_id: integer | null, name: string}>, existing_coverage: object {covered: boolean, type: string, flow_id: integer, flow_name: string}, warnings: array<string>, recommended_route: string, recommended_binding: object {taxonomy: string, term_id: integer | null, name: string}, recurring_eligible: boolean, scope_evidence: object {bounded: boolean, type: string, host: string, official_host: string, event_page_shape: string}, detected_format: string, source_metadata: object, suggested_artist_name: string, suggested_artist_term_id: integer | null}`.
- **Permission:** WP-CLI execution or a logged-in user.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Fetches remote pages and runs source qualification/extraction.

## Calendar

Registration: [`events-calendar.php`](../inc/Abilities/events-calendar.php).

### `extrachill/events-calendar`

- **Purpose:** Returns paginated date-grouped calendar events with optional taxonomy, geo, scope, and search filtering.
- **Input:** `page` (integer, optional, default 1); `month` (string `YYYY-MM`, optional); `date` (string `YYYY-MM-DD`, optional); `date_start` (string `YYYY-MM-DD`, optional); `date_end` (string `YYYY-MM-DD`, optional); `venue` (string slug, optional); `venue_id` (integer, optional); `promoter` (string slug, optional); `location` (string slug, optional); `event_type` (string slug, optional); `scope` (`today`, `tonight`, `this-weekend`, `this-week`, optional); `lat` (number, optional); `lng` (number, optional); `radius` (integer, optional, default 25); `search` (string, optional); `past` (boolean, optional, default false).
- **Strict input:** the schema sets `additionalProperties: false`, so unknown keys fail validation with a `WP_Error` instead of being ignored. `date_start` / `date_end` are inclusive, passed straight to `data-machine-events/get-calendar-page`, and intersected with `month` and `scope`. An impossible date returns `invalid_date_start` / `invalid_date_end` and `date_start` after `date_end` returns `invalid_date_range` (status 400). `date` is a single-day filter equivalent to `date_start = date_end = date`; events keep calendar day ordering (priority events first). An impossible `date` returns `invalid_date`, and `date` combined with `date_start` or `date_end` returns `invalid_date_combination` (status 400).
- **Slug filters:** `venue`, `promoter`, `location` and `event_type` must resolve to an existing term. An unknown slug returns `invalid_venue`, `invalid_promoter`, `invalid_location` or `invalid_event_type` (status 400, data includes `param` and `slug`) rather than dropping the filter and returning the whole calendar.
- **Output:** `object {dates: array<object {date: string, label: string, events: array<any>}>, total: integer, page: integer, has_more: boolean}`. Search responses also include `suggestions`, `fallback`, `fallback_term` and `notice`.
- **Search correction:** With Extra Chill Search active, a confident correction on zero results retries the full calendar search (text and terms), keeping the original date, scope, geo and taxonomy constraints. One or two results are kept as-is and may carry a confident suggestion. The browser calendar gets the same full re-search through data-machine-events' `data_machine_events_search_corrected_query` filter; the notice names the corrected name and the prelude does not link to it again. Only when that corrected search also finds nothing does the calendar fall back to the correction's term (`data_machine_events_search_fallback_term_ids`). When data-machine-events already applied the correction, the ability reports it (`fallback`, `fallback_term`, `notice`) without retrying.
- **Permission:** Public. `venue_id` only narrows the published listing (like the `venue` slug), so it needs no venue authorization.
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## Check Venue Duplicate

Registration: [`events-check-venue-duplicate.php`](../inc/Abilities/events-check-venue-duplicate.php).

### `extrachill/events-check-venue-duplicate`

- **Purpose:** Checks for existing venues matching a given name. Returns matching venue records for duplicate detection.
- **Input:** `name` (string, required); `city` (string, optional); `address` (string, optional); `state` (string, optional); `country` (string, optional).
- **Output:** `array<object {id: integer, name: string, slug: string, address: string, city: string, state: string, country: string, zip: string, latitude: number, longitude: number, coordinates: string, timezone: string, website: string}>`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## By Artist

Registration: [`events-by-artist.php`](../inc/Abilities/events-by-artist.php).

### `extrachill-events/events-by-artist`

- **Purpose:** Resolve a canonical Extra Chill artist to its Events-site artist term and return the artist events.
- **Input:** `artist_term_id` (integer, required); `scope` (string, optional); `limit` (integer, optional).
- **Output:** `object {taxonomy: string, term_id: integer, term_slug: string, found: boolean, upcoming: array<object>, past: array<object>}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Tonight

Registration: [`events-tonight.php`](../inc/Abilities/events-tonight.php).

### `extrachill-events/events-tonight`

- **Purpose:** List tonight's shows that have not started, one per city. Shows need a named artist, one venue and a known start time; small rooms lead within a city, and the busiest cities take turns leading each day.
- **Input:** None.
- **Output:** `object {schema_version: string, items: array<object>}`. Items hold `title`, `canonical_url`, `timestamp` (venue-local ISO 8601), `venue`, `city` and `city_slug`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; the homepage reads it through the `events-tonight` owner projection.

## Upcoming Shows for Owner

Registration: [`upcoming-shows-for-owner.php`](../inc/Abilities/upcoming-shows-for-owner.php).

### `extrachill-events/upcoming-shows-for-owner`

- **Purpose:** Return public upcoming shows for a published, bound artist profile or an existing Events-site venue or promoter term. Invalid or unsupported references return an empty list.
- **Input:** `owner_reference` (string, required); `limit` (integer, 1–25, default 10).
- **Output:** `object {owner_type: string, upcoming: array<object>}`. `owner_type` is `artist`, `venue` or `promoter` (empty when the reference is unsupported). Items use the Events By Artist shape (`event_id`, `title`, `permalink`, `venue_name`, `date_iso`, `date_display`, `time_display`, empty when the start time is unknown) plus `artist_names` (array of strings, lineup order). Link Pages render these rows; ticket links live on the event page.
- **Exposure:** Public read-only REST ability (`GET` on its `/run` route).

## Filters

Registration: [`events-filters.php`](../inc/Abilities/events-filters.php).

### `extrachill/events-filters`

- **Purpose:** Returns available filter options (venues, promoters, locations) for the events calendar.
- **Input:** No fields.
- **Output:** `object {venues: array<any>, promoters: array<any>, locations: array<any>}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## Geocode

Registration: [`events-geocode.php`](../inc/Abilities/events-geocode.php).

### `extrachill/events-geocode`

- **Purpose:** Geocode a search query to lat/lon coordinates via Nominatim. Results scoped to US.
- **Input:** `q` (string, required).
- **Output:** `array<object {lat: number, lon: number, display_name: string}>`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## Get Venue

Registration: [`events-get-venue.php`](../inc/Abilities/events-get-venue.php).

### `extrachill/events-get-venue`

- **Purpose:** Returns detailed information for a single venue by term ID.
- **Input:** `id` (integer, required).
- **Output:** `object {id: integer, name: string, slug: string, address: string, city: string, state: string, country: string, zip: string, latitude: number, longitude: number, coordinates: string, timezone: string, website: string, url: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## List Venues

Registration: [`events-list-venues.php`](../inc/Abilities/events-list-venues.php).

### `extrachill/events-list-venues`

- **Purpose:** Returns venues with optional geo-proximity, viewport-bounds, and location-taxonomy filtering.
- **Input:** `location` (string, optional); `sw_lat` (number, optional); `sw_lng` (number, optional); `ne_lat` (number, optional); `ne_lng` (number, optional); `lat` (number, optional); `lng` (number, optional); `radius` (integer, optional, default 25).
- **Output:** `array<object {id: integer, name: string, slug: string, address: string, formatted_address: string, city: string, state: string, zip: string, country: string, latitude: number, longitude: number, coordinates: string, timezone: string, website: string, url: string, event_count: integer}>`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: calendar-discovery](../../extrachill-api/docs/routes/events/calendar-discovery.md).

## Locations

Registration: [`events-locations.php`](../inc/Abilities/events-locations.php).

### `extrachill/events-locations`

- **Purpose:** Search or resolve selectable locations from the canonical Events taxonomy.
- **Input:** `mode` (string, required); `search` (string, optional); `slug` (string, optional); `limit` (integer, optional, default 10).
- **Output:** `object {locations: array<object {term_id: integer, name: string, slug: string, archive_url: string, coordinates: object {lat: number, lon: number}, hierarchy: object {region: string, state: string, label: string}}>, location: object {term_id: integer, name: string, slug: string, archive_url: string, coordinates: object {lat: number, lon: number}, hierarchy: object {region: string, state: string, label: string}}}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Public Entity Projections

Registration: [`events-public-entity-projections.php`](../inc/Abilities/events-public-entity-projections.php).

### `extrachill/events-public-entity-projections`

- **Purpose:** Batch-resolves public names and canonical URLs for Events-owned subscription identities.
- **Input:** `schema_version` (string, required); `items` (array<object {entity_type: string, slug: string}>, required).
- **Output:** `object {schema_version: string, items: array<object {entity_type: string, slug: string, status: string, name: string, url: string}>}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Upcoming Counts

Registration: [`events-upcoming-counts.php`](../inc/Abilities/events-upcoming-counts.php).

### `extrachill/events-upcoming-counts`

- **Purpose:** Returns upcoming-event counts per taxonomy term. Supports venue, location, artist, and festival taxonomies.
- **Input:** `taxonomy` (string, required); `slug` (string | null, optional); `location_slug` (string | null, optional); `limit` (integer, optional, default 0); `rollup` (boolean, optional, default false).
- **Output:** `array<object {term_id: integer, name: string, slug: string, count: integer, url: string}>`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Venue Expansion

Registration: [`VenueExpansionAbilities.php`](../inc/Abilities/VenueExpansionAbilities.php).

### `extrachill/expand-venues`

- **Purpose:** Plan or schedule bounded, resumable venue expansion for one or more cities.
- **Input:** `city` (string, optional); `cities` (array<string>, optional); `country` (string, optional); `query` (string, optional); `preset` (string, optional, `small-room` or `small-town`); `max_cities` (integer, optional); `max_venues_per_city` (integer, optional); `discovery_budget` (integer, optional, discovery operations = cities); `qualification_budget` (integer, optional); `skip_existing` (boolean, optional); `radius` (integer, optional); `interval` (string, optional); `request_delay_ms` (integer, optional); `max_verdict_age_days` (integer, optional); `city_delay_seconds` (integer, optional); `city_time_budget_seconds` (integer, optional, 10–180, default 90: per-run wall-clock budget for each city job); `per_venue_timeout_seconds` (integer, optional, 10–300, default 60, clamped to `city_time_budget_seconds`: hard wall-clock cap per venue qualification; a venue that hits it is reported with status/verdict `timeout`, counted in `rejection_reasons.timeout`, and the city continues); `agent_id` (integer, optional); `agent_slug` (string, optional); `apply` (boolean, optional, default false).
- **Candidate cap:** `skip_existing` defaults to true. Venues with an existing flow or a current verdict that needs no follow-up are counted as skipped without taking a slot under `max_venues_per_city`. Stale verdicts and timeouts remain eligible for qualification, and a current structured verdict without a flow can still be used to create one. Set `skip_existing` to false to include current venues in the capped list for reporting and known-venue enrichment; existing flows are still not duplicated.
- **Time limits:** the run budget is checked before each venue, and the per-venue cap bounds each qualification. A venue that starts just inside the budget can still run its full cap, so the worst-case run length is budget + cap (150s with defaults). One slow venue can therefore push a run past its budget and trigger a continuation.
- **Known venue names:** expansion accepts names that agree after removing articles, punctuation, and city/state words, or that share a distinctive name fragment (including a whole three-character word such as `DC9`). It rejects other discovery matches as `known_venue_name_conflict` in the venue row's `rejection_reason` and the report's `rejection_reasons`. Even a shared street address does not allow enrichment or a new flow for that match.
- **Flyer-only venues:** a `qualified_for_flyer` venue is connected to its public Instagram account when one is found. A saved `_venue_instagram` wins. Otherwise, a website handle must match the known term's name, or the Places name when there is no matched term. It can match a distinctive word or adjacent short words, the full compact name (at least four characters after dropping a leading article and city/state words), or a distinctive three-character word with only generic or city/state words around it. A domain match alone does not establish ownership. A unique name match in the header, footer, or social blocks takes priority over a unique name match in the body. A lone site-wide handle or a unique domain-only match that fails the name check is reported as `instagram_parent_account`, with the candidate in `instagram` for manual review. Expansion does not enrich or create a term, save that handle, or create a flow for that rejection. When no website handle is selected or held for review, Places data is the fallback. A readable handle is saved with `data-machine-events/update-venue` and its profile URL goes through `extrachill-events/submit-event-source`; a venue without a term gets its canonical one first. The expansion pipeline is passed as `pipeline_id`, so a venue without events or without a city pipeline of its own still connects. Auto-approved venues get the row status `added_instagram` with `instagram`, `flow_id`, and `venue_term_id`, and count under `counts.added_instagram`, separate from `added`. An account that already has a flow or an approved submission counts as skipped. Rejections are recorded in `rejection_reason` and `rejection_reasons` as `instagram_parent_account`, `flyer_no_instagram`, `instagram_unreadable`, `instagram_pending_review`, or `instagram_submission_failed`; `instagram_detail` carries the underlying code when available. The row keeps the `qualified_for_flyer` verdict. While that verdict is current, later runs skip the venue unless `skip_existing` is false. Auto-approval needs the job to run as events staff.
- **Output:** `object {mode: string, plan: object, batch?: object}; batch is returned only in apply mode`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues expand` adapter.
- **Instagram rate limits:** An `instagram_rate_limit` error from preflight or returned directly by submission defers the venue with reason `instagram_rate_limited`. The city finishes its other candidates, then reuses its continuation chain to retry the Instagram connections without rediscovery or requalification. There are at most three connection attempts per venue (initial attempt, a retry after 45 minutes, and another after 90 more minutes if still limited), subject to the existing city continuation cap. An account that remains rate limited at the cap is rejected as `instagram_rate_limited`, not `instagram_unreadable`. A venue that was retried reports `instagram_attempts` in its final row.
- **Side effects:** Apply queues a Data Machine expansion batch; plan-only does not write. A city job that uses up its time budget with venues remaining completes with status `continued` and `continuation_job_id`. It also queues a follow-up job of the same task type and agent context, which resumes from the carried candidates, rows, counts, and rate usage without repeating discovery. A chain is capped at 10 continuations; past the cap the job fails with an explicit message.
- **Discovery budgeting:** each city is one discovery operation. Its Places queries (`plan.cities[].discovery_queries`) and Places request ceiling (`discovery_requests`, three pages per query, max 30) are reported per city and in `rate_budget.discovery_requests`. Per-city reports record `rate.discovery_requests` actually spent and an informational `room_size` per venue. A continuation reuses the carried discovery results, so it does not repeat discovery or spend more Places requests.

### `extrachill/venue-expansion-report`

- **Purpose:** Read per-city and aggregate results for venue expansion jobs.
- **Input:** `batch_job_id` (integer, optional); `job_ids` (array<integer>, optional).
- **Output:** `object {schema: string, status: string, cities_scheduled: integer, cities_reported: integer, city_statuses: object, counts: object, rejection_reasons: object, cities: array<object>}`; batch reports may also include `batch_status` and `unstarted_cities`. Continued cities are followed through `continuation_job_id` to the final merged report (`continuation_chain` lists the hops); a city stays `processing` while a continuation is pending. `cities[].instagram_waiting` lists unfinished Instagram connections with `name`, `url`, `instagram`, `reason`, `instagram_detail`, `instagram_attempts`, and `retry_at` (Unix seconds). They count toward `remaining_venues`, not `counts.rejected`. `continuation_scheduled_at` (Unix seconds, when present) is the requested start time of the delayed city continuation; the list clears as connections reach a final outcome. Failed cities carry `error` with the job status reason (`failed - <reason>`), engine error detail, and the step child job's id, status, and error. The code is `child_orphaned` when the child is still processing under a failed parent.
- **Instagram connections:** each city lists the venues it connected in `instagram_venues` (`name`, `instagram`, `flow_id`); `counts.added_instagram` totals them per city and overall.
- **Web-search failures:** City reports include `web_search_errors` and `warnings`. A small-town city with no successful web query due to a web-search failure carries the `web_search_unavailable` warning without failing Places-based expansion. Continuations preserve both fields. The aggregate `web_search_errors` maps each code to the number of cities reporting it and the first message. When there are errors, `web_search_summary` reports how many cities encountered a web-search error out of the total scheduled.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues expand-report` adapter.

### `extrachill/uncovered-venues`

Registration: [`UncoveredVenuesAbilities.php`](../inc/Abilities/UncoveredVenuesAbilities.php).

- **Purpose:** List venues that have upcoming events on the calendar but no active automatic import, for any location or network-wide. Read-only.
- **Input:** `location` (term ID, slug or name, optional; descendant locations included); `state` (string, optional, `_venue_state`; `SC` and `South Carolina` both match); `country` (string, optional, `_venue_country`; common codes and names match); `lookback_days` (integer, default 90); `min_upcoming` (integer, default 1); `limit` (integer, default 50, max 500); `offset` (integer, default 0). No filter means network-wide.
- **Coverage:** a venue is covered when an enabled, scheduled (interval not `manual`, not paused, `enabled` not false) Data Machine flow produced a published event at the venue inside the lookback window or upcoming, or is bound to the venue. Bound flows are approved event-source submissions with a venue binding (`artist_url_submissions.flow_id`, `entity_taxonomy = venue`) and `extrachill/add-venue` flows (event_import handler config `venue` term ID, or an `instagram_account` username matching `_venue_instagram`). A bound flow stops covering its venue once it has run for 7 days (or the lookback window, if shorter) inside the window without producing an event. Events with no producing flow, or whose `_datamachine_event_source` starts with `manual`, never count toward coverage.
- **Output:** `object {location: object|null, state, country, lookback_days, min_upcoming, totals: {venues_with_upcoming, uncovered, covered}, venues: array, limit, offset, has_more}`. Each venue: `term_id`, `name`, `city`, `state`, `upcoming_count`, `manual_upcoming_count`, `instagram`, `website`, `latest_automated_import` (latest post date of a flow-produced event in the window, or null), `status` (`no_flow`, `flow_inactive`: related flows are paused or manual-only, `flow_zero_yield`: a bound scheduled flow has produced nothing) and `flow_ids`. Sorted by `manual_upcoming_count` descending.
- **Scale:** fixed number of aggregate queries (grouped events, flows, submissions, bounded jobs, term meta prime), never a per-venue loop.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues uncovered` adapter.

## Commerce Seller

Registration: [`CommerceSellerAbilities.php`](../inc/Abilities/CommerceSellerAbilities.php).

### `extrachill/get-commerce-seller`

- **Purpose:** Resolve a venue or promoter as a shop seller and report whether the current user may manage its finances. Public identity resolves for anyone; finance authority is false for anonymous visitors.
- **Input:** `type` (string, required); `id` (integer, optional); `slug` (string, optional).
- **Output:** `object {type: string, id: integer, name: string, slug: string, url: string, manage_url: string, can_manage_finances: boolean}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; [API: shipping-labels](../../extrachill-api/docs/routes/shop/shipping-labels.md); [API: orders](../../extrachill-api/docs/routes/shop/orders.md); [API: products](../../extrachill-api/docs/routes/shop/products.md); [API: shipping-address](../../extrachill-api/docs/routes/shop/shipping-address.md); [API: stripe-connect](../../extrachill-api/docs/routes/shop/stripe-connect.md).

### `extrachill/list-commerce-sellers`

- **Purpose:** List venues and promoters whose finances the current user may manage.
- **Input:** No fields.
- **Output:** `object {sellers: array<object {type: string, id: integer, name: string, slug: string, url: string, manage_url: string, can_manage_finances: boolean}>}`.
- **Permission:** Current user ID must be positive.
- **Other sites:** call the contract function `extrachill_events_managed_sellers( $user_id )` for the same rows without `url`. It runs in-process and trusts the user ID it is given, so authenticate the user first. Discovery only: money-moving code still asks the Events site.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Event Perk

Registration: [`EventPerkAbilities.php`](../inc/Abilities/EventPerkAbilities.php).

### `extrachill/get-event-perk`

- **Purpose:** Get an event's RSVP perk configuration.
- **Input:** `event` (string, required).
- **Output:** Readers who can't manage the event get `ticket_codes` empty and no `hidden` types. `object {tickets_enabled: boolean, ticket_price_minor: integer, ticket_currency: string, ticket_quantity: integer, ticket_seller: object {type: string, id: integer}, ticket_types: array<object {id: string, name: string, price_minor: integer, quantity: integer, hidden: boolean}>, ticket_codes: array<object {code: string, percent_off: integer, amount_off_minor: integer, max_uses: integer, ticket_types: array<string>}>, post_id: integer, enabled: boolean, text: string, password_required: boolean, mode: string, capacity: integer, claimed: integer, checked_in: integer, spots_left: integer | null, full: boolean, allotments_enabled: boolean, image_id: integer, image_url: string, pass_image_url: string, pass_image_source: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.

### `extrachill/set-event-perk`

- **Purpose:** Enable or disable an RSVP perk on an event, set its attendee-facing description, and choose how guests get on the list (mode). Empty or omitted fields keep their current value.
- **Input:** `tickets_enabled` (boolean, optional); `ticket_price_minor` (integer, optional); `ticket_currency` (string, optional); `ticket_quantity` (integer, optional); `ticket_seller` (object {type: string, id: integer}, optional); `ticket_types` (array, optional: up to 10 types; an omitted `id` is made from the name); `ticket_codes` (array, optional: up to 50 codes, 3–32 letters, digits or dashes); `event` (string, required); `enabled` (boolean, optional); `text` (string, optional); `clear_text` (boolean, optional, default false); `mode` (string, optional); `password` (string, optional); `clear_password` (boolean, optional, default false); `capacity` (integer, optional); `image_id` (integer, optional); `allotments_enabled` (boolean, optional).
- **Output:** `object {success: boolean, event: object {tickets_enabled: boolean, ticket_price_minor: integer, ticket_currency: string, ticket_quantity: integer, ticket_seller: object {type: string, id: integer}, ticket_types: array<object {id: string, name: string, price_minor: integer, quantity: integer, hidden: boolean}>, ticket_codes: array<object {code: string, percent_off: integer, amount_off_minor: integer, max_uses: integer, ticket_types: array<string>}>, post_id: integer, title: string, enabled: boolean, text: string, password_required: boolean, mode: string, capacity: integer, allotments_enabled: boolean, image_id: integer, image_url: string, pass_image_url: string, pass_image_source: string}}`.
- **Permission:** Event managers can configure the perk. Artists without event management access can submit ticket-only changes for their own published submission, with an explicit artist seller they manage, provided the show has no seller or already uses one of their artist sellers. Ticket setup accepts venue, promoter, and artist sellers, checks seller finance authority separately from show access, and asks Shop to confirm payout readiness before opening sales or switching a live offer to another seller. This does not grant artists guest list, door, or venue access.
- **Exposure:** `show_in_rest: true`; `wp extrachill events guest-list` adapter.
- **Side effects:** Writes event perk, guest-list and ticket settings; hashes passwords and may update artwork/capacity.

## Location Event

Registration: [`LocationEventAbilities.php`](../inc/Abilities/LocationEventAbilities.php).

### `extrachill/get-location-events`

- **Purpose:** Query events by Extra Chill location taxonomy.
- **Input:** `location` (string, required); `date_start` (string, optional); `date_end` (string, optional); `limit` (integer, optional, default 50).
- **Output:** `object {location: object {term_id: integer, name: string, slug: string}, events: array<object {id: integer, title: string, date: string, start_time: string, venue: string, permalink: string}>, returned_count: integer, message: string}`.
- **Permission:** `current_user_can('read')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Managed Venue Voices

Registration: [`ManagedVenueVoicesAbilities.php`](../inc/Abilities/ManagedVenueVoicesAbilities.php).

### `extrachill/get-managed-venue-voices`

- **Purpose:** Returns public venue identities represented by the current authenticated user.
- **Input:** No fields.
- **Output:** `object {voices: array<object {reference: string, term_id: integer, name: string, slug: string, url: string, description: string}>}`.
- **Permission:** Authenticated current user; rejects any input identity claims.
- **Other sites:** call the contract function `extrachill_events_managed_venue_voices( $user_id )` for the same rows in-process. It trusts the user ID it is given, so authenticate the user first. A failed read is a `WP_Error`, never an empty list.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Venue Profile

Registration: [`VenueProfileAbilities.php`](../inc/Abilities/VenueProfileAbilities.php).

### `extrachill/get-venue-profile`

- **Purpose:** Read the canonical member-facing profile for an authorized venue.
- **Input:** `venue_term_id` (integer, required).
- **Output:** `object {term_id: integer, name: string, description: string, address: string, city: string, state: string, zip: string, country: string, phone: string, website: string, ticketing_url: string, capacity: string, logo_attachment_id: integer, logo: object {attachment_id: integer, site_id: integer, url: string, alt: string, mime_type: string, width: integer, height: integer}, revision: string}`.
- **Permission:** `TeamCapabilities::authorize('ec_access_venue', venue_term_id)`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/update-venue-profile`

- **Purpose:** Update member-editable venue fields at an expected canonical revision.
- **Input:** `venue_term_id` (integer, required); `expected_revision` (string, required); `profile` (object {name: string, description: string, address: string, city: string, state: string, zip: string, country: string, phone: string, website: string, capacity: string}, required).
- **Output:** `object {success: boolean, term_id: integer, updated_fields: array<string>, revision: string, profile: object {term_id: integer, name: string, description: string, address: string, city: string, state: string, zip: string, country: string, phone: string, website: string, ticketing_url: string, capacity: string, logo_attachment_id: integer, logo: object {attachment_id: integer, site_id: integer, url: string, alt: string, mime_type: string, width: integer, height: integer}, revision: string}}`.
- **Permission:** `TeamCapabilities::authorize('ec_access_venue', venue_term_id)`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Updates venue term/profile metadata with optimistic revision checking.

## Door Access

Registration: [`DoorAccessAbilities.php`](../inc/Abilities/DoorAccessAbilities.php).

### `extrachill/grant-door-access`

- **Purpose:** Give a person check-in access: resolve or create their account from an email (or attach an existing username) and add them to the event's venue team, or its promoter team, as a non-owner member. Never grants ownership; an existing member is left unchanged. Returns the account login and email to sanity-check, a claim link for new or unclaimed accounts, and near-match accounts when the email has no exact account.
- **Input:** `email` (string, required); `event_id` (integer, optional); `venue_term_id` (integer, optional); `promoter_term_id` (integer, optional); `team_type` (string, optional); `user_login` (string, optional).
- **Output:** `object {user_id: integer, user_login: string, email: string, created_account: boolean, membership: object {status: string, is_owner: boolean, created: boolean, version: integer, created_by_user_id: integer}, claim_url: string | null, claim_throttled: boolean, team_type: string, team_term_id: integer, near_matches: array<object {user_id: integer, user_login: string, email: string, registered: string, distance: integer}>}`.
- **Permission:** DoorAccessService resolves the team, requires an existing authenticated actor, then site admin, staff access capability, or active team membership; execution-principal scope must permit access.
- **Exposure:** `show_in_rest: true`; `wp extrachill events door-access` adapter.
- **Side effects:** Resolves/creates an account, grants non-owner team membership, and may send a claim/access email.

## Priority Event

Registration: [`PriorityEventAbilities.php`](../inc/Abilities/PriorityEventAbilities.php).

### `extrachill/grant-event-priority-boost`

- **Purpose:** Idempotently grant paid priority to a canonical event.
- **Input:** `event` (integer ID or string ID/slug, required); `external_reference` (string, required); `idempotency_key` (string, required).
- **Output:** `object {success: boolean, replayed: boolean, existing_priority_preserved: boolean, event: object {post_id: integer, title: string, slug: string, priority: boolean}, receipt: object {operation_id: string, actor_id: integer, granted_at: string}}`.
- **Permission:** Trusted commerce request, or authenticated execution actor with administrator authority.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Persists an idempotency receipt, marks the event priority and clears the priority cache.

### `extrachill/list-priority-events`

- **Purpose:** List all events marked as priority for calendar sorting.
- **Input:** No fields.
- **Output:** `object {events: array<object {post_id: integer, title: string, slug: string, date: string}>, count: integer}`.
- **Permission:** `current_user_can('edit_posts')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/set-priority-event`

- **Purpose:** Mark or unmark an event as priority for calendar sorting.
- **Input:** `event` (integer ID or string ID/slug, required); `priority` (boolean, optional, default true).
- **Output:** `object {success: boolean, event: object {post_id: integer, title: string, priority: boolean}, message: string}`.
- **Permission:** `current_user_can('edit_posts')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Updates event priority metadata and clears the priority event cache.

## Local Scene Digest Guest

Registration: [`LocalSceneDigestGuestAbilities.php`](../inc/Abilities/LocalSceneDigestGuestAbilities.php).

### `extrachill/guest-subscribe-local-scene-digest`

- **Purpose:** Ask for a city's weekly show email with only an email address. Resolves or creates a claimable account and emails a signed confirm link; the subscription is recorded only when the inbox owner confirms. See [existing guide](local-scene-weekly-digest.md).
- **Input:** `location_slug` (string, required); `email` (string, required); `referrer` (string, optional); `utm` (object, optional).
- **Output:** `object {status: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; [API: guest-digest-and-refunds](../../extrachill-api/docs/routes/events/guest-digest-and-refunds.md).
- **Side effects:** Resolves or creates a claimable account and stores local-scene subscription preferences.

### `extrachill/unsubscribe-local-scene-digest`

- **Purpose:** Resolve a signed Local Scene digest unsubscribe link. Without confirm it returns a scanner-safe confirmation page and never changes consent; with confirm it removes only that location's digest subscription. See [existing guide](local-scene-weekly-digest.md).
- **Input:** `confirm` (boolean, optional); `token` (string, optional). Other fields are ignored.
- **Output:** `object {status: string, title: string, message: string, action_html: string, html: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; [API: local-scene-digest-unsubscribe](../../extrachill-api/docs/routes/events/local-scene-digest-unsubscribe.md).
- **Side effects:** Verifies the signed token; confirmation updates subscription state.

### `extrachill/list-guest-digest-requests`

- **Purpose:** List every guest (email-only) Local Scene digest request row with its confirm-email delivery record. Emails are masked (first character and domain).
- **Input:** `status` (string, optional: `pending`, `confirmed`, `all`; default `all`).
- **Output:** `object {status: string, total: integer, requests: array}`. Each row: `user_id`, `email` (masked), `slug`, `status` (`pending`/`confirmed`), `requested_at`, `confirmed_at`, `email_status` (`queued`/`failed`/`sent`/null), `email_queued_at`, `email_action_id`, `email_error`, `email_sent_at`, `sends`, `reminded_at`. Legacy rows read missing delivery fields as null.
- **Permission:** `manage_options`.
- **Exposure:** `show_in_rest: false`; CLI: `wp extrachill events digest-requests [--status=pending|confirmed|all] [--format=table|json] --url=events.extrachill.com`.
- **Side effects:** None (read-only).

## Team Term Link Page

Registration: [`TeamTermLinkPageAbilities.php`](../inc/Abilities/TeamTermLinkPageAbilities.php).

Venue and promoter Link Pages share one management family per owner kind. Each name below exists twice, once with `venue` and once with `promoter`. The owner key is `venue_term_id` or `promoter_term_id`. Shared rules for the 16 management abilities:

- **Permission:** `authorize()` delegates to the owner class: venues need `TeamCapabilities::authorize('ec_access_venue')`, promoters need `ec_access_promoter` (an active verified promoter). The Link Pages engine reauthorizes inside each operation.
- **Exposure:** `show_in_rest: true`. The venue-settings managed workspace calls `get-*`, `provision-*` and `patch-*`; no other API or CLI callers were found.
- **Document output:** `object {created?: boolean, venue|promoter: {term_id, owner_reference, title, management_url, snapshot}, link_page: {link_page_id, css_vars, links, link_sections, bio, settings, background_image_id, background_image_url, public_url, revision, …}}`. The venue snapshot carries `location`; the promoter snapshot carries `entity_type: Organization`.
- **Concurrency:** Writes require `expected_revision`, the 64-character hex `link_page.revision` from the last read. A stale revision conflicts.
- **Bounds:** Links are at most 10 sections of 25 links each, each `{id?, link_text, link_url, expires_at?}`. `css_vars` is a closed map of Link Page CSS variables. `settings` is a closed map (`link_expiration_enabled`, `redirect_enabled`, `redirect_target_url`, `youtube_embed_enabled`, `meta_pixel_id`, `google_tag_id`, `google_tag_manager_id`, `social_icons_position`, `profile_image_shape`, `background_image_id`).

### `extrachill/provision-venue-link-page`

- **Purpose:** Create the venue's Link Page from its canonical profile, or return the existing one.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Document output.
- **Side effects:** Under the owner authority lock, creates the Link Page and its snapshot on the Link Pages storage blog if missing. Idempotent.

### `extrachill/provision-promoter-link-page`

- **Purpose:** Promoter counterpart of `extrachill/provision-venue-link-page`.
- **Input:** `promoter_term_id` (integer, required).
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/get-venue-link-page`

- **Purpose:** Read the venue's composed Link Page document.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Document output, via `ec_read_link_page()`.

### `extrachill/get-promoter-link-page`

- **Purpose:** Read the promoter's composed Link Page document.
- **Input:** `promoter_term_id` (integer, required).
- **Output:** Document output.

### `extrachill/save-venue-link-page-links`

- **Purpose:** Replace the venue Link Page's links.
- **Input:** `venue_term_id`, `links` (sections), `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** Rechecks the link bounds even on direct execution (`invalid_venue_link_page_links`), then saves through `ec_save_link_page()`.

### `extrachill/save-promoter-link-page-links`

- **Purpose:** Promoter counterpart of `extrachill/save-venue-link-page-links`.
- **Input:** `promoter_term_id`, `links`, `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/save-venue-link-page-styles`

- **Purpose:** Save the venue Link Page's style variables.
- **Input:** `venue_term_id`, `css_vars` (at least one key), `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** Saves the styles through `ec_save_link_page()`.

### `extrachill/save-promoter-link-page-styles`

- **Purpose:** Promoter counterpart of `extrachill/save-venue-link-page-styles`.
- **Input:** `promoter_term_id`, `css_vars`, `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/save-venue-link-page-settings`

- **Purpose:** Save the venue Link Page's settings.
- **Input:** `venue_term_id`, `settings` (at least one key), `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** Saves the settings through `ec_save_link_page()`.

### `extrachill/save-promoter-link-page-settings`

- **Purpose:** Promoter counterpart of `extrachill/save-venue-link-page-settings`.
- **Input:** `promoter_term_id`, `settings`, `expected_revision` (all required).
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/patch-venue-link-page`

- **Purpose:** Atomically save only the changed areas of the venue Link Page.
- **Input:** `venue_term_id`, `expected_revision` (required), plus at least one of `links`, `css_vars`, `settings`, `background_image_id` (integer ≥0), or `default_tab_id` (an existing tab ID, subject to the Link Pages tabs rollout).
- **Output:** Document output.
- **Side effects:** One save under one canonical lock; links are bound-checked first. Not idempotent.

### `extrachill/patch-promoter-link-page`

- **Purpose:** Promoter counterpart of `extrachill/patch-venue-link-page`.
- **Input:** `promoter_term_id`, `expected_revision` (required), plus at least one area as for venues, including `default_tab_id`.
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/refresh-venue-link-page-snapshot`

- **Purpose:** Rebuild the Link Page's stored snapshot from the venue's canonical profile.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Document output.
- **Side effects:** Rewrites the snapshot under the owner authority lock. Idempotent.

### `extrachill/refresh-promoter-link-page-snapshot`

- **Purpose:** Promoter counterpart of `extrachill/refresh-venue-link-page-snapshot`.
- **Input:** `promoter_term_id` (integer, required).
- **Output:** Document output.
- **Side effects:** As for venues.

### `extrachill/get-venue-link-page-analytics`

- **Purpose:** Read views and clicks for the venue Link Page.
- **Input:** `venue_term_id` (integer, required); `date_range` (integer 1–90, default 30), `start_date`, `end_date` (`YYYY-MM-DD`, optional).
- **Output:** `object {start_date, end_date, days, summary: {total_views, total_clicks}, chart_data: {labels, datasets}, top_links: array<{text, identifier, clicks}>}`. Fails with `analytics_unavailable` (503) when no provider answers the `extrachill_get_link_page_analytics` filter.

### `extrachill/get-promoter-link-page-analytics`

- **Purpose:** Promoter counterpart of `extrachill/get-venue-link-page-analytics`.
- **Input:** `promoter_term_id` (integer, required); `date_range`, `start_date`, `end_date` (optional).
- **Output:** As for venues.

### `extrachill/list-approved-promoters`

- **Purpose:** List the bounded public projection of active verified Events promoters.
- **Input:** No fields.
- **Output:** `object {promoters: array<object {name: string, slug: string, description: string, website: string, profile_url: string, link_page_url: string, promoter_term_id: integer}>, count: integer}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Market Report

Registration: [`MarketReportAbilities.php`](../inc/Abilities/MarketReportAbilities.php).

### `extrachill/market-report`

- **Purpose:** Generate a market overview for event calendar locations with traffic, events, venues, and flow data.
- **Input:** `location` (string, optional); `days` (integer, optional); `limit` (integer, optional); `sort` (string, optional).
- **Output:** `object {success: boolean, locations: array<object {name: string, slug: string, term_id: integer, events: integer, upcoming_events: integer, venues: integer, flows: object {venue_scrapers: integer, ticketmaster: integer, dice: integer, total: integer}, ga: object {sessions: integer, pageviews: integer}, gsc: object {clicks: integer, impressions: integer, position: number}, opportunity_score: number}>, summary: object {total_locations: integer, total_events: integer, total_venues: integer, total_flows: integer}}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events` adapter.

Market demand includes both `/location/` archives and `/events/<slug>/` pages (up to 25,000 rows per source/provider). Event slugs from both providers are resolved together in one database query to published `data_machine_events` posts and their `location` terms. Child terms roll up to reported ancestor markets, deduplicated per event/market; unmatched URLs are ignored. A location filter still includes demand assigned to its descendants.

Both `ga` and `gsc` include `archive` and `events` objects with the same metric fields as their parent. Existing parent fields remain the combined totals (GA sessions are summed page-level sessions, not deduplicated users/sessions across pages). GSC position is impression-weighted across both sources. Empty sources have zero-valued metrics. CLI `event_impr` and `event_clicks` expose event-page search demand alongside combined `gsc_impr` and `gsc_clicks`.

Opportunity formula (unchanged except for combined demand): `(5 * ga.sessions + 0.5 * gsc.impressions + 0.1 * events) * (10 / max(1, venue_scrapers + 1))`, rounded to one decimal. Venues and clicks do not affect the score.

Tests: `tests/Unit/Abilities/MarketReportAbilitiesTest.php`, in the `managed-wordpress` suite.

Each location also carries `subscriptions` (`digest_subscribers`, `pending_guest_requests`, `new_digest_subscribers` in the `days` window, and `venue_update_subscribers` summed over the location's venues) and `calendar_demand` (`archive_landings`, `zero_result_landings`, and `zero_result_scope_queries` from human `calendar_query` events; venue archives roll up to their locations). The top-level `uncovered_demand` lists location and venue archives with zero-result human traffic, ranked by count and capped at 50. Sort by `subscribers` or `demand`. Subscriber counts come from the counts-only `extrachill_users_entity_subscription_counts()` reader; calendar demand comes from `extrachill_analytics_calendar_archive_demand()`. Both degrade to zero when their owning plugin is absent.

### `extrachill/local-scene-digest-subscriber-summary`

- **Purpose:** Network-wide Local Scene digest demand: confirmed subscribers summed across cities, the number of cities with at least one subscriber, and pending guest requests. Counts only; never returns an audience.
- **Input:** none.
- **Output:** `object {total_subscribers: integer, cities: integer, pending_guest_requests: integer}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true` (admin-only via the permission callback). Read by `wp extrachill platform health` for the events site `digest_subscribers` cell. Runs in-process on the events site; from any other `--url` it reads `GET /wp-abilities/v1/abilities/extrachill/local-scene-digest-subscriber-summary/run` on the events site through `ec_cross_site_rest_request()`.

## Where To Play

Registration: [`WhereToPlayAbilities.php`](../inc/Abilities/WhereToPlayAbilities.php). Logic: [`inc/core/WhereToPlay/`](../inc/core/WhereToPlay/).

### `extrachill/booking-intel-query`

- **Purpose:** The free "Where should my band play?" lookup (extrachill#2251). For a reference artist and a city, it returns the rooms in that city that book comparable bills, ranked by fit and never by fame, plus local acts to share a bill with.
- **Input:** `artist` (artist term slug, required); `city` (location term slug, required); `venue_limit` (integer 1–10, default 8); `act_limit` (integer 1–10, default 8). No additional properties.
- **Output:** `object {reference, city, window_months, venues: array<object {venue_id, name, slug, url, tier, comparable_bills, shows_in_window, recent_bills, promoters, action: object {type: inquiry|contact|claim, label, url, claim_url, contact_type?: email|url}}>, acts: array<object {name, slug, url, shared_bills, shared_rooms, local_support}>, cached}`. Output never includes follower counts or other popularity fields.
- **Permission:** Public (`__return_true`); no account needed. Anonymous callers are limited to 20 lookups/hour per IP and signed-in users to 120/hour, both through `extrachill_rate_limit_admit`. A limiter outage fails closed (503). WP-CLI skips the limiter.
- **Exposure:** `show_in_rest: true`. `GET /extrachill/v1/where-to-play` (extrachill-api) returns 429 with `Retry-After`. `wp extrachill events where-to-play <artist> <city>` (extrachill-cli). Page at `/where-to-play/` on the events site.

Ranking ([`WhereToPlayRanker`](../inc/core/WhereToPlay/WhereToPlayRanker.php)): a city bill scores at its strongest signal, in this order: co-bill with an act the reference shared a bill with (3), the reference itself (2), an act from the reference's out-of-town rooms (1.5), a genre match (0.5). A venue's score is its bill points × tier weight × (0.5 + 0.5 × the share of its shows that fit). Small tiers weigh more (`listening_room`, `bar_gig`, `club`) and `concert_hall`/`amphitheater` weigh less. At most two big rooms are listed. Ties go to the smaller room. Acts rank by 3·co-bills + shared rooms + 0.5·genre bills. Local Support candidates (`extrachill/artist-query-local-support-candidates`, producer `booking_intel`) get a 1.5× boost.

Bounds ([`WhereToPlayGraph`](../inc/core/WhereToPlay/WhereToPlayGraph.php)): every read joins `datamachine_event_dates` with a date window. The reference uses −24/+6 months and the city uses −12/+3 months. City reads are scoped to the city term and its children, and capped at 1,500 events. Grouped counts run only over explicit venue/artist ID lists. Results are cached for 12 hours per (reference, city, limits). Venue actions are resolved after the cache, so turning booking on shows up immediately.

Actions, in precedence order: `inquiry` > `contact` > `claim`. Each venue's fallback action is `claim` ("Tell this venue about Extra Chill", plus the managing-a-venue docs link). extrachill-booking swaps in `inquiry` ("Send booking inquiry") through `extrachill_events_where_to_play_venue_action` when booking is enabled. The link carries `ec_from=where-to-play` and points at the venue's `#booking-inquiry` form. Events never reads booking state. When there is no inquiry but the venue's own website publishes a booking contact (see below), the action is `contact` ("Contact for booking"): `url` is `mailto:<email>` (preferred, `contact_type: email`) or the booking page URL (`contact_type: url`); `claim_url` stays as the secondary link. Venues with neither keep the `claim` fallback unchanged.

Analytics: `booking_intel_lookup` (server, one per answered lookup; carries `inquiry_ready` and `contact_ready` counts) and `booking_intel_inquiry_sent` (server, from extrachill-booking, once per inquiry receipt that came from the lookup). Venue views are browser `cta_click` events with `cta=booking_intel_venue_view`. Contact clicks are `cta_click` events with `cta=where_to_play_contact_clicked` and label `venue:<venue_id> type:<email|url>`; the address itself is never recorded (mailto destinations fall back to the current page).

### Venue booking contacts

Registration: [`VenueContactAbilities.php`](../inc/Abilities/VenueContactAbilities.php). Logic: [`VenueContactDiscovery`](../inc/core/WhereToPlay/VenueContactDiscovery.php) (fetch, storage, scheduling) and the pure [`VenueContactParser`](../inc/core/WhereToPlay/VenueContactParser.php) (extrachill#2420).

Discovery fetches the venue's `_venue_website` home page plus at most two same-site booking/contact links (3 requests total, 8s timeout, plain `wp_remote_get`, no bot-block evasion). It keeps only a PUBLIC booking contact published by the venue: an email whose local part says booking/talent, or whose nearby text says booking / book a show / talent buying (info@, hello@ and private-events/tickets inboxes never match without booking context), otherwise a same-site booking page, or a Google Forms/Typeform/JotForm/Airtable link labelled booking. Other external links are neither fetched nor stored. Nothing is guessed or constructed. Results are venue term meta: `_venue_booking_email`, `_venue_booking_url`, `_venue_booking_contact_checked_at` (always stamped, even when nothing is found or the fetch fails; a failed fetch keeps earlier finds).

Lazy and bounded: each where-to-play lookup queues `extrachill_events_discover_venue_booking_contact` (Action Scheduler, group `extrachill-events`, unique per venue) for at most 3 non-inquiry venues that were never checked or were checked 90+ days ago.

#### `extrachill/venue-booking-contact-discover`

- **Purpose:** Check one venue's website and store its booking contact.
- **Input:** `venue` (term ID or slug, required); `force` (bool, default true); `dry_run` (bool, default false; fetches and parses, writes nothing).
- **Output:** `object {venue_id, name, status: found_email|found_url|none|no_website|error|skipped, email, url, requests, message}`.
- **Permission:** `manage_options` or WP-CLI. Not exposed over REST.

#### `extrachill/venue-booking-contact-backfill`

- **Purpose:** Run discovery over venues with a website.
- **Input:** `limit` (1–500, default 25); `city` (location term slug; includes child locations: venues used by events in that location); `force` (bool; recheck venues checked in the last 90 days); `dry_run` (bool).
- **Output:** `object {results: array<discover output>, summary: {checked, found_email, found_url, none, error}}`.
- **Permission:** `manage_options` or WP-CLI. CLI: `wp extrachill venues booking-contact <venue>` and `wp extrachill venues booking-contact --backfill --limit=N [--city=<slug>] [--force] [--dry-run]`.

Tests: `tests/Unit/WhereToPlay/`, in the `managed-wordpress` suite.

## Pending Event Submissions

Registration: [`PendingEventSubmissionsAbility.php`](../inc/Abilities/PendingEventSubmissionsAbility.php).

### `extrachill/pending-event-submissions`

- **Purpose:** List public event submissions awaiting review.
- **Input:** No fields.
- **Output:** `array of pending submission review rows, sorted by event proximity then waiting time`.
- **Permission:** `current_user_can('edit_others_posts')`.
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Events Bot:** submissions are first reviewed by the events-bot agent in an ephemeral Data Machine workflow (job source `events_bot_review`), which records its decision through `extrachill/events-bot-review-decision`. The daily digest lists pending submissions only. See [Public event submission review](event-submission-review.md#events-bot-review).

### `extrachill/events-bot-review-decision`

Registration: [`EventSubmissionAutoReview.php`](../inc/Abilities/EventSubmissionAutoReview.php).

- **Purpose:** The Events Bot's decision tool (`events_bot_review_decision`) for one pending event submission: approve/reject resolve its pending action through `agents/resolve-pending-action`; escalate leaves it pending for a human.
- **Input:** `post_id`, `decision` (`approve`, `reject`, `escalate`), `rationale`, `checks` (per-check `{status, detail}`; unreadable source checks can also supply `reason: source_unreadable` for the opt-in repeat-submitter policy).
- **Output:** the resolver result, or `{success, decision: escalate}`; `WP_Error` when refused (missing evidence, kill switch off, incomplete checks, venue city mismatch, unjustified reject).
- **Permission:** the configured Events Bot agent context, or `PermissionHelper::can_manage()`.
- **Exposure:** `show_in_rest: false`; Data Machine pipeline tool `events_bot_review_decision`. The review workflow also projects `data-machine-events/get-event`, `get-venue`, `get-venue-events` and `query-events` as `events_get_event`, `events_get_venue`, `events_get_venue_events` and `events_query_events`.

### `extrachill/events-bot-correct-submission`

Registration: [`EventSubmissionAutoReview.php`](../inc/Abilities/EventSubmissionAutoReview.php).

- **Purpose:** Apply a source-backed correction to a pending public event submission before deciding.
- **Input:** `post_id`, `field` (`venue_city`, `venue_state`, `venue_address`, `performer`, `ticket_url`), `value` (string), `evidence` (source quote or event listing URL). For `performer`, supply the name the listing identifies as organizer, not a replacement performer.
- **Output:** `{success, corrected_fields}` or `WP_Error`. Attempting to correct a shared venue requires escalation.
- **Permission:** The configured Events Bot agent context or a Data Machine manager. Disabled when the bot's auto-decisions are off.
- **Exposure:** `show_in_rest: false`; Data Machine pipeline tool `events_bot_correct_submission`.
- **Side effects:** Updates the eligible venue field or Event Details block, removes only the matching organizer's artist relationship when applicable, and appends the correction audit entry to post meta.

## Qualify Digest

Registration: [`QualifyDigestAbilities.php`](../inc/Abilities/QualifyDigestAbilities.php).

### `extrachill/qualify-digest`

- **Purpose:** Render and (optionally) send the weekly qualify v2 activity digest email.
- **Input:** `since` (string, optional, default "1 week ago"); `recipient` (string, optional, default ""); `format` (string, optional, default "html"); `dry_run` (boolean, optional, default false).
- **Output:** `object {window_start: string, window_end: string, recipient: string, sent: boolean, dry_run: boolean, counts: object, body: string}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** Unless dry-run, queues a digest email through `datamachine/send-email-queued` and logs the outcome. Data Machine only queues mail for an identified user or the system, so the weekly `QualifyDigestSystemTask` runs the ability as the system; for other callers without a user, the result is `sent: false`.

## Venue Qualification

Registration: [`VenueQualificationAbilities.php`](../inc/Abilities/VenueQualificationAbilities.php).

### `extrachill/qualify-venue`

- **Purpose:** Test if a venue website has scrapable events by running the actual universal web scraper against it.
- **Input:** `url` (string, optional); `name` (string, optional); `flow_id` (integer, optional); `persist_verdict` (boolean, optional, default true); `deadline` (number, optional, absolute Unix timestamp); `timeout_seconds` (number, optional, ignored when `deadline` is set). With a deadline, qualification checks it before the homepage fetch and each candidate URL, clamps every HTTP request timeout to the time left, and returns a non-persisted `timeout` verdict (`timed_out: true`) when it is hit.
- **Linked event pages:** The candidate walk fetches one page per candidate and follows no detail links. If the walk does not qualify a structured source, the qualifier retries up to two reachable listings that yielded raw HTML, a vision flyer, or an empty scrape (`scraper_failed` with `Scraper returned no results.`). Transport failures, fetch blocks, and attempts that found structured events are not retried. Known listing paths (including `/events.php`) rank ahead of the homepage and generic paths, regardless of the walk outcome. Each retry can follow up to eight detail links within the shared scraper attempt cap and per-venue deadline. Two or more structured events qualify the venue with the listing as `events_url`; fewer leave the walk's verdict intact, including a flyer verdict. The pass runs before the headless render retry and records its findings in `fingerprint.detail_follow_pass`; an unsupported source with linked events below the threshold is reported by `qualify-stats` in the `extractor` cohort.
- **Dice platforms:** `fingerprint.platforms_detected` lists `dice_fm` for any Dice link or widget, and also `dice_widget` when the page calls `DiceEventListWidget.create(`. Only `dice_widget` has a scraper extraction method, so an unqualified widget page is an `extractor` cohort and plain `dice.fm/event/` links are not.
- **Output:** `object {qualified: boolean, verdict: string, events_url: string, method: string, event_count: integer, fingerprint: object, improvement_hint: string, agent_guidance: string, warnings: array<any>, production_context: object, repair_proposal: object | null}`.
- **Permission:** `current_user_can('manage_options')`. Scheduled rechecks (`dme/qualify_recheck`) have no user, so `QualifyRecheckHandler` grants permission for that one call through `QualifyFingerprinter::execute_trusted_ability()`.
- **Exposure:** `show_in_rest: true`; `wp extrachill venues` adapter; `wp extrachill venues requalify-pending` adapter; `wp extrachill venues requalify-flow` adapter.
- **Side effects:** Fetches remote pages and runs extraction/qualification; may persist verdicts and use vision fallback.

## Event Location Alignment

Registration: [`EventLocationAlignmentAbilities.php`](../inc/Abilities/EventLocationAlignmentAbilities.php).

### `extrachill/reconcile-event-locations`

- **Purpose:** Audit or repair event location taxonomy assignments so they align with the venue city.
- **Input:** `apply` (boolean, optional, default false); `post_ids` (array<integer>, optional); `limit` (integer, optional, default 500); `offset` (integer, optional, default 0); `include_matches` (boolean, optional, default false).
- **Output:** `object {checked_count: integer, mismatch_count: integer, fixed_count: integer, unresolved_count: integer, flow_fallback_count: integer, results: array<object {post_id: integer, title: string, venue: string, venue_city: string, assigned_location: string, expected_location: string, flow_id: integer, flow_config_location: string, status: string, reason: string}>, message: string}`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: true`; `wp extrachill events` adapter; `wp extrachill events flows repair-locations` adapter.
- **Side effects:** With apply enabled, changes event location assignments; otherwise reports mismatches.

## Festival Term Repair

Registration: [`FestivalTermRepairAbilities.php`](../inc/Abilities/FestivalTermRepairAbilities.php). Registered only when the festival rules and Data Machine Events are loaded. See [Festival Rules](integration/festival-rules.md#operator-repair).

### `extrachill/repair-festival-terms`

- **Purpose:** List events whose festival term was derived from an ordinary word, remove the certain ones, or put removed terms back.
- **Input:** `apply` (boolean, optional, default false); `restore` (boolean, optional, default false; needs `event_ids`, excludes `apply`); `festival_id` (integer, optional); `event_ids` (array<integer>, optional). A filter that is present but holds no ID is refused, as is any unknown field.
- **Output:** `object {rows: array<object {event_id: integer, title: string, date: string, festival_id: integer, festival: string, venue: string, artists: string, reason: string, removable: boolean}>, removed: integer, failed: array<integer>, restored: array<object {event_id: integer, result: string}>}`. `rows` is empty for a restore. `result` is `restored`, `no_record` or `failed`.
- **Permission:** `current_user_can('manage_options')`.
- **Exposure:** `show_in_rest: false`; `wp extrachill events repair-festival-terms` adapter.
- **Side effects:** With `apply`, removes the festival term from removable rows and records it in post meta. With `restore`, puts recorded terms back and marks them as kept.

## Event Submission

Registration: [`EventSubmissionAbilities.php`](../inc/Abilities/EventSubmissionAbilities.php).

### `extrachill/submit-event`

- **Purpose:** Process an event submission from the public form. Validates input, stores flyers, and executes an ephemeral Data Machine workflow. See [existing guide](event-submission-review.md).
- **Input:** `event_title` (string, optional); `event_date` (string, optional); `event_time` (string, optional); `venue_name` (string, optional); `venue_term_id` (integer, optional); `event_city` (string, optional); `event_lineup` (string, optional); `event_link` (string, optional); `notes` (string, optional); `contact_name` (string, optional); `contact_email` (string, optional); `flyer` (object, optional).
- **Output:** `object {message: string, job_id: integer}`.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: false`; API/CLI: none found.
- **Side effects:** May create a claimable account, runs a submission workflow, handles flyer media and sends submission notifications.

## Venue Graphics

Registration: [`VenueGraphicsAbilities.php`](../inc/Abilities/VenueGraphicsAbilities.php).

### `extrachill/venue-graphics-build`

- **Purpose:** Render Instagram-ready carousel slides of one authorized venue's upcoming shows for a date range. Returns the slides as PNG data URIs.
- **Input:** `venue_term_id` (integer, required); `date_start` (string, required); `date_end` (string, required); `layout` (string, optional); `title` (string, optional).
- **Output:** `object {success: boolean, venue_term_id: integer, venue_name: string, date_start: string, date_end: string, layout: string, title: string, total_events: integer, slide_count: integer, slides: array<object {filename: string, data_uri: string}>}`.
- **Permission:** `TeamCapabilities::authorize('ec_access_venue', venue_term_id)`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Priority Term

Registration: [`PriorityTermAbilities.php`](../inc/Abilities/PriorityTermAbilities.php).

### `extrachill/list-priority-venues`

- **Purpose:** List all venues marked as priority for calendar sorting.
- **Input:** No fields.
- **Output:** `object {venues: array<object {term_id: integer, name: string, slug: string}>, count: integer}`.
- **Permission:** `current_user_can('manage_categories')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/set-priority-venue`

- **Purpose:** Mark or unmark a venue as priority for calendar sorting.
- **Input:** `venue` (string, required); `priority` (boolean, optional, default true).
- **Output:** `object {success: boolean, venue: object {term_id: integer, name: string, priority: boolean}, message: string}`.
- **Permission:** `current_user_can('manage_categories')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Updates venue priority and invalidates its priority cache.

### `extrachill/list-priority-promoters`

- **Purpose:** List all promoters whose events are automatically marked as priority.
- **Input:** No fields.
- **Output:** `object {promoters: array<object {term_id: integer, name: string, slug: string}>, count: integer}`.
- **Permission:** `current_user_can('manage_categories')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/set-priority-promoter`

- **Purpose:** Mark or unmark a promoter as priority. Events from priority promoters are automatically marked as priority events.
- **Input:** `promoter` (string, required); `priority` (boolean, optional, default true).
- **Output:** `object {success: boolean, promoter: object {term_id: integer, name: string, priority: boolean}, events_flagged: integer, message: string}`.
- **Permission:** `current_user_can('manage_categories')`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Updates promoter priority/cache; enabling flags upcoming published events, while disabling does not clear existing event flags.

## Ticket

Registration: [`TicketAbilities.php`](../inc/Abilities/TicketAbilities.php).

### `extrachill/get-event-ticket-offer`

- **Purpose:** get-event-ticket-offer See [existing guide](paid-tickets.md).
- **Input:** `event` (string | integer, required); `code` (string, optional, case-insensitive).
- **Output:** `object {event_id: integer, title: string, url: string, enabled: boolean, price_minor: integer, currency: string, remaining: integer | null, sale_open: boolean, seller: object {type: string, id: integer}, ticket_types: array<object {id: string, name: string, price_minor: integer, unit_price_minor: integer, remaining: integer | null, code_applies: boolean}>, code: object {code: string, percent_off: integer, amount_off_minor: integer, max_uses: integer, ticket_types: array<string>} | null, code_invalid: boolean}`. `ticket_types` lists buyer-visible types (hidden types only when `code` unlocks them) with `unit_price_minor` after the code. A legacy single-price offer reads as one `general` type. `price_minor` is the cheapest public type. `sale_open` also needs a buyable type. Codes themselves are never listed.
- **Permission:** Always allowed by the callback (no authentication check).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/get-calendar-ticket-offers`

- **Purpose:** Read the current native ticket state for calendar cards without embedding inventory or prices in cached page HTML.
- **Input:** `events` (required array of up to 30 event IDs or slugs).
- **Output:** `object {offers: array<object {url: string, state: open|sold_out|cancelled, label: string}>}`. Open offers show the lowest currently available public ticket price, without applying codes or temporary checkout holds. Events without an applicable public offer are omitted.
- **Permission:** Public, read-only. Only published, non-password-protected events are included.
- **Exposure:** `show_in_rest: true`; use the core abilities run route with GET.

### `extrachill/get-event-ticket-seller`

- **Purpose:** Resolve the seller for Shop's refund and order report permission checks, even for an unpublished event.
- **Input:** `event` (positive integer, required).
- **Output:** `object {seller: object {type: string, id: integer} | null}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/issue-ticket-passes`

- **Purpose:** issue-ticket-passes See [existing guide](paid-tickets.md).
- **Input:** `event` (string | integer, required); `quantity` (integer, required); `name` (string, required); `email` (string, required); `idempotency_key` (string, required); `order_reference` (string, required); `payment_reference` (string, required); `ticket_type` (string, optional, default `general`). The type's own quantity is enforced with show capacity; a type removed after payment still issues.
- **Output:** `object {status: issued|sold_out|show_unavailable, passes: array<object {code: string, url: string}>, emails_failed: integer}`. Cancelled, unpublished and disabled shows return `show_unavailable` without issuing passes.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Issues idempotent ticket pass rows and emails newly issued passes; `emails_failed` counts emails that could not be queued.

### `extrachill/get-ticket-order-status`

- **Purpose:** get-ticket-order-status See [existing guide](paid-tickets.md).
- **Input:** `order_reference` (string, required).
- **Output:** `object {event_id: integer, passes: array<object {code: string, status: string, url: string}>, any_redeemed: boolean, refundable: boolean}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/revoke-ticket-passes`

- **Purpose:** revoke-ticket-passes See [existing guide](paid-tickets.md).
- **Input:** `order_reference` (string, required); `reason` (string, required).
- **Output:** `object {revoked: integer}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Revokes order passes; dispute handling notifies seller owners and preserves redeemed check-ins.

### `extrachill/restore-ticket-passes`

- **Purpose:** restore-ticket-passes See [existing guide](paid-tickets.md).
- **Input:** `order_reference` (string, required); `reason` (string, required); `email` (string, optional).
- **Output:** `object {restored: integer}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Restores order passes and optionally emails restored passes.

### `extrachill/notify-commerce-seller`

- **Purpose:** notify-commerce-seller See [existing guide](paid-tickets.md).
- **Input:** `seller` (object {type: string, id: integer}, required); `subject` (string, required); `preheader` (string, optional); `body_html` (string, required); `cta_url` (string, optional); `cta_label` (string, optional).
- **Output:** `object {sent: integer}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Emails seller owners the supplied commerce notification.

### `extrachill/resend-ticket-pass-emails`

- **Purpose:** resend-ticket-pass-emails See [existing guide](paid-tickets.md).
- **Input:** `order_reference` (string, required); `email` (string, required).
- **Output:** `object {emailed: integer, failed: integer}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Emails the order's active passes to the buyer again (not idempotent).

### `extrachill/email-recovered-ticket-passes`

- **Purpose:** Send one recovery email containing active passes for the supplied paid ticket orders.
- **Input:** `order_references` (array of strings, required); `email` (string, required). Shop scopes the references to this billing address before calling.
- **Output:** `object {queued: boolean}`.
- **Permission:** Verified ticket service authority (`extrachill_events_ticket_has_service_authority`).
- **Exposure:** `show_in_rest: true`; Shop service only.
- **Side effects:** Queues one email grouped by show when any of the references have active passes (not idempotent).

## Managed Event

Registration: [`ManagedEventAbilities.php`](../inc/Abilities/ManagedEventAbilities.php). The names are the `LIST_ABILITY` and `UPDATE_ABILITY` class constants. Scope rules are described in [promoter authority](promoter-authority.md#managed-events).

### `extrachill/list-managed-events`

- **Purpose:** List published events at venues where the user is an active venue-team member, or tagged with a promoter where they are an active promoter member.
- **Input:** All optional: `when` (`upcoming` default, `past`, `any`), `date_from`, `date_to` (`YYYY-MM-DD`), `venue_term_id`, `promoter_term_id`, `scope` (`mine` default, `all`), `limit` (1–100, default 20), `page` (default 1). Filters narrow the user's scope; they never widen it.
- **Output:** `object {events: array<{id, title, start, end, venue, promoters, permalink, guest_list: {enabled, mode, password_required}}>, managed: {all, venues, promoters}, total, page, limit}`.
- **Permission:** A signed-in user whose agent principal ceiling admits `read`. `scope: all` also requires `edit_others_posts`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found (intended for agents through the Extra Chill MCP).

### `extrachill/update-managed-event`

- **Purpose:** Edit the details of an event the user manages.
- **Input:** `event` (integer, required); optional `startDate`, `startTime`, `endDate`, `endTime`, `description`, `price`, `ticketUrl`, `eventStatus` (`EventScheduled`, `EventPostponed`, `EventCancelled`, `EventRescheduled`), `eventType` (event-type vocabulary). Send at least one field. Venue and promoter are rejected.
- **Output:** `object {success: boolean, event_id: integer, status: updated|no_change, updated_fields: array<string>, warnings: array}`.
- **Permission:** The managed scope must cover the event, and the event must be published unless the user has `edit_others_posts`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Applies the update through Data Machine Events' `EventUpdateAbilities::executeUpdateEvent()`. When something changed, the event is marked human-owned (`EventOwnership::markHumanOwned()`), so later imports only fill empty fields.

## Promoter Workspace

Registration: [`PromoterWorkspaceAbilities.php`](../inc/Abilities/PromoterWorkspaceAbilities.php). Both abilities are read-only and need only an effective signed-in user (`TeamAuthorization::effective_user_id()`); results cover only identities that user holds.

### `extrachill/list-managed-workspace-identities`

- **Purpose:** List the venue and promoter identities the user can manage.
- **Input:** No fields.
- **Output:** `object {actor: {id, name}, identities: array<{reference: "venue:N"|"promoter:N", type, id, name, is_owner, permissions}>}`. Permissions are drawn from `access_venue`, `manage_members`, `manage_finances`, `access_promoter`.
- **Permission:** Signed-in user.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/resolve-managed-workspace-context`

- **Purpose:** Resolve the selected workspace identity and its context.
- **Input:** `selected_reference` (string, required; `""`, `venue:N` or `promoter:N`).
- **Output:** `object {actor, identities, selection: {reference, state: active|empty|stale|denied, type?, id?, reason?}, promoter: identity + link_page {status: available|not_provisioned|unavailable, management_url} | null, venue: identity|null, granted_venues: [], promoter_relationships: []}`.
- **Permission:** Signed-in user.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

## Venue Calendar Feed

Registration: [`VenueCalendarFeedAbilities.php`](../inc/Abilities/VenueCalendarFeedAbilities.php). All four take `venue_term_id` and return the feed state `object {venue_term_id, bound, feed_url, status: active|paused|error|"", last_synced, last_error, event_count?, created?, updated?, unchanged?, cancelled?, skipped?, excluded?}`. Permission is `current_user_can('ec_access_venue', venue_term_id)`. Exposure is `show_in_rest: true`; the venue-settings Calendar feed tab calls them.

### `extrachill/get-venue-calendar-feed`

- **Purpose:** Read the venue's feed binding and sync state.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Feed state.
- **Permission:** `ec_access_venue`.
- **Exposure:** `show_in_rest: true`; Calendar feed tab.

### `extrachill/set-venue-calendar-feed`

- **Purpose:** Bind a public ICS feed to the venue.
- **Input:** `venue_term_id` (integer), `feed_url` (string; `webcal://` is normalized to `https://`), both required.
- **Output:** Feed state plus `event_count`, the number of importable entries found.
- **Permission:** `ec_access_venue`.
- **Exposure:** `show_in_rest: true`; Calendar feed tab.
- **Side effects:** Fetches the URL (15 s timeout) and rejects unreachable, non-2xx, oversized or non-calendar responses. It then stores the URL in term meta with status `active` and clears the last error.

### `extrachill/sync-venue-calendar-feed`

- **Purpose:** Import the bound feed now.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Feed state merged with sync counts.
- **Permission:** `ec_access_venue`.
- **Exposure:** `show_in_rest: true`; Calendar feed tab.
- **Side effects:** Fails with `venue_calendar_feed_not_bound` when no feed is bound. Reactivates a paused or errored binding, then runs `VenueCalendarFeedSync::sync_venue()`. That sync upserts only events whose source is this venue's feed.

### `extrachill/remove-venue-calendar-feed`

- **Purpose:** Remove the venue's feed binding.
- **Input:** `venue_term_id` (integer, required).
- **Output:** The cleared feed state.
- **Permission:** `ec_access_venue`.
- **Exposure:** `show_in_rest: true`; Calendar feed tab.
- **Side effects:** Deletes the binding term meta (URL, status, last synced, last error). Imported events are kept.

## Promoter Authority

Registration: [`PromoterAuthorityAbilities.php`](../inc/Abilities/PromoterAuthorityAbilities.php). The verification and membership model is described in [promoter authority](promoter-authority.md). Every operation is `show_in_rest: true` with no API/CLI caller found. Execution reauthorizes with the same capability as the permission callback, using `TeamAuthorization::effective_user_id()`.

- **Organization object:** `{id, promoter_term_id, status: active|revoked, version, verified_by_user_id, verified_at, updated_at, revoked_by_user_id, revoked_at}`.
- **Membership object:** `{id, promoter_term_id, user_id, is_owner, status, version, created_by_user_id, created_at, updated_at, …}`.
- **Invitation object:** `{id, public_id, team_term_id, team_type, user_id, is_owner, status, version, invited_by_user_id, created_at, updated_at, expires_at, resolved_at, delivery_status, delivery_attempts, delivered_at, display_name?, email?, delivery_queued?, account_created?}`.

### `extrachill/verify-promoter-organization`

- **Purpose:** Verify a promoter term, optionally bootstrapping its first owner.
- **Input:** `promoter_term_id` (integer, required); `owner_user_id` (integer, optional).
- **Output:** `object {organization, membership: membership|null}`.
- **Permission:** `ec_verify_promoter` (site administrator).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Writes `_ec_promoter_status` and `_ec_promoter_verification` term meta; creates the owner membership when `owner_user_id` is given.

### `extrachill/revoke-promoter-organization`

- **Purpose:** Revoke a verified promoter while preserving its history.
- **Input:** `promoter_term_id`, `expected_version` (integers, required).
- **Output:** Organization object.
- **Permission:** `ec_revoke_promoter` (site administrator).
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Marks the organization revoked. Revoked organizations accept no membership changes.

### `extrachill/create-promoter-membership`

- **Purpose:** Add an existing network user to a verified promoter.
- **Input:** `promoter_term_id`, `user_id` (integers), `is_owner` (boolean), all required.
- **Output:** Membership object.
- **Permission:** `ec_manage_promoter_members`: a site administrator, or an active owner of that promoter.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Inserts a `promoter` row in `ec_team_members`. Fails if more than 100 rows are stored.

### `extrachill/update-promoter-membership`

- **Purpose:** Set or clear a member's owner flag.
- **Input:** `promoter_term_id`, `user_id`, `is_owner`, `expected_version` (all required).
- **Output:** Membership object.
- **Permission:** `ec_manage_promoter_members`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Versioned update. An owner cannot demote the final active owner; administrators can.

### `extrachill/revoke-promoter-membership`

- **Purpose:** Revoke a promoter membership.
- **Input:** `promoter_term_id`, `user_id`, `expected_version` (all required).
- **Output:** Membership object.
- **Permission:** `ec_manage_promoter_members`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Versioned revocation; the row is preserved. The same final-owner rule applies.

### `extrachill/set-promoter-membership-access`

- **Purpose:** Switch a non-owner promoter member's access on or off; the promoter counterpart of `extrachill/set-venue-membership-access` on the same `ec_team_members` primitive.
- **Input:** `promoter_term_id`, `user_id`, `enabled` (boolean), `expected_version` (all required).
- **Output:** Membership object (includes `access_changed_by_user_id`, `access_changed_at`).
- **Permission:** `ec_manage_promoter_members`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Versioned status change between `active` and `paused`; the same owner and self-switch rules apply. Emits `extrachill_events_promoter_authority_changed` with `membership_access_updated`.

### `extrachill/list-promoter-memberships`

- **Purpose:** List the preserved membership records of one promoter.
- **Input:** `promoter_term_id` (integer, required).
- **Output:** Array of membership objects, at most 100.
- **Permission:** `ec_manage_promoter_members`.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/invite-promoter-member`

- **Purpose:** Invite someone to a promoter team by email.
- **Input:** `promoter_term_id` (integer), `email` (string), `is_owner` (boolean), all required.
- **Output:** Invitation object with `delivery_queued` and `account_created`.
- **Permission:** Any signed-in user at the callback. `TeamOnboardingService::invite()` then requires member-management authority on the promoter.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Creates an unclaimed network account (`extrachill/create-user`) if the email has none. Persists the invitation and queues email delivery through Action Scheduler. A newly created account is rolled back on failure.

### `extrachill/resend-promoter-invitation`

- **Purpose:** Rotate the token and resend a pending invitation.
- **Input:** `invitation_id`, `expected_version` (integers, required).
- **Output:** Invitation object.
- **Permission:** Signed-in user; the service requires member-management authority.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Rotates the token, bumps the version and queues another delivery.

### `extrachill/cancel-promoter-invitation`

- **Purpose:** Cancel a pending invitation.
- **Input:** `invitation_id`, `expected_version` (integers, required).
- **Output:** Invitation object.
- **Permission:** Signed-in user; the service requires member-management authority.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Cancels the invitation and deletes the unclaimed account it created, if still unused.

### `extrachill/list-promoter-invitations`

- **Purpose:** List invitations for a promoter team.
- **Input:** `promoter_term_id` (integer, required).
- **Output:** Array of invitation objects with `display_name` and `email`.
- **Permission:** Signed-in user; the service requires member-management authority.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.

### `extrachill/respond-promoter-invitation`

- **Purpose:** Accept or reject an invitation as the invited user.
- **Input:** `public_id`, `token` (strings), `promoter_term_id` (integer), `is_owner` (boolean), `expected_version` (integer), `decision` (`accepted` or `rejected`), all required.
- **Output:** Invitation object.
- **Permission:** Signed-in user. The repository binds the invitation to that user and checks the token and every echoed field.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Acceptance activates the membership. Rejection, or expiry (410), removes an unused invitation-created account.

## Venue Membership

Registration: [`VenueMembershipAbilities.php`](../inc/Abilities/VenueMembershipAbilities.php). Every operation is permitted by `TeamCapabilities::authorize('ec_manage_venue_members', venue_term_id)` and reauthorized inside execution. Every operation returns the membership object `{id, venue_term_id, user_id, display_name, email, is_owner, status: active|invited|revoked|paused, version, created_by_user_id, created_at, updated_at, revoked_at, access_changed_by_user_id, access_changed_at}` and is `show_in_rest: true`.

### `extrachill/create-venue-membership`

- **Purpose:** Add an existing network user to a venue as an active member.
- **Input:** `venue_term_id`, `user_id` (integers), `is_owner` (boolean), all required.
- **Output:** Membership object.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; used by the network rig journey seeds.
- **Side effects:** Inserts an active venue row through `VenueMembershipRepository::create()`.

### `extrachill/update-venue-membership`

- **Purpose:** Change a member's owner flag.
- **Input:** `venue_term_id`, `user_id`, `is_owner`, `expected_version` (all required).
- **Output:** Membership object.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings Team tab.
- **Side effects:** Versioned change through `TeamMembershipRepository::change_member()`.

### `extrachill/revoke-venue-membership`

- **Purpose:** Revoke a venue membership.
- **Input:** `venue_term_id`, `user_id`, `expected_version` (all required).
- **Output:** Membership object.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings Team tab.
- **Side effects:** Versioned revocation through `TeamMembershipRepository::change_member()`; the row is preserved.

### `extrachill/set-venue-membership-access`

- **Purpose:** Switch a non-owner member's venue access on or off. Off (`paused`) keeps the member on the roster but every venue authorization check, booking surface, door list, guest list, ticket report and venue notification denies them. On restores `active` access without a new invitation.
- **Input:** `venue_term_id`, `user_id`, `enabled` (boolean), `expected_version` (all required).
- **Output:** Membership object.
- **Permission:** `ec_manage_venue_members` (venue owners, events staff, administrators).
- **Exposure:** `show_in_rest: true`; venue-settings Team tab switch. Idempotent, not destructive.
- **Side effects:** Versioned change through `TeamMembershipRepository::set_member_access()`, which records `access_changed_by_user_id` and `access_changed_at`. Owners cannot be switched off (`venue_membership_owner_access`), nobody can flip their own switch (`venue_membership_self_access`), and only `active` or `paused` rows can change (`venue_membership_access_unavailable`). A paused member cannot be made an owner until switched back on.

### `extrachill/list-venue-memberships`

- **Purpose:** List a venue's members.
- **Input:** `venue_term_id` (integer, required); optional `is_owner`, `status`, `limit` (1–100, default 50), `offset` (default 0).
- **Output:** Array of membership objects.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings block.

### `extrachill/venue-export-show-updates-subscribers`

- **Purpose:** Export the fans who opted in to one venue's weekly show updates (extrachill#1724), so the venue keeps its email audience.
- **Input:** `venue_term_id` (integer, required).
- **Output:** `subscribers[]` (`email`, `display_name`, `unsubscribe_url`), `venue_name`, `export_date`, `total`.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`. Registered in [`VenueShowUpdatesAbilities.php`](../inc/Abilities/VenueShowUpdatesAbilities.php).
- **Side effects:** None. Only subscribers who still allow notification email are returned.

## Venue Onboarding

Registration: [`VenueOnboardingAbilities.php`](../inc/Abilities/VenueOnboardingAbilities.php). Claims and invitations run through the shared `TeamOnboardingService` from Extra Chill Users, with the venue `VenueOnboardingAdapter`. All are `show_in_rest: true`; the output schema is a loose object or array holding the public claim or invitation record.

### `extrachill/submit-venue-claim`

- **Purpose:** Ask to become the owner of an unmanaged venue.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Claim record.
- **Permission:** Signed-in user.
- **Exposure:** `show_in_rest: true`; venue-settings Claims tab.
- **Side effects:** Inserts a pending claim. Fails if the user already has an invitation or membership for the venue.

### `extrachill/review-venue-claim`

- **Purpose:** Approve or reject a pending claim.
- **Input:** `claim_id`, `expected_version` (integers), `decision` (`approved` or `rejected`), all required; `reason` (string, optional, up to 1000 characters).
- **Output:** Claim record, including `review_reason`.
- **Permission:** `review_team_claims` (`ec_users_team_claims_permission()`; super admins pass).
- **Exposure:** `show_in_rest: true`; venue-settings Claims tab; Studio Review tab; `wp extrachill users claims`.
- **Side effects:** Versioned decision. Approval grants the claimant an owner membership under the membership lock. The reason is stored on the claim. The claimant is emailed the decision (approval links to venue settings; rejection includes the reason).

### `extrachill/cancel-venue-claim`

- **Purpose:** Withdraw a pending claim.
- **Input:** `claim_id`, `expected_version` (integers, required).
- **Output:** Claim record.
- **Permission:** Signed-in user; the repository checks the claim's actor.
- **Exposure:** `show_in_rest: true`; venue-settings block.
- **Side effects:** Marks the claim `cancelled`.

### `extrachill/list-venue-claims`

- **Purpose:** List claims for review.
- **Input:** `status` (`pending`, `approved`, `rejected`, `cancelled`; optional).
- **Output:** Array of claim records with `claim_type`, `team_name`, `team_url`, `claimant_name`, `claimant_email`, `review_url` and `review_reason`.
- **Permission:** `review_team_claims` (`ec_users_team_claims_permission()`; super admins pass).
- **Exposure:** `show_in_rest: true`; venue-settings block; Studio Review tab; `wp extrachill users claims list`.

### `extrachill/create-venue-invitation`

- **Purpose:** Invite someone to a venue team by email.
- **Input:** `venue_term_id` (integer), `email` (email), `is_owner` (boolean), all required.
- **Output:** Invitation record with `delivery_queued` and `account_created`.
- **Permission:** `ec_manage_venue_members`. Active owners can invite to their venue; site administrators and Extra Chill Team members with `access_events_admin` can invite to any venue, even one with no members. Execution-principal ceilings still apply.
- **Exposure:** `show_in_rest: true`; venue-settings Team tab.
- **Side effects:** Like `extrachill/invite-promoter-member`: may create an unclaimed account, persists the invitation and queues email delivery.

### `extrachill/resend-venue-invitation`

- **Purpose:** Rotate the token and resend a pending invitation.
- **Input:** `venue_term_id`, `invitation_id`, `expected_version` (integers, required).
- **Output:** Invitation record.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings Team tab.
- **Side effects:** Rotates the token and queues another delivery.

### `extrachill/cancel-venue-invitation`

- **Purpose:** Cancel a pending invitation.
- **Input:** `venue_term_id`, `invitation_id`, `expected_version` (integers, required).
- **Output:** Invitation record.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings Team tab.
- **Side effects:** Cancels the invitation and deletes the unused account it created.

### `extrachill/list-venue-invitations`

- **Purpose:** List a venue's invitations.
- **Input:** `venue_term_id` (integer, required).
- **Output:** Array of invitation records with `display_name` and `email`.
- **Permission:** `ec_manage_venue_members`.
- **Exposure:** `show_in_rest: true`; venue-settings block.

### `extrachill/respond-to-venue-invitation`

- **Purpose:** Accept or reject a venue invitation as the invited user.
- **Input:** `invitation_id` (UUID public ID), `token` (64 characters), `venue_term_id` (integer), `is_owner` (boolean), `expected_version` (integer), `decision` (`accepted` or `rejected`), all required.
- **Output:** Invitation record.
- **Permission:** Signed-in user; the repository binds the invitation to that user and token.
- **Exposure:** `show_in_rest: true`; API/CLI: none found.
- **Side effects:** Acceptance activates the membership. Rejection or expiry removes an unused invitation-created account.

## Venue partner credentials

- `extrachill/issue-venue-partner-key`
- `extrachill/rotate-venue-partner-key`
- `extrachill/revoke-venue-partner-key`
- `extrachill/status-venue-partner-key`

All take `{venue_term_id: integer >= 1}` and execute on the events site.
`manage_members` is available to active owners of that venue, site administrators, and Extra Chill Team members with `access_events_admin`. The staff and administrator overrides do not require venue membership and still respect the execution-principal ceiling.
These abilities are not REST-exposed. Output includes `venue_term_id`, `active`,
`created_at`, `issued_by`, `last_four`, and `last_used_at` (nullable when absent).
Issue and rotate additionally return `key`, shown only in that response. Issue
rejects an existing credential; rotate explicitly replaces it. Revoke is idempotent.
Only a keyed hash is stored; status never returns that hash. Last-use writes are
throttled to five minutes and isolated from credential storage to avoid resurrecting
a concurrently revoked key.

CLI: `wp extrachill venues partner-key issue|rotate|revoke|status <venue-term-id> --user=<authorized-user> --url=events.extrachill.com`.
Treat issuance output as a secret; do not capture it in shared logs.

Verification (used by the partner events ability) treats every unusable key —
missing, malformed, forged, rotated, revoked, or for a deleted venue — as one
401 `extrachill_partner_key_invalid`.

### `extrachill/get-partner-venue-events`

- **Purpose:** Partner-website feed (#1802): the upcoming events of the one venue a partner key belongs to, shaped for server-rendered HTML plus JSON-LD. The key selects the venue; there is no venue input.
- **Input:** `partner_key` (string, required); `limit` (integer 1–50, default 20).
- **Output:** `venue` `{id, name, slug, url, booking_embed_url|null}`; `events[]` `{id, title, url, start, end|null, timezone, performers[], price|null, image|null, excerpt|null, status, ticket{url|null, label, kind}, schema}`; `generated_at` (ISO 8601); `cache_ttl` (300). `start`/`end` are ISO 8601 with the venue's offset; `timezone` is the venue's IANA zone. `ticket.kind` is `checkout` (first-party sale open; URL is the event page that hosts checkout), `external` (outside seller; URL is the event page, whose ticket button runs the first-party affiliate redirect), `info` (event page), or `none` (sold out or cancelled; `url` null). `schema` is the `extrachill/event-schema` entity (extrachill-seo) projected for partners: every offer's `url` (single `Offer`, `AggregateOffer` and its nested offers, or a list) is replaced with `ticket.url`, or removed when `ticket.url` is null, and any other URL on a non-Extra Chill host (venue website, organizer site, remote image) is dropped, so no outside seller or third-party link reaches partner HTML. Our own event pages still emit the unmodified entity. `schema` is null only when that plugin is unavailable. `booking_embed_url` is the venue page with `booking-embed=1` when booking is enabled with at least one allowlisted parent origin; the partner appends `parent-origin`.
- **Composes:** `data-machine-events/query-events` (publish-only upcoming listing filtered by the `venue` term), data-machine-events' public event-data and venue-data helpers, `extrachill/event-schema`, and `extrachill/get-event-ticket-offer`.
- **Errors:** 401 `extrachill_partner_key_invalid`; 400 `extrachill_partner_events_limit`; 503 `extrachill_partner_events_unavailable` when the event query ability is missing.
- **Permission:** The partner key (`__return_true` at the ability boundary; authentication happens in the operation).
- **Exposure:** `show_in_rest: false`; extrachill-api GET `/extrachill/v1/partner/events` with header `X-Extrachill-Partner-Key` (events-site route affinity).
- **Side effects:** Throttled key last-used stamp only.
