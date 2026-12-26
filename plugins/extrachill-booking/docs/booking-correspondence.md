# Booking correspondence

Venue booking configuration version 2 contains a versioned `correspondence` section with a booking address, fixed variable schema, three plain-text templates, and reminder policies. Persisted version 1 documents and version 1 update clients normalize into version 2. Updates use the existing venue-scoped revision lock and atomic audit record.

`extrachill/preview-booking-correspondence-template` requires venue authorization and an expected template version. The send path uses the same renderer, derives booking and venue variables server-side, and snapshots the rendered subject and body in the durable intent. Enabled reminder policies own the delay and expected statuses; dispatch suppresses a pending reminder if its template or policy version changes. Rendering is a single non-recursive replacement pass over allowlisted `{{variable}}` tokens. Unknown variables, subject newlines, unsupported template keys, stale versions, and invalid reminder statuses are rejected.

Messages are queued through Data Machine as the platform, not as the current user, because automatic replies and reminders run with no user and venue members may not send site mail themselves. Venue authorization is checked before that. When Data Machine definitely refuses a message, it is recorded as failed and can be retried within the attempt limit. When the outcome is unknown, the message needs reconciliation and is not resent.

Every queued message carries its intent ID and claim attempt as Data Machine `correlation`. When the email reaches its final outcome, Data Machine fires `datamachine_queued_email_result` with those values, and Booking settles a message that still needs reconciliation:

- `sent` records the message as `queued`, with the worker's action ID.
- `failed` records the message as `failed`, so it can be retried within the attempt limit.

Results without a Booking correlation, for unknown intents, for an earlier attempt, or for messages that are already settled change nothing. In particular, a message already recorded as `queued` stays `queued` if its delivery later fails. A result that cannot be stored is written to the Data Machine log.

`extrachill/reconcile-booking-message` recovers a reminder whose schedule receipt was lost by finding its Action Scheduler action. For a queued message it only reports `queue_result: not_received`, because the queue stores no readable message reference. Messages queued before correlation was added never receive a result and keep needing reconciliation.

End-to-end email threading and inbound attachment ingestion remain blocked by [Data Machine #2992](https://github.com/Extra-Chill/data-machine/issues/2992). Events must not invent a second transport or mailbox. The blocker must first provide queued-send threading headers, durable outbound Message-ID receipts, opaque inbound provider references, private attachment handoffs, and provider-authenticated sender evidence suitable for SPF/DKIM/DMARC-equivalent trust decisions. Extra-Chill/extrachill-events#313 stays open until that contract is available and the remaining ingestion, matching, human-reply suppression, and reconciliation work is complete.
