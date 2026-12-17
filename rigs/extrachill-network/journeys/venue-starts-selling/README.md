# Venue Starts Selling

[Extra Chill #2598](https://github.com/Extra-Chill/extrachill/issues/2598)
starts with a scraped venue and calendar entry, a reviewer, and a legacy
non-owner roster member. The claimant account, ownership, payout account,
new show, ticket offer, orders, and passes are not seeded.

The browser signs up on Auth, claims the venue from Events, and has staff
review the claim. It looks for payout setup in Venue Settings, accepts the
seller agreement in Shop, and completes the fake hosted Stripe form. The
fake answers the real Stripe SDK calls and sends a signed `account.updated`
webhook to Shop. Event submission uses the real form and Data Machine
workflow; the fixture substitutes inference and drains that submission's
queued steps locally. Cloudflare's widget script cannot load in the sandbox,
so the browser writes the solved-widget token it would add (as
`anonymous-event-submission` does) and the server accepts it through the
product's Turnstile bypass seam. The owner configures GA, a hidden VIP tier, and a
discount code through ticket setup. Two separate guest sessions buy tickets
through the Events checkout form and the fake hosted Stripe checkout. The
owner reviews sales, changes the price, checks one buyer in on a phone, and
refunds the other. The non-finance member opens the same Tickets tab to
check for a readable refusal and the absence of refund controls.

The grader checks browser observations against membership, submission,
ticket offer, payment provider, WooCommerce, pass, and buyer mail records.
Zero and negative prices are tested separately. Quantity zero currently
means use guest-list capacity, not sell zero tickets; the scenario checks
that the form explains and persists that fallback. The Shop ticket order
path does not send the merchandise seller order email, so the journey
checks buyer pass mail rather than requiring a seller email that is not
implemented.

The sandbox database is SQLite, and Data Machine deliberately refuses
identity-backed post upserts there
([data-machine#2971](https://github.com/Extra-Chill/data-machine/issues/2971):
SQLite does not claim InnoDB parity). The owner's submission and its
workflow job still run for real, but the event upsert fails closed, so the
show is never created in this runtime. The grade reports `publish-show` as a
sandbox-gap skip only when the job failed with that exact refusal and no show
exists; any other failure stays a finding. Cases that need the show skip
with that attribution.

Known findings are narrow: [#2603](https://github.com/Extra-Chill/extrachill/issues/2603)
on access after claim approval, [#2602](https://github.com/Extra-Chill/extrachill/issues/2602)
on payout discovery and dead-end setup errors,
[#2612](https://github.com/Extra-Chill/extrachill/issues/2612) on missing
Tickets-tab totals, and [#2613](https://github.com/Extra-Chill/extrachill/issues/2613)
on turning sales off with outstanding orders. An unmatched failure is a
regression; a fixed pin requires removal. Reaching a prerequisite does not
pass downstream cases: cases blocked by it are skips, and each skip names the root case (and its
pinned issue, if any) that blocked it.

From the repository root, regenerate the browser contract with
`python3 rigs/extrachill-network/journeys/venue-starts-selling/build-journey.py`.
Run `node rigs/extrachill-network/tests/contract.test.mjs` for recipe wiring.
Select `venue-starts-selling` in the Journeys workflow for browser and
server-side verification. Screenshots and observations belong to the run,
not to checked-in evidence files.
