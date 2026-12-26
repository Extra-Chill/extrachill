# Booking workspace access

## GET /events/booking-workspace-access

**Source:** `inc/routes/events/booking-workspace-access.php`. **Permission:** `is_user_logged_in` (401 `rest_forbidden`). **Parameters:** none.

Tells whether the current user can open the Events booking workspace. `extrachill-booking` calls it from other sites to decide whether to show the Manage Events link, because only Events holds venue and promoter relationships.

**Owner:** `ec_events_user_has_managed_identity()` in `extrachill-booking`. **Response:** `{allowed: boolean}`.

The route is registered only on the Events site, and only while Booking is active. Site affinity: `events`.
