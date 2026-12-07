# Artist Claims Endpoint

## Route
`POST /wp-json/extrachill/v1/artist-claims`

## Purpose
Receives the "Claim this artist" form on Events artist pages
(extrachill#2232, extrachill#2334). The claim ability
`extrachill/submit-artist-claim` is registered by extrachill-artist-platform,
which is active only on the artist site, so the Events host cannot run it from
`/wp-abilities/v1`. This route forwards the claim to the artist site with
`ec_cross_site_rest_request( 'artist', 'POST', '/wp-abilities/v1/abilities/extrachill/submit-artist-claim/run', array( 'body' => array( 'input' => … ) ) )`
as the current user, like the team claims bridge.

## Request Parameters
| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `artist_term_id` | integer | Yes | Events artist term ID. |
| `evidence_url` | string | No | Official site or social URL (max 500 chars). Omitted when empty. |

## Permissions
Logged-in users only (`401 artist_claim_login_required` otherwise). The
artist-site ability stays authoritative for validation, claimability and
permissions.

## Response
The public claim returned by the ability (`id`, `artist_term_id`, `status`,
`version`, …). Ability errors keep their code and status (for example
`409 artist_claim_already_bound`, `400 invalid_artist_claim_evidence`); the
loopback's "Cross-site request … failed:" message prefix is removed.

## File
`inc/routes/artists/artist-claims.php`
