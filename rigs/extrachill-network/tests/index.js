// Node resolves the explicit `node --test …/tests/` argument to this entry point.
const test = require('node:test');

test('network recipe contract', () => import('./contract.test.mjs'));
test('Gardner persona contract', () => import('./gardner-persona-contract.test.mjs'));
test('deploy gate probe contract', () => import('./gate-probes.test.mjs'));
