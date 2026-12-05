# Extra Chill AI Adventure abilities

Extra Chill AI Adventure registers its abilities in the `extrachill-ai-adventure` category (also registered by this plugin): the deterministic story-progression step used by the game-master agent, and four authoring abilities that build and edit adventures without the block editor. No AI runs inside any of them.

### `extrachill/progress-story`

- **Purpose:** Checks a trigger ID against the current step's available triggers and returns the destination step when it matches.
- **Input:**
  - `trigger_id` (string, required): the trigger the game master believes the player activated.
  - `triggers` (array of `{ id: string, destination: string }`, required): the triggers available at the current step.
- **Output:**
  - On a match: `{ progressed: true, next_step_id: <destination>, trigger_id }`.
  - On no match: `{ progressed: false, next_step_id: "", trigger_id }`.
  - Errors: `missing_trigger_id`, `no_triggers`, or `no_destination` (the matched trigger has an empty destination).
- **Permission:** `__return_true`, so it is public. The ability is a pure function over its input and reads no stored data.
- **Exposure:** `show_in_rest` not set (defaults to false). Annotations: not readonly, idempotent, not destructive. Called by the Agents API runtime tool `extrachill/progress-story` (`inc/tools/progress-story-tool.php`), whose executor runs the ability through `wp_get_ability()` during block turns (`inc/runtime/conversation-runner.php`). No `extrachill-api` route or `wp extrachill` command found. See the [plugin README](../README.md) for the agent and tool architecture.

## Authoring abilities

These let an agent or operator create, inspect, validate, and update an adventure without wp-admin. They follow the `extrachill/trivia-create` precedent: callers supply a fully authored tree, and the abilities validate it and serialize it into the same block markup the editor saves. That markup is the `extrachill/ai-adventure` > `-path` > `-step` blocks, plus the parent's `innerBlocksJSON` attribute the runtime plays from. Code: `inc/authoring/adventure-shape.php` (shape, validation, and serialization) and `inc/abilities/adventure-authoring.php` (registration). A sample tree is in [`examples/adventure.json`](../examples/adventure.json).

**Adventure shape** (input to create/update/validate, output of get):

```json
{
  "title": "...", "adventure_prompt": "...", "persona": "...",
  "paths": [ { "label": "...", "prompt": "...", "steps": [
    { "id": "intro", "label": "...", "prompt": "...",
      "triggers": [ { "action": "Player opens the door", "destination": "<step id> | end_game" } ] }
  ] } ]
}
```

Text fields are plain text. Rules match `extrachill_ai_adventure_normalize_config()`:

- 1 to 12 paths, at most 32 steps per path, and 1 to 64 steps in total.
- Step ids must be unique and match `[A-Za-z0-9_-]{1,64}`. `end_game` is reserved.
- At most 12 triggers per step. Every trigger needs an action, and its destination must be an existing step id or `end_game`.
- Length limits: title 200, adventure prompt 4000, persona 2000, path prompt 2000, step prompt 3000, trigger action 300.

`title` is required. An empty `persona` falls back to the block default.

### `extrachill/ai-adventure-validate`

- **Input:** the adventure shape.
- **Output:** `{ valid, errors: [ { code, field, message } ], path_count, step_count }`. Writes nothing. Error codes include `unknown_destination`, `duplicate_step_id`, `reserved_step_id`, `invalid_step_id`, `oversize_field`, and `missing_field`.
- **Permission:** `edit_posts`.

### `extrachill/ai-adventure-create`

- **Input:** the adventure shape plus either `post_id` (append the adventure to an existing post) or `post_title` (defaults to the adventure title), `post_status` (`draft` by default), and `post_type` (`post` by default) for a new post.
- **Output:** `{ post_id, post_url, edit_url, block_index, path_count, step_count, created }`.
- **Validation:** runs validate first. An invalid tree returns an `invalid_adventure` error (status 422, with the error list in `data.errors`), and nothing is written.
- **Permission:** `edit_post` on `post_id` when given, otherwise `edit_posts`.

### `extrachill/ai-adventure-get`

- **Input:** `post_id`, plus optional `index` (zero-based, used when a post holds several adventures).
- **Output:** `{ post_id, index, adventure_count, adventure }`. The `adventure` value is the shape above, read from the saved `innerBlocksJSON`, so it can be passed straight back to create or update.
- **Permission:** `edit_post` on the post.

### `extrachill/ai-adventure-update`

- **Input:** `post_id`, optional `index` (default 0), and the adventure shape. Replaces that adventure block in place and leaves the rest of the post content untouched.
- **Output and validation:** same as create.
- **Permission:** `edit_post` on the post.

**Exposure:** all four are `show_in_rest: true`, matching `extrachill/trivia-create`. `extrachill-cli` wraps them as `wp extrachill content adventure create|get|update|validate`:

```bash
wp extrachill content adventure validate --file=adventure.json
wp extrachill content adventure create --file=adventure.json [--post_id=<id>] [--title=<post title>] [--status=draft] [--post_type=post]
wp extrachill content adventure get <post_id> [--index=0] [--format=json]
wp extrachill content adventure update <post_id> --file=adventure.json [--index=0]
```

`get --format=json` prints only the adventure shape, so `get … --format=json > adventure.json`, then an edit, then `update … --file=adventure.json` round-trips.
