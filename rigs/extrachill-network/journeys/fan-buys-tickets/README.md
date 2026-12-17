# Fan buys tickets

[#2597](https://github.com/Extra-Chill/extrachill/issues/2597) follows Mira, an anonymous fan on a 390 px phone who later registers on desktop. The seed sets up a venue, artist, published shows and a connected seller. It does not create Mira's account or any of her orders.

| Browser path | What the grade checks |
| --- | --- |
| Events home → calendar → venue and artist listings | Find the seeded show, see a priced ticket CTA on each listing, and open the same checkout. When a CTA is absent, the show link still exercises discovery independently. |
| Real buy form | Invalid email and excessive quantity are explained without creating an order or Stripe session. Two rapid buy clicks create one guest order and one Stripe session. Visible amounts are checked against the Stripe line items and WooCommerce total. |
| Local provider → return → inbox | Pay through the signed sandbox webhook, refresh the real confirmation, and open a pass from the captured email. Check the pass against the issued rows and the show details, and check that refresh changes neither fulfilment nor mail. |
| Back / expiry | Follow the actual Stripe cancel URL, inspect the abandoned order and retry on the show. Simulate provider time reaching the 30-minute expiry and check that the real webhook releases stock and that the show explains what happened. |
| Sold out / past / cancelled | No visible buy control. The grade checks the show state, copy and absence of checkout orders. The past show must be opened from the venue calendar’s **Past Events** view, not from the empty archive’s fallback list. |
| Desktop registration | Register the same guest email and open My Account → Tickets, comparing the visible list to the order's stored customer. |

The rig uses Ticket Night's Stripe SDK fake, loopback failure observer and queued mail drain. The browser submits the real checkout form; only the fake Stripe destination is substituted with a local provider screen. No live Stripe or SMTP is used. Expiry advances the fake provider's clock, not WordPress's clock or the order timestamp. The inbox exposes captured `wp_mail` output, not a generated pass URL.

The grade pins source-identified findings to [#2605](https://github.com/Extra-Chill/extrachill/issues/2605) (listing CTAs), [#2606](https://github.com/Extra-Chill/extrachill/issues/2606) (upfront prices), [#2607](https://github.com/Extra-Chill/extrachill/issues/2607) (cancelled checkout hold), [#2608](https://github.com/Extra-Chill/extrachill/issues/2608) (expiry copy), [#2609](https://github.com/Extra-Chill/extrachill/issues/2609) (cancelled show), [#2601](https://github.com/Extra-Chill/extrachill/issues/2601) (guest order recovery), and [#2630](https://github.com/Extra-Chill/extrachill/issues/2630) (taxonomy archive calendars empty on SQLite; the grade records each archive's row and date-bucket queries as discovery evidence). Pins match the specific symptom, not missing browser evidence. A pin that passes requires removal; missing checkpoints are a regression, not a pass.

## Running it

On SQLite, [Data Machine Events’ count-query bug](https://github.com/Extra-Chill/data-machine/issues/4454) can hide **Past Events** even when the venue calendar lists upcoming shows. To verify the navigation on SQLite, use a Data Machine Events build with the count-query fix. The journey does not bypass the missing control.

Follow the [rig setup](../../README.md) and select `fan-buys-tickets` in the Network journeys workflow or in `extrachill_journeys`. The workflow packages the checked-out components and runs the full browser flow. Keep screenshots and the grade payload in run artifacts. To change browser steps, edit `build-journey.py` and regenerate the committed `journey.json`.
