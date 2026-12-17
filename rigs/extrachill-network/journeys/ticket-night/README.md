# Ticket night

[Journey #2574](https://github.com/Extra-Chill/extrachill/issues/2574) follows
Chris Gardner (venue finance owner), a guest buyer on a 390 px phone, the
door, and a separate signed-in buyer across Events and Shop.

| Path | What is exercised |
| --- | --- |
| 1–2 | The real `/guest-list/tickets/` form configures five tickets: $20 GA, hidden VIP, and NIGHT25 (25% off, two uses). The phone submits four GA tickets through the product checkout JS. The grade compares the pending order, hold and Stripe payload with the `$20 × 4`, account-pays example in [Shop's ticket docs](../../../../plugins/extrachill-shop/docs/tickets.md). |
| 3–4 | Signed completion and replay go through the Shop webhook. The grade checks the order, order-linked passes, booking ledger and captured mail. The browser opens the Session return URL and pass, then the door admits a guest. |
| 5 | Raw browser REST requests bypass form constraints, not server validation. Cases include hidden VIP, invalid and exhausted codes, quantity bounds, ASCII and CJK names, terms, a past show, and the final tickets held by another checkout. |
| 6–7 | The seller uses Venue Settings → Tickets; a direct request to the same refund route tests refusal after check-in. Separate orders cover dashboard refunds, dispute won/lost, early refund, and payment after cancellation. An isolated, seeded paid pass exercises Door Remove even when checkout fulfilment is broken. |
| 8 | A signed-in buyer checks out and opens `/my-account/tickets/`; the grade checks the stored customer and the visible show. |

The seed creates ancillary offers so cases cannot poison one another's inventory.
The main show's offer is never seeded. No live Stripe or SMTP is used: the SDK
HTTP client fakes account, session and refund operations and logs requests on
Shop. Mail is captured at `pre_wp_mail`; the fixture runs the real queued-mail
worker after issuance so the check does not depend on sandbox cron. Browser
egress remains limited to the two rig hosts. The redirected Stripe URL is
observed before the browser hits that fence, not visited on the real service.

Cross-site requests go through the rig's loopback bridge
(`compat/loopback.php`, #2572), which serves `127.0.0.1` REST requests in a
child PHP process and never sends a real request. Its worker writes the reply
to a private file, because Playground's `proc_open` pipe can return before a
slow child (Shop boots WooCommerce) writes. The journey's `loopback.php` only
records failed loopback replies for the grade; it never sends.

The Stripe fake keeps each charge's refund and dispute state, set by the
browser bridge before it delivers the webhook, and serves it from
`GET /v1/payment_intents/{id}` and `GET /v1/disputes`.

The grade pins only the issue-specific outcomes for #2567–#2571 and one
exercised #2573 finding (zero-decimal currency). The venue Tickets tab and its
"Refund everyone" control are pinned to #2583: Venue Settings renders blank
when the booking bundle calls the missing `sameDocument`. The pass link is pinned
to #2587 (the reserved `name` query var redirects it to the event) and My
Account → Tickets to #2588 (Shop has no account page template). A pinned case that passes
requires unpinning; an unrelated failure is a regression. A dependent case
that cannot run, such as opening an unissued pass, is a skip, not a pass.

## Running it

From the monorepo root, install the rig as described in the
[rig README](../../README.md), then run:

```sh
HOMEBOY_SETTINGS_JSON="$(jq -nc --arg theme "$PWD/themes/extrachill" \
  '{extrachill_theme_source:$theme,extrachill_journeys:["ticket-night"]}')" \
  homeboy rig up extrachill-network
```

Use the rig's package settings for deploy-parity components. Browser captures
and the `EXTRACHILL_JOURNEY_RESULT` payload belong to the run's artifacts.
To edit browser steps, change `build-journey.py`, run it, and commit the
regenerated `journey.json` alongside it.
