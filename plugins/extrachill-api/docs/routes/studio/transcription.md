# Studio transcription results

Paths are relative to `/wp-json/extrachill/v1`. **Source:** `inc/routes/studio/transcription.php`. Both routes save a finished transcript as the user's draft on the main site, and find an existing draft by job ID instead of creating a second one. `extrachill-studio` owns the handlers in `inc/transcription/`.

The routes are registered only where Studio is active. They have no site affinity.

## POST /transcribe/callback

**Permission:** public at the route. The transcription service has no WordPress login, so `ec_studio_transcription_handle_callback()` verifies its `Authorization: Bearer` token itself. The token must be signed with the network's transcription secret and have the `callback:write` scope; its subject is the draft's author.

**Parameters (JSON body):** `job_id`, `status`, `content.transcription`, optional `files` and `stats`. Any `status` other than `complete` is acknowledged and skipped.

On success it creates the draft, records analytics and emails the user. A repeated callback returns the first result.

**Errors:** `missing_auth` or `invalid_token` (401), `forbidden_scope` (403), `unknown_user` (404), and 400 for an unusable payload. The service should retry on 503.

## POST /transcribe/draft

**Permission:** `ec_studio_transcription_persist_permission_check()`: signed in (401) with `manage_options` or `access_transcribe` (403), both `rest_forbidden`.

**Parameters:** `job_id` string and `transcript` string, both required; optional `filename` string.

The user's browser calls this when it sees the job finish, in case the callback never arrives. **Response:** `{post_id, created, edit_url}`; `created` is false when the draft already existed.

**Errors:** `rest_missing_callback_param`, `missing_job_id`, `invalid_job_id` or `empty_transcript` (400), `draft_create_failed` (503).
