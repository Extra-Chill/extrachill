<?php
/**
 * Canonical Analytics Event-Name Contract
 *
 * SINGLE cross-plugin source of truth for the team-experience and
 * artist-funnel analytics event_type strings (Extra-Chill/extrachill-users#129).
 *
 * Why extrachill-analytics owns these names
 * -----------------------------------------
 * extrachill-analytics owns the analytics substrate: the events table and
 * the `extrachill/track-analytics-event` ability that EVERY emitter across
 * extrachill-users / -studio / -mcp / -artist-platform already calls at
 * runtime. That ability call is an existing hard runtime dependency on this
 * plugin — so referencing a constant defined here adds ZERO new coupling.
 * extrachill-analytics is also `Network: true` (active on every site), so
 * these constants are guaranteed defined wherever an emitter or reader runs.
 *
 * Defining the names ONCE here — and having every emit site AND every reader
 * reference the constant instead of a bare string literal — means a rename
 * happens in exactly one place and can never silently desync an emit from a
 * read (the "permanently-zero metric, no error" failure mode #129 is about).
 *
 * Consumers reference these constants directly. They do NOT need a local
 * string fallback: if extrachill-analytics were ever absent, the
 * `extrachill/track-analytics-event` ability would also be absent and each
 * emit helper's existing `if ( ! $ability ) { return 0; }` guard no-ops the
 * emit before the event_type is ever used.
 *
 * @package ExtraChill\Analytics
 * @since   0.5.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pageview event — one row per real (non-bot) front-end view, carrying the
 * anonymous first-party visitor_id when present. Payload fields are post_id,
 * route_family, view_kind, referrer_host, utm_source/utm_medium/utm_campaign, and
 * the server-owned is_bot verdict.
 * This is the deterministic per-visitor history the retention rollups read.
 */
const EC_ANALYTICS_EVENT_PAGEVIEW = 'pageview';

/**
 * Active platform event contracts.
 *
 * These names are emitted in production and consumed by first-party reports.
 * Server-owned emitters keep using the flexible track-event ability, but MUST
 * limit payloads to the documented fields and preserve the existing privacy
 * behavior:
 *
 * - user_registration: user_id, source, method, referrer, utm.
 * - newsletter_signup: context, list_id.
 * - search: search_term, result_count; source and is_bot are server stamps.
 * - search_attack: the search fields plus classification, pattern_family,
 *   matched_token, ip, user_agent, and is_bot security diagnostics.
 * - 404_error: requested_url, referer, user_agent, ip_hash, is_bot.
 * - email_sent: recipient_count, context, is_bot.
 * - email_failed: recipient_count, context, error_code, is_bot.
 * - redirect_fire: rule_id, from_url, to_url, dest_host, dest_path, is_bot.
 *
 * Registration and newsletter payloads are intentionally documented rather
 * than enforced here: their trusted server emitters need the existing flexible
 * ability contract, including additive attribution fields.
 */
const EC_ANALYTICS_EVENT_USER_REGISTRATION = 'user_registration';
const EC_ANALYTICS_EVENT_NEWSLETTER_SIGNUP = 'newsletter_signup';
const EC_ANALYTICS_EVENT_SEARCH            = 'search';
const EC_ANALYTICS_EVENT_SEARCH_ATTACK     = 'search_attack';
const EC_ANALYTICS_EVENT_404_ERROR         = '404_error';
const EC_ANALYTICS_EVENT_EMAIL_SENT        = 'email_sent';
const EC_ANALYTICS_EVENT_EMAIL_FAILED      = 'email_failed';
const EC_ANALYTICS_EVENT_EMAIL_OUTCOME     = 'email_outcome';
const EC_ANALYTICS_EVENT_REDIRECT_FIRE     = 'redirect_fire';

/**
 * Public browser-adapter event contracts.
 *
 * These payloads cross unauthenticated REST adapters before reaching the
 * track-event ability, so write-integrity.php enforces the listed fields and
 * bounds. `is_bot` is always server-owned and removed from browser input.
 *
 * - share_click: destination, share_url.
 * - bridge_click / bridge_impression: dest_site, source_post, source_site, term, optional placement.
 * - outbound_click: dest_host, dest_url, category.
 * - cta_click: cta, label, dest, placement, route. `cta` is either the
 *   `data-ec-track` override or a short stable hash of route + label + dest,
 *   computed server-side so the id survives re-renders (see
 *   extrachill/track-cta-click).
 * - network_click: dest_host (network host), dest_path (path only, max 512),
 *   label (max 80), placement (max 40), route. source_url is origin + pathname;
 *   visitor_id comes from the first-party cookie and is_bot is server-owned.
 * - content_link_click: post_id (source post, proven by the server-rendered
 *   pageview proof), dest_host (network host, the current host included),
 *   dest_path (path only, max 512), label (max 80), link_kind (server-owned:
 *   same_site|network). Fires for links inside the post body only, so it is
 *   the crosslink-density measurement (#1436).
 * - calendar_query: trigger, scope, has_date_range, search_term, taxonomies
 *   (taxonomy to term slugs), archive_taxonomy, archive_term, result_count, route,
 *   and optional fallback_shown (bool) / fallback_count (int >= 0). result_count
 *   is always the requested query's count (0 when an empty-archive fallback
 *   rendered); fallback_count is the number of fallback events/items shown.
 *   search_term is normalized server-side before storage (trim, collapse
 *   internal whitespace, mb_strtolower, cap 100 characters); a term that is
 *   empty after normalization (e.g. a search-box clear) is dropped, so a
 *   missing key means "no term". The report groups on this normalized value.
 * - form_submit: form, placement, route. NEVER field values — the write gate
 *   admits no input-value dimension for this event type (see
 *   extrachill/track-form-submit). The event submission block opts out;
 *   use event_submission_result instead to measure accepted submissions.
 * - form_start: form (`events_submission_form`), once per page load on the
 *   first field edit or submit attempt in the manual event submission form.
 * - submit_blocked: form (`events_submission_form`), reason (a bounded
 *   Turnstile diagnostic or `invalid_field:<name>`). Never field values.
 */
const EC_ANALYTICS_EVENT_SHARE_CLICK       = 'share_click';
const EC_ANALYTICS_EVENT_BRIDGE_CLICK      = 'bridge_click';
const EC_ANALYTICS_EVENT_BRIDGE_IMPRESSION = 'bridge_impression';
const EC_ANALYTICS_EVENT_OUTBOUND_CLICK    = 'outbound_click';
const EC_ANALYTICS_EVENT_CTA_CLICK         = 'cta_click';
const EC_ANALYTICS_EVENT_NETWORK_CLICK     = 'network_click';
const EC_ANALYTICS_EVENT_CONTENT_LINK      = 'content_link_click';
const EC_ANALYTICS_EVENT_FORM_SUBMIT       = 'form_submit';
const EC_ANALYTICS_EVENT_FORM_START        = 'form_start';
const EC_ANALYTICS_EVENT_SUBMIT_BLOCKED    = 'submit_blocked';
const EC_ANALYTICS_EVENT_CALENDAR_QUERY    = 'calendar_query';
const EC_ANALYTICS_CALENDAR_TRIGGERS       = array( 'search', 'date_range', 'scope', 'taxonomy_filter', 'clear', 'pagination', 'geo', 'initial' );

/** Logged-out attendance login gate shown; contract documented with the attendance funnel below. */
const EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED = 'attendance_login_prompted';

/**
 * First-consumer experiment contract.
 *
 * Network owns assignment and validates its code-owned definition before
 * firing bounded server-side hooks. Analytics persists only these exact names
 * and fields. Assignment records allocation; exposure records actual 50%
 * viewport visibility. Neither event implies the other.
 */
const EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT           = 'experiment_assignment';
const EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE             = 'experiment_exposure';
const EC_ANALYTICS_EXPERIMENT_GEO_BRIDGE_HOLDOUT         = 'geo-bridge-holdout';
const EC_ANALYTICS_EXPERIMENT_SURFACE_SINGLE_POST_BRIDGE = 'single-post-bridge';
const EC_ANALYTICS_EXPERIMENT_VARIANTS                   = array( 'control', 'treatment' );

/**
 * Browser-originated events admitted by the public adapter boundary.
 *
 * @var string[]
 */
const EC_ANALYTICS_PUBLIC_BROWSER_EVENTS = array(
	EC_ANALYTICS_EVENT_SHARE_CLICK,
	EC_ANALYTICS_EVENT_BRIDGE_CLICK,
	EC_ANALYTICS_EVENT_BRIDGE_IMPRESSION,
	EC_ANALYTICS_EVENT_OUTBOUND_CLICK,
	EC_ANALYTICS_EVENT_CTA_CLICK,
	EC_ANALYTICS_EVENT_NETWORK_CLICK,
	EC_ANALYTICS_EVENT_CONTENT_LINK,
	EC_ANALYTICS_EVENT_FORM_SUBMIT,
	EC_ANALYTICS_EVENT_FORM_START,
	EC_ANALYTICS_EVENT_SUBMIT_BLOCKED,
	EC_ANALYTICS_EVENT_CALENDAR_QUERY,
	EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED,
);

/**
 * Server-only event submission result, once per handled attempt:
 * - outcome: `ok` (workflow accepted) or a server error code.
 * - authenticated: bool, whether the submitter had a session on entry.
 * - has_flyer: bool, whether a flyer upload was supplied.
 * - published: bool, true for accepted submissions queued with trusted publish
 *   status; false for pending or rejected submissions. Not a publication receipt.
 * No contact details, flyer metadata, error messages, or other form values.
 */
const EC_ANALYTICS_EVENT_SUBMISSION_RESULT = 'event_submission_result';

/** Server-only email fallback funnel, with step `link_sent` or `confirmed`. */
const EC_ANALYTICS_EVENT_SUBMISSION_EMAIL = 'event_submission_email';

/**
 * Server-only submission review history, not a browser funnel event.
 * bot_verdict records decisions, check names/statuses and refusal codes;
 * resolved records the outcome, resolver, elapsed time and corrected field names.
 * Never send form values, rationale, check details or signed-link credentials.
 */
const EC_ANALYTICS_EVENT_SUBMISSION_REVIEW = 'event_submission_review';

/**
 * "Where should my band play?" booking-intel lookup (Extra-Chill/extrachill#2251).
 *
 * - booking_intel_lookup (server-only, extrachill-events): reference_type
 *   (`artist`), artist_term_id, city_term_id, venue_count, act_count,
 *   inquiry_ready (venues offering an inquiry), contact_ready (venues
 *   offering "Contact for booking" from the venue's own public booking
 *   email or page, extrachill#2420), cached (bool), surface
 *   (`page`, `rest`, `cli`, `ability`). No IPs, names or free text.
 * - booking_intel_inquiry_sent (server-only, extrachill-booking):
 *   venue_term_id, surface (`where_to_play`). Recorded once per inquiry
 *   receipt when the inquiry came from a lookup inquiry link.
 * - Venue views from the results page are browser cta_click rows with
 *   cta = EC_ANALYTICS_CTA_BOOKING_INTEL_VENUE_VIEW (the `data-ec-track`
 *   override), so they pass the same write gate and is_bot stamp.
 * - "Contact for booking" clicks are browser cta_click rows with
 *   cta = EC_ANALYTICS_CTA_WHERE_TO_PLAY_CONTACT_CLICKED and the label
 *   `venue:<venue_term_id> type:<email|url>` (the `data-ec-track-label`
 *   override). placement is `where_to_play` on the page and
 *   `artist_platform_manage` in the artist manager tab. The address is never
 *   recorded: mailto: destinations fall back to the current page.
 *
 * Readers combine these with extrachill_analytics_human_events_sql().
 */
const EC_ANALYTICS_EVENT_BOOKING_INTEL_LOOKUP        = 'booking_intel_lookup';
const EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT  = 'booking_intel_inquiry_sent';
const EC_ANALYTICS_CTA_BOOKING_INTEL_VENUE_VIEW      = 'booking_intel_venue_view';
const EC_ANALYTICS_CTA_WHERE_TO_PLAY_CONTACT_CLICKED = 'where_to_play_contact_clicked';
const EC_ANALYTICS_BOOKING_INTEL_EVENTS              = array(
	EC_ANALYTICS_EVENT_BOOKING_INTEL_LOOKUP,
	EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT,
);

/**
 * "Where should you play next?" links into the booking-intel lookup from
 * artist surfaces (Extra-Chill/extrachill#2332).
 *
 * Clicks are browser cta_click rows through the existing delegated CTA
 * listener: cta = EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK (the `data-ec-track`
 * override) and placement = one surface from
 * EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES (the `data-ec-track-placement`
 * override):
 *
 * - events_artist_archive     — the link on an Events artist page.
 * - artist_claim_confirmation — the next step shown after a claim is filed.
 * - artist_platform_manage    — the link on the owner's artist dashboard.
 *
 * The landing lookup itself is booking_intel_lookup (surface `page`). No
 * names, emails or prefilled values are recorded: dest is host+path only.
 */
const EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK      = 'where_to_play_link';
const EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES = array(
	'events_artist_archive',
	'artist_claim_confirmation',
	'artist_platform_manage',
);

// Only Cloudflare's six-digit diagnostic codes, never arbitrary browser text.
const EC_ANALYTICS_EVENT_SUBMISSION_TURNSTILE_ERROR_PATTERN = '^turnstile_error:[0-9]{6}$';
const EC_ANALYTICS_EVENT_SUBMISSION_FORM                    = 'events_submission_form';
const EC_ANALYTICS_EVENT_SUBMISSION_BLOCKERS                = array(
	'turnstile_missing',
	'turnstile_refresh_failed',
	'turnstile_timeout',
	'turnstile_error:unknown',
	'email_fallback_offered',
	'invalid_field:contact_name',
	'invalid_field:contact_email',
	'invalid_field:flyer',
	'invalid_field:event_title',
	'invalid_field:event_date',
	'invalid_field:event_time',
	'invalid_field:venue_name',
	'invalid_field:event_city',
	'invalid_field:event_lineup',
	'invalid_field:event_link',
	'invalid_field:notes',
);

/** Community writes recorded from bbPress creation hooks; no post content. */
const EC_ANALYTICS_EVENT_COMMUNITY_TOPIC_CREATED = 'community_topic_created';
const EC_ANALYTICS_EVENT_COMMUNITY_REPLY_CREATED = 'community_reply_created';

/** Team-experience events (team membership + Studio usage; MCP defined below). */
const EC_ANALYTICS_EVENT_TEAM_MEMBER_ADDED        = 'team_member_added';
const EC_ANALYTICS_EVENT_TEAM_MEMBER_REMOVED      = 'team_member_removed';
const EC_ANALYTICS_EVENT_STUDIO_DRAFT_CREATED     = 'studio_draft_created';
const EC_ANALYTICS_EVENT_STUDIO_SUBMITTED         = 'studio_submitted_for_review';
const EC_ANALYTICS_EVENT_STUDIO_TRANSCRIPTION_RUN = 'studio_transcription_run';

/**
 * MCP server usage.
 *
 * Roadie's successor surface is the network ability registry reached over
 * MCP by the operator's own agent (extrachill-mcp). Roadie's six months of
 * data showed the failure mode these two events exist to catch: every one of
 * its 55 recorded tool calls was `present_question`, so the agent was
 * interrogating people rather than acting, and nobody could see that until
 * the numbers were read. MCP inherits the risk exactly — if a model cannot
 * get from intent to the right ability, the same outcome recurs on someone
 * else's inference.
 *
 * `mcp_tool_invoked` therefore carries the **resolved ability name** the
 * caller reached through `extrachill/ability-call`, not the meta-tool name.
 * The server advertises exactly two tools, so recording the tool name alone
 * would read `ability-search, ability-call` forever and teach nothing about
 * which capabilities are actually used.
 */
const EC_ANALYTICS_EVENT_MCP_SESSION_STARTED = 'mcp_session_started';
const EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED    = 'mcp_tool_invoked';

/**
 * The MCP usage event set.
 *
 * @var string[]
 */
const EC_ANALYTICS_MCP_USAGE_EVENTS = array(
	EC_ANALYTICS_EVENT_MCP_SESSION_STARTED,
	EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED,
);

/**
 * General account-onboarding events.
 *
 * The ordered happy path is `onboarding_viewed` -> `onboarding_completed`.
 * Submission failures describe validation or persistence failures alongside
 * that path. Reminder events record reminder delivery and a later completion
 * attributed to a reminder without exposing the reminder recipient.
 *
 * Emitters MUST keep event_data privacy-safe. The payload contract is limited
 * to `user_id`, registration `source`, `method`, and `surface`, plus boolean
 * state such as `has_local_scene`. The anonymous `visitor_id`, when available,
 * remains a top-level ability argument for pre/post-login stitching. Never
 * record a Local Scene slug or name, or PII such as an email address, username,
 * display name, IP address, or free-form user input.
 */
const EC_ANALYTICS_EVENT_ONBOARDING_VIEWED             = 'onboarding_viewed';
const EC_ANALYTICS_EVENT_ONBOARDING_SUBMISSION_FAILED  = 'onboarding_submission_failed';
const EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED          = 'onboarding_completed';
const EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_SENT      = 'onboarding_reminder_sent';
const EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_RECOVERED = 'onboarding_reminder_recovered';

/**
 * Local Scene prompt events.
 *
 * Emitters MUST keep event_data privacy-safe. Payloads are limited to
 * `user_id` and boolean state such as `visibility` or `has_local_scene`.
 * Never record a Local Scene slug or name, or PII such as an email address,
 * username, display name, IP address, or free-form user input.
 */
const EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_VIEWED    = 'local_scene_prompt_viewed';
const EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_DISMISSED = 'local_scene_prompt_dismissed';
const EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_COMPLETED = 'local_scene_prompt_completed';

/**
 * Concert attendance funnel events (Extra-Chill/extrachill-users#450).
 *
 * Emitted server-side from the interactive `extrachill/set-event-mark` path
 * only, and only on a real state transition. Bulk concert-history imports
 * never emit them. `event_data` is limited to `user_id`, `event_id`,
 * `blog_id`, `timing` (upcoming|ongoing|past), boolean `first_mark`, and
 * `source` (button|intent), and optional `context` (partner_rsvp). The generic
 * `cta_click` adapter records clicks through the button's `data-ec-track` id.
 *
 * `attendance_login_prompted` is the one browser-originated step: the
 * logged-out attendance UI emits it once per page load per event when it
 * actually shows the login/signup gate, through the
 * `extrachill/track-attendance-login-prompted` ability. Its payload is closed:
 * `event_id`, `blog_id`, `timing` (upcoming|ongoing|past), `action`
 * (going|i_was_there|check_in) and optional `context` (partner_rsvp|past_hero).
 * The visitor is logged out, so it never carries a `user_id`. The constant is
 * declared beside the other browser events so the public adapter list can
 * reference it.
 */
/**
 * My Shows quick-add search (`extrachill/search-events-for-marking`).
 *
 * Emitted server-side by extrachill-users for every non-empty query typed into
 * the My Shows quick-add box. `event_data` is limited to `search_term`
 * (trimmed, max 100 chars), `result_count` (int >= 0) and `period`
 * (past|upcoming|all). Kept apart from site `search` so the site search-gap
 * totals do not shift; the search-demand report merges both.
 */
const EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH = 'my_shows_search';

const EC_ANALYTICS_EVENT_ATTENDANCE_MARKED         = 'attendance_marked';
const EC_ANALYTICS_EVENT_ATTENDANCE_UNMARKED       = 'attendance_unmarked';
const EC_ANALYTICS_EVENT_ATTENDANCE_INTENT_RESUMED = 'attendance_intent_resumed';

const EC_ANALYTICS_ATTENDANCE_TIMINGS         = array( 'upcoming', 'ongoing', 'past' );
const EC_ANALYTICS_ATTENDANCE_PROMPT_ACTIONS  = array( 'going', 'i_was_there', 'check_in' );
const EC_ANALYTICS_ATTENDANCE_PROMPT_CONTEXTS = array( 'partner_rsvp', 'past_hero' );

/**
 * Guest (logged-out) attendance funnel events (Extra-Chill/extrachill#2293).
 *
 * Emitted server-side by extrachill-users' guest attendance abilities, never
 * from the browser. Never record the email address or the city.
 * - `attendance_guest_prompted`: the inline email step opened. Anonymous:
 *   `event_id`, `blog_id`, `timing`, optional `context` (partner_rsvp).
 * - `attendance_guest_step`: how far the visitor got in the open email step,
 *   at most once per step per opened email step per page load. Anonymous:
 *   `event_id`, `blog_id`, `timing`, `step`, optional `context`
 *   (partner_rsvp|ticket_click). Never the email, its length or error text.
 *   `step` is `viewed` (email field at least half visible in a visible tab),
 *   `started` (first input in the email field) or `failed` (submit rejected).
 * - `attendance_guest_submitted`: the email step was submitted and the mark
 *   recorded as pending confirmation. `user_id`, `event_id`, `blog_id`,
 *   `timing`, boolean `digest_opt_in`, optional `context`.
 * - `attendance_guest_confirmed`: the signed confirm link turned the pending
 *   mark into a counted one. `user_id`, `event_id`, `blog_id`, `timing`,
 *   boolean `first_mark`.
 */
const EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED  = 'attendance_guest_prompted';
const EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_STEP      = 'attendance_guest_step';
const EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED = 'attendance_guest_submitted';
const EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED = 'attendance_guest_confirmed';

/**
 * Private show rating events (Extra-Chill/extrachill#2705).
 *
 * Emitted server-side by extrachill-users. The rating value itself is private
 * and never recorded.
 * - `show_rating_prompted`: the post-show "How was it?" email was queued.
 *   `user_id`, `event_id`, `blog_id`.
 * - `show_rating_saved`: a 1-5 rating was stored through
 *   ec_users_set_show_rating(). `user_id`, `event_id`, `blog_id`, `source`
 *   (email|my_shows).
 */
const EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED = 'show_rating_prompted';
const EC_ANALYTICS_EVENT_SHOW_RATING_SAVED    = 'show_rating_saved';

/**
 * Local Scene digest subscription events (Extra-Chill/extrachill-events#962).
 *
 * Emitted server-side when a subscription to the weekly Local Scene digest
 * is newly created. `event_data` is limited to `user_id`, `surface`
 * (event_page|post_mark|location_archive), `event_id` when the surface is an
 * event, and boolean `via_continuation`. Never record the Local Scene slug
 * or name, consistent with the Local Scene prompt privacy rule above.
 */
const EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED = 'local_scene_digest_subscribed';

/**
 * Artist-funnel events.
 *
 * The activation funnel a new member walks while trying to build/claim an
 * artist page, ordered start -> finish:
 *
 *   user_registration        (emitted by extrachill-users on account create)
 *     -> artist_signup_started        entered the create-artist flow
 *       -> artist_profile_created     profile row inserted
 *         -> artist_profile_first_publish   link page created/published
 *
 * Every emit site carries the anonymous first-party `visitor_id` (as the
 * top-level ability arg) AND the `user_id` (in event_data) so a single
 * member's pre/post-login path stitches into one queryable sequence and the
 * step-to-step drop-off (and the specific abandon step) is computable. This
 * is the same visitor_id<->user_id stitching the registration referrer/UTM
 * work keys on (Extra-Chill/extrachill-users#145) — built once, shared.
 *
 * The access events sit upstream of this funnel. Self-service records the
 * request and grant; `artist_access_approved` is reserved for legacy reviews.
 *
 * `artist_access_granted` has one bounded, privacy-safe payload contract:
 * `user_id` is a positive server-owned integer, `source` is exactly
 * `onboarding` or `request`, and `method` is one of `artist`, `professional`, or
 * `artist_and_professional`. Emitters MUST NOT add names, emails, usernames,
 * profile text, Local Scene values, or other free-form/user-controlled data.
 */
const EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED      = 'artist_access_requested';
const EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED       = 'artist_access_approved';
const EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED        = 'artist_access_granted';
const EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_VIEWED  = 'artist_corner_prompt_viewed';
const EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_CLICKED = 'artist_corner_prompt_clicked';
const EC_ANALYTICS_EVENT_ARTIST_SIGNUP_STARTED        = 'artist_signup_started';
const EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED       = 'artist_profile_created';
const EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH = 'artist_profile_first_publish';
/**
 * An owner saved changes to their Link Page from the editor. Recorded server
 * side after storage persisted the write, so an editor that loads but cannot
 * save shows up as editor pageviews with no matching saves.
 */
const EC_ANALYTICS_EVENT_ARTIST_LINK_PAGE_SAVED = 'artist_link_page_saved';

/**
 * Claim-this-artist path (extrachill#2232): an unclaimed Events artist page
 * converts a visitor into a reviewed artist member.
 *
 *   artist_claim_cta_clicked — the "Claim this artist" CTA was followed,
 *     logged in or not (anonymous visitor_id stitches the later steps).
 *   artist_claim_submitted   — a signed-in member filed a pending claim.
 *   artist_claim_approved    — an operator approved it and the term is bound.
 *
 * Payloads carry only server-owned integers: `user_id`, `artist_term_id`,
 * `claim_id`, and on approval `artist_id`. No names, emails or URLs.
 */
const EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED = 'artist_claim_cta_clicked';
const EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED   = 'artist_claim_submitted';
const EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED    = 'artist_claim_approved';

const EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_ONBOARDING = 'onboarding';
const EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_REQUEST    = 'request';
const EC_ANALYTICS_ARTIST_ACCESS_GRANTED_METHODS           = array(
	'artist',
	'professional',
	'artist_and_professional',
);

/**
 * Artist-funnel FRICTION events — the failure/thrash modes that sit alongside
 * the ordered happy-path steps above but are NOT themselves steps.
 *
 * These make onboarding funnel leaks visible: instead of a person silently
 * vanishing between two happy-path steps, an anomaly emit records WHY the
 * funnel thrashed. They carry the same `visitor_id` (top-level ability arg)
 * AND `user_id` (event_data) stitching as the steps, so a friction event
 * attributes to the same person the funnel reader already counts.
 *
 *   artist_profile_duplicate_created — a member who already has an artist
 *     profile created ANOTHER one (a dead-end thrash: the second profile is
 *     not the activation the funnel is measuring, it is wasted motion).
 *   user_reregistration_attempt — an already-known person tried to register a
 *     fresh account (a duplicate-account / re-registration signal: the top of
 *     the funnel is leaking returning users into new identities).
 *
 * The emit CALLS live in extrachill-artist-platform / extrachill-users
 * (separate PRs); this contract gives those emits a canonical name to write.
 */
const EC_ANALYTICS_EVENT_ARTIST_PROFILE_DUPLICATE_CREATED = 'artist_profile_duplicate_created';
const EC_ANALYTICS_EVENT_USER_REREGISTRATION_ATTEMPT      = 'user_reregistration_attempt';

/**
 * The team-experience event set surfaced by the cohort rollup
 * (`extrachill/get-team-experience-stats` in extrachill-users). Readers
 * build their query array by iterating this group instead of re-listing
 * the strings.
 *
 * @var string[]
 */
const EC_ANALYTICS_TEAM_EXPERIENCE_EVENTS = array(
	EC_ANALYTICS_EVENT_TEAM_MEMBER_ADDED,
	EC_ANALYTICS_EVENT_TEAM_MEMBER_REMOVED,
	EC_ANALYTICS_EVENT_STUDIO_DRAFT_CREATED,
	EC_ANALYTICS_EVENT_STUDIO_SUBMITTED,
	EC_ANALYTICS_EVENT_STUDIO_TRANSCRIPTION_RUN,
	EC_ANALYTICS_EVENT_MCP_SESSION_STARTED,
	EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED,
);

/**
 * All general account-onboarding events. Order follows the lifecycle; failure
 * and reminder signals are not additional required funnel steps.
 *
 * @var string[]
 */
const EC_ANALYTICS_ONBOARDING_FUNNEL_EVENTS = array(
	EC_ANALYTICS_EVENT_ONBOARDING_VIEWED,
	EC_ANALYTICS_EVENT_ONBOARDING_SUBMISSION_FAILED,
	EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED,
	EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_SENT,
	EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_RECOVERED,
);

/**
 * Ordered required steps in the general account-onboarding happy path.
 *
 * @var string[]
 */
const EC_ANALYTICS_ONBOARDING_HAPPY_PATH = array(
	EC_ANALYTICS_EVENT_ONBOARDING_VIEWED,
	EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED,
);

/**
 * Local Scene prompt events in lifecycle order.
 *
 * @var string[]
 */
const EC_ANALYTICS_LOCAL_SCENE_PROMPT_EVENTS = array(
	EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_VIEWED,
	EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_DISMISSED,
	EC_ANALYTICS_EVENT_LOCAL_SCENE_PROMPT_COMPLETED,
);

/**
 * Concert attendance funnel events in lifecycle order.
 *
 * @var string[]
 */
const EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS = array(
	EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED,
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED,
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_STEP,
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED,
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED,
	EC_ANALYTICS_EVENT_ATTENDANCE_INTENT_RESUMED,
	EC_ANALYTICS_EVENT_ATTENDANCE_MARKED,
	EC_ANALYTICS_EVENT_ATTENDANCE_UNMARKED,
);

/**
 * Local Scene digest subscription events.
 *
 * @var string[]
 */
const EC_ANALYTICS_LOCAL_SCENE_DIGEST_EVENTS = array(
	EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED,
);

/**
 * Write policy for event types that opt in to special handling.
 *
 * `account_outcome` is reserved for server-only events whose owning workflow
 * verifies the identity in event_data.user_id. The writer checks that the
 * account exists and can use it as authenticated analytics context even when
 * there is no session or visitor cookie. Never set this for browser writes.
 * Events without this property use the standard request classification.
 *
 * @var array<string, array{account_outcome: bool}>
 */
const EC_ANALYTICS_EVENT_WRITE_POLICIES = array(
	EC_ANALYTICS_EVENT_USER_REGISTRATION             => array( 'account_outcome' => true ),
	EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED => array( 'account_outcome' => true ),
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED    => array( 'account_outcome' => true ),
	EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED    => array( 'account_outcome' => true ),
	EC_ANALYTICS_EVENT_ATTENDANCE_MARKED             => array( 'account_outcome' => true ),
);

/**
 * The artist-funnel event set.
 *
 * @var string[]
 */
const EC_ANALYTICS_ARTIST_FUNNEL_EVENTS = array(
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED,
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED,
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED,
	EC_ANALYTICS_EVENT_ARTIST_SIGNUP_STARTED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH,
);

/**
 * Distinct upstream access-path events surfaced by the activation reader.
 * Order preserves the explicit request/approve branch before auto-grant.
 *
 * @var string[]
 */
const EC_ANALYTICS_ARTIST_ACCESS_EVENTS = array(
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED,
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED,
	EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED,
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED,
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED,
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED,
);

/**
 * The claim-this-artist path, in lifecycle order. A subset of the access
 * events so the activation reader reports it next to request/approve/grant.
 *
 * @var string[]
 */
const EC_ANALYTICS_ARTIST_CLAIM_EVENTS = array(
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED,
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED,
	EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED,
);

/**
 * The activation sub-funnel — the ordered start->finish steps a new member
 * walks when building an artist page, EXCLUDING the upstream access-gate
 * events. Readers iterate this to compute step-to-step conversion and locate
 * the abandon step. Order is significant (funnel sequence).
 *
 * @var string[]
 */
const EC_ANALYTICS_ARTIST_ACTIVATION_STEPS = array(
	EC_ANALYTICS_EVENT_ARTIST_SIGNUP_STARTED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH,
);

/**
 * The activation FRICTION event set — failure/thrash signals that run
 * alongside the ordered activation steps but are not steps themselves. The
 * funnel reader counts each of these by DISTINCT person to surface a
 * measurable thrash/abandon signal next to the happy-path conversion. Order
 * is NOT significant (these are independent anomalies, not a sequence).
 *
 * @var string[]
 */
const EC_ANALYTICS_ARTIST_ACTIVATION_FRICTION_EVENTS = array(
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_DUPLICATE_CREATED,
	EC_ANALYTICS_EVENT_USER_REREGISTRATION_ATTEMPT,
);
