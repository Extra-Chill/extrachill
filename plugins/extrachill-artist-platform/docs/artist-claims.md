# Artist claims

An unclaimed artist page on events.extrachill.com (`/artist/{slug}`) shows a
"Claim this artist" CTA (extrachill#2232). A claim is reviewed by an operator;
clicking or submitting grants nothing.

## Flow

1. **CTA** — `extrachill-events/inc/core/artist-claim-cta.php` renders on
   `extrachill_events_artist_archive_actions($term)` only while the term is not
   bound to an artist profile. This plugin is active only on the artist site,
   so the read-only state chain (`ec_artist_claim_term_state()`: Events term →
   canonical main term → bound `artist_profile`) lives in Artist Platform’s `contract.php`, loaded on every site by extrachill-network. The Events site
   calls it in-process (`extrachill-events/inc/core/artist-claim-term-state.php`),
   a few `switch_to_blog()` reads with no HTTP loopback to the artist host
   (extrachill#2346). This plugin keeps the mutating side (binding lock, bind,
   claims, abilities) and calls the same functions. If the resolver errors
   (for example a mapping conflict), no CTA renders. The markup is identical for every visitor
   (logged-out pages are page-cached) and carries no nonce. The button posts to
   `admin-post.php?action=extrachill_artist_claim`, which records
   `artist_claim_cta_clicked` and sends logged-out visitors through login or
   registration and back to `?artist_claim=1#artist-claim`.
2. **Submit** — on that return, `assets/js/artist-claim.js` opens the claim
   form, fetches a REST nonce, and posts `{artist_term_id, evidence_url}` to
   `POST /extrachill/v1/artist-claims` on the Events host. That extrachill-api
   route (logged-in users only) forwards the input to
   `extrachill/submit-artist-claim` on the artist site as the current user and
   preserves its error status; the ability stays authoritative for
   validation and permissions. The claimant may supply a URL as evidence. Emits
   `artist_claim_submitted`. The team review address is emailed a Studio
   deep link (`?tab=review&claim=<id>`) and the evidence signals. The evidence
   page is fetched once here (`wp_safe_remote_get()`, 4 seconds per request, two
   redirects, 1 MB) to look for the claimant's email address.
3. **Review** — a reviewer holding `review_team_claims` (the team role carries
   it; super admins pass) approves or rejects in the Studio Review tab or with
   `wp extrachill users claims`, both running `extrachill/list-artist-claims`
   and `extrachill/review-artist-claim`. The list carries advisory evidence
   signals (`email_domain_matches_url`, `url_matches_known_link`,
   `slug_in_url`, `email_on_evidence_page`); they never approve anything, and
   listing never makes a network call.
   `wp extrachill users claims recheck <id>` fetches a pending claim's evidence
   page again. A rejection may carry a
   `reason`, stored on the claim. The claimant is emailed the decision; an
   approval lists every artist tool, and the city line is left out when the
   artist has no shows with a known city.
4. **Binding on approval** — before the review transaction,
   `ec_artist_claim_bind()` binds the Events term to an `artist_profile`: the
   one named by `artist_id` (it must be managed by the claimant), the profile
   already bound to the canonical artist term, or a new one created through
   `extrachill/create-artist`. The claimant becomes an active member. Binding is
   idempotent; a term bound to someone else's profile fails with
   `artist_claim_already_bound` (409) and the claim stays pending. Inside the
   review transaction the adapter only verifies the binding. Emits
   `artist_claim_approved` and purges the cached Events artist page.

## Storage

Claims use the generic team claim table and `TeamOnboardingService` through
`ArtistClaimAdapter` (claim team type `events_artist`), which implements the
users plugin's `TeamClaimResolver`: the claim anchor (an Events artist term)
differs from the membership team (an `artist_profile`). Artists are not a full
team type yet (#1258 Phase B).

- Events term → profile mapping: term meta `_extrachill_events_artist_term_id`
  on the canonical artist term (never overwritten).
- Claim evidence: user meta `ec_artist_claim_evidence` keyed by claim ID:
  `url`, `version`, `email_on_page`, `checked_at` (UTC) and, when the page could
  not be fetched or read in full, `check_error`. A failed check reads as no match.

`email_on_evidence_page` matches the full address in page text or a `mailto:`
link, including `[at]` / ` at ` spellings. Free-mail addresses count. Addresses
added by JavaScript or hidden by a host's email protection are not seen.

## Filters

- `extrachill_team_claim_example_links` — example URLs in artist and venue
  approval emails, keyed by tool (owned by extrachill-users). Artist keys:
  `shows`, `discovery`, `link_page`, `merch`, `profile`. Venue keys: `events`,
  `booking`, `door`, `tickets`.
- `extrachill_artist_claim_service` — replace the claim service (tests).
- `extrachill_artist_claim_free_email_domains` — mail hosts that never count as
  an email-domain match.
- `extrachill_artist_claim_known_urls` — extra URLs known to belong to the
  artist, for `url_matches_known_link`.
