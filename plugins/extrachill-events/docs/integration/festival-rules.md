# Festival Rules

Extra Chill Events decides what a festival is for imported events. Data Machine
Events (DME) provides the extension points and stays free of festival knowledge.
The code is in `inc/core/data-machine-events/`.

## What the rules decide

| Decision | Extension point | Code |
| --- | --- | --- |
| An imported set or listing belongs to an existing festival event | `datamachine_duplicate_strategies` | `festival-duplicate-strategy.php` |
| "Festival @ Venue" names a festival and a venue | `data_machine_events_parse_venue_name` | `festivals.php` |
| An event may have several festivals | `data_machine_events_multi_valued_taxonomies` | `festivals.php` |
| The daily check removes or reports doubtful festival terms | `data_machine_events_term_checks` | `festival-term-check.php` |

`festival-names.php` holds the name comparison they share. One generic word, such
as "Jazz", is not evidence of a festival in a title or venue name.

## Import matching

The strategy has priority 1, ahead of DME's own strategy (5). A festival's sets
often share its ticket link, and matching on that link first would overwrite the
festival event with one set.

- A set (`festival_lineup`) only adds its terms to the festival event.
- A listing of the festival itself (`festival_listing`) is an ordinary update.
- An unclear venue, or more than one matching event, is no match.

## Ownership

`ExtraChill_Events_Festivals::take_over()` runs on `plugins_loaded`, when both
plugins have loaded in either order. It removes DME's `FestivalTermDefaults`
callbacks and registers the ones above. If the installed DME lacks an extension
point, its own rule stays in place. Without DME nothing is registered.

## Operator repair

`wp extrachill events repair-festival-terms` (extrachill-cli) lists the events
whose festival term came from an ordinary word. It calls the administrator-only
ability `extrachill/repair-festival-terms`, so every run needs `--user`:

```bash
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms --festival=123 --apply
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms --events=456 --restore
```

- The default is a dry run. `--apply` removes the term from `remove` rows only.
- `--restore` also undoes removals made by the daily check and by the former
  `wp data-machine-events repair-festival-terms`.
- A `--festival` or `--events` value without an ID is an error, so a typo never
  widens `--apply` to every event.

## Stored data

Post meta on events, in the same format DME used:

- `_datamachine_event_festival_repair`: removed festival terms, for undo.
- `_datamachine_event_festival_kept`: festival terms a person put back, which the
  check does not remove again.
