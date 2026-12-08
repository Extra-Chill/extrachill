# Journey: door-night-phone

Door night on a phone (Extra-Chill/extrachill#2362). Door staff work a
guest list of about 150 names at a venue modeled on the Royal American. The
phone is 390x844, touch, in dark mode, with one 360px Android pass. The
owner and manager work Setup from their phones, a band fills its spots from
its invite link, and a guest's pass QR is checked at `/rsvp-verify/`.
`grade.php` then holds every claim against the passes and check-ins tables
the product wrote. The Royal American runs real door check-in on 12/17. This
journey is the dress rehearsal.

## Who walks it

All of these are fixture users created by `seed.php`, not pinned personas.

- **Dee Door (Royal)** (`auth-user-id=2363`): door staff. A plain subscriber
  and an active, switched-on member of the venue's team, as real door staff
  are. Walks the door paths (1–10, 15, 16, 17 and the 360px pass). In path
  6 she is refused the walk-up add: only owners and managers get it.
- **Otto Off (Royal)** (`2364`): a second door staffer, switched off with
  the Team switch's own ability. Walks path 9 and the on/off half of path
  13.
- **Rae Owner (Royal)** (`2361`): venue owner, on the Extra Chill `team`
  role (the rollout rung venue membership management sits behind). Walks
  the owner half of the walk-up (6), Setup (11), imports (12), team (13)
  and bands (14).
- **Max Manager (Royal)** (`2362`): the venue's second owner (the manager). Removes a name (15)
  and turns the guest list off mid-night (16). Also stands in for "the
  other phone" in path 4.
- **Nia New (Royal)** (`2365`): added to the team by email in path 13, then opens
  the door.
- **The band** (no user): Door Test Band opens its invite link logged out
  (14).

## Fixture

Venue "Royal Door Test Hall" with tonight's show "Little Stranger + Damn
Skippy (Door Test)" at 8:00 pm venue time, plus tomorrow's "SUSTO (Door Test)". The door
list holds 147 people across sections: typed names (accents, apostrophes,
two Sam Riveras, a 4-ticket buyer, a +2, a very long name), a Wholly Ticket
spreadsheet (38 tickets, one barcode each, imported through
`extrachill/import-ticket-spreadsheet`), the venue's standing list, and a
band party (4 members, 2 spots each, all already in). A few names are
checked in before the phones arrive. Everything goes through the product's
registered abilities. The seed writes rows directly only when an ability
refuses for a sandbox reason.

## Paths and what the grade checks

| # | Path | Who | Checked against |
| --- | --- | --- | --- |
| 1 | Open the show from a link; then from Venue Settings > Door | door | door list renders names above the fold; Door tab lists tonight first with one tap to the door |
| 2 | Search: partial, last name, accent-free, accent, `'`, `’`, no apostrophe, typo, long name, no match, clear | door | visible rows |
| 3 | Check in a single, a 4-ticket buyer (1, then the rest), a +2, one name from each section | door | passes and check-ins tables |
| 4 | Double tap; a second phone checked the name in a moment ago; two phones at the same moment | door + manager | one check-in row each, made by the right user |
| 5 | Mis-tap: undo from the phone | door | an Undo/Not in control |
| 6 | Walk-up (Extra-Chill/extrachill#2408): door staff search an unknown name; then the owner adds it from her phone | door, owner | door staff see Not on the list and no `[data-door-walk-up]` button (absent or hidden); the owner gets it, one tap checks the pass in with `issued_by_user_id` = the owner and the source line "Walk-up, added by Rae Owner (Royal)" |
| 7 | Reload: header count | door | the tables at that moment (fixture tally) and the section counts |
| 8 | Network drop on Check in; slow 3G | door | no false Checked in, an error, nothing written; a busy state, then one check-in |
| 9 | Switched-off staffer opens the door link | off staff | no names, no Check in |
| 10 | What door staff can reach (Setup, settings) | door | no Setup controls |
| 11 | Setup on a phone: every section opens, fits 390px, settings save | owner | overflow, saved notice |
| 12 | Import: paste, photo of a paper list, Wholly Ticket file twice, text file twice | owner | no doubles in the passes table; the photo is read for review |
| 13 | Team: add by email; switch on; they see the door; switch off; they don't | owner, off staff, new | door visibility per switch |
| 14 | Bands: owner invites; band fills its last spot, hits its limit, asks for more | owner, band | band passes = spots |
| 15 | Manager removes a name; the door stops showing it | manager, door | pass revoked |
| 16 | Guest list off mid-night: the door still works | manager, door | names stay; check-ins land |
| 17 | Pass QR at `/rsvp-verify/` (check in; already used); tap the one Scan button beside Find a name, then type a Wholly barcode and a code not on the list | door | check-ins table; "Not on this list"; closed, no scan field shows, and one tap opens it (extrachill#2409) |
| — | Threat model: Already in, Not on the list, same name, with the band, taps after typing, readable in the dark | door | row text, contrast ≥ 4.5:1 |
| — | Results above the fold: after searching "Already In Avery" and after a no-match search, the first row (or the Not on the list notice) is fully inside 390x844, with Scan on the search row (extrachill#2409) | door | bounding boxes vs. the viewport |
| — | Every page: no sideways scroll at 390/360px, taps ≥ 44px, no console errors, every class styled, dark mode | all | per-page audit |

## Tap counts

Measured from the moment the name is typed:

- **Name said → checked in: 1 tap** (Check in on the only matching row).
- **Name said → turned away: 0 taps**. The empty result is the answer.

## Approximations and their gaps

- **Two phones are one browser plus an ability call.** `door-fixture.php`
  answers `?ec_door_phone_b=<name>` by calling `extrachill/redeem-event-pass`
  as the manager, the same call a second phone's Check in tap makes. The
  door phone then taps the same name. *Gap:* the second phone's screen is
  never rendered, so nothing is learned about what that phone showed, and
  "the same moment" is a `Promise.all` of the fixture call and a tap.
  That's close, but it is not two radios racing.
- **Network drop.** The page's `fetch` is patched to reject calls to
  `redeem-event-pass` with `TypeError: Failed to fetch`. *Gap:* only that
  request fails. Real dead zones also drop page loads, assets and the
  reconnect, and a request that reaches the server whose response is lost
  is not simulated.
- **Slow 3G.** The same patch delays `redeem-event-pass` by 6 seconds before
  sending it. *Gap:* this is latency on one request, not bandwidth.
  Everything else loads at sandbox speed.
- **Dark mode** is `prefers-color-scheme: dark` emulation, not an OS theme,
  and contrast is computed from styles, not measured on a screen.
- **The photo import** uploads a canvas-drawn PNG of two names. The
  sandbox has no AI provider key, so the product answers "Reading names
  from a photo is unavailable right now". The case stays pinned to
  Extra-Chill/extrachill#2175, so this path is not proven here.
- **The camera** is not exercised. Path 17 types the barcode into the scan
  box (camera scanning is Extra-Chill/extrachill#2360).
- **Rewrite rules.** The rig activates plugins from another blog's context,
  so the events site's stored rules can miss the plugin's own
  `/rsvp-verify/` rule. The fixture flushes once from an events request when
  that rule is missing, and records that it did
  (`ec_door_night_rewrite_repaired`, shown in the p17 evidence).

## Findings

Every finding is pinned in `grade.php` (`$dnp_known_findings`) to an open
issue. Pinned findings are not regressions. When an issue is fixed, the run
reports the case as `unpin`. Each finding carries a one-line `detail`, which
the journeys workflow prints in its summary.

| Case(s) | Issue | Evidence |
| --- | --- | --- |
| p01-venue-settings-door-tab | Extra-Chill/extrachill#2398 | `evidence/p01-venue-settings-door-tab.png` |
| p02-search-smart-apostrophe, p02-search-no-apostrophe, p02-search-typo | Extra-Chill/extrachill#2388 | `evidence/p02-search-smart-apostrophe.png`, `evidence/p02-search-no-apostrophe.png`, `evidence/p02-search-typo.png` |
| t-already-in, t-already-in-wholly, t-not-on-list-clear, p04-second-phone, t-readable-dark | Extra-Chill/extrachill#2387 | `evidence/t-already-in-avery.png`, `evidence/t-already-in-wholly-ticket.png`, `evidence/t-not-on-the-list.png`, `evidence/p04-second-phone-already-in.png` |
| t-band-count | Extra-Chill/extrachill#2389 | `evidence/t-with-the-band.png` |
| p05-mistap-undo | Extra-Chill/extrachill#2391 | `evidence/p05-mistap-no-undo.png` |
| p08-network-drop | Extra-Chill/extrachill#2390 | `evidence/p08-network-drop.png` |
| p11-setup-saves | Extra-Chill/extrachill#2393 | `evidence/p11-settings-saved.png` |
| p12-photo | Extra-Chill/extrachill#2175 | `evidence/p12-photo-of-list.png` |
| p16-list-off-door-works | Extra-Chill/extrachill#2386 | `evidence/p16-door-after-off.png` |
| p17-verify-pass, p17-verify-already | Extra-Chill/extrachill#2400 | `evidence/p17-verify-page.png`, `evidence/p17-verify-already-in.png` |
| all-tap-targets | Extra-Chill/extrachill#2399 | `evidence/p01-door-first-look.png` (the Check in and More buttons) |

## Run it

On the Lab, with the monorepo packages built from the branch (as in the
rig README's "Monorepo package sourcing" and `.github/workflows/journeys.yml`):

```bash
homeboy --output select.json deploy extrachill-monorepo \
  --ref "$(git rev-parse HEAD)" --outdated --dry-run
packages="$(jq -ce '.data.results | map({key: .id, value: {artifact_path, content_key}}) | from_entries' select.json)"
homeboy rig up extrachill-network --placement lab \
  --setting-json extrachill_journeys='["door-night-phone"]' \
  --setting-json extrachill_monorepo_packages="$packages" \
  --setting extrachill_wp_codebox_bin=/abs/path/to/wp-codebox
```

Locally, the same settings go in `HOMEBOY_SETTINGS_JSON` for
`homeboy rig up extrachill-network`. If Chrome dies with "Socket path too
long", set `TMPDIR` to a short path.

The result's `EXTRACHILL_JOURNEY_RESULT:` line (base64 JSON) holds every case
with its outcome, `detail`, evidence and `pinned_issue`. Screenshots are in
the run's artifact root under `files/browser/`.

`journey.json` is generated. Edit `build-journey.py`, then run
`python3 build-journey.py > journey.json`.

## Evidence

`evidence/` holds one screenshot per path and one per finding from a Lab run,
cropped to 390px wide and kept small. Everything else stays in the rig's
artifact root.
