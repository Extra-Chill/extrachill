# Photo contest night journey

Two phone-sized (390×844) personas walk a live `extrachill/photo-contest` page on extrachill.com.

1. **entrant-at-venue**: lands on the contest page, taps **Upload your costume photo**, picks a camera-roll JPEG (set on the file input, since steps cannot drive a native file chooser), then fills email, name and Instagram handle in the entry modal and submits. The upload goes through the real multipart upload and the Turnstile-guarded `extrachill/v1/content-blocks/photo-contest/submit` route. The entrant should then land on the share panel with a personal link and an in-person QR code (from `extrachill/v1/tools/qr-code`).
2. **friend-voter**: at the venue or not, opens an earlier entrant's personal share link (`?entry=<id>`), votes with an email, taps again (which must not double-count), then taps "See all entries" and votes for a second costume using the remembered email. Its email prompt opens in a modal.
3. **entrant-checks-in-later**: on another phone, tries to get back to their entry with only their email. Email is only asked inside the modal after a photo, so the persona picks a photo, types the email and is observed there (`entrant-other-phone`), then finishes the modal to see whether the existing entry is handed back.

## Seed decisions
- The contest page is recreated by domain. Entries and voting are open now, with a backstop close three days out and finalists display on.
- Three earlier entrants are submitted through `extrachill_content_blocks_photo_contest_submit_entry()`. Only the photo store seam is substituted, with a sideload, because a run-php process has no HTTP upload. The browser entrant uses the real upload path.
- Submit and vote pass request admission through the rig's sandbox-compat store for the shared limiter (`extrachill_rate_limit_store`), the way Redis admits them in production.
- The camera-roll pick is observed as `picked` (files on the input when the change fired). The form keeps the File in state and clears the input, so `files` reads 0 afterwards; the step waits for the modal preview instead.
- Turnstile uses Cloudflare's always-pass test keys, plus the product's `extrachill_bypass_turnstile_verification` seam, because an automated browser cannot solve a challenge.

`build-journey.py` generates `journey.json`. Edit the script, not the JSON.
