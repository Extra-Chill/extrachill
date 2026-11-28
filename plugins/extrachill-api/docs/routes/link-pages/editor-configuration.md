# Link Page editor configuration

## GET /wp-json/extrachill/v1/link-pages/editor-configuration

**Source:** `inc/routes/link-pages/editor-configuration.php`.

**Permission callback:** `is_user_logged_in`; owner ability applies Link Page access checks. Used by the extrachill.link edit shell with WordPress-native bearer authentication.

**Parameters:** optional `link_page_id` integer, default 0, sanitized with `absint` and cast to integer.

**Owner/ability:** `extrachill-link-pages`, `extrachill/get-link-page-editor-configuration`.

**Response:** owner-defined configuration object (owner adapter, identities, fonts and adapter scripts), returned unchanged (200).

Missing ability or ability API returns `ability_not_found` (500). Ability errors propagate, with status 400 added when upstream error data has no status.

## POST /wp-json/extrachill/v1/link-pages/editor-preview

Send the canonical `link_page_id`, the editor's `draft` document, and a `dirty_areas` array. The route uses the editor's existing bearer or WordPress cookie authentication and forwards the JSON to `extrachill/render-link-page-draft`. The ability checks the same owner permission as saving; it does not save anything.

The response is `{ "html": "…" }` with `Cache-Control: private, no-store`. Display the result in an iframe with an empty `sandbox` attribute, not in the editor DOM.
