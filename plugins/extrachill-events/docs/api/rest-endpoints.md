# REST API Endpoints

## Event Submissions

The REST adapters live in Extra Chill API. Successful submissions run the Events plugin's `extrachill/submit-event` ability.

### POST /wp-json/extrachill/v1/event-submissions

- Members: send the WordPress session cookie and `X-WP-Nonce` for `wp_rest`. No Turnstile token is required. Each member can make 10 submissions per fixed hour.
- Guests: send `turnstile_response`, `contact_name`, and `contact_email`. The server verifies Turnstile before invoking the ability.

Send an `event_title` and `event_date` (YYYY-MM-DD), or attach a `flyer` via multipart form data. Optional fields include `event_time` (HH:MM), `venue_name`, `venue_term_id`, `event_city`, `event_lineup`, `event_link`, and `notes`. Accepted submissions return the workflow's message and job ID; errors use the standard WordPress REST error format.

### POST /wp-json/extrachill/v1/event-submissions/email

This separate guest fallback takes the same event and contact fields, without a Turnstile token. It accepts JPG, PNG, WebP, or PDF flyers up to 2 MiB (the form shrinks larger images first) and returns `{"sent":true}` when WordPress accepts the confirmation email for delivery. Limits are three requests per client per fixed minute and two links per normalized recipient address per fixed hour.

The signed link expires after one hour. Opening it displays a confirmation button without submitting anything. Pressing the button consumes the link and sends the show through the usual guest review path, even if a different account is signed in. No account, event, workflow, or team notice is created before confirmation. Held fields and flyer bytes are stored together in a private, non-autoloaded site option, never in public uploads. The option is deleted on confirmation or removed by the hourly expiry sweep. A confirmed flyer is restored to a temporary file only for the ability call, then removed.
