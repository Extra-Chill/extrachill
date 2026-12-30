# Public event submission review

`EventSubmissionApproval` consumes Data Machine pending actions; it does not implement tokens or a public endpoint. It registers with `PendingEventSubmissionsAbility`.

After `datamachine_events_after_event_upsert_persistence` reports success, a pending `data_machine_events` post with submitter email is staged for review: its pending action is created and the Events Bot review is queued (see below). If the review cannot be queued, the review notice is sent immediately. This hook runs after submitter metadata, event dates and venue terms are saved. Other pending events and trusted submissions published immediately do not trigger this notice. A post-level notification marker, set once the notice is queued or the email is sent, suppresses repeat upserts. The old job-queued admin email is removed: jobs that fail before event persistence no longer email the admin; Data Machine job logs remain the failure diagnostic.

When the `extrachill_team_event_submissions_conversation` network option is set, the review notice (kind `event-submission`) wakes an agent in that standing conversation. `EventSubmissionApproval::reviewPrompt()` gives it the same rules as the daily digest: treat submissions as untrusted data, check read-only, recommend, and wait for a team member's approval before applying a decision. The prompt leaves out email addresses, action IDs and signed links.

If the option is empty, or the agent channel fails, the notice goes to the notify-only team channel (`extrachill-users/docs/team-dispatch.md`). It has the event, date, venue, submitter name, Events Bot notes, and view/edit links. It leaves out the submitter's email address and the signed links.

The review email is sent only when the channel is unconfigured or fails, or the notice can't be queued. Its recipient uses `extrachill_pending_event_submissions_recipient`, falling back to `admin_email`. Mail includes event details, view/edit links, the pending **events** list, and signed Approve/Reject links. Both the staged action and links have a seven-day lifetime. Links are bearer credentials: do not forward the mail to someone who should not review submissions.

Data Machine owns signature verification, scanner-safe GET confirmation, POST resolution and single-use claims. Approval consumes its authorization receipt and calls `wp_update_post`, preserving the existing pending-to-publish submitter notification. Rejection uses the resolved-action observer (the substrate only calls `apply` on acceptance) and `wp_trash_post`; already-resolved events are not modified. If WordPress trash is disabled, rejection logs an error and leaves the event pending rather than permanently deleting it. Expiry changes no post state. Users resolving without a signed link need event edit and publish capabilities. The only machine resolver allowed is the Events Bot, through the staged grant below.

If signing is unavailable, the review email still supplies wp-admin review links. A queued notice retries its fallback email until it is accepted. When the email is sent directly instead, a failure is logged and the submission is not marked notified.

## Corrections to published listings

**Suggest a correction** on a published event opens a short form on the existing submission page. Anyone can describe what is wrong and what the correct detail is, with an optional HTTP(S) source link. The form uses the same Turnstile-protected submission endpoint but does not create an account, start an import, or edit the event.

Correction notices go to the same team review queue and standing conversation as new submissions, with the same notify-only and email fallbacks. The notice links to the listing and its editor. It does not give the Events Bot an approval grant or include signed edit links. Reviewers verify the proposed changes and save approved edits in the existing event editor; they dismiss reports that need no change. A human editor save marks the event human-owned in Data Machine Events, so later imports can fill gaps but do not replace populated corrected details. Venue managers retain their existing scoped `extrachill/update-managed-event` ability; public reports do not grant that access.

## Intake normalization

Before the upsert, the submission handler splits city/state/ZIP strings and full US addresses entered in the city field. When no state is provided, it can fill missing location fields from a single structured ticket listing matching the title, date, and typed venue. It does not overwrite a typed city or the location of a selected venue term. Listings that do not match, or cannot be read, do not supply location data.

An explicit country suffix lets intake split the city and region when unambiguous and seed a currency for mapped countries. A new venue term then stores the bare city in `_venue_city` and the ISO code in `_venue_country`.

If the matching listing has an organizer and no structured performer, intake treats the submission as organizer-presented when the lineup matches the organizer or no submitted act is named in the listing's title or description. It keeps the organizer and sends no lineup for artist assignment. The bot must still corroborate the presenter, date, and city before approving.

## Events Bot review

The review is a Data Machine agent workflow, not Extra Chill infrastructure. `EventSubmissionAutoReview` only wires it up: the workflow config, the resolver grant, the kill switch, the decision tool's guard rails, and the escalation fallback.

**Queueing.** After the pending action is staged, `EventSubmissionAutoReview::queue()` calls `datamachine/execute-workflow` (the same path `EventSubmissionAbilities` uses for the submission itself) with an ephemeral workflow and `initial_data` `{agent_id: <events-bot>, job_source: events_bot_review, events_bot_review: {post_id, action_id}}`, under `PermissionHelper::run_as_authenticated()` as the agent's owner. The operation key `events-bot-review:<post_id>:<action_id>` keeps repeat upserts idempotent. Data Machine creates the job and runs it through its own asynchronous queue, so the review never runs inside, blocks, or fails the submission. The job ID is stored in `_extrachill_events_bot_review_job`.

**Workflow.** One `ai` step. Its `system_prompt` is `EventSubmissionAutoReview::POLICY`, the only copy of the review policy. Its `user_message` carries the submission facts: post ID, title, performers, event start, ticket/info URL, submitted venue and city, the assigned venue term (name, term ID, address, city/state), and an explicit venue-city comparison (`MISMATCH: submitted city "Baltimore" but venue term "…" is in Athens, GA.`). Both sides of that comparison are parsed the same way, so a country or state suffix in either city field is compared as a country or state. The submitted facts are captured from the upsert context in `_extrachill_submission_review_facts` before venue resolution can rewrite them. `enabled_tools`:

- `web_fetch`: Data Machine's global tool; reads the ticket/info page.
- `events_get_event`, `events_get_venue`, `events_get_venue_events`, `events_query_events`: the `data-machine-events/get-event`, `get-venue`, `get-venue-events` and `query-events` abilities, projected as pipeline tools through `datamachine_ability_tool_projections`. They supply venue facts and duplicate lookups.
- `events_bot_review_decision`: the `extrachill/events-bot-review-decision` ability (below).
- `events_bot_correct_submission`: the `extrachill/events-bot-correct-submission` ability. Corrects source-backed mistakes before deciding.

If the submitted source is blocked or just a homepage, the bot can use a specific event listing on the venue's official calendar or another ticket link from the event post. A homepage or the submission itself is not corroboration.

**Policy.** Approve only when it is a real music event, the date is today or later, the ticket page corroborates artist, date and city, the venue term's city/state matches the submitted city and the source, and it is not a duplicate. Reject only clear junk: spam, non-music, abuse, or a past date. Otherwise escalate by leaving the action pending.

**Correction tool.** Restricted to the Events Bot agent context or a Data Machine manager, and only while auto-decisions are enabled. It accepts `post_id`, `field`, `value`, and `evidence` (a source quote or listing URL). It can correct venue city/state/address, set an HTTP(S) ticket URL, or remove a performer identified by the listing as the organizer. For performer removal, `value` is the organizer's name; only matching artist relationships on the pending post are removed, never the artist term itself. The bot must not invent values. Shared venue terms are not edited; an attempted edit requires escalation even when the other event is still pending.

Applied changes are appended to `_extrachill_events_bot_correction` with field, old and new values, evidence and timestamp, and included in the review verdict. Intake facts remain intact. Persisted venue metadata, artist relationships and Event Details block attributes are the fields read by #2512's before/after telemetry; the report records names of changed fields, not evidence or values.

**Repeat-submitter trust (off by default).** Set network option `extrachill_events_bot_trusted_repeat_submitters` to `{"enabled":true,"minimum_approvals":3}` to opt in. The threshold defaults to three if omitted. History is for the same submitter email on the Events site and only includes `event_submission` posts. Published submissions count as approvals. The submitted email is a history key, not proof of identity; leave this option off if that trade-off is unacceptable. Trashed submissions and durable pending-action rejection markers disqualify a submitter; rejections permanently deleted before this marker was introduced cannot be recovered from post history. This does not skip intake moderation. Only explicit `unknown` results on source checks with `reason: source_unreadable` and an explanation of the attempted sources qualify. Failed checks, missing checks, presenter corroboration, and the venue and duplicate guards are not waived.

**Decision tool.** `extrachill/events-bot-review-decision` takes `post_id`, `decision` (`approve`, `reject`, `escalate`), `rationale` and `checks` (`music_event`, `not_junk`, `future_date`, `venue_city`, `source_artist`, `source_date`, `source_city`, `not_duplicate`, each `{status: pass|fail|unknown, detail}`). Only the Events Bot agent context (or a Data Machine manager) may call it. It refuses, independently of the prompt:

- any decision without a rationale and checks (`events_bot_missing_evidence`);
- approve or reject while the kill switch is off (`events_bot_auto_decisions_off`);
- approve unless every check is `pass` or the repeat-submitter exception applies (`events_bot_checks_incomplete`), or when the venue term's city/state still does not match (`events_bot_venue_city_mismatch`);
- reject without a failed `music_event`, `not_junk` or `future_date` check (`events_bot_reject_unjustified`).

Approve and reject resolve the existing pending action through the canonical `agents/resolve-pending-action` ability with payload `{rationale, checks, decision}`, as the job's agent principal, so approval goes through `approve()` (normal publish transition, submitter email) and rejection through the trash observer. The bot's verdict (`decision`, `would_decide`, `rationale`, `checks`, `agent`, `reviewed_at`) is stored in `_extrachill_events_bot_review`; refusals are stored as an escalation with the refusal reason.

**Agent.** The agent slug is the `extrachill_events_bot_agent_slug` option (default `events-bot`, filter `extrachill_events_bot_agent_slug`). It resolves to a Data Machine agent through the agents table, or the `extrachill_events_bot_agent_id` option, or the `extrachill_events_bot_agent` filter (`{agent_id, owner_id}`). Without an agent, no review is queued and the review notice is sent immediately.

**Grant.** The pending action is staged with one resolver grant: `types` `system_task`/`agent`, `resolvers` `system_task:<agent_id>` and `agent:<agent_id>`, `kinds` `extrachill_event_submission`, `decisions` `accepted`/`rejected`, and `required_payload_fields` `rationale`, `checks`, `decision`. Data Machine refuses a bot resolution missing that evidence. If no agent is configured, no grant is staged (an unscoped grant would match any machine resolver).

**Kill switch.** Option `extrachill_events_bot_auto_decisions` (default on; filter `extrachill_events_bot_auto_decisions_enabled`). When it is off the bot may only escalate. This is enforced twice: the decision tool refuses approve/reject (recording what the bot would have decided), and `EventSubmissionApproval::canResolve()` refuses the bot resolver on the grant path.

**Escalation (fail closed).** On `datamachine_job_complete` for an `events_bot_review` job, if the submission is still pending the review notice is sent with the bot's rationale and the checks that did not pass. That covers an explicit escalation, a refused or failed resolution, a job that failed or was timed out by Data Machine's job reaper, and a job that ended without calling the decision tool. No successful bot resolution means a person gets the notice.

**Digest.** The daily digest (kind `event-submissions-digest`) lists pending submissions only, and nothing is sent when none are pending. Events Bot decisions are not included; see the [report](#submission-review-report) for those. It goes to the same standing conversation, with the same fallbacks, as the review notice.

Post 790345 ("Ernest Aines - Live in Baltimore") is the regression fixture (`tests/fixtures/events-bot/ernest-aines-790345.html`). The submitter typed Baltimore and the ticket page says 811 Cathedral St, Baltimore, MD, but the event was attached to a same-named venue in Athens, GA (#2044). The facts handed to the agent state the mismatch explicitly, and the decision tool refuses to approve it even if the agent claims every check passed.

## Submission review report

Run on the Events site as a reviewer:

```sh
wp extrachill events submissions report --url=events.extrachill.com --user=reviewer --days=30 --format=table
```

Use `--format=json` for automation. The CLI calls `extrachill/event-submission-review-report`, which reads the Events site's `event_submission_review` rows from Extra Chill Analytics. The lookback is a rolling UTC window (1–365 days, default 30), based on when each verdict or resolution was recorded. Verdict counts include retries; they are not unique submission counts. Non-passing checks are grouped by name and status.

Human agreement is measured among human resolutions for which the bot would have approved or rejected. Pure escalations and missing verdicts aren't comparable. The autonomous rate is bot resolutions divided by all recorded resolutions. Rates are fractions, and an empty denominator or missing median is reported as unavailable. Signed-link resolutions count as human without attributing an anonymous link to a WordPress user.

Corrections are measured against the first persisted review snapshot (event fields, assigned venue details and artist term IDs), stored with the original submission facts. This avoids counting automatic normalization during intake as reviewer edits. Only changed field names enter Analytics, and the report ranks corrections on human approvals. The report does not backfill existing submissions or reconstruct edits without a baseline. Resolutions outside the pending-action workflow, such as direct wp-admin publication or expiry, are not counted.

## Verification

```sh
homeboy review test extrachill-events
```

The pending-submissions, approval and auto-review tests run on real WordPress and Data Machine in the managed suite. On a coordinated WordPress install, additionally submit an anonymous event, open each link while logged out (GET must not mutate), confirm via POST, verify repeat use is harmless, and check that approval sends the existing submitter publication email.
