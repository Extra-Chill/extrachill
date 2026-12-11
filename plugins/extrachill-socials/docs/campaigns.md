# Team Instagram campaigns

Open **Manage Social Media** from a team manager, or open `/?team_socials=1` on the main site. Select a team and an existing connected Instagram account. Pick a recent post, enter comma-separated comment keywords, and write the private reply. The reply supports `{url}` and `{title}`; there is no follower requirement or recipient list. Campaign activation configures a reply to matching Instagram comments; it does not send a message itself.

The default destination creates a Short Link owned by the selected team. You can also pick one of that team's existing Short Links or explicitly use a direct HTTP(S) URL. New Short Links use the team's existing allowance. Disable a campaign from the list to free an active campaign slot.

## API and CLI

| Method | `extrachill/v1` route | Ability |
| --- | --- | --- |
| GET | `/socials/campaigns` | `extrachill/socials-campaigns-list` |
| POST | `/socials/campaigns` | `extrachill/socials-campaigns-save` |
| POST | `/socials/campaigns/disable` | `extrachill/socials-campaigns-disable` |
| GET | `/socials/recent-posts` | `extrachill/socials-recent-posts` |

All requests require `team_type` and `team_id`. Recent posts and writes require `account` (the team-owned account ref); writes also require `media_id`. Enable requires `keywords` and `template`. Pass `short_link_id` to reuse a link, or `destination_url` to create one. To opt out of Short Links, pass `destination_mode: direct` and a `destination_url`. Use `blog_id` from a listed campaign when disabling it; new campaigns are configured on the main site. The team index continues to report campaigns from across the network.

The CLI equivalents are `wp extrachill socials campaigns list`, `enable`, and `disable`. Pass `--user` for the acting team member and `--help` for parameters.

## Upstream dependencies

- Data Machine [#4392](https://github.com/Extra-Chill/data-machine/issues/4392) supplies Instagram Login, [#4393](https://github.com/Extra-Chill/data-machine/issues/4393) supplies consumer-owned accounts, and [#4394](https://github.com/Extra-Chill/data-machine/issues/4394) supplies account-aware Instagram abilities. The screen shows a coming-soon notice and campaign writes return HTTP 501 until the relevant schemas accept `account`. The existing site account is never used for a team.
- Until a team OAuth flow supplies `ec_socials_instagram_team_connect_url`, the screen does not offer the site-account authorization URL as a substitute. Named accounts provisioned by the team-scoped provider can still appear in the picker. The adapter preserves upstream permission checks; verify ordinary team members on the deployed Data Machine version before rollout.
- The current keyword-DM list/settings responses do not expose per-campaign sent or skipped counts or the last run. These fields are `null` when the account-scoped list does not supply them. The screen displays a dash rather than implying that no messages were sent. The runtime for polling, webhooks, and private replies remains in Data Machine; this release does not introduce a delivery scheduler.
