// Fail closed on unbuilt release packages (Extra-Chill/extrachill#2038).
//
// The Homeboy WordPress build treats a failed `npm run build` as a warning
// and still zips the source tree, so a component whose frontend build breaks
// ships without build/. A component declares its required compiled output as
// `extensions.wordpress.settings.package_artifacts` in homeboy.json; the
// packager fails when a declared pattern matches no file.
//
// This check requires every plugin/theme with a `build` script to declare
// package_artifacts. PENDING lists components not yet migrated; it may only
// shrink.
import { existsSync, globSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));

export const PENDING = new Set([
  'extrachill',
  'extrachill-ai-adventure',
  'extrachill-analytics',
  'extrachill-artist-platform',
  'extrachill-booking',
  'extrachill-community',
  'extrachill-contact',
  'extrachill-events',
  'extrachill-link-pages',
  'extrachill-seo',
  'extrachill-shop',
  'extrachill-studio',
  'extrachill-users',
]);

const readJson = (file) => JSON.parse(readFileSync(file, 'utf8'));
const errors = [];

for (const manifestFile of globSync(['plugins/*/homeboy.json', 'themes/*/homeboy.json'], { cwd: root }).sort()) {
  const dir = path.join(root, path.dirname(manifestFile));
  const packageFile = path.join(dir, 'package.json');
  if (!existsSync(packageFile)) continue;
  if (!readJson(packageFile).scripts?.build) continue;

  const manifest = readJson(path.join(root, manifestFile));
  const id = manifest.id ?? path.basename(dir);
  const artifacts = manifest.extensions?.wordpress?.settings?.package_artifacts;
  const declared = Array.isArray(artifacts) && artifacts.length > 0;

  if (declared) {
    if (PENDING.has(id)) {
      errors.push(`${id}: declares package_artifacts; remove it from PENDING in tools/check-build-artifacts.mjs`);
    }
    for (const pattern of artifacts) {
      if (typeof pattern !== 'string' || pattern === '' || pattern.startsWith('/') || pattern.split('/').includes('..')) {
        errors.push(`${id}: package_artifacts entries must be non-empty component-relative paths without '..': ${JSON.stringify(pattern)}`);
      }
    }
  } else if (!PENDING.has(id)) {
    errors.push(`${id}: has a build script but no extensions.wordpress.settings.package_artifacts in ${manifestFile.split(path.sep).join('/')}; a failed build would ship a package without its compiled output (#2038)`);
  }
}

if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('Every build-script component declares its required build output (or is pending).');
