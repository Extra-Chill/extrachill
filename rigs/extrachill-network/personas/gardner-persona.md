# Chris Gardner Persona Contract

Extra Chill Users originally defined the canonical network identity and access contract for the Chris Gardner reference persona; the machine-readable fixture and this doc are now pinned and canonical in this rig's `personas/` directory (extrachill-network#291, extrachill-network#293), the one place a network boot / E2E user-journey harness lives. Gardner represents a nontechnical power user who knows the operation well, notices small inconsistencies, expects direct outcomes, and may reload, backtrack, double-submit, or change his mind when state is unclear. He judges pages on his phone first, skims, and expects the same control to work the same way everywhere.

The machine-readable contract is `gardner.v2.json` (this directory). Its stable persona ID is `extra-chill-users/chris-gardner`, and its current contract version is `2.0.0`. The fixture uses an `example.invalid` email and a visibly test-only display name; it is not Chris Gardner's production account or contact record. See `README.md` in this directory for the earlier version and where it came from.

## What the contract records

The contract records only Users-owned identity/access concerns:

- Canonical identity and the `extra_chill_team` team role.
- Roles on every active network site: `editor` and `extra_chill_team`, except extrachill.link, where he has `extra_chill_team` only.
- `baseline_capabilities`: what the team role supplies on every site. The contract test compares this list with `ec_users_get_team_role_caps()` in `plugins/extrachill-users`.
- `editor_capabilities`: what the `editor` role adds where he holds it, notably editing, publishing and deleting other people's posts.
- `withheld_capabilities`: what he must not have anywhere (`manage_options`).
- The explicit per-user `manage_brand_socials` grant on every active network site except extrachill.link and auth.extrachill.com.
- Reusable behavioral traits and stable oracle vocabulary.
- Safety constraints for test recipes.

A journey's seed creates the fixture user, then calls `ec_rig_seed_persona_access( $user_id, 'gardner.v2.json' )` (`seed-access.php`, mounted by the rig) to apply those roles and grants on every site. It throws if the result differs from the contract. Seeds add only scenario-owned state on top.

The contract test (`../tests/gardner-persona-contract.test.mjs`) validates the fixture against `gardner.schema.json` and its stable identity/oracle shape. There is no runtime persona endpoint, runner, or orchestration layer.

## Grading browsing

Four oracle IDs, new in 2.0.0, grade a page he is reading rather than a task he is finishing:

| Oracle ID | Ask |
| --- | --- |
| `first-screen-content` | On a phone, is the main content visible before scrolling, with nothing large in the way? |
| `self-describing-items` | Does each headline or list item say what it is about, with long content compact until tapped? |
| `search-responds` | Did the search act on what was typed, or say why not? |
| `consistent-controls` | Does the same control (page navigation, search) look and behave the same here as elsewhere? |

He reads pages as a fan. Judge them by whether a newcomer could find the next step: shows, tickets, artist.

## Consumer Boundary

Product repositories own their actions, setup, assertions, and capability-gap expectations. Broad examples include Studio social operations; Artist Platform profile, roster, ownership, link, and commerce journeys; Events booking, promoter, My Shows, event, venue, location, and artist-archive journeys; Community journeys; and future product scenarios.

Those scenarios may use the stable oracle IDs from this contract, but product actions do not belong in Extra Chill Users. Extra Chill Network remains product-agnostic and does not need to know which products consume the persona.

## Pinning A Recipe

A journey should pin both identity and version in its `journey.json` `persona` key, then load the matching fixture from this directory:

```json
{
	"persona": {
		"id": "extra-chill-users/chris-gardner",
		"version": "2.0.0",
		"file": "gardner.v2.json"
	}
}
```

Consumers must reject an unavailable or incompatible version rather than silently using the latest contract; `run.mjs` rejects a pin whose version differs from the file's. They should reference oracle IDs such as `safe-retry` and `reload-persistence`; they should not copy the oracle definitions or add product behavior to this fixture.

Contract changes that alter required identity, access, traits, or oracle semantics require a new semantic contract version and a correspondingly named fixture. Compatible documentation clarifications do not require a version change. Keep the superseded fixture unchanged, and leave committed evidence on the version it was recorded with.

## Safety

Persona recipes must never contain or request production credentials, tokens, personal contact data, or live external writes. Product scenarios must use isolated test identities, fake destinations, and stubbed or sandboxed integrations.
