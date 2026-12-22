#!/usr/bin/env node
/**
 * Pins every WordPress.org component in components.json to its current stable
 * release: version from the plugin API, SHA-256 from the versioned zip.
 *
 *   node rigs/extrachill-network/refresh-pins.mjs [slug ...]
 */
import { createHash } from 'node:crypto';
import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { wporgZipUrl } from './run.mjs';

/** Pins `components` in place. Returns one line per changed pin. */
export async function refreshPins(components, slugs = [], fetchImpl = fetch) {
  const wporg = components.plugins.filter((component) => component.source === 'wporg');
  const unknown = slugs.filter((slug) => !wporg.some((component) => component.slug === slug));
  if (unknown.length > 0) {
    throw new Error(`Not a WordPress.org component in components.json: ${unknown.join(', ')}.`);
  }
  const get = async (url) => {
    const response = await fetchImpl(url).catch((error) => {
      throw new Error(`${url}: ${error.cause?.code ?? error.message}`);
    });
    if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`);
    return response;
  };
  const changes = [];
  for (const component of wporg) {
    if (slugs.length > 0 && !slugs.includes(component.slug)) continue;
    const info = await (await get(`https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&slug=${component.wporgSlug}`)).json();
    if (!info.version) throw new Error(`WordPress.org reports no version for ${component.wporgSlug}.`);
    const zip = Buffer.from(await (await get(wporgZipUrl({ ...component, version: info.version }))).arrayBuffer());
    const pin = { version: info.version, sha256: createHash('sha256').update(zip).digest('hex') };
    if (pin.version === component.version && pin.sha256 === component.sha256) continue;
    changes.push(`${component.slug}: ${component.version ?? 'unpinned'} -> ${pin.version} (${pin.sha256})`);
    Object.assign(component, pin);
  }
  return changes;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const file = path.join(path.dirname(fileURLToPath(import.meta.url)), 'components.json');
  const components = JSON.parse(await readFile(file, 'utf8'));
  const changes = await refreshPins(components, process.argv.slice(2));
  if (changes.length > 0) await writeFile(file, `${JSON.stringify(components, null, 2)}\n`);
  console.log(changes.join('\n') || 'Every pin is current.');
}
