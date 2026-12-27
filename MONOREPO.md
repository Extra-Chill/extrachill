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

`homeboy.yml` runs each changed component's own lint and tests on PRs, and also those of the components that depend on it on `main` (homeboy-action `components: changed`), reported as one `homeboy / Components` check, plus a `Site infrastructure` job for `deploy/` and the rig. `journeys.yml` boots the network from this checkout and runs the user journeys.

PRs squash-merge directly into `main` once the three required checks pass: `homeboy / Components`, `Site infrastructure` and `Journeys on the network rig`. A PR does not have to be up to date with `main`, so two PRs can pass separately and break together. A PR can also break a component that depends on the one it changes, which its own checks do not test. The `homeboy.yml` run on `main` is there to catch both. It fails only for problems the merge introduced, and a failure alerts #alerts, because the next merge can pass while `main` is still broken. Each merge gets its own run, which checks what that merge changed and is never cancelled by a newer push. Release commits skip it, because they only change versions and changelogs.

Journeys run on `main` after the merge, not on PRs, where `Journeys on the network rig` passes without running any. **A broken journey is therefore found after the merge and can already have been released.** For a change that could break one, run them before merging: `gh workflow run journeys.yml --ref <branch>`.

A push to `main` runs every default journey when `plugins/`, `themes/`, `packages/` or the rig changed since the last full run on `main`. Merges that land close together share a run. A failed run alerts `#alerts`, as the nightly run does. Release commits run one journey to refresh the package cache.

## Deploy model

Merging to `main` does not deploy by itself. Merged changes are released about an hour after the merge, and each successful Release run starts `deploy.yml`, which ships every component whose latest release differs from production. Production runs releases, not `main`'s tip. A merge that lands while a release is running waits for that release and then its own hour. To release and deploy without the wait, run `gh workflow run release.yml`. Roll forward by releasing a fix; an emergency rollback deploys an older commit with `unreleased_ref` ([deploy/README.md](deploy/README.md)).

## Releases and changelogs

Every component keeps its own version, `CHANGELOG.md` and GitHub Releases. PRs squash-merge with their title, and `test:`, `docs:`, `ci:`, `chore:`, `build:` and `style:` commits don't make a release. Title a PR that also changes shipped code by that change, such as `fix(shop): …`; `Site infrastructure` fails otherwise. A merge starts `release.yml`, which waits 60 minutes and then releases main's tip: each component that has unreleased commits since its own `<component-id>-vX.Y.Z` tag. Releases run one after another in a single job (homeboy-action `components: all`), and only commits under that component's directory count toward its release. Merges during the wait join that release, and one more run stays pending behind it for the newest merge. A run with nothing unreleased changes nothing. The wait is the timer on the `release-window` environment (repository settings); without it every merge releases right away. `gh workflow run release.yml` skips the wait. A failed release is not retried until the next merge or manual run. Deploys ship these releases, so a change is not live until its component is released.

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
| `extrachill-socials` | `plugins/extrachill-socials` | all sites (network-activated) |
| `extrachill-studio` | `plugins/extrachill-studio` | studio.extrachill.com |
| `extrachill-users` | `plugins/extrachill-users` | all sites (network-activated) |
| `extrachill` | `themes/extrachill` | all sites (network theme) |
| `@extrachill/api-client` | `packages/api-client` | npm package (build-time) |
| `@extrachill/components` | `packages/components` | npm package (build-time) |
| `@extrachill/tokens` | `packages/tokens` | npm package (build-time) |
<!-- site-map:end -->

Not here: `extrachill-app` (native app), `extrachill-event-bundles` (private), `blocks-everywhere` (third-party fork), the Data Machine family (its own monorepo later), and `homeboy`, `wp-codebox` and `wp-native-client`.
