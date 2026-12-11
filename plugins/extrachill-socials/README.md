# Extra Chill Socials

Owner-neutral connected accounts and Instagram campaigns for the Extra Chill network. Social Media is a team product alongside Link Pages and Shop. See [Team Instagram campaigns](docs/campaigns.md) for the screen, REST and CLI adapters, and upstream dependency behavior.

## Ownership API

- `ec_socials_team_to_owner()` and `ec_socials_owner_to_team()` translate between a `(team_type, team_id)` and a Data Machine owner tuple. Team types come from the Extra Chill Users membership repository.
- `ec_socials_build_account_ref()` and `ec_socials_parse_account_ref()` round-trip canonical `owner_type:owner_id:name` references. They return `null` for invalid or unsupported identities.
- `ec_socials_can_manage_team( $team_type, $team_id, $user_id )` checks the actor's current active membership or super-admin status. The two Data Machine authorization filters use this same check. Legacy site accounts and foreign owners retain their existing policies. Socials must handle its own trusted cron/webhook routing from persisted configs, not authorize user ID `0` through these filters.
- `ec_socials_team_accounts( $team_type, $team_id, $platform = 'instagram' )` returns `platform`, `name`, and `account_ref`, never credentials. Use an empty platform to list all providers. This is a server-side read; check team access before exposing its results to a user.
- `ec_socials_user_teams()` returns `{team_type, team_id}` picker entries for the current user's active memberships. Super admins can see all teams with membership records.

## Quotas and integration

Free teams get one connected account across all providers and one active keyword-DM campaign across the network. A team with an active Extra Chill supporter on its roster has no limit. Use `ec_socials_team_quota( $kind, $team_type, $team_id )` (`account` or `campaign`; zero means unlimited) and the `ec_socials_team_account_usage()` / `ec_socials_team_campaign_usage()` counters. Reconnecting a named account and editing an already active campaign do not consume another slot.

The plugin loads without Data Machine or Data Machine Socials. Live use needs the named-owner and account-aware contracts in [Data Machine #4393](https://github.com/Extra-Chill/data-machine/issues/4393) and [#4394](https://github.com/Extra-Chill/data-machine/issues/4394):

- Account reads use the auth provider's `list_named_accounts( $owner_type, $owner_id )`. A provider without this API contributes no accounts to the listing.
- Socials calls `datamachine_socials_can_add_account( $allowed, $platform, $account_ref )` before connecting and `datamachine_socials_can_enable_keyword_dm( $allowed, $platform, $account_ref, $media_id )` before enabling. These are quota checks, not authorization checks. Start with `true` after authorizing the actor, honor `WP_Error` and other denials, and serialize each check with the corresponding write if concurrent operations must enforce a hard limit.
- Campaign configuration stays site-local in Socials. After a successful write to `datamachine_socials_keyword_dm_media`, this plugin indexes only the `account`, `media_id`, and `enabled` fields of team-owned configs in a network option per team, partitioned by the source blog. Disable and delete free a slot; configs using the legacy site account are ignored. Activate this plugin before enabling team campaigns so their writes populate the index.

## Local tests

Run `php tests/socials-smoke.php` or `phpunit -c phpunit.xml.dist` from this plugin directory. The tests use standalone fixtures for WordPress, team membership, and the upstream contracts.
