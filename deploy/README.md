# Network deploy

[Deploy](../.github/workflows/deploy.yml) is the single workflow with SSH access to production. Every unattended run polls both Homeboy projects:

1. **External releases:** `deploy extrachill-site --outdated --dry-run` resolves which GitHub releases are newer than the installed components, without cloning their repositories.
2. **Monorepo packages:** `deploy extrachill-monorepo --outdated --dry-run` (no `--ref`) resolves each attached plugin and theme at its latest `<id>-vX.Y.Z` release (asset `<id>.zip`, the same path external components use), compares it with production receipts and installed trees, and exports packages for the rig. A component with commits on main but no new release is not deployed until its release exists. `deploy/combine-plans.sh` fails closed if any planned package is not its component's own release tag. Selection is read-only.
   - **Release trains (#2714):** Release publishes components one at a time, so a poll can see one merge only partly released. Unattended runs therefore check with `deploy/release-train.py` first. A component is pending when it has commits on main since its `<id>-vX.Y.Z` tag that the latest successful full Release run has not evaluated yet. A run evaluates main's tip when its release job starts, not the commit that triggered it. "Unreleased" uses Release's own rule (`discover`, `release_tags`, `last_tag`, `unchanged_since_release` and `incomplete_release` from homeboy-action's `scripts/release/run-monorepo-releases.py`). Components Release already evaluated and declined (docs-only, `major-requires-flag`) never block. With pending components:
     - **A Release run is queued or running:** the monorepo scope is deferred and the summary says `release train in flight: <ids>; deferring monorepo deploy`. That run's completion ships the train. A run that is only held (status `waiting` for the release window's timer, or `pending` behind another run) does not count, so deploys are not blocked for the hour.
     - **No Release run is active, but a pending commit is already released for another component it touched** (a run failed, was cancelled, or released a single component): the monorepo scope is deferred as `release train incomplete` until a full Release run finishes the set. Run `gh workflow run release.yml` to finish it right away.
     - **Otherwise** the commits are waiting for the next Release run. This is normal: the latest releases ship and nothing is warned about.

     A component is tagged before its GitHub Release is published, so one that failed in between looks released (#3148). With or without pending components, the monorepo scope is also deferred as `release train incomplete`, naming that component, when its unfinished release contains a commit that is already in another component's finished release. Release commits do not count as shared, and an unfinished release that shares no commit with a finished one blocks nothing. Only components tagged since the last successful full Release run are looked up. The next full Release run finishes the release.

     External releases ship in every case, and deferred packages remain rig inputs. If the Release run list cannot be read, the monorepo scope is deferred and the next tick retries. Manual dispatches skip the check.
3. **Gate:** if either scope has changes the rig can test, the local `network-rig-gate` action boots a disposable 11-site network. It receives `extrachill_release_set` (the planned external release pins) and `extrachill_monorepo_packages` (package paths and content keys, including already-current components). The rig consumes those packages without rebuilding. A failed gate blocks both deploys. Components the project applies through a host command (`component_overrides` with `deploy_strategy: "command"`, i.e. the agent toolchain) are not WordPress code: they stay out of the release set and never trigger the gate on their own.
4. **Deploy and verify:** each scope runs only if it has planned changes. The monorepo deploy runs the same release-only selection with the build cache and receipt-checks its updates (`--verify`). External plugins ship from their release assets, then Homeboy applies any [toolchain update](wp-coding-agents/README.md) through its host-owned command. The external deploy is followed by `--check`. The bulk external deploy re-resolves releases after the gate; it is not version-pinned to the plan.

Production never builds, packages, or polls. Polls that compare nothing because all components were skipped are errors, not healthy no-ops. Structural skips such as missing extensions also fail the run so persistent drift is visible.

## Triggers and queue

A merge starts [Release](../.github/workflows/release.yml), which waits 60 minutes on the `release-window` environment's timer and then releases main's tip, including merges that landed during the wait. `gh workflow run release.yml` skips the wait, and the deploy follows. The environment and its timer are repository settings; without them every merge releases right away.

Release holds back a component with a breaking change (`major-requires-flag`) until someone picks its version, and posts the hold to #alerts once. Release it with `gh workflow run release.yml -f component=plugins/<component> -f bump=<major|minor>`.

Completion of **Release** on `main` with `success` or `failure`, a registered `repository_dispatch: component-released`, and the off-peak twice-hourly schedule all run the same two-scope poll. A failed Release run counts because it may have published releases before it failed, for example when a commit landed mid-run (#3148); the release train check decides whether they can ship. Cancelled and skipped Release runs never start a deploy. GitHub cron is best-effort; repositories can opt into a prompt trigger with `dispatch-repo: Extra-Chill/extrachill` in their `release.yml@v2` caller (homeboy-action#476). Otherwise, a component repository only needs to cut GitHub Releases.

The workflow holds `deploy-main` through the gate and deploys, with `cancel-in-progress: false`. GitHub keeps only one pending run; whichever unattended run survives the queue picks up changes left behind in either scope.

Only repository dispatches are filtered. A dispatch for an unregistered component or a monorepo member logs a notice and skips deployment without notifying Discord (#1092). Monorepo members ship through the monorepo project and do not need release-asset dispatches. A `wp-coding-agents` release dispatch uses the same full poll as any registered external plugin.

## Automation and manual runs

Unattended runs only mutate production when the repository variable `DEPLOY_AUTOMATION` is exactly `enabled`. Any other value (including unset or `paused`) makes them read-only. Manual runs use the `dry_run` input regardless of the variable.

Actions → Deploy → Run workflow:

| Input | Effect |
|---|---|
| `component` | Restrict deployment to one registered external component (e.g. `data-machine`). Unknown IDs fail in Plan. Empty polls both scopes. |
| `version` | Pin the external release when `component` is set; otherwise ignored. Empty uses the latest release. |
| `unreleased_ref` | **Emergency override.** Build monorepo packages from this commit or ref (`main` = main's tip) instead of their latest releases, with `--ref <sha> --confirm-dangerous`. Empty (the default) ships releases only. The run summary and Discord post carry `:warning: Unreleased deploy from <sha12>`. Ignored in single-component mode, which uses the released packages for the gate but never deploys them. |
| `dry_run` | Defaults to `true`: plan, gate and dry-run each nonempty scope without changing production. Selection can contact production to compare installed state. |
| `skip_network_gate` | Logged emergency bypass for a known-good hotfix when the rig itself is broken. Does not bypass planning or verification. |

A live single-component run verifies only that external component. Monorepo components roll forward by releasing a fix. An emergency rollback dispatches the previous commit as `unreleased_ref` with `dry_run: false`; selection compares that tree with production, ships what differs, and is reported as an unreleased deploy. For an external rollback, target the prior version; Homeboy still requires `--allow-downgrade` for a downgrade.

One Discord report covers both scopes; healthy no-ops stay quiet. Deployed components are listed as `previous → new` versions, and a successful deploy adds a capped **Deployment log** of the shipped changelog entries, rendered by `deploy/deployment-log.sh` from Homeboy's `previous_version`/`changes` fields (omitted when Homeboy does not report them) (#2426). Deferred components are reported separately from successful version changes and configuration skips, and retry on the next poll if still outdated. `deploy-evidence-<run_id>` contains the structured plans and deploy/verify results when available. `network-gate-evidence-<run_id>` contains the rig result and artifacts when the rig ran. Evidence is kept for 30 days; the run summary and Discord surface site-level gate failures when available.

## Checked-in config: `deploy/homeboy/`

| Path | Contents |
|---|---|
| `projects/extrachill-site/extrachill-site.json` | External deploy attachments (`id` and `remote_path`, empty `local_path`), target server and site root |
| `projects/extrachill-monorepo/extrachill-monorepo.json` | Monorepo attachments with repository-relative `local_path`s under `plugins/` and `themes/` |
| `servers/hetzner.json` | Host, restricted `deploy` user, port and null `identity_file` |
| `components/<id>.json` | External registry: GitHub `remote_url` and optional strategy settings |

Add an external deployable to both the project and the registry. Its repository must have a usable public GitHub Release: the job token reads release metadata and `homeboy.json` without a checkout (homeboy#14782, #14796). Multi-component repositories use component-prefixed tags. `chubes-gallery-lightbox` has no release and is not attached; private `Automattic/intelligence` cannot be resolved by this workflow and is shipped manually (#244).

Homeboy 0.542.2 rebuilds path-attached monorepo components from their release tag rather than downloading the release asset, and fails a project run on a component with no release at all rather than waiting (Extra-Chill/homeboy#20592). Monorepo selection and deploy share the content-keyed Homeboy build cache. Packaging fails closed (`HOMEBOY_REQUIRE_FRONTEND=1`): a failed frontend build cannot produce a source-only ZIP. Components declare required compiled files in `extensions.wordpress.settings.package_artifacts`; `tools/check-build-artifacts.mjs` checks those declarations.

## Production access

`EXTRACHILL_DEPLOY_SSH_KEY` and `EXTRACHILL_DEPLOY_KNOWN_HOSTS` are org secrets restricted to `extrachill`. The SSH user is `deploy`, not `opencode`, and can write only to the plugin and theme directories under `/var/www/extrachill.com`. The toolchain updater has a narrowly scoped self-upgrade grant described in [wp-coding-agents/README.md](wp-coding-agents/README.md).

## Local checks

From the repository root:

```sh
php deploy/tests/deploy-workflow-smoke.php
python3 deploy/tests/deploy-dispatch-route-test.py
python3 deploy/tests/deploy-monorepo-test.py
```
