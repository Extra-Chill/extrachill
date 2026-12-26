# Studio Compose

Paths are relative to `/wp-json/extrachill/v1`. **Source:** `inc/routes/studio/compose.php`. **Permission:** `ec_studio_compose_permission_check()`: signed in (401) with `manage_options` or `access_studio` (403), both `rest_forbidden`.

Studio's editor uses these routes to write articles on the main site. `extrachill-studio` owns the handlers in `inc/compose/rest.php`. They forward to the main site's core `/wp/v2` routes as the same user, so core's own permission checks apply too, and core's responses and errors come back. `{id}` is a main-site ID.

| Route | Purpose |
| --- | --- |
| `GET /studio/compose/posts` | The user's 20 most recently modified drafts |
| `POST /studio/compose/posts` | Create a post |
| `GET /studio/compose/posts/{id}` | Read a post |
| `POST /studio/compose/posts/{id}` | Update a post |
| `GET /studio/compose/posts/{id}/autosaves` | List autosaves |
| `POST /studio/compose/posts/{id}/autosaves` | Save an autosave |
| `GET /studio/compose/media` | Browse the media library |
| `POST /studio/compose/media` | Upload an image |
| `GET /studio/compose/media/{id}` | Read a media item |

**Post writes** accept `title`, `content` and `status`; any status other than `draft` or `pending` is ignored. Autosaves accept `title` and `content`. Updating a post that has left review returns `ec_studio_compose_post_state_conflict` (409).

**Media** queries pass through to core, and the pagination headers come back. Uploads take a JPEG, PNG, GIF or WebP in the `file` field, plus optional `caption`, `alt_text` and `title`.

The routes are registered only where Studio is active. They have no site affinity.
