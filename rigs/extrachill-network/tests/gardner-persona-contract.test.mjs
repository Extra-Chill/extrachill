/**
 * Contract validation for the canonical Gardner test persona, now pinned
 * (and canonical) in this rig's own personas/ directory
 * (extrachill-network#293). Ported from extrachill-users
 * tests/js/gardner-persona.test.js, which used Jest + Ajv; neither is a
 * dependency of this repo, so this is a plain node:test file with a small
 * self-contained validator for the subset of JSON Schema draft-07
 * gardner.schema.json actually uses (type, const, required, properties,
 * additionalProperties, pattern, minItems, uniqueItems, items, enum,
 * minLength) -- adding Ajv as a new dependency of a repo with no existing
 * package.json/node_modules would be a bigger footprint than this schema
 * warrants.
 */
import { strict as assert } from 'node:assert';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { assertPersonaPin, buildRecipe, setReleaseLookup } from '../run.mjs';

// Pin a fixed release: building a recipe must not call the live GitHub API.
setReleaseLookup(async (_repo, prefix) => `${prefix}9.9.9`);

const root = path.dirname(fileURLToPath(import.meta.url));
const VERSION = '2.0.0';
const FILE = 'gardner.v2.json';
const personaPath = path.join(root, '../personas', FILE);
const schemaPath = path.join(root, '../personas/gardner.schema.json');
const personaSource = readFileSync(personaPath, 'utf8');
const persona = JSON.parse(personaSource);
const schema = JSON.parse(readFileSync(schemaPath, 'utf8'));

/**
 * Validate a value against the small subset of JSON Schema draft-07 this
 * repo's persona schema actually uses. Throws with a descriptive message
 * (not a boolean) on the first violation, which is enough for one fixed,
 * hand-authored contract file.
 */
function validateAgainstSchema(value, node, at = '$') {
  if (node.const !== undefined) {
    assert.deepEqual(value, node.const, `${at} must equal ${JSON.stringify(node.const)}, got ${JSON.stringify(value)}`);
    return;
  }
  if (node.enum !== undefined) {
    assert.ok(node.enum.includes(value), `${at} must be one of ${JSON.stringify(node.enum)}, got ${JSON.stringify(value)}`);
    return;
  }
  if (node.type === 'object') {
    assert.equal(typeof value, 'object');
    assert.ok(value !== null && !Array.isArray(value), `${at} must be an object`);
    for (const key of node.required ?? []) {
      assert.ok(Object.hasOwn(value, key), `${at} is missing required property "${key}"`);
    }
    if (node.additionalProperties === false) {
      const allowed = new Set(Object.keys(node.properties ?? {}));
      for (const key of Object.keys(value)) {
        assert.ok(allowed.has(key), `${at} has unexpected property "${key}"`);
      }
    }
    for (const [key, propertySchema] of Object.entries(node.properties ?? {})) {
      if (Object.hasOwn(value, key)) {
        validateAgainstSchema(value[key], propertySchema, `${at}.${key}`);
      }
    }
    return;
  }
  if (node.type === 'array') {
    assert.ok(Array.isArray(value), `${at} must be an array`);
    if (node.minItems !== undefined) {
      assert.ok(value.length >= node.minItems, `${at} must have at least ${node.minItems} items, got ${value.length}`);
    }
    if (node.uniqueItems) {
      const seen = new Set(value.map((entry) => JSON.stringify(entry)));
      assert.equal(seen.size, value.length, `${at} must not contain duplicate items`);
    }
    if (node.items) {
      value.forEach((entry, index) => validateAgainstSchema(entry, node.items, `${at}[${index}]`));
    }
    return;
  }
  if (node.type === 'string') {
    assert.equal(typeof value, 'string', `${at} must be a string`);
    if (node.pattern) {
      assert.ok(new RegExp(node.pattern).test(value), `${at} must match /${node.pattern}/, got ${JSON.stringify(value)}`);
    }
    if (node.minLength !== undefined) {
      assert.ok(value.length >= node.minLength, `${at} must be at least ${node.minLength} characters`);
    }
  }
}

validateAgainstSchema(persona, schema);
console.log('gardner persona matches its versioned schema');

assert.equal(persona.persona_id, 'extra-chill-users/chris-gardner');
assert.equal(persona.contract_version, VERSION);
assert.equal(persona.reference_persona.name, 'Chris Gardner');
assert.deepEqual(persona.fixture_identity, {
  username: 'gardner_persona_fixture',
  display_name: 'Chris Gardner (Test Persona)',
  email: 'gardner-persona@example.invalid',
  non_production: true,
});
const access = persona.network_access;
assert.equal(access.team_role, 'extra_chill_team');
assert.deepEqual(access.site_membership, {
  scope: 'every-active-network-site',
  roles: ['editor', 'extra_chill_team'],
  exceptions: [{ site: 'extrachill.link', roles: ['extra_chill_team'] }],
});
assert.deepEqual(access.editor_capabilities, ['edit_others_posts', 'publish_posts', 'delete_others_posts', 'manage_categories']);
assert.deepEqual(access.withheld_capabilities, ['manage_options']);
assert.deepEqual(access.explicit_user_grants, [{
  capability: 'manage_brand_socials',
  scope: 'every-active-network-site',
  except_sites: ['extrachill.link', 'auth.extrachill.com'],
}]);

// A misspelled exception would silently seed the default access instead.
const topology = JSON.parse(readFileSync(path.join(root, '../network-topology.json'), 'utf8'));
const domains = topology.sites.map((site) => site.domain);
for (const site of [
  ...access.site_membership.exceptions.map((exception) => exception.site),
  ...access.explicit_user_grants.flatMap((grant) => grant.except_sites),
]) {
  assert.ok(domains.includes(site), `${site} must be a site in network-topology.json`);
}

// The team role is the source of the baseline. access_roadie stayed in 1.0.0
// after the role dropped it because nothing compared the two.
const roleSource = readFileSync(path.join(root, '../../../plugins/extrachill-users/inc/team-members/role.php'), 'utf8');
const roleBody = roleSource.match(/function ec_users_get_team_role_caps\(\) \{([\s\S]*?)\n\}/)?.[1] ?? '';
const roleCapabilities = [...roleBody.matchAll(/^\s*'([a-z_]+)'\s*=> true,/gm)].map((match) => match[1]);
assert.deepEqual([...access.baseline_capabilities].sort(), roleCapabilities.sort(), 'baseline_capabilities must equal what ec_users_get_team_role_caps() grants');
console.log('gardner persona keeps its stable identity and Users-owned access contract');

const oracleIds = persona.oracles.map((oracle) => oracle.id);
assert.equal(new Set(oracleIds).size, oracleIds.length, 'oracle IDs must be unique');
assert.deepEqual(oracleIds, [
  'task-completion',
  'obvious-state',
  'reload-persistence',
  'safe-retry',
  'duplicate-prevention',
  'attribution',
  'actionable-errors',
  'jargon-avoidance',
  'server-authorization',
  'first-screen-content',
  'self-describing-items',
  'search-responds',
  'consistent-controls',
]);
const previous = JSON.parse(readFileSync(path.join(root, '../personas/gardner.v1.json'), 'utf8'));
assert.equal(previous.contract_version, '1.0.0', 'gardner.v1.json stays frozen for the evidence recorded with it');
assert.deepEqual(persona.oracles.slice(0, previous.oracles.length), previous.oracles, 'existing oracle IDs keep their meaning');
assert.deepEqual(persona.behavioral_traits, [...previous.behavioral_traits, 'phone-first', 'skims', 'expects-consistency']);
console.log('gardner persona publishes each stable cross-product oracle exactly once');

assert.ok(persona.fixture_identity.email.endsWith('@example.invalid'));
assert.deepEqual(persona.safety, {
  production_credentials: false,
  tokens: false,
  personal_contact_data: false,
  live_external_writes: false,
});
assert.ok(!/(?:api[_-]?key|password|secret)/i.test(personaSource), 'persona fixture must not mention api keys, passwords, or secrets');
assert.ok(
  !/(?:https?:\/\/|\+?1?[ .-]?\(?\d{3}\)?[ .-]?\d{3}[ .-]?\d{4})/.test(personaSource),
  'persona fixture must not contain a URL or a phone-number-shaped string',
);
console.log('gardner persona contains no live identity material or permitted external side effects');

// Every consumer agrees on the version. Committed evidence is not a consumer:
// it keeps the version it was recorded with.
const journeysRoot = path.join(root, '../journeys');
const pinned = [];
for (const id of readdirSync(journeysRoot)) {
  const journeyPath = path.join(journeysRoot, id, 'journey.json');
  if (!existsSync(journeyPath)) continue;
  const journey = JSON.parse(readFileSync(journeyPath, 'utf8'));
  if (journey.persona?.id === persona.persona_id) {
    pinned.push(id);
    assert.deepEqual(journey.persona, { id: persona.persona_id, version: VERSION, file: FILE }, `${id} must pin the current contract`);
  }
  for (const name of readdirSync(path.join(journeysRoot, id)).filter((file) => /\.(?:php|py|md)$/.test(file))) {
    const source = readFileSync(path.join(journeysRoot, id, name), 'utf8');
    for (const [reference, version] of source.matchAll(/chris-gardner@(\d+\.\d+\.\d+)/g)) {
      assert.equal(version, VERSION, `${id}/${name} refers to ${reference}`);
    }
    for (const [reference] of source.matchAll(/gardner\.v\d+\.json/g)) {
      assert.equal(reference, FILE, `${id}/${name} refers to ${reference}`);
    }
    // Any seed that creates Gardner takes his access from the contract.
    if (name === 'seed.php' && source.includes(persona.fixture_identity.username)) {
      assert.match(source, /ec_rig_seed_persona_access\( [^,]+, 'gardner\.v2\.json' \);/, `${id} must seed Gardner's access from the contract`);
    }
  }
}
assert.ok(pinned.length > 0, 'at least one journey pins Gardner');
const contractDoc = readFileSync(path.join(root, '../personas/gardner-persona.md'), 'utf8');
assert.ok(contractDoc.includes(`current contract version is \`${VERSION}\``) && contractDoc.includes(`"version": "${VERSION}"`));
assert.ok(readFileSync(path.join(root, '../personas/README.md'), 'utf8').includes(`| \`${FILE}\` | \`${persona.persona_id}@${VERSION}\` |`));
console.log('every Gardner consumer agrees on the contract version');

const pin = { id: 'example', persona: { id: persona.persona_id, version: VERSION, file: FILE } };
assertPersonaPin(pin, persona);
assert.throws(() => assertPersonaPin(pin, previous), /pins persona .*@2\.0\.0', but personas\/gardner\.v2\.json is .*@1\.0\.0'/);
const recipe = await buildRecipe({ extrachill_journeys: pinned }, path.join(root, '..'));
const mounts = recipe.inputs.mounts.filter((mount) => mount.metadata?.kind === 'journey-persona');
assert.deepEqual(mounts.map((mount) => mount.target), [
  '/wordpress/wp-content/mu-plugins/rig-persona-seed-access.php',
  `/wordpress/wp-content/mu-plugins/rig-persona-${FILE}`,
], 'the contract and its seeding function mount once for all journeys that pin it');
console.log('journeys that pin Gardner boot with his contract mounted');

console.log('gardner persona contract ok');
