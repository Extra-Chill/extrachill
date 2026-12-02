# Network deploy

`.github/workflows/deploy.yml` is the active release-polling workflow with SSH access to production. `.github/workflows/deploy-monorepo.yml` is its staged replacement (plan-only until the explicit cutover below). Both use the same restricted SSH secrets and `deploy-main` concurrency lock. It **polls**: every 30 minutes it asks Homeboy which components installed on the server are behind their latest GitHub Release, and deploys those from the release asset.

```
any component repo: merge to main
  └─ release.yml@v2 → tag + GitHub Release + ZIP        (that is the repo's whole obligation)

extrachill-network / deploy.yml   every 30 min
  1. homeboy deploy extrachill-site --outdated
       one GitHub API call per component, no clones, no checkouts
  2. [gate, once #223 lands] homeboy rig up extrachill-network
  3. deploy each outdated component from its release asset
  4. homeboy deploy extrachill-site --check → evidence artifact
```

Production never builds, packages, or polls. The runner never clones a component — Homeboy reads each one's `homeboy.json` and release metadata from its GitHub repository (homeboy#14782, #14796).

## Why polling

A component repository does not have to know this workflow exists. It cuts GitHub Releases; that is all. No `dispatch-repo`, no cross-repo token, no per-repo deploy wiring — and it works identically for components whose repositories live outside this org.

GitHub's cron is best-effort and drops most ticks (3 scheduled runs in two days at the time of writing), so `repository_dispatch: component-released` (set `dispatch-repo: Extra-Chill/extrachill` on a repo's `release.yml@v2` caller — homeboy-action#476) is the prompt path. Every dispatch runs a full poll tick (`deploy extrachill-site --outdated`), not a single-component deploy. The `deploy-main` concurrency group keeps only one pending run, so a burst of releases cancels all but the last queued dispatch. Because the survivor deploys everything outdated, the cancelled releases ship with it.

A multi-plugin repo dispatches every component it releases, so some dispatches name components this network does not deploy (for example `wp-native-shell`). The `route` job checks the dispatched id against `deploy/homeboy/components/`. When the id isn't registered, the run logs a notice, skips the `deploy` job and stays green with no Discord post (#1092). A dispatch that names a member of this monorepo (`plugins/*`, `themes/*`) is skipped the same way, because `deploy-monorepo.yml` deploys those from `main`. That stops a release-asset install from double-deploying or racing it. Only `repository_dispatch` is filtered. A manual `workflow_dispatch` that names an unknown component still fails in Plan.

## Safety: `DEPLOY_AUTOMATION`

Unattended runs (schedule and `repository_dispatch`) only mutate the server when the repository variable `DEPLOY_AUTOMATION` is exactly `enabled`. Anything else — unset, empty, `paused` — and they plan and report without touching anything.

This means merging this workflow is inert: the schedule starts running immediately and shows you, every 30 minutes, exactly what it *would* deploy. Review a few cycles, then set the variable.

```
gh variable set DEPLOY_AUTOMATION --body enabled  --repo Extra-Chill/extrachill   # go live
gh variable set DEPLOY_AUTOMATION --body paused   --repo Extra-Chill/extrachill   # back to plan-only
```

A manual `workflow_dispatch` is an explicit human decision and is never gated by the variable — an operator can always deploy or verify on demand.

## Checked-in config: `deploy/homeboy/`

A Homeboy config root, selected with `HOMEBOY_CONFIG_ROOT` (homeboy#14783):

| Path | Contents |
|---|---|
| `projects/extrachill-site/extrachill-site.json` | server id, base path, path roots, remote logs, and the 9 deployable attachments (`id` + `remote_path`, `local_path` empty) |
| `servers/hetzner.json` | host, user, port; `identity_file` is `null` |
| `components/<id>.json` | standalone registry: `remote_url` (GitHub) + `remote_path`. The GitHub `remote_url` is what makes checkout-less resolution apply. |

Nothing here is secret. `database.name`/`user` are empty and `api.enabled` is false.

Adding a deployable = one attachment line in the project + one registry file. `tests/deploy-workflow-smoke.php` checks they agree.

**A component is only deployable here if Homeboy can resolve a GitHub Release for it.** Two site components are deliberately absent:

- `chubes-gallery-lightbox` (`chubes4/chubes-gallery-lightbox`) has one tag and no GitHub Release. It joins once its repo gets a `release.yml`.
- `intelligence` (`Automattic/intelligence`) is a **private** repository. Checkout-less resolution reads each component's release metadata with the job's `github.token`, which cannot read a private repository in another organisation, so every poll skipped it and failed the run. It is used rarely on this network and is shipped manually instead (#244).

Every other attached component resolves from its own repository's latest release. Components in a multi-component monorepo (`data-machine-socials` in `Extra-Chill/data-machine`, `wp-native-auth` in `Extra-Chill/wp-native`) resolve from their newest prefixed `<id>-v*` release and the `homeboy.json` in their subdirectory. Components outside Extra-Chill (for example `Automattic/wp-codebox`) must be public for the same reason; derive `remote_url` from `git remote get-url origin`, never by guessing the org.

## Secrets (org-level, repository access restricted to `extrachill`)

| Name | Contents |
|---|---|
| `EXTRACHILL_DEPLOY_SSH_KEY` | Private key for the dedicated `deploy` user on the VPS |
| `EXTRACHILL_DEPLOY_KNOWN_HOSTS` | `known_hosts` line(s) for the server (`ssh-keyscan -H <host>`) |

Homeboy also needs a GitHub token to read `homeboy.json` and release metadata from each component repository; the runner's `GITHUB_TOKEN` covers public and org repos.

## VPS side

A dedicated `deploy` user, **not** `opencode`, with write access limited to `wp-content/plugins`, `wp-content/themes`, and `wp-content/mu-plugins` under `/var/www/extrachill.com`. No sudo. `servers/hetzner.json` `user` must match.

## Manual runs

Actions → Deploy → Run workflow:

| Inputs | Effect |
|---|---|
| `component` + `version`, `dry_run: true` (default) | plan one component at one version, no server contact |
| `component` + `version`, `dry_run: false` | deploy it |
| `component` only | deploy its latest GitHub Release |
| nothing | everything behind its latest release |

**Rollback** = deploy the previous version: `component` + the prior `version`. There is no separate rollback mode; Homeboy's `--allow-downgrade` guard applies, so a downgrade prompts for `--allow-downgrade` — add it to the plan step if you need it routinely.

Every run uploads `deploy-evidence-<run_id>` with Homeboy's structured JSON for the deploy and the post-deploy `--check`.

## Blocked: homeboy#14813

The poll cannot function yet. On Homeboy v0.378.0 only `deploy <project> <component> --version <v>` resolves a checkout-less component. `--check` skips every one of them, and `--outdated` therefore reports **"No outdated components found"** — a silent false negative, not a clean bill of health.

That is the worst failure mode for an unattended loop: it would report nothing-to-do forever while the server drifted. `DEPLOY_AUTOMATION` must stay unset until homeboy#14813 ships, and the workflow fails loudly if a poll resolves nothing (see the plan step) rather than trusting that message.

## Pre-deploy network rig gate

Both deploy workflows use the local `network-rig-gate` action to boot a disposable 11-site network with the selected packages (and release pins for the release poller). A failed gate blocks Deploy. The run summary and Discord report include site-level assertion errors when available, and `network-gate-evidence-<run_id>` retains the rig result and artifacts for 30 days. Only the release poller offers the logged `skip_network_gate` emergency bypass.

## First run

1. Create the two secrets and the `deploy` user. Leave `DEPLOY_AUTOMATION` unset.
2. Let the schedule run a few cycles and read what it plans. The first batch reflects however far the server has drifted, which may be large.
3. Run workflow: `component=extrachill-cache`, `version=<latest>`, `dry_run: true`, then `false`. Confirm `--check` in the evidence artifact and zero new fatals in `wp-content/debug.log`.
4. Rollback drill: deploy the previous version.
5. `gh variable set DEPLOY_AUTOMATION --body enabled` when the planned batches look right.

## Monorepo deploy (#390)

`deploy-monorepo.yml` runs after every Release on `main` and on manual
dispatch. Dispatch defaults to `dry_run: true`; nothing mutates the server
unless `MONOREPO_DEPLOY_AUTOMATION=enabled`.

1. Check out `sha` (dispatch; empty means `main`).
2. **Select:** `homeboy deploy extrachill-monorepo --ref <sha> --outdated
   --dry-run`. Homeboy builds every attached component at that sha, reusing
   content-keyed packages from `HOMEBOY_BUILD_CACHE_DIR`. It then compares each
   build with the server's deploy receipt and installed tree. Selection is
   read-only and needs no record of what was last deployed.
3. **Gate:** when anything is outdated, boot the network rig once with
   `extrachill_monorepo_packages` in `HOMEBOY_SETTINGS_JSON`. The map carries
   `artifact_path` and `content_key` from every Select result, including
   `current` components. Select and the gate share the runner filesystem;
   the gate uses those zips without rebuilding. A missing package fails by
   component ID. The gate summary and `component-packages.json` record the
   paths and content keys. A failed gate blocks deploy; there is no bypass.
4. **Deploy:** `homeboy deploy extrachill-monorepo --ref <sha> --outdated
   --verify --confirm-dangerous` deploys what is outdated, then receipt-checks
   exactly what it deployed. Discord reporting and 30-day evidence uploads
   follow the release workflow; healthy no-ops stay quiet.

Both actions use `config-dir: deploy/homeboy`. Project attachments carry
repo-relative `local_path`s (`plugins/<id>`, `themes/<id>`), which Homeboy
resolves from the workspace root. A replaced, failed or cancelled run heals on
the next run, because selection always starts from the server's state.

Packaging fails closed (#2038). Both deploy workflows set
`HOMEBOY_REQUIRE_FRONTEND=1` on every step that builds packages. Without it,
the WordPress build reports a failed `npm run build` as a warning and zips the
source tree without `build/`. Components with a `build` script declare the
compiled files they need in
`extensions.wordpress.settings.package_artifacts`, and the packager fails if a
listed file is missing. This applies to release builds too, which run in the
reusable homeboy-action workflow where this repo cannot set the environment.
`tools/check-build-artifacts.mjs` requires every build-script component to make
that declaration. Components that have not been migrated yet are listed in its
`PENDING` set, and that list may only shrink.

### Cutover / rollback

- Pause polling with `DEPLOY_AUTOMATION=paused`, and never enable both models.
- To revert the model, pause `MONOREPO_DEPLOY_AUTOMATION`, then re-enable the
  release workflow and `DEPLOY_AUTOMATION`.
- Source rollback: dispatch the old sha with `dry_run: false`. Selection
  compares that tree with production, so it deploys exactly the components that
  differ.

Both workflows hold `deploy-main` for the whole job, gate included, with
`cancel-in-progress: false`. The release poller and journeys have no Select
result with monorepo packages, so they use a separate Homeboy dry-run against
an empty localhost target. The release poller combines those packages with
its existing external release pins. The Homeboy package cache is still used;
the rig never builds from the checkout.

Targeted local checks:

```sh
python3 tests/deploy-monorepo-test.py  # PyYAML; workflow parse + config tests
php tests/deploy-workflow-smoke.php
homeboy deploy extrachill-monorepo --ref HEAD --outdated --dry-run
```
