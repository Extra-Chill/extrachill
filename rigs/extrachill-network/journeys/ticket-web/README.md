# Ticket Web

[Journey #2600](https://github.com/Extra-Chill/extrachill/issues/2600) follows one Charleston show across Events, Shop, Artist and extrachill.link. The fixture supplies an existing one-seat $20 offer, a mapped artist profile and Link Page, a connected venue seller, and a fan account. It does not purchase, RSVP, change the price, or cancel the show.

1. Observe the public show, `/all/`, the city and venue archives, the artist profile and Link Page, and Near Me. Read the venue partner feed using its fixture key and inspect the Event JSON-LD, upcoming sitemap and share metadata.
2. The seller saves $30 in Ticket Setup. Revisit the exact same URLs as an anonymous visitor. The journey leaves invalidation to production hooks; it does not manually clear caches between states. Cache evidence records the `X-Extrachill-Cache` header and compares successive states only when the previous URL was observed warm. The rig still performs its standard CLI purges around seed and grade.
3. The fan marks Going and buys the last ticket through the real checkout form. The shared Ticket Night fake observes Stripe without external egress, and the fixture delivers a signed completion to the real Shop webhook. The queued mail worker runs inside `action_scheduler_run_queue`. Check the sold-out surfaces, WooCommerce order, Stripe line items, paid pass, captured mail, My Shows and the account-to-pass-to-event links.
4. The seller uses Venue Settings → Tickets → **Show cancelled? Refund everyone**. Check the updated public surfaces, persisted sale closure, original order refund and pass revocation.

A missing prerequisite is not a pass. Exact matches for open issues are recorded as findings, and a pinned case that passes requires unpinning. The initial pins (#2606, #2610, #2611, #2614, #2615) are based on source inspection; the browser grade independently checks their signatures. Run the journey before adding further pins, and give each distinct product failure its own issue with the observed evidence.

## Run

Select `ticket-web` in the **Network journeys** workflow or run from the monorepo root with the prerequisites and package configuration in the [rig README](../../README.md):

```sh
homeboy rig up extrachill-network --setting-json extrachill_journeys='["ticket-web"]'
```

Edit `build-journey.py` and regenerate `journey.json` together. Browser captures and the `EXTRACHILL_JOURNEY_RESULT` belong to the run artifacts, not the repository.
