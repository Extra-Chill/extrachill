/**
 * Diagnostic evidence for journey runs (extrachill#2916): the PHP error log
 * each journey exported, and the browser network and console log of every
 * failed browser step.
 *
 * WP Codebox writes every browser step to the same `files/browser/` and has no
 * option for a directory per step, so a step's logs are gone once the next one
 * finishes. While the recipe runs, `watchBrowserSteps` copies each finished
 * step's logs aside; `writeJourneyEvidence` then keeps the copies whose step
 * the result envelope reports as failed.
 */
import { copyFile, mkdir, readdir, readFile, rm, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';

const LOGS = ['network.jsonl', 'console.jsonl'];
// Written after the logs: browser-actions and browser-probe use different names.
const SUMMARIES = ['action-summary.json', 'summary.json'];
const POLL_MS = 250;

export const FAILED_STEPS_DIRECTORY = 'failed-browser-steps';

const mtime = async (file) => (await stat(file).catch(() => undefined))?.mtimeMs;

/** Copies the logs of the step that last finished in each runtime directory, once per step. */
async function snapshotBrowserSteps(artifacts, staging, seen) {
  const runtimes = (await readdir(artifacts).catch(() => [])).filter((name) => name.startsWith('runtime-'));
  for (const file of runtimes.flatMap((name) => SUMMARIES.map((summary) => path.join(artifacts, name, 'files/browser', summary)))) {
    const finished = await mtime(file);
    if (finished === undefined || seen.get(file)?.finished === finished) continue;
    let startedAt;
    try { startedAt = Date.parse(JSON.parse(await readFile(file, 'utf8')).startedAt); } catch { continue; } // Still being written.
    if (Number.isNaN(startedAt)) continue;
    const directory = path.join(staging, String(startedAt));
    await mkdir(directory, { recursive: true });
    for (const log of LOGS) {
      const source = path.join(path.dirname(file), log);
      // A log newer than the summary already belongs to the next step.
      if ((await mtime(source) ?? Infinity) > finished) continue;
      await copyFile(source, path.join(directory, log));
    }
    seen.set(file, { finished });
  }
}

/**
 * Copies every browser step's logs into `staging` until the returned function
 * is called. Never throws: missing evidence must not change a run's outcome.
 */
export function watchBrowserSteps(artifacts, staging, interval = POLL_MS) {
  const seen = new Map();
  let running = true;
  let wake = () => {};
  const loop = (async () => {
    while (running) {
      await snapshotBrowserSteps(artifacts, staging, seen).catch(() => {});
      if (running) await new Promise((resolve) => { wake = resolve; setTimeout(resolve, interval); });
    }
    await snapshotBrowserSteps(artifacts, staging, seen).catch(() => {});
  })();
  return async () => { running = false; wake(); await loop; };
}

/** Writes `php-errors-<journey>.log` and `failed-browser-steps/<index>-<step>/` into `artifacts`. */
export async function writeJourneyEvidence(envelope, artifacts, staging) {
  for (const execution of envelope.executions ?? []) {
    const { kind, php_log_journey: journey } = execution.recipeStepMetadata ?? {};
    const encoded = kind === 'php-error-log-export' && String(execution.stdout ?? '').match(/EXTRACHILL_PHP_ERROR_LOG:([A-Za-z0-9+/=]+)/)?.[1];
    if (!encoded) continue;
    const { log } = JSON.parse(Buffer.from(encoded, 'base64').toString('utf8'));
    await writeFile(path.join(artifacts, `php-errors-${journey}.log`), log);
  }

  const target = path.join(artifacts, FAILED_STEPS_DIRECTORY);
  await rm(target, { recursive: true, force: true });
  const snapshots = (await readdir(staging).catch(() => [])).map(Number);
  for (const failure of envelope.stepFailures ?? []) {
    if (!String(failure.command).startsWith('wordpress.browser-') || !failure.metadata?.journey) continue;
    // Steps run one at a time, so the start time identifies the step.
    const snapshot = snapshots.find((startedAt) => startedAt >= Date.parse(failure.startedAt) && startedAt <= Date.parse(failure.finishedAt));
    if (snapshot === undefined) continue; // The browser never started.
    const step = String(failure.metadata.step ?? failure.metadata.kind).replace(/[^\w-]+/g, '-');
    const directory = path.join(target, `${failure.index}-${failure.metadata.journey}-${step}`);
    await mkdir(directory, { recursive: true });
    for (const log of LOGS) await copyFile(path.join(staging, String(snapshot), log), path.join(directory, log)).catch(() => {});
  }
}
