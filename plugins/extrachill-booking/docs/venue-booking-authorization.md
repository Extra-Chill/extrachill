# Venue Booking Authorization

Venue booking authority belongs to Extra Chill Events. Network user identity
and WordPress capabilities continue to belong to Extra Chill Users, while venue
identity remains the Events-site `venue` taxonomy term.

## Authorization

Venue access and finances require an active membership for the exact Events
venue. An active owner can open Venue Settings and manage that venue’s finances
without the `extra_chill_team` role or the `venue_booking` rollout. Approving a
first-owner claim creates that membership; it does not assign a WordPress role
or grant `access_events_admin`.

Non-owners still need both `access_events_admin` and the `venue_booking`
rollout for venue access, and cannot manage finances. Agent execution retains
the existing feature gate and capability ceiling even for owners. Staff and
administrators can administer venue membership without a membership row, but
have no override for venue access or finances.

Working the door (`ec_work_venue_door`) needs only an active membership,
owner or not. Door staff are plain members, so on a normal web request they get
the Venue Settings Door tab and its door lists without the staff role or the
rollout, and nothing else: no venue settings, team or finances. Agent execution
still needs `access_events_admin` inside its capability ceiling.

Recording, listing, and calculating sales evidence require ordinary venue
access. Finalizing, marking paid, and voiding require finance authority. Paid
and void writes also revalidate the booking version under lock; payment is
limited to completed bookings.

Only `active` memberships authorize access. `invited`, `paused` (access
switched off from the Team tab) and `revoked` rows authorize nothing and
receive no booking notifications.

The final active owner cannot be demoted or revoked. Owner-removing mutations
lock all memberships for the venue before checking this invariant. Every
membership write also rechecks the actor's authority while those rows are locked.

Membership abilities are not registered until schema version 3 has been fully
verified. Installation migrates the unreleased role column to `is_owner`,
preserving only rows that were previously marked `owner`, and then removes the
obsolete column. Installation also verifies InnoDB because row locks and
transactions are part of the authorization contract.

## Abilities

- `extrachill/create-venue-membership`
- `extrachill/update-venue-membership`
- `extrachill/revoke-venue-membership`
- `extrachill/list-venue-memberships`

Every ability uses the same owner/administrator authorization service in its
permission callback and rechecks authorization during execution. Create adds an
existing network user as active. Update changes only structural ownership.
Revoke preserves the row and records its revoked timestamp. Update and revoke
require the caller's `expected_version`.
