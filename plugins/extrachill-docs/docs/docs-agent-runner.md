# Docs Agent Runner

How to run [Docs Agent](https://github.com/Automattic/docs-agent) against a monorepo plugin, how to read the result, and what a reviewer must check before merging. This guide is for maintainers, not end users. End-user help lives in each plugin's `docs/user/`.

## Moving parts

- `.github/workflows/docs-agent.yml` runs Docs Agent nightly and on manual dispatch. It has one SHA pin to `Automattic/docs-agent/.github/workflows/maintain-docs.yml`, which in turn pins a WP Codebox release. The comment above the `uses:` line records why each pin moved.
- `runner-configs/platform-map.yml` holds each component's `runner` block: lane, `run_kind`, `docs_branch`, writable paths, `source_delta`, drift checks, `max_turns`, model, and the full prompt.
- `scripts/docs-agent-config.py` resolves and validates runner blocks and prints the workflow's job matrix (`--event workflow_dispatch <component>` or `--event schedule`). `tests/test_docs_agent_config.py` checks the map, the dispatch choices, the schedule filter, and the pin.
- `scripts/docs-agent-publish-batch.py` combines a run's changes into the one nightly PR. `tests/test_docs_agent_publish_batch.py` runs it against real Git repositories.
- `runner-configs/writing-rules.md` is the voice standard the prompt tells the agent to follow. The drift check `scripts/check-user-docs-voice.php` enforces part of it.

## Dispatch

```sh
# Validate configuration only (dry_run defaults to true).
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-shop

# Live run: the agent edits docs and opens or adds to the shared nightly pull request.
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-shop -f dry_run=false
```

Only components with a `runner` block appear in the `component` choice. To add one, add the block and the choice together; the config test fails if they disagree.

When a new plugin ships user-facing features, pick one:

- **Its features belong in an existing component's help** (link pages under Artist Platform, booking under Events): add the plugin's source folders to that component's `source_delta` and name the plugin in its brief's read scope. Its changes then trigger that component's nightly run.
- **It needs its own help section:** add a `runner` block with `run_kind: bootstrap` and a `bootstrap_contract` (for example `required_globs` with a minimum page count), dispatch it once, review and merge the PR, then switch the block to `maintenance`. A manual dispatch always runs the chosen component, whether or not its source changed.

## Nightly schedule

The workflow also runs every night at 07:00 UTC (`cron: '0 7 * * *'`, US night). Scheduled runs are live (`dry_run` is false) and use each component's `run_kind`, which is `maintenance` for every configured component.

- **Which components:** every component with a `runner` block in `platform-map.yml`. There is no hand-maintained list; adding a runner block adds the component to the nightly run.
- **Skip rule:** a component runs only if a commit on `main` in the last 24 hours (`CHANGE_WINDOW_HOURS` in `scripts/docs-agent-config.py`) changed a file under `plugins/<component>/` outside `plugins/<component>/docs/`. Docs-only changes, including merged docs PRs, do not trigger a run. Scheduled runs check out `main` with full history and the config job runs `git log HEAD --since="24 hours ago" --name-only -- plugins/`.
- **Nothing changed:** the matrix is empty, `has_components` is `false`, and the `docs-agent` job is skipped. The workflow still succeeds.
- **Limits:** the matrix uses `fail-fast: false`, so one failing component does not cancel the others, and `max-parallel: 1`, so components run one after another. Jobs share a concurrency group per component (`docs-agent-<component>`), so a manual dispatch waits for that component's scheduled job.
- **Output:** one PR on `docs-agent/user-docs` covering every component that changed. See [One PR per night](#one-pr-per-night).

A source change that lands just before a run is picked up that night. If a scheduled run fails or is missed, the change leaves the 24-hour window, so dispatch that component by hand. Do not use **Re-run failed jobs** on a component after the `publish` job has finished: the batch branches it needs are gone.

Each maintenance run gets a list of the source commits since its docs last changed, so the agent checks what shipped. Any docs edit resets that window. To catch features that shipped before a recent docs fix, dispatch the component with `since` set to a date (`2026-11-01`) or a day count (`30d`):

```sh
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-events -f dry_run=false -f since=30d
```

To preview tonight's matrix locally:

```sh
python3 plugins/extrachill-docs/scripts/docs-agent-config.py --event schedule --ref origin/main
```

## One PR per night

Every live run, scheduled or manual, ends in the same PR on `docs-agent/user-docs`, titled `docs: nightly user docs maintenance`:

1. The `config` job creates `docs-agent/batch-<run>-<attempt>-base`, a branch frozen at the commit the run started from.
2. Each component publishes to `docs-agent/batch-<run>-<attempt>` against that base, one at a time. The first opens an internal batch PR and the rest add commits to it. It is opened with `github.token`, so it runs no CI.
3. The `publish` job rebuilds `docs-agent/user-docs` as one commit on current `main`, opens or updates the PR as the homeboy-ci app, and deletes the batch branches, which closes the internal PR. It runs even when a component failed.

Components do not publish straight to `docs-agent/user-docs` because WP Codebox v0.43.1 keeps earlier commits only while the branch still descends from its base. When `main` moves during a run, it replaces the branch with the current component's files alone. When the branch exists without an open PR, it publishes to `<branch>-<base-sha-12>` instead, which splits the batch; the `publish` job collects those branches too.

What ends up in the PR:

- If the PR is still open from an earlier night, its files are kept. When both changed the same file, the newer run's version wins.
- If `main` changed the same file in the meantime, `main`'s version is kept and the file is listed under "Left out" in the PR body.
- A leftover `docs-agent/user-docs` branch without an open PR is replaced, so closing the PR discards its changes.
- If no component changed its docs, the open PR is left alone.

Cancelling a run skips `publish`. Delete its two `docs-agent/batch-*` branches by hand. If only `publish` failed, re-run that job; the batch is still there.

## When packaged docs disappear

The hourly publisher (`extrachill_docs_publish_plugin_docs`) publishes the docs shipped inside installed plugins. If a mapped plugin published docs before but its installed copy now has no publishable files, or the plugin directory is gone, the publisher writes one line to the PHP error log:

```text
Extra Chill Docs: packaged user docs disappeared for plugins/extrachill-shop: the installed plugin has no publishable docs files. Existing pages were kept.
```

- It logs once per disappearance, not every hour. Reported repos are held in the `extrachill_docs_missing_docs_repos` option.
- Existing pages and the stored fingerprint stay in place.
- When the docs return, the flag clears. Unchanged docs are not republished; changed docs publish as usual.
- A mapped plugin that never published docs is not reported.

To fix it, check that the plugin's release package contains its docs folder, then redeploy.

## Runner settings

| Setting | Meaning |
| --- | --- |
| `run_kind` | `bootstrap` writes a first docs surface and must publish a PR. It needs `bootstrap_contract`, for example `required_globs` with a minimum page count. `maintenance` updates existing docs and may finish with no changes. |
| `source_delta` | Required for maintenance. Each item names the source the run must check (`source_refs`, each under a `plugins/<plugin>/` directory; a component may watch another plugin that powers its product, as artist-platform does for link pages). With `requires_documentation_change: true`, the run fails unless docs change. |
| `max_turns` | Agent turn budget, 1–120, default 40. Raise it only with run evidence and note the run ID beside the value (see the shop entry). |
| `docs_branch` | Must be `docs-agent/user-docs`, the shared nightly PR branch. Live runs reach it through a batch branch; see [One PR per night](#one-pr-per-night). |
| `writable_paths` | Must equal `plugins/<component>/docs/user/**`. The config script rejects anything else. |

Each batch commit is titled `docs(<component>): user docs <run_kind>`, because the workflow passes the component as `docs_scope`. The nightly PR's body links the latest run and lists the changed files by component.

## Reading a run

Each run uploads an artifact named `codebox-agent-task-result-<run_id>`:

```sh
gh run download <run_id> -R Extra-Chill/extrachill -n codebox-agent-task-result-<run_id> -D run
jq '{status, failure, workspace_apply: .workspace_apply.status, applied: .workspace_apply.applied_paths, agent_turn_limit, pr: .publication.pull_request.url, branch: .publication.branch.head}' \
  run/.codebox/agent-task-workflow-result.json
```

The fields in `.codebox/agent-task-workflow-result.json` to check:

- `failure` is `null` on success. On failure it is `{stage, code, message}`. `stage` is one of `agent`, `apply`, `verification`, or `publication`.
- `workspace_apply.status` should be `applied` or `no-op`. `writes-not-applied` means the agent's edits never reached the checkout, and `unapplied_paths` lists them. `rejected` paths fell outside `writable_paths`.
- `agent_turn_limit` reports `turn_count` against `max_turns`. If `max_turns_reached` is `true` (code `max_turns_exceeded`), the agent ran out of turns while still working. Its partial work is not applied. Raise `max_turns` with that run as the evidence, or narrow the prompt.
- `publication` holds the batch branch, commit, and internal batch `pull_request` (`url`, `opened` or `reused`), not the nightly PR. The `publish` job log links that one.

The transcript is `.codebox/agent-task-artifacts/transcript.json`. To list every tool call with its status:

```sh
jq -c '.executions[].parsed.tool_observability.calls[] | {sequence, turn, tool_name, status, error}' \
  run/.codebox/agent-task-artifacts/transcript.json
```

- `failed` calls show `error.code`. Arguments and file contents are redacted, so pair each failure with the turn around it.
- `workspace_git_status` and `workspace_git_diff` should succeed. Before WP Codebox v0.33.7 they always failed with `tool_call_failed`, so agents could not review their own changes.
- `.executions[].parsed.workspace_mutations` is the write ledger: which paths each write tool touched.

`.codebox/agent-task-artifacts/docs-agent-completion-report.json` is the deterministic completion check: the source-delta coverage and whether docs changed.

## Review and auto-merge

A green run means the agent finished, its edits applied, and the drift checks passed. It does not mean the docs are right. The real risk is the agent stripping accurate content, so only small, docs-only PRs merge without a human.

`.github/workflows/docs-agent-automerge.yml` runs `plugins/extrachill-docs/scripts/docs-agent-automerge.py` when `Homeboy` or `User docs voice` finishes on a `docs-agent/` branch, every 30 minutes, and on manual dispatch (dry run by default). It does nothing while a Docs Agent run is queued or running, so a half-finished batch never merges. Otherwise it squash-merges a Docs Agent PR only when all of these gates pass:

1. The homeboy-ci app opened it, and the head branch starts with `docs-agent/`.
2. Every changed file, including the old path of a rename, is under `plugins/<component>/docs/user/` for a component with a `runner` block. A rename may not cross components.
3. For each component separately, deleted lines are no more than added lines, and no more than 10. The thresholds (`MAX_DELETIONS`, `REQUIRED_CHECKS`) sit at the top of the script.
4. `homeboy / Components`, `Site infrastructure` and `User docs voice` are green on the head commit.

The nightly PR lands as one commit, `docs: nightly user docs maintenance (#N)`. The merge uses the homeboy-ci app token, so the push to `main` triggers `release.yml` like any other merge. A `docs:` commit does not cut a release. The docs go live with each component's next normal deploy.

Per-component PRs opened before the shared branch (`docs-agent/<component>-user-docs[-<12hex>]`) still merge under the same gates, limited to the component named by the branch or title. When several open PRs touch one component, the oldest merges first and the others wait for a later pass. If the nightly PR then conflicts, the next Docs Agent run that changes docs rebuilds it on current `main`.

A PR that fails a gate stays open with one comment, `Docs Agent auto-merge: held for human review`, listing each component that failed and why. One failing component holds the whole nightly PR. The comment is updated in place when the PR is re-evaluated. A PR only waiting on checks gets no comment.

A held PR needs a human review. Before merging it:

1. Read the whole diff, especially the removed lines. Maintenance must keep accurate content. Every deletion or rewrite should be backed by the plugin source: the feature is gone, or a value changed.
2. Check that concrete examples and numbers were kept, such as fees, limits, notice periods, and worked examples. Replacing a correct value with "check the tab" is a regression. For example, shop PR #1493 removed the Lifetime Membership and Event Boost sections and the $25 fee example.
3. Spot-check new claims against the plugin source under `plugins/<component>/`.
4. Run `php plugins/extrachill-docs/scripts/check-user-docs-voice.php plugins/<component>/docs/user`.

If a run strips content, close the PR without merging (this drops every component's changes in it, so dispatch the others again) and file the problem against `Automattic/docs-agent`. Its maintenance packages own the content-preservation rule. For component-specific facts, tighten the prompt in `platform-map.yml`.
