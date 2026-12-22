# Extra Chill monorepo

The whole Extra Chill WordPress platform in one repository: the network theme, every live `extrachill-*` plugin, and the shared npm packages. Tracking: [#385](https://github.com/Extra-Chill/extrachill/issues/385).

## Status: live

This repository is the source of truth for every member below. The 25 original repositories are frozen (a `monorepo-freeze` ruleset blocks pushes) and will be archived; their history and release tags live on here, with tags renamed to `<component-id>-vX.Y.Z`. The old theme repository is now `Extra-Chill/extrachill-theme`. This repository used to be `Extra-Chill/extrachill-network`, and GitHub redirects the old URLs.

Directory names are WordPress plugin and theme slugs, not just folder names: `plugins/extrachill-events` deploys to `wp-content/plugins/extrachill-events`, and production records active plugins by that path. Renaming a directory deactivates the plugin on every site that runs it, so names here change only together with a migration.

Every component, including `extrachill-network`, lives in its own directory with its own `homeboy.json`. The repo root holds only site-level infrastructure:

| Path | What it is |
|---|---|
| `deploy/homeboy/projects/extrachill-monorepo` | Deploy targets for every monorepo member, polled by `deploy.yml` |
| `deploy/homeboy/projects/extrachill-site` + `components/` | Release-polled components that are *not* in this repo (Data Machine family, `wp-codebox`, …; `deploy.yml`) |
| `deploy/tests/` | Deploy and nginx contract tests |
| `deploy/nginx`, `docs/nginx` | Server artifacts |
| `rigs/extrachill-network` | The 11-site network rig and user journeys; boots members from this checkout |

## Documentation

The [documentation map](docs/README.md) defines where user help, developer reference and cross-component architecture belong, explains publishing to docs.extrachill.com, and indexes every component's docs. Start with the [architecture overview](docs/architecture.md) for relationships between network services and access surfaces.

## CI

`homeboy.yml` runs each changed component's own lint and tests (homeboy-action `components: changed`), reported as one `homeboy / Components` check, plus a `Site infrastructure` job for `deploy/` and the rig. `journeys.yml` boots the network from this checkout and runs the user journeys when a change touches `plugins/`, `themes/`, `packages/` or the rig. Other changes pass its `Journeys on the network rig` check with "no journey-relevant changes".

`main` merges through a squash merge queue. `homeboy / Components`, `Site infrastructure` and `Journeys on the network rig` are required, and each runs again on the queued merge commit (`merge_group`), so a PR can't land on results from a stale base. Queue a PR with **Merge when ready** on GitHub. From a script, use the `enqueuePullRequest` GraphQL mutation: `gh api graphql -f query='mutation{enqueuePullRequest(input:{pullRequestId:"<node id>"}){mergeQueueEntry{position}}}'`. `gh pr merge` calls the auto-merge API, which is off for this repo. Changes outside the journey paths skip the journeys in the queue too. Direct merges to `main` are for the ruleset's bypass list only.

## Deploy model

Merging to `main` leads to a release, and production runs releases only. When a Release run finishes, `deploy.yml` deploys each component whose latest release is newer than production. It also polls twice an hour. While a component has commits waiting for a release, unattended runs hold back all monorepo packages, so components that changed together ship together. Details, manual runs and rollback: [deploy/README.md](deploy/README.md).

## Releases and changelogs

Every component keeps its own version, `CHANGELOG.md` and GitHub Releases. `release.yml` releases each component that has unreleased commits since its own `<component-id>-vX.Y.Z` tag. Releases run one after another in a single job (homeboy-action `components: all`), and only commits under that component's directory count toward its release.

Every commit on `main` rebuilds all merge queue entries, and each release pushes one commit per component. `release.yml` therefore runs a short gate first (`deploy/release-gate.py`) on every merge and every 15 minutes:

- **Queue empty:** it releases. The last merge of a batch releases everything.
- **Queue busy:** it holds the release until the oldest unreleased commit has waited 60 minutes (`MAX_WAIT_MINUTES`). A held run ends green and starts no deploy.
- **Queue unreadable:** it logs a warning and releases.

To release immediately, whatever the queue is doing, run:

```sh
gh workflow run release.yml
```

The gate, and a job after each release, also cancel `merge_group` runs whose commit is no longer the head of a live queue entry, so replaced runs don't hold runners.

## Layout and where each component runs

Generated from the network rig's activation matrix, which mirrors production. Check it with `node tools/site-map.mjs --check`; CI runs that check in the `Site infrastructure` job.


<!-- site-map:begin (generated by tools/site-map.mjs; edit rigs/extrachill-network/components.json) -->
| Component | Path | Active on |
|---|---|---|
| `extrachill-ai-adventure` | `plugins/extrachill-ai-adventure` | extrachill.com |
| `extrachill-analytics` | `plugins/extrachill-analytics` | all sites (network-activated) |
| `extrachill-api` | `plugins/extrachill-api` | all sites (network-activated) |
| `extrachill-artist-platform` | `plugins/extrachill-artist-platform` | artist.extrachill.com |
| `extrachill-blog` | `plugins/extrachill-blog` | extrachill.com |
| `extrachill-booking` | `plugins/extrachill-booking` | events.extrachill.com |
| `extrachill-cache` | `plugins/extrachill-cache` | all sites (network-activated) |
| `extrachill-cli` | `plugins/extrachill-cli` | all sites (network-activated) |
| `extrachill-community` | `plugins/extrachill-community` | community.extrachill.com |
| `extrachill-contact` | `plugins/extrachill-contact` | extrachill.com |
| `extrachill-content-blocks` | `plugins/extrachill-content-blocks` | community.extrachill.com, extrachill.com |
| `extrachill-docs` | `plugins/extrachill-docs` | docs.extrachill.com |
| `extrachill-events` | `plugins/extrachill-events` | events.extrachill.com |
| `extrachill-link-pages` | `plugins/extrachill-link-pages` | all sites (network-activated) |
| `extrachill-mcp` | `plugins/extrachill-mcp` | auth.extrachill.com |
| `extrachill-network` | `plugins/extrachill-network` | all sites (network-activated) |
| `extrachill-news-wire` | `plugins/extrachill-news-wire` | wire.extrachill.com |
| `extrachill-newsletter` | `plugins/extrachill-newsletter` | all sites (network-activated) |
| `extrachill-search` | `plugins/extrachill-search` | all sites (network-activated) |
| `extrachill-seo` | `plugins/extrachill-seo` | all sites (network-activated) |
| `extrachill-shop` | `plugins/extrachill-shop` | shop.extrachill.com |
| `extrachill-studio` | `plugins/extrachill-studio` | studio.extrachill.com |
| `extrachill-users` | `plugins/extrachill-users` | all sites (network-activated) |
| `extrachill` | `themes/extrachill` | all sites (network theme) |
| `@extrachill/api-client` | `packages/api-client` | npm package (build-time) |
| `@extrachill/components` | `packages/components` | npm package (build-time) |
| `@extrachill/tokens` | `packages/tokens` | npm package (build-time) |
<!-- site-map:end -->

Not here: `extrachill-app` (native app), `extrachill-event-bundles` (private), `blocks-everywhere` (third-party fork), the Data Machine family (its own monorepo later), and `homeboy`, `wp-codebox` and `wp-native-client`.
