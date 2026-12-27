# Team Dispatch

`inc/core/team-dispatch.php` delivers notices to the team's channel through the `agents/dispatch-message` ability, with email as the fallback. Docs feedback (`extrachill-docs`), [editorial submissions](#editorial-submissions), and [claims and event submissions](#claims-and-event-submissions) use it.

## Configuration

Network site options, all empty by default. Each has a filter of the same name.

| Option | Purpose |
|---|---|
| `extrachill_team_dispatch_channel` | Channel that starts an agent session |
| `extrachill_team_dispatch_notify_channel` | Channel that only posts a notice |
| `extrachill_team_dispatch_recipient` | Destination for notices that do not name their own |
| `extrachill_team_review_recipient` | Destination for [claim and event submission notices](#claims-and-event-submissions); defaults to `extrachill_team_dispatch_recipient` |
| `extrachill_team_event_submissions_conversation` | Existing conversation where an agent reviews [event submissions](#event-submissions-conversation) (`extrachill-events`); empty keeps their notices notify-only |

Set them with `wp network meta update 1 <option> <value>`. Without a recipient and at least one channel, notices are emailed.

## Queue a notice

`ec_users_queue_team_notice( array $notice )` stores the notice, schedules a WP-Cron job and returns `true`. On a `WP_Error` nothing was queued, so the caller must deliver the notice itself.

Jobs are stored and run on the main site, whichever site calls the helper, because only the main site can run the dispatch channels.

| Key | Purpose |
|---|---|
| `kind` | Short identifier, sent as dispatch metadata |
| `agent_message` | Prompt for an agent session; leave empty to never start one |
| `notice_message` | Text for the notify-only channel |
| `recipient` | Destination for both channels, stored with the job; defaults to `extrachill_team_dispatch_recipient`. Take it from configuration, never from user input |
| `conversation_id` | Existing conversation for the agent channel to continue; empty starts a new one. The notify-only channel never gets it. Take it from configuration, never from user input |
| `email` | `to`, `subject`, `message` and `headers` for `wp_mail()` |
| `email_copy` | Also send the email after a channel delivery, for details that must stay out of the channel |

Pass public input through `ec_users_team_dispatch_untrusted_block( $label, $text )`, or `ec_users_team_dispatch_neutralize( $text )` for a single line. Both break up mentions and code fences and remove email addresses.

## Delivery

The agent channel is tried first (when there is an `agent_message`), then the notify-only channel, then email.

- The job is an option on the main site and is deleted only after delivery. A job already queued on another site is still delivered from there.
- A channel is struck off the job before it is tried, so a later run never repeats it.
- A failed email is retried after 10 minutes, backing off to once a day, until it is accepted.
- If a worker dies mid-delivery, another run continues with the next route after about 30 minutes. If the dead worker's message had already gone out, the team sees that notice twice; it is never lost.

The permission grant on `agents_dispatch_message_permission` applies only to the job being dispatched, only while it is being dispatched.

## Editorial submissions

`inc/notifications/review-notify.php` watches main-site posts entering `pending`, so submissions from Studio, wp-admin, REST and WP-CLI are all announced. The reviewer (the main site's `admin_email` user, or else its first editor) gets a bell notification. The team gets a notice that asks an agent to prep the post against the editorial checklist and wait for approval before publishing. If neither channel delivers, the reviewer gets an email with the review link.

- Each submission is announced once, including on retry. Saving a pending post announces nothing; sending it back to draft and submitting it again does.
- A reviewer's own submission is not announced.

These main-site options (`wp option`, not network options) each have a filter of the same name:

| Option | Purpose |
|---|---|
| `extrachill_studio_review_recipient` | Destination for review notices; defaults to `extrachill_team_dispatch_recipient` |
| `extrachill_studio_review_mention` | Reviewer to mention; a numeric chat user ID becomes a mention, anything else is used as written |

The channels are the `extrachill_team_dispatch_*` ones above.

## Claims and event submissions

These notices go to `ec_users_team_review_recipient()`, which reads the `extrachill_team_review_recipient` network option.

| Kind | Source | Agent session |
|---|---|---|
| `team-claim` | A new artist or venue claim (`inc/teams/TeamClaimNotifier.php`) | Checks the claim read-only and recommends a decision. A team member decides in Studio |
| `event-submission` | A public event submission that needs a person (`extrachill-events`) | None by default; see [below](#event-submissions-conversation) |
| `event-submissions-digest` | The daily list of pending submissions (`extrachill-events`) | None by default; see [below](#event-submissions-conversation) |

Channel messages leave out email addresses and signed approve/reject links. The fallback email has both. If a notice can't be queued, the same email is sent directly.

`inc/core/team-review-notices.php` holds the shared parts: `ec_users_team_review_email()` renders `ec_send_email()` arguments into a notice's `email`, `ec_users_team_review_line()` makes public input safe for one line, and `ec_users_team_review_url()` removes email addresses from a public link.

### Event submissions conversation

Set `extrachill_team_event_submissions_conversation` to the ID of one standing conversation to have an agent review submissions there: each one that needs a person, and the daily digest of all pending ones. Set it only once the agent channel's transport supports `conversation_id`.

The agent checks each pending submission read-only, posts a recommendation for each and waits. It publishes or rejects only after a team member approves in that conversation, by resolving the submission's pending action with `agents/resolve-pending-action`.

If the agent channel fails, the plain notice goes to the notify-only channel, then email. Notices stay notify-only when the option is empty. No digest is sent when nothing is pending.
