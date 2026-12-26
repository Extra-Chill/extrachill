# AI Adventure gameplay

## POST /ai-adventure

**Source:** `inc/routes/ai-adventure/gameplay.php`. **Permission:** `extrachill_ai_adventure_permission_check()`. Anyone may play, but the request must have the right fields for its action and a valid signed token. Each client gets 30 requests a minute, and each game session 12.

**Parameters (JSON body):** `action` is required. Fields that don't belong to the action are rejected.

| `action` | Required fields | Purpose |
| --- | --- | --- |
| `start` | `adventure`, `characterName` | Begin a game from the signed reference in the rendered block |
| `introduce` | `state` | Enter the next step |
| `play` | `state`, `playerInput` | Take a turn |

`adventure` is limited to 512 characters, `state` to 24576, `characterName` to 60 and `playerInput` to 500.

**Owner:** `extrachill_ai_adventure_handle_request()` in `extrachill-ai-adventure`. The story comes from the saved block, never from the request. **Response:** `{narrative, nextStepId, state}`; send `state` back with the next turn.

**Errors:** `rest_invalid_param`, `invalid_game_request` or `invalid_game_action` (400), `invalid_game_state` (403), `invalid_adventure` (422), `public_write_rate_limited` (429). Provider errors propagate.

The route is registered only where AI Adventure is active. It has no site affinity.
