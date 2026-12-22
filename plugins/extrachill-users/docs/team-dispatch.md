# Team Dispatch

`inc/core/team-dispatch.php` delivers notices to the team's channel through the `agents/dispatch-message` ability, with email as the fallback. The first consumer is docs feedback (`extrachill-docs`).

## Configuration

Network site options, all empty by default. Each has a filter of the same name.

| Option | Purpose |
|---|---|
| `extrachill_team_dispatch_channel` | Channel that starts an agent session |
| `extrachill_team_dispatch_notify_channel` | Channel that only posts a notice |
| `extrachill_team_dispatch_recipient` | Destination handed to either channel |

Set them with `wp network meta update 1 <option> <value>`. Without a recipient and at least one channel, notices are emailed.

## Queue a notice

`ec_users_queue_team_notice( array $notice )` stores the notice, schedules a WP-Cron job on the current site and returns `true`. On a `WP_Error` nothing was queued, so the caller must deliver the notice itself.

| Key | Purpose |
|---|---|
| `kind` | Short identifier, sent as dispatch metadata |
| `agent_message` | Prompt for an agent session; leave empty to never start one |
| `notice_message` | Text for the notify-only channel |
| `email` | `to`, `subject`, `message` and `headers` for `wp_mail()` |
| `email_copy` | Also send the email after a channel delivery, for details that must stay out of the channel |

Pass public input through `ec_users_team_dispatch_untrusted_block( $label, $text )`, or `ec_users_team_dispatch_neutralize( $text )` for a single line. Both break up mentions and code fences and remove email addresses.

## Delivery

The agent channel is tried first (when there is an `agent_message`), then the notify-only channel, then email.

- The job is an option on the queuing site and is deleted only after delivery.
- A channel is struck off the job before it is tried, so a later run never repeats it.
- A failed email is retried after 10 minutes, backing off to once a day, until it is accepted.
- If a worker dies mid-delivery, another run continues with the next route after about 30 minutes. If the dead worker's message had already gone out, the team sees that notice twice; it is never lost.

The permission grant on `agents_dispatch_message_permission` applies only to the job being dispatched, only while it is being dispatched.
