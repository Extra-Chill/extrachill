# Event Submission Block

Frontend block for collecting event submissions that route into Data Machine flows.

## Block Details

- **Name**: `extrachill/event-submission`
- **Version**: 0.2.8
- **Category**: widgets
- **Icon**: calendar-alt

## Block Attributes

### headline
- **Type**: string
- **Default**: "Submit an Event"
- **Description**: Main heading displayed above the form

### description
- **Type**: string
- **Default**: "Share your show details and we'll review them for the events calendar."
- **Description**: Descriptive text explaining the submission process

### flowId
- **Type**: string
- **Default**: ""
- **Description**: Data Machine flow ID for processing submissions

### successMessage
- **Type**: string
- **Default**: "Thanks! We'll review your submission and reach out if we need anything else."
- **Description**: Message shown after successful submission

### buttonLabel
- **Type**: string
- **Default**: "Send Submission"
- **Description**: Text for the submit button

## Form Fields

### Conditional Contact Fields (for non-logged-in users)
- **Contact Name**: Required text field
- **Contact Email**: Required email field

### Event Details
- **Event Title**: Required text field
- **Event Date**: Required date picker
- **Show Time**: Optional time picker for when the music starts (not doors). Becomes the event start time.
- **Venue**: Optional text field
- **City / Region**: Optional text field
- **Lineup / Headliners**: Optional text field
- **Ticket or Info Link**: Optional URL field

### Additional Information
- **Additional Details**: Optional textarea (4 rows)
- **Flyer Upload**: File upload (JPG, PNG, WebP, PDF)

### Security
- **Cloudflare Turnstile**: Spam protection widget

## Form Behavior

### User State Handling
- **Logged-in Users**: Contact fields hidden, submission attributed to current user
- **Anonymous Users**: Contact fields required for identification

### URL Import Preview

Logged-in users can test a calendar URL. The block shows progress and gives qualification up to 60 seconds, including reading the response body. If no events are found or the preview times out, it reveals and focuses the manual form, prefills the event link without replacing a manually entered link, and suggests uploading a flyer.

With Extra Chill Analytics active, each preview that reaches the ability records one `event_source_preview` event with `origin: server`, `outcome`, `url_host`, `url_path`, `verdict`, `extraction_method`, `events_found`, and `duration_ms`. Qualification fields are `null` when qualification did not produce them. The URL excludes credentials, query, and fragment; unrecognized path segments are redacted because they may contain personal data or tokens. Browser deadline aborts send a separate best-effort event with `origin: browser` and `outcome: timeout`. Filter by origin when counting attempts so a browser timeout does not double-count a preview that later finishes on the server.

### Validation
- Required fields: Contact name/email (if shown), event title, event date
- Email format validation
- URL format validation for ticket links
- File type restrictions for uploads

### Submission Process
The form sends members' submissions with a WordPress REST nonce and does not load Turnstile for them. If their session expires, the form keeps their entries and lets them sign in in another tab before retrying.

Guests normally submit with a server-verified Turnstile token. If the check fails or times out after Send, the form keeps their entries and offers **Email me a link to finish**. The email link opens a confirmation page; only the button on that page sends the show for review. See the [REST endpoints](../api/rest-endpoints.md) for limits and supported flyer types.

## Styling

### CSS Classes
- `.ec-event-submission` - Main container
- `.ec-event-submission__inner` - Inner wrapper
- `.ec-event-submission__headline` - Form heading
- `.ec-event-submission__description` - Form description
- `.ec-event-submission__form` - Form element
- `.ec-event-submission__grid` - Field grid container
- `.ec-event-submission__field` - Individual field wrapper
- `.ec-event-submission__field--full` - Full-width field
- `.ec-event-submission__field--file` - File upload field
- `.ec-event-submission__turnstile` - Security widget container
- `.ec-event-submission__actions` - Submit button container
- `.ec-event-submission__status` - Status message area

### Responsive Design
- Grid layout adapts to screen size
- Fields stack on mobile devices
- Button maintains full width on small screens

## Dependencies

### Required Functions
- `ec_enqueue_turnstile_script()` - Loads Cloudflare Turnstile JavaScript
- `ec_render_turnstile_widget()` - Renders security widget

### REST API Endpoint
- **Route**: `/wp-json/extrachill/v1/event-submissions`
- **Method**: POST
- **Purpose**: Processes form submissions and routes to Data Machine flows

## File Structure

```
blocks/event-submission/
├── block.json          # Block registration and attributes
├── render.php          # Server-side rendering
├── style.css           # Frontend and editor styles
├── view.js             # Frontend JavaScript
├── src/
│   ├── index.js        # Block registration (compiled)
│   └── edit.js         # Editor interface (compiled)
└── build/              # Compiled assets (generated)
```

## Usage

1. Add the "Event Submission Form" block to any page
2. Configure the block settings in the editor sidebar
3. Set the Flow ID to route submissions to the correct Data Machine flow
4. Customize headline, description, and button text as needed
5. The form handles the rest automatically</content>
<parameter name="filePath">docs/blocks/event-submission.md