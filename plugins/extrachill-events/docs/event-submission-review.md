# Public event submission review

`EventSubmissionApproval` consumes Data Machine pending actions; it does not implement tokens or a public endpoint. It registers with `PendingEventSubmissionsAbility`.

After `datamachine_events_after_event_upsert_persistence` reports success, a pending `data_machine_events` post with submitter email is staged for review: its pending action is created and the Events Bot review is queued (see below). If the review cannot be queued, the review email is sent immediately, as before. This hook runs after submitter metadata, event dates and venue terms are saved. Other pending events and trusted submissions published immediately do not trigger this email. A post-level notification marker suppresses repeat upserts. The old job-queued admin email is removed: jobs that fail before event persistence no longer email the admin; Data Machine job logs remain the failure diagnostic.

The recipient uses `extrachill_pending_event_submissions_recipient`, falling back to `admin_email`. Mail includes event details, view/edit links, the pending **events** list, and signed Approve/Reject links. Both the staged action and links have a seven-day lifetime. Links are bearer credentials: do not forward the mail to someone who should not review submissions.

Data Machine owns signature verification, scanner-safe GET confirmation, POST resolution and single-use claims. Approval consumes its authorization receipt and calls `wp_update_post`, preserving the existing pending-to-publish submitter notification. Rejection uses the resolved-action observer (the substrate only calls `apply` on acceptance) and `wp_trash_post`; already-resolved events are not modified. If WordPress trash is disabled, rejection logs an error and leaves the event pending rather than permanently deleting it. Expiry changes no post state. Users resolving without a signed link need event edit and publish capabilities. The only machine resolver allowed is the Events Bot, through the staged grant below.

If signing is unavailable, the review email still supplies wp-admin review links. Mail delivery failures retain the existing dispatch logging behavior; this change does not add a mail retry queue.

## Events Bot review

`EventSubmissionAutoReview` reviews each staged submission in a single WP-Cron event (`extrachill_events_bot_review_submission`), never inside the submission request. Failures inside the review escalate; they never fail the submission.

**Agent.** The agent slug is the `extrachill_events_bot_agent_slug` option (default `events-bot`, filter `extrachill_events_bot_agent_slug`). It resolves to a Data Machine agent through the agents table, or the `extrachill_events_bot_agent_id` option, or the `extrachill_events_bot_agent` filter (`{agent_id, owner_id}`).

**Grant.** The pending action is staged with one resolver grant: `types` `system_task`/`agent`, `resolvers` `system_task:<agent_id>` and `agent:<agent_id>`, `kinds` `extrachill_event_submission`, `decisions` `accepted`/`rejected`, and `required_payload_fields` `rationale`, `checks`, `decision`. Data Machine refuses a bot resolution missing that evidence. If no agent is configured, no grant is staged (an unscoped grant would match any machine resolver). The bot resolves the existing action as its `system_task:<agent_id>` principal, the same principal a Data Machine AI step owned by the agent uses, so approval goes through `approve()` (normal publish transition, submitter email) and rejection through the trash observer.

**Checks.** Each one is recorded as `pass`, `fail` or `unknown` with a detail:

- `music_event`, `not_junk`: from the judge (see below).
- `future_date`: the event day is today or later.
- `venue_city`: the assigned venue term's city/state matches the city (and state, when both are known) the submitter typed. The submitted facts are captured from the upsert context in `_extrachill_submission_review_facts` before venue resolution can rewrite them.
- `source_artist`, `source_date`, `source_city`: the fetched info/ticket URL mentions the headliner, the event date, and the venue term's city. Script/style bodies are ignored.
- `not_duplicate`: no other published/pending/scheduled event at the same venue term on the same day with the same headliner.

**Decision.**

- **Reject** only for clear junk: the judge returns `spam`, `non_music` or `abuse`, or the date is past.
- **Approve** only when every check above passes.
- **Escalate** everything else. The post stays pending and the existing review email (signed Approve/Reject links) is sent with the bot's rationale and the checks that did not pass at the top.

If Data Machine refuses the resolution, the bot records a `resolution` failure and escalates. The verdict (`decision`, `would_decide`, `rationale`, `checks`, `failed`, `reviewed_at`, `agent`) is stored in `_extrachill_events_bot_review`, and the rationale and checks are also the resolution payload stored on the pending action. Auto approvals and rejections are logged in the `extrachill_events_bot_recent_decisions` option. The daily digest lists them with view/edit links, then clears the log. A digest with only bot decisions is still sent.

Post 790345 ("Ernest Aines - Live in Baltimore") is the regression fixture (`tests/Fixtures/events-bot/ernest-aines-790345.html`). The submitter typed Baltimore and the ticket page says 811 Cathedral St, Baltimore, MD, but the event was attached to a same-named venue in Athens, GA (#2044). Both `venue_city` and `source_city` fail, so the bot escalates.

**Kill switch.** Option `extrachill_events_bot_auto_decisions` (default on; filter `extrachill_events_bot_auto_decisions_enabled`). When it is off, every submission escalates with the bot's notes, including what it would have decided.

**Judge (AI step).** Music and junk judgement goes through the `EventSubmissionJudge` interface, supplied by the `extrachill_events_bot_judge` filter. A Data Machine job run as the events-bot agent is the intended implementation, but none ships yet. With no judge, `music_event` is `unknown`, so nothing is auto-approved and only past dates are auto-rejected. Every other submission escalates with the deterministic checks attached.

Verification:

```sh
vendor/bin/phpunit -c phpunit-event-submission-approval-unit.xml.dist
vendor/bin/phpunit -c phpunit-event-submission-auto-review-unit.xml.dist
vendor/bin/phpunit -c phpunit-pending-event-submissions-unit.xml.dist
vendor/bin/phpunit -c phpunit.xml.dist
```

The isolated approval suite tests consumer wiring with Data Machine/WordPress doubles. On a coordinated WordPress install, additionally submit an anonymous event, open each link while logged out (GET must not mutate), confirm via POST, verify repeat use is harmless, and check that approval sends the existing submitter publication email.
