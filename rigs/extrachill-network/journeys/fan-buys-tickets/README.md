# Fan buys tickets

[#2597](https://github.com/Extra-Chill/extrachill/issues/2597) follows Mira, an anonymous fan on a 390 px phone who later registers on desktop. The seed sets up a venue, artist, published shows and a connected seller. It does not create Mira's account or any of her orders.

| Browser path | What the grade checks |
| --- | --- |
| Events home → calendar → venue and artist listings | Find the seeded show, see a priced ticket CTA on each listing, and open the same checkout. When a CTA is absent, the show link still exercises discovery independently. |
| Real buy form | Invalid email and excessive quantity are explained without creating an order or Stripe session. Two rapid buy clicks create one guest order and one Stripe session. Visible amounts are checked against the Stripe line items and WooCommerce total. |
| Local provider → return → inbox | Pay through the signed sandbox webhook, refresh the real confirmation, and open a pass from the captured email. Check the pass against the issued rows and the show details, and check that refresh changes neither fulfilment nor mail. |
| Show → Lost your tickets? | As a guest, ask Shop's “Email me my tickets” form for an unknown address and then for her own. Both get the same message; her inbox receives a mail linking every issued pass, and the unknown address receives nothing. |
| Back / expiry | Follow the actual Stripe cancel URL, inspect the abandoned order and retry on the show. Simulate provider time reaching the 30-minute expiry and check that the real webhook releases stock and that the show explains what happened. |
| Sold out / past / cancelled | No visible buy control. The grade checks the show state, copy and absence of checkout orders. The past show is reached from the venue calendar's Past Events view. |
| Desktop registration → linking | Register the same guest email and open My Account → Tickets. Ask for the emailed link, open it from the inbox, confirm, and check that the guest show now appears there and that the stored order's `customer_id` is the new account. |

The rig uses Ticket Night's Stripe SDK fake, loopback failure observer and queued mail drain. Before opening the inbox, a sandbox tool runs each site's pending recovery and mail actions, since the rig has no async cron. The browser submits the real checkout form; only the fake Stripe destination is substituted with a local provider screen. No live Stripe or SMTP is used. Expiry advances the fake provider's clock, not WordPress's clock or the order timestamp. The inbox exposes captured `wp_mail` output, not a generated pass URL.

The grade pins source-identified findings to [#2605](https://github.com/Extra-Chill/extrachill/issues/2605) (listing CTAs), [#2606](https://github.com/Extra-Chill/extrachill/issues/2606) (upfront prices), [#2607](https://github.com/Extra-Chill/extrachill/issues/2607) (cancelled checkout hold), [#2608](https://github.com/Extra-Chill/extrachill/issues/2608) (expiry copy), and [#2609](https://github.com/Extra-Chill/extrachill/issues/2609) (cancelled show). Pins match the specific symptom, not missing browser evidence. A pin that passes requires removal; missing checkpoints are a regression, not a pass.

## Running it

Follow the [rig setup](../../README.md) and select `fan-buys-tickets` in the Network journeys workflow or in `extrachill_journeys`. The workflow packages the checked-out components and runs the full browser flow. Keep screenshots and the grade payload in run artifacts. To change browser steps, edit `build-journey.py` and regenerate the committed `journey.json`.
