import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const root = new URL('../../', import.meta.url);
// Move FLOOR to 8.5 once production runs PHP 8.5.
const FLOOR = '8.4';
const RUNTIME = '8.5';
const constraint = `>=${FLOOR}`;
const [major, minor] = FLOOR.split('.').map(Number);
const phpStanVersion = String(major * 10000 + minor * 100);
// Use tracked files so locally installed dependencies do not affect CI parity.
const files = execFileSync('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8' })
  .split('\0').filter((file) => file && !file.split('/').includes('vendor'));
const tracked = new Set(files);
const read = (file) => readFileSync(new URL(file, root), 'utf8');
const json = (file) => JSON.parse(read(file));

function checkDeclarations(check) {
  const failures = [];
  check((file, field, actual, expected) => {
    if (actual !== expected) {
      failures.push(`${file}: ${field} must be ${JSON.stringify(expected)}, got ${JSON.stringify(actual) ?? 'missing'}`);
    }
  });
  assert.equal(failures.length, 0, failures.join('\n'));
}

test(`every first-party WordPress plugin and theme requires PHP ${FLOOR}`, () => {
  checkDeclarations((expect) => {
    const headerTypes = [
      [/^plugins\/[^/]+\/[^/]+\.php$/, /^[ \t/*#@]*Plugin Name:/im],
      [/^themes\/[^/]+\/style\.css$/, /^[ \t/*#@]*Theme Name:/im],
    ];
    for (const [filePattern, namePattern] of headerTypes) {
      for (const file of files.filter((path) => filePattern.test(path))) {
        // WordPress only reads the first 8 KiB for metadata.
        const header = readFileSync(new URL(file, root)).subarray(0, 8192).toString('utf8');
        if (namePattern.test(header)) {
          const floor = /^[ \t/*#@]*Requires PHP:[ \t]*([^\r\n]*)/im.exec(header);
          expect(file, 'Requires PHP', floor?.[1].replace(/\s*(?:\*\/|\?>).*$/, '').trim(), FLOOR);
        }
      }
    }
  });
});

test(`first-party Composer manifests and matching locks use PHP ${FLOOR}`, () => {
  checkDeclarations((expect) => {
    for (const file of files.filter((path) => /(^|\/)composer\.json$/.test(path))) {
      const manifest = json(file);
      expect(file, 'require.php', manifest.require?.php, constraint);
      const platform = manifest.config?.platform;
      if (Object.hasOwn(platform ?? {}, 'php')) {
        expect(file, 'config.platform.php', platform.php, FLOOR);
      }
      const lockFile = file.replace(/\.json$/, '.lock');
      if (tracked.has(lockFile)) {
        const lock = json(lockFile);
        expect(lockFile, 'platform.php', lock.platform?.php, constraint);
        expect(lockFile, 'platform-overrides.php', lock['platform-overrides']?.php, Object.hasOwn(platform ?? {}, 'php') ? FLOOR : undefined);
      }
    }
  });
});

test(`all components run PHP ${RUNTIME} in Homeboy`, () => {
  checkDeclarations((expect) => {
    const components = new Set(files.filter((file) => /^(plugins|themes|packages)\/[^/]+\//.test(file))
      .map((file) => file.split('/').slice(0, 2).join('/')));
    for (const component of components) {
      const file = `${component}/homeboy.json`;
      const config = tracked.has(file) ? json(file) : {};
      expect(file, 'php_version', config.php_version, RUNTIME);
      const wordpress = config.extensions?.wordpress;
      if (wordpress) {
        expect(file, 'extensions.wordpress.settings.wordpress_runtime_php_version', wordpress.settings?.wordpress_runtime_php_version, RUNTIME);
        if (Object.hasOwn(wordpress, 'php')) {
          expect(file, 'extensions.wordpress.php', wordpress.php, RUNTIME);
        }
      }
      if (Object.hasOwn(config.runtimes ?? {}, 'php')) {
        expect(file, 'runtimes.php.version', config.runtimes.php?.version, RUNTIME);
      }
    }
  });
});

test(`static analysis targets the PHP ${FLOOR} floor`, () => {
  checkDeclarations((expect) => {
    for (const file of files.filter((path) => /(^|\/)(phpcs\.xml|phpstan\.neon)(\.dist)?$/.test(path))) {
      for (const [, version] of read(file).matchAll(/<config\s+name="testVersion"\s+value="([^"]*)"/g)) {
        expect(file, 'PHPCS testVersion', version, `${FLOOR}-`);
      }
      for (const [, version] of read(file).matchAll(/^[ \t]*phpVersion:[ \t]*([^\r\n#]*)/gm)) {
        expect(file, 'PHPStan phpVersion', version.trim(), phpStanVersion);
      }
    }
  });
});

test(`GitHub workflow PHP pins are ${RUNTIME}`, () => {
  checkDeclarations((expect) => {
    for (const file of files.filter((path) => /^\.github\/workflows\/[^/]+\.ya?ml$/.test(path))) {
      for (const [, pin] of read(file).matchAll(/^[ \t]*php-version:[ \t]*([^\r\n#]*)/gm)) {
        expect(file, 'php-version', pin.trim().replace(/^(['"])(.*)\1$/, '$2'), RUNTIME);
      }
    }
  });
});
