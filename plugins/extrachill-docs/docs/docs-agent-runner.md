# Docs Agent Runner

How to run [Docs Agent](https://github.com/Automattic/docs-agent) against a monorepo plugin, how to read the result, and what a reviewer must check before merging. This guide is for maintainers, not end users. End-user help lives in each plugin's `docs/user/`.

## Moving parts

- `.github/workflows/docs-agent.yml` runs Docs Agent nightly and on manual dispatch. It has one SHA pin to `Automattic/docs-agent/.github/workflows/maintain-docs.yml`, which in turn pins a WP Codebox release. The comment above the `uses:` line records why each pin moved.
- `runner-configs/platform-map.yml` holds each component's `runner` block: lane, `run_kind`, writable paths, `source_delta`, drift checks, `max_turns`, model, and the full prompt.
- `scripts/docs-agent-config.py` resolves and validates runner blocks and prints the workflow's job matrix (`--event workflow_dispatch <component>` or `--event schedule`). `tests/test_docs_agent_config.py` checks the map, the dispatch choices, the schedule filter, and the pin.
- `runner-configs/writing-rules.md` is the voice standard the prompt tells the agent to follow. The drift check `scripts/check-user-docs-voice.php` enforces part of it. For `docs/partner` it checks only vendor names and the follow feature, because those readers are web developers.
- `runner-configs/live-facts.md` lists facts about the live site that source cannot show. Every prompt reads it, and it overrides source. See [Live facts](#live-facts).

## Dispatch

```sh
# Validate configuration only (dry_run defaults to true).
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-shop

# Live run: the agent edits docs and opens a pull request.
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-shop -f dry_run=false
```

Every published section in the map has a `runner` block, and each one appears in the `component` choice. To add one, add the block and the choice together; the config test fails if they disagree.

When a new plugin ships user-facing features, pick one:

- **Its features belong in an existing component's help** (link pages under Artist Platform, booking under Events): widen that component's [reading scope](#reading-scope).
- **It needs its own help section:** add a `runner` block with `run_kind: bootstrap` and a `bootstrap_contract` (for example `required_globs` with a minimum page count), dispatch it once, review and merge the PR, then switch the block to `maintenance`. A manual dispatch always runs the chosen component, whether or not its source changed.

## Reading scope

An article often describes screens that live in another plugin. Ticket setup, for example, is in the Shop help but its code is in `plugins/extrachill-events`. Each runner block therefore names what its articles describe, in two places that must agree:

- **The prompt** names each plugin or theme the agent may read and what it is for.
- **`source_refs`** names the files or directories to watch. A change to one triggers the component's nightly run, and its commits appear in the run's list of recent source changes.

In a related plugin, list exact files or narrow directories, never the whole plugin, so unrelated changes do not trigger runs. Avoid wildcards inside a file name: the recent-changes list widens them to the whole folder. The config test fails if a watched path does not exist or its plugin is missing from the prompt, so update the refs when you move a file.

When an article goes stale because of code outside its scope, add that code to both places.

## Live facts

Source shows what the code can do, not what is switched on or who has access today. Put such facts in `runner-configs/live-facts.md`: one dated plain sentence each. Change a fact when the site changes, and remove it once source shows the same thing. A change to this file does not trigger runs, so dispatch the affected components by hand.

## Nightly schedule

The workflow also runs every night at 07:00 UTC (`cron: '0 7 * * *'`, US night). Scheduled runs are live (`dry_run` is false) and use each component's `run_kind`, which is `maintenance` for every configured component.

- **Which components:** every component with a `runner` block in `platform-map.yml`. There is no hand-maintained list; adding a runner block adds the component to the nightly run.
- **Skip rule:** a component runs only if a commit on `main` in the last 24 hours (`CHANGE_WINDOW_HOURS` in `scripts/docs-agent-config.py`) changed a file matching the component's `source_refs`. Changes to docs, tests, version numbers and unrelated code do not trigger a run. Scheduled runs check out `main` with full history and the config job runs `git log HEAD --since="24 hours ago" --name-only -- plugins/ themes/`.
- **Nothing changed:** the matrix is empty, `has_components` is `false`, and the `docs-agent` job is skipped. The workflow still succeeds.
- **Limits:** the matrix uses `fail-fast: false`, so one failing component does not cancel the others, and `max-parallel: 1`, so components run one after another. Jobs share a concurrency group per component (`docs-agent-<component>`), so a manual dispatch waits for that component's scheduled job.
- **Output:** one PR covering every component whose docs changed. See [One PR per night](#one-pr-per-night).

A source change that lands just before a run is picked up that night. If a scheduled run fails or is missed, the change leaves the 24-hour window, so dispatch that component by hand. Do not use **Re-run failed jobs** on a component after the `publish` job has finished: the base branch it needs is gone.

Each maintenance run gets a list of the source commits since its docs last changed, so the agent checks what shipped. Any docs edit resets that window. To catch features that shipped before a recent docs fix, dispatch the component with `since` set to a date (`2026-11-01`) or a day count (`30d`):

```sh
gh workflow run docs-agent.yml -R Extra-Chill/extrachill -f component=extrachill-events -f dry_run=false -f since=30d
```

To preview tonight's matrix locally:

```sh
python3 plugins/extrachill-docs/scripts/docs-agent-config.py --event schedule --ref origin/main
```

## One PR per night

Every live run, scheduled or manual, opens at most one PR of its own, titled `docs: nightly user docs maintenance`:

1. The `config` job creates `docs-agent/user-docs-<run id>-<attempt>-base`, a branch frozen at the commit the run started from.
2. Each component publishes to `docs-agent/user-docs-<run id>-<attempt>` against that base, one at a time, as the homeboy-ci app. The first opens the PR and the rest add commits to it.
3. The `publish` job retargets the PR to `main`, sets its title, closes and reopens it to start CI, and deletes the base branch. It runs even when a component failed. If no component changed its docs, there is no PR and it only deletes the base.

The base is frozen because WP Codebox keeps earlier commits only while the PR branch descends from its base. If the PR targeted `main` and `main` moved during the run, the next component would replace the earlier ones' work. GitHub compares a PR with its merge base, so after retargeting the PR shows only the docs changes even when `main` has moved.

Until the PR is retargeted, workflows filtered to `branches: [main]` do not run on it. `journeys.yml` has no such filter, but it selects no journeys for docs-only changes.

A run never adds to an earlier night's PR. See [Review and auto-merge](#review-and-auto-merge) for the order they merge in.

- **Cancelled run:** `publish` is skipped. Close the PR if there is one, and delete the run's `docs-agent/user-docs-*` branches by hand.
- **`publish` failed:** re-run that job. If the PR already targets `main`, close and reopen it by hand instead to start CI, and delete the base branch.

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
| `source_delta` | Required for maintenance. Each item names the source the run must check (`source_refs`, each under a `plugins/<plugin>/` or `themes/<theme>/` directory; see [Reading scope](#reading-scope)). With `requires_documentation_change: true`, the run fails unless docs change. |
| `max_turns` | Agent turn budget, 1–120, default 40. Raise it only with run evidence and note the run ID beside the value (see the shop entry). |
| `audience` | The Docs Agent lane: `user` for help articles, `technical` for the partner guides in `plugins/extrachill-api/docs/partner/`. |
| `writable_paths` | Must equal `plugins/<component>/<docs_subpath>/**`: `docs/user`, or `docs/partner` for extrachill-api. The config script rejects anything else. |

Each component's commit in the PR is titled `docs(<component>): user docs <run_kind>`, because the workflow passes the component as `docs_scope`. The PR body links the run.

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
- `publication` holds the branch, commit, and `pull_request` (`url`, `opened` or `reused`). Every component after the first reports `reused`.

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

`.github/workflows/docs-agent-automerge.yml` runs `plugins/extrachill-docs/scripts/docs-agent-automerge.py` when `Homeboy` or `User docs voice` finishes on a `docs-agent/` branch, every 30 minutes, and on manual dispatch (dry run by default). It does nothing while a Docs Agent run is queued or running, so a half-finished batch never merges, and it ignores PRs whose base is not `main`. Otherwise it squash-merges a Docs Agent PR only when all of these gates pass:

1. The homeboy-ci app opened it, and the head branch starts with `docs-agent/`.
2. Every changed file, including the old path of a rename, is under `plugins/<component>/docs/user/` for a component with a `runner` block. A rename may not cross components.
3. For each component separately, deleted lines are no more than added lines, and no more than 10. The thresholds (`MAX_DELETIONS`, `REQUIRED_CHECKS`) sit at the top of the script.
4. `homeboy / Components`, `Site infrastructure` and `User docs voice` are green on the head commit.
5. It does not conflict with `main`.
6. A second agent found no changed claim contradicted, and none unconfirmed in added text. See [Claim check](#claim-check).

The partner guides are outside `docs/user/`, so a nightly PR that changes them is always held, along with the other components in it. Review it by hand.

Before merging, the homeboy-ci app restores text the claim check marked needless, even if a claim held the PR. It does this only on a branch in this repo that passes the author and path gates, and only if GitHub shows that the app made every commit and was the only one to update the branch. If it cannot verify that, it leaves the branch alone.

The script checks the snapshot patch against the original file and the checked head. If they match and the head has not moved, it puts back just the old lines from the patch. If nothing remains to change, it closes the PR with a comment and does not push. Otherwise it pushes one restore commit. The PR cannot merge in that pass; the new head needs CI and a new claim check. The commit has a marker, so later passes only report needless edits. A dry run prints what it would restore and does not push or close anything.

The nightly PR lands as one commit, `docs: nightly user docs maintenance (#N)`. A `docs:` commit does not cut a release. The docs go live with each component's next release.

Per-component PRs opened before the nightly PR (`docs-agent/<component>-user-docs[-<12hex>]`) still merge under the same gates, limited to the component named by the branch or title. When several open PRs touch one component, the oldest merges first and the others wait for a later pass. If a newer one then conflicts, it is held with a comment; later runs do not rebuild it.

A PR that fails a gate stays open with one comment, `Docs Agent auto-merge: held for human review`, listing each component that failed and why. One failing component holds the whole nightly PR. The comment is updated in place when the PR is re-evaluated. A PR only waiting on checks, or on its claim check, gets no comment.

A held PR needs a human review. Before merging it:

1. Read the whole diff, especially the removed lines. Maintenance must keep accurate content. Every deletion or rewrite should be backed by the source in the component's reading scope or by `live-facts.md`: the feature is gone, a value changed, or new text replaced it.
2. Check that concrete examples and numbers were kept, such as fees, limits, notice periods, and worked examples. Replacing a correct value with "check the tab" is a regression. For example, shop PR #1493 removed the Lifetime Membership and Event Boost sections and the $25 fee example.
3. If the claim check held it, work through the listed claims as described in [Claim check](#claim-check). If another gate held it, the claims were probably never checked: spot-check new claims, and who the article says can use the feature, against the source in the component's reading scope.
4. Run `php plugins/extrachill-docs/scripts/check-user-docs-voice.php plugins/<component>/docs/user` (`docs/partner` for extrachill-api).

If a run strips content, close the PR without merging (this drops every component's changes in it, so dispatch the others again) and file the problem against `Automattic/docs-agent`. Its maintenance packages own the content-preservation rule. For component-specific facts, tighten the prompt in `platform-map.yml`; for facts about the live site, add a line to `live-facts.md`.

### Claim check

The other gates cannot tell whether an article is true. `scripts/docs-agent-claims.py` has a second agent compare every factual claim the diff adds, changes or removes with the source on `main` and `live-facts.md`. A live fact wins over source.

| Verdict | Added text | Removed text |
| --- | --- | --- |
| supported | Source or a live fact shows it is true in ordinary use. | It was wrong or out of date, the article still says it, or no reader needs it. |
| contradicted | A reader following it would take a wrong step, miss a needed one, or be wrong about cost, access, privacy, data loss or an API contract. | It is still true, the article no longer says it, and a reader needs it to finish a task or make a decision. |
| unconfirmed | No proof either way. | Unclear whether it is still true. |

Claims are judged by what a reader would do or expect in ordinary use. A rare failure or unusual setup alone, such as a mail provider outage, is not a contradiction: the claim is supported and the explanation notes the exception. General advice and opinion, such as "check your spam folder", are not factual claims and get no verdict.

Any contradicted claim holds the PR, and so does an unconfirmed claim in added text. An unconfirmed claim in removed text does not: it is listed as `not holding` in the `Docs claims` check run and the workflow log. The hold comment lists each holding claim with the article file and line, the claim and the evidence, contradicted claims first. Removed text uses the old file's line number.

The same agent judges each run of changed lines that both adds and removes text. A replacement is `needed` if the old text was wrong, out of date, or missing something the reader needs. It is `needless` if the old text was true, complete enough, and at least as clear. When unsure, the agent says `needed`. Pure additions and removals get only claim verdicts. Needless replacements are listed in the check run and log; they do not hold the PR on their own.

- **When it runs:** only on a PR that passes gates 1–5, so a PR that is already held costs nothing. The result is a `Docs claims` check run on the head commit. Each commit is checked once, and a new push needs a new check.
- **When it fails:** a missing result means wait. An error, a timeout, or output with the wrong shape is a hold with the reason. It never merges unchecked.
- **What Python verifies without the model:** the diff is complete, every changed article has claims, every changed line with text is accounted for, every replacement has exactly one verdict with a reason, and every cited line exists. Files in a plugin's `docs/` directory are not accepted as evidence.
- **Safety:** code runs from `main` only, and the PR reaches the checker as a JSON file. The agent can only list, search and read files inside the checkout. Its job holds the model key and no GitHub token beyond the read-only one used for checkout, which is not kept. A separate job records the result, restores needless replacements, and applies the merge gates.
- **Settings:** the model, turn limit and time limits are at the top of the script. Keep `MODEL` stronger than the writer's `model` in `platform-map.yml`.

What to do with a hold:

- **Contradicted:** open the cited line. If the claim is wrong, fix the article on the PR branch, or restore the removed text. If the evidence is a live fact that is out of date, correct `live-facts.md` on `main` and check again.
- **Unconfirmed (added text):** find the proof yourself. If only the live site shows it, add a dated line to `live-facts.md` on `main` and check again. If you cannot prove it, remove the claim.
- **Check failed:** read the reason and the workflow log, then check again.
- **The checker is wrong:** merge by hand after the review above.

A push to the PR branch starts a new check once its other checks are green. To check the same commit again, for example after changing `live-facts.md`:

```sh
# Replace the stored result, then merge or hold as usual.
gh workflow run docs-agent-automerge.yml -R Extra-Chill/extrachill -f dry_run=false -f pr=1234

# Only print the verdicts in the workflow log. Works on any PR that changes help articles, held or not.
gh workflow run docs-agent-automerge.yml -R Extra-Chill/extrachill -f pr=1234
```
