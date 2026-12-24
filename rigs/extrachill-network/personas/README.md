# Rig personas

Canonical, versioned persona contracts consumed by this rig's journeys. This
directory is their only home: `extrachill-users` defined the first version and
no longer keeps a copy (extrachill-network#291, extrachill-network#293).

| File | Persona | Status |
| --- | --- | --- |
| `gardner.v2.json` | `extra-chill-users/chris-gardner@2.0.0` | Current. Every journey that uses Gardner pins this version (extrachill#3007). |
| `gardner.v1.json` | `extra-chill-users/chris-gardner@1.0.0` | Frozen, from extrachill-users `627533b`. Kept so evidence recorded with 1.0.0 still resolves; no journey pins it. |
| `gardner.schema.json` | JSON Schema for the current contract version | |
| `gardner-persona.md` | Human-readable contract doc and versioning rules | |
| `seed-access.php` | `ec_rig_seed_persona_access()`, which gives a fixture user the access a contract declares | |

To change a contract, follow the versioning rules in `gardner-persona.md`: add
a new `gardner.v<major>.json`, then update the schema, the doc, this table, the
contract test (`../tests/gardner-persona-contract.test.mjs`) and every pinning
journey in the same commit. Leave `journeys/*/evidence/` alone. A journey whose
`journey.json` names a missing persona file, or a version that differs from the
file's, fails recipe validation loudly.

Single-scenario fixture users (e.g. the "returning subscriber" or the
live-registering "new creative" in the Gardner event-RSVP journey) are
**not** personas and do not belong here -- see the events journey README for
the reasoning.
