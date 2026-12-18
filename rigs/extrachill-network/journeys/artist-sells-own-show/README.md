# Artist sells their own show

[#2599](https://github.com/Extra-Chill/extrachill/issues/2599) follows Far Signal Tour, an artist with no account playing an independent DIY venue. Start at `extrachill.link/join`, create the artist and Link Page, save a music link, connect payouts in Shop, then use **Shows → Add a show** to submit at Signal Room DIY. An anonymous phone session checks the public Link Page against the saved link.

The seed provisions public pages, the public Shop rollout, the venue, and one unrelated listing for a separate operator probe. It does not create the artist, their show, an account binding, or a ticket offer. The Stripe fake from `ticket-night` captures account creation and the account link; the fake provider's **Finish test payout setup** button delivers signed `account.updated` through the real webhook. The grade compares the payout screen with the seller binding and fake calls, and the submission receipt with the queued job and captured mail. No live Stripe or SMTP is used.

## Selling the show

The independent operator opens the real ticket form and checks that the connected artist appears in the seller picker even while the artist's submission is awaiting review. This control does not grant the persona permission to edit the venue's events.

The submission goes through the real asynchronous workflow; only inference is replaced. A seeded events editor then publishes it from the real editor; no status is written directly. After that the artist opens **Set up tickets** on their show, picks their artist profile as the seller and saves a $15 offer, and tries to add **Upcoming Shows** to their Link Page. An anonymous phone fan finds the show from the Link Page, the artist profile and the venue's Events listing, and buys two tickets; the provider screen delivers a signed `checkout.session.completed`. The artist then checks the door list and Shop, and invites a bandmate from **Profile Managers**. The bandmate accepts from a test inbox, and the grade checks they can see the show but not the money. The bandmate then tries to sell their own earlier show as the artist, from the seller list and by calling the ticket ability directly, and tries to re-price the artist's show; both are refused and neither offer changes ([#2672](https://github.com/Extra-Chill/extrachill/issues/2672)).

Each skip names the case that blocked it. Known findings are pinned narrowly: [#1689](https://github.com/Extra-Chill/extrachill/issues/1689) (no way for an artist to add Upcoming Shows to their Link Page) and [#2671](https://github.com/Extra-Chill/extrachill/issues/2671) (the artist gets the public guest view and sees the sale nowhere).

## Run

From the monorepo root, prepare the packages as described in the [rig README](../../README.md), then run:

```sh
HOMEBOY_SETTINGS_JSON="$(jq -nc --arg theme "$PWD/themes/extrachill" \
  '{extrachill_theme_source:$theme,extrachill_journeys:["artist-sells-own-show"]}')" \
  homeboy rig up extrachill-network
```

Edit `build-journey.py` and regenerate `journey.json` with `python3 build-journey.py` from this directory. The network journey run captures browser screenshots and the structured grade for review.
