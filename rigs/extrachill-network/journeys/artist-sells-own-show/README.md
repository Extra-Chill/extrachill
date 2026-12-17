# Artist sells their own show

[#2599](https://github.com/Extra-Chill/extrachill/issues/2599) follows Far Signal Tour, an artist with no account playing an independent DIY venue. Start at `extrachill.link/join`, create the artist and Link Page, save a music link, connect payouts in Shop, then use **Shows → Add a show** to submit at Signal Room DIY. An anonymous phone session checks the public Link Page against the saved link.

The seed provisions public pages, the public Shop rollout, the venue, and one unrelated listing for a separate operator probe. It does not create the artist, their show, an account binding, or a ticket offer. The Stripe fake from `ticket-night` captures account creation and the account link; the fake provider's **Finish test payout setup** button delivers signed `account.updated` through the real webhook. The grade compares the payout screen with the seller binding and fake calls, and the submission receipt with the queued job and captured mail. No live Stripe or SMTP is used.

## Current boundary

The independent operator opens the real ticket form to inspect its seller picker even when the artist's submission is still awaiting review. [#2604](https://github.com/Extra-Chill/extrachill/issues/2604) pins the absence of the payout-ready artist in that picker. A missing form, missing artist, or missing payout setup does not match the pin. If the artist becomes selectable, the grade asks for the pin to be removed. This control does not grant the persona permission to edit the venue's events.

The submission still goes through the real asynchronous editorial workflow. This journey does not fabricate a published show or substitute a venue seller to get a sale. Ticket discovery, phone checkout, artist sales and guest list, and bandmate finance separation are **not yet exercised**; the grade lists them as skips, not passes.

## Run

From the monorepo root, prepare the packages as described in the [rig README](../../README.md), then run:

```sh
HOMEBOY_SETTINGS_JSON="$(jq -nc --arg theme "$PWD/themes/extrachill" \
  '{extrachill_theme_source:$theme,extrachill_journeys:["artist-sells-own-show"]}')" \
  homeboy rig up extrachill-network
```

Edit `build-journey.py` and regenerate `journey.json` with `python3 build-journey.py` from this directory. The network journey run captures browser screenshots and the structured grade for review.
