import { globSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const dependencyFields = ['dependencies', 'devDependencies', 'optionalDependencies'];

// Peer ranges ship inside packed tarballs (local_workspace_dependencies packs
// packages/* before installing them into consumers), where a relative file:
// path no longer points anywhere. Peers therefore stay semver ranges, but each
// one must accept the workspace package's current version.
const parseVersion = (value) => {
  const match = /^v?(\d+)(?:\.(\d+|[xX*]))?(?:\.(\d+|[xX*]))?/.exec(value);
  if (!match) return null;
  return [1, 2, 3].map((index) => (match[index] === undefined || /[xX*]/.test(match[index]) ? null : Number(match[index])));
};
const compare = (a, b) => {
  for (let index = 0; index < 3; index++) {
    if (a[index] !== b[index]) return a[index] < b[index] ? -1 : 1;
  }
  return 0;
};
const fill = (parts) => parts.map((part) => part ?? 0);
const comparatorAllows = (comparator, version) => {
  if (comparator === '' || comparator === '*' || /^[xX]$/.test(comparator)) return true;
  const match = /^(\^|~|>=|<=|>|<|=)?\s*(.+)$/.exec(comparator);
  const parts = match && parseVersion(match[2]);
  if (!parts) return false;
  const operator = match[1] ?? '=';
  const low = fill(parts);
  if (operator === '>=') return compare(version, low) >= 0;
  if (operator === '>') return compare(version, low) > 0;
  if (operator === '<=') return compare(version, low) <= 0;
  if (operator === '<') return compare(version, low) < 0;
  let high;
  if (operator === '^') {
    const index = low[0] !== 0 || parts[1] === null ? 0 : low[1] !== 0 || parts[2] === null ? 1 : 2;
    high = low.map((part, position) => (position < index ? part : position === index ? part + 1 : 0));
  } else {
    const wildcard = parts.findIndex((part) => part === null);
    if (operator !== '~' && wildcard === -1) return compare(version, low) === 0;
    if (operator !== '~' && wildcard === 0) return true;
    const index = operator === '~' ? (parts[1] === null ? 0 : 1) : wildcard - 1;
    high = low.map((part, position) => (position < index ? part : position === index ? part + 1 : 0));
  }
  return compare(version, low) >= 0 && compare(version, high) < 0;
};
const rangeAllows = (range, version) => range.split('||').some((set) => {
  const comparators = set.trim().replace(/(>=|<=|>|<|=|\^|~)\s+/g, '$1').split(/\s+/).filter(Boolean);
  return comparators.every((comparator) => comparatorAllows(comparator, version));
});

const manifests = globSync(['packages/*/package.json', 'plugins/*/package.json', 'themes/*/package.json'], { cwd: root })
  .sort()
  .map((file) => ({
    file: file.split(path.sep).join('/'),
    manifest: JSON.parse(readFileSync(path.join(root, file), 'utf8')),
  }));

const workspaces = new Map();
const workspaceVersions = new Map();
for (const { file, manifest } of manifests) {
  if (file.startsWith('packages/') && manifest.name) {
    workspaces.set(manifest.name, path.posix.dirname(file));
    workspaceVersions.set(manifest.name, manifest.version);
  }
}

const errors = [];
for (const { file, manifest } of manifests) {
  const directory = path.posix.dirname(file);
  for (const field of dependencyFields) {
    for (const [name, spec] of Object.entries(manifest[field] ?? {}).sort()) {
      const target = workspaces.get(name);
      if (!target) continue;

      const expected = path.posix.relative(directory, target) || '.';
      const localPath = typeof spec === 'string' && spec.startsWith('file:') ? spec.slice(5) : '';
      if (!localPath || path.posix.normalize(localPath).replace(/\/$/, '') !== expected) {
        errors.push(`${file}: ${field}.${name} is ${JSON.stringify(spec)}; expected "file:${expected}"`);
      }
    }
  }
  for (const [name, spec] of Object.entries(manifest.peerDependencies ?? {}).sort()) {
    if (!workspaces.has(name)) continue;
    const version = parseVersion(workspaceVersions.get(name) ?? '');
    if (typeof spec !== 'string' || /^(file|link|workspace):/.test(spec) || !version || version.includes(null) || !rangeAllows(spec, version)) {
      errors.push(`${file}: peerDependencies.${name} is ${JSON.stringify(spec)}; expected a semver range that accepts the workspace version ${JSON.stringify(workspaceVersions.get(name) ?? null)}`);
    }
  }
}

if (errors.length) {
  console.error(errors.join('\n'));
  process.exitCode = 1;
} else {
  console.log('Workspace dependencies use local file: specs.');
}
