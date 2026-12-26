# Guest Attendance Endpoints

## Routes
- `POST /wp-json/extrachill/v1/events/{id}/guest-attendance`
- `POST /wp-json/extrachill/v1/events/{id}/guest-attendance/prompt`

## Purpose
Logged-out Going / I Was There / Check in (Extra-Chill/extrachill#2293). Both routes are thin adapters over extrachill-users abilities:

- `guest-attendance` → `extrachill/guest-mark-event`. Resolves or creates an email-only account via `extrachill/resolve-account-by-email`, records the mark as **pending confirmation**, and emails a signed confirm link (throttled per account and event). Confirming writes the real attendance row and offers the set-password (claim) step while the account is unclaimed. When `digest_opt_in` is true, the event city's weekly Local Scene digest is requested through `extrachill/guest-subscribe-local-scene-digest`, which keeps its own double opt-in.
- `guest-attendance/prompt` → `extrachill/record-guest-attendance-prompt`. Records the anonymous `attendance_guest_prompted` funnel event when the inline email step opens, or `attendance_guest_step` when `step` is sent.

A pending mark is never counted: public attendee counts and lists, artist/venue proof, rank points and RSVP passes only see confirmed marks. Door check-in is unchanged.

Site affinity: `events` (the `/extrachill/v1/events/` prefix).

## Admission
| Route | Admission |
| --- | --- |
| `guest-attendance` | Cloudflare Turnstile (`turnstile_response`) via `ec_turnstile_check_request()`, then the per-client public-write rate limit, scope `guest-attendance`, default 5 per minute (filter `extrachill_api_guest_attendance_rate_limit`). |
| `guest-attendance/prompt` | Per-client public-write rate limit, scope `guest-attendance-prompt`, default 40 per minute (filter `extrachill_api_guest_attendance_prompt_rate_limit`): one opened step sends up to four events. No Turnstile: the widget has not run when the step opens, and the event carries no personal data. |

Both abilities are `show_in_rest: false`; these routes are their only public boundary.

## Request: `guest-attendance`
| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `id` | integer (path) | Yes | Event post ID. Forwarded as `event_id`. |
| `email` | string | Yes | Sanitized with `sanitize_email()`. |
| `turnstile_response` | string | Yes in production | Consumed by admission, never forwarded. |
| `blog_id` | integer | No | Defaults to the canonical Events site. |
| `digest_opt_in` | boolean | No | Default `false`. Only an explicit `true` requests the digest. |
| `analytics_context` | string | No | Optional `partner_rsvp` or `ticket_click` attribution. |
| `referrer` | string | No | External referrer URL for attribution. |
| `utm` | object | No | Only `utm_*` keys are forwarded, as sanitized text. |

## Request: `guest-attendance/prompt`
| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `id` | integer (path) | Yes | Event post ID. Forwarded as `event_id`. |
| `blog_id` | integer | No | Defaults to the canonical Events site. |
| `analytics_context` | string | No | Optional `partner_rsvp` or `ticket_click` attribution. |
| `step` | string | No | `viewed` (email field at least half visible in a visible tab), `started` (first input) or `failed` (submit rejected). Omit to record the prompt itself. Any other value is a 400. |

## Responses
`guest-attendance` success is always opaque:

```json
{ "status": "check_inbox" }
```

It never says whether the email had an account, was throttled, or had already confirmed. `guest-attendance/prompt` returns `{ "status": "recorded" }`.

## Errors
| Code | Status | When |
| --- | --- | --- |
| `turnstile_missing_token` / `turnstile_failed` | 403 | Missing or invalid Turnstile token. |
| `public_write_rate_limited` | 429 | Over the per-client budget. |
| `invalid_email` | 400 | Not a valid email. |
| `event_not_found` / `event_not_published` | 404 / 400 | Not a published event. |
| `guest_attendance_unavailable` | 503 | A dependency (account resolver, mail) is missing. |
| `guest_attendance_failed` | 500 | Generic failure; no account details are exposed. |
