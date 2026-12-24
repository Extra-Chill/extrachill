/**
 * Node preload for WP Codebox: give every PHP process its own process id.
 *
 * Playground locks SQLite by process id, in one lock table shared by every PHP
 * process. The main thread numbers the request workers from 1. A PHP child
 * (proc_open, such as compat/loopback-worker.php) is numbered by the worker
 * thread that spawned it, whose own ProcessIdAllocator also starts at 1. POSIX
 * locks never conflict inside one process, so that child, request worker 1 and
 * every other child write at once and delete each other's rollback journal:
 * "disk I/O error" (SQLITE_IOERR_DELETE_NOENT).
 *
 * Numbering each worker thread from its own block restores the locking for
 * every write. Remove this once Playground allocates ids across threads.
 */
import { registerHooks } from 'node:module';

const TARGET = /\/@php-wasm\/universal\/index\.js$/;
const PATCH = `
;import { threadId as ecRigThreadId } from 'node:worker_threads';
if (ecRigThreadId > 0) {
  const ecRigClaim = ProcessIdAllocator.prototype.claim;
  ProcessIdAllocator.prototype.claim = function () {
    if (!this.ecRigBlock) {
      this.ecRigBlock = true;
      this.initialId = this.nextId = ecRigThreadId * 1000 + 1;
    }
    return ecRigClaim.call(this);
  };
}
`;

registerHooks({
  load(url, context, nextLoad) {
    const loaded = nextLoad(url, context);
    if (!TARGET.test(url.split('?')[0])) {
      return loaded;
    }
    const source = String(loaded.source);
    if (!/^class ProcessIdAllocator\b/m.test(source) || !/this\.initialId = \w+, this\.maxId = \w+, this\.nextId = \w+/.test(source)) {
      throw new Error('Playground\'s ProcessIdAllocator changed; review rigs/extrachill-network/compat/unique-process-ids.mjs before running the rig.');
    }
    return { ...loaded, source: source + PATCH };
  },
});
