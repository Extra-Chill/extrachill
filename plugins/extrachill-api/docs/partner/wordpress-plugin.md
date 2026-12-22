# WordPress plugin setup

Display your venue's Extra Chill shows on your WordPress site as crawlable HTML, with structured event data included automatically.

## Get your venue key

[Contact Extra Chill](https://extrachill.com/contact-us/) and tell us your venue name. We'll send you a key that connects your site to that venue.

Keep the key private, like a password. Don't put it on a page, in a screenshot, or in public code. If it gets out, or you change website providers, ask us to replace or cancel it.

## Install and connect

1. Download `extrachill-partner.zip` from the [latest release](https://github.com/Extra-Chill/extrachill-partner/releases/latest) of [Extra-Chill/extrachill-partner](https://github.com/Extra-Chill/extrachill-partner).
2. On your own site (WordPress 6.5+ and PHP 7.4+), open **Plugins → Add New Plugin → Upload Plugin**. Upload the ZIP, install it, and activate it.
3. Open **Settings → Extra Chill**, paste the key, and save. Your venue's name appears when the key works. The saved key is not shown in full.

To update later, download the newest ZIP from the same page and upload it the same way.

## Add upcoming events

Edit the page where you want your schedule and insert the **Upcoming events** block (`extrachill-partner/upcoming-events`). Or add a Shortcode block containing:

```text
[extrachill_events limit="10"]
```

Use a limit from 1 to 50. Publish the page and check it while signed out. The block and shortcode share the same server renderer: visitors and crawlers receive event HTML and one JSON-LD script per event, even if you place the block twice. Ticket buttons use the supplied Extra Chill links. A successful response with no events shows a no-upcoming-shows state.

## Optional booking embed

Add the booking embed block (`extrachill-partner/booking-embed`) if you want booking enquiries on the page. It appears only when the venue has a booking embed URL; otherwise the editor shows a notice and visitors see nothing.

Ask the Extra Chill team to add your site's HTTPS origin (for example, `https://www.example.com`) to the venue's booking embed allowlist. The plugin supplies that origin as `parent-origin` when rendering the iframe. Booking is the only iframe; upcoming events are never iframed.

## Caching and outages

The plugin caches responses for **15 minutes** by default (filterable by your developer). This local plugin cache is distinct from the API's five-minute cache guidance for custom builds. Changes to a show may take a cache cycle to appear.

If the API is unavailable, visitors see the last-known-good event list when one exists, or no event section if there is no saved list. They do not see API errors or key details. Logged-in administrators see a small notice, including for an invalid key (401). Check Settings → Extra Chill and contact the team if the connection cannot be restored.

For a non-WordPress site, use the [custom-build guide](custom-builds.md).
