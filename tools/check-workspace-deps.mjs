import { globSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const dependencyFields = ['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'];

const manifests = globSync(['packages/*/package.json', 'plugins/*/package.json', 'themes/*/package.json'], { cwd: root })
  .sort()
  .map((file) => ({
    file: file.split(path.sep).join('/'),
    manifest: JSON.parse(readFileSync(path.join(root, file), 'utf8')),
  }));

const workspaces = new Map();
for (const { file, manifest } of manifests) {
  if (file.startsWith('packages/') && manifest.name) {
    workspaces.set(manifest.name, path.posix.dirname(file));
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
}

if (errors.length) {
  console.error(errors.join('\n'));
  process.exitCode = 1;
} else {
  console.log('Workspace dependencies use local file: specs.');
}
