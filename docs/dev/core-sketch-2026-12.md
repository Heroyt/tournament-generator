# Sketch: core, adapters and saved state

Goes with `survey-2026-12.md` and `options-2026-12.md`. This was the basis for discussion. **What was decided is in `design-1.0.md`**, which counts wherever the two differ. It assumes option C of question 1: objects that never change.

## The boundary

**The core calculates, the application remembers.** The core gets plain data, returns plain data, and knows no database, clock, framework or output.

```mermaid
flowchart LR
    App[Application] --> Adapter[Framework adapter]
    Adapter --> Core[Core]
    App --> Core
    Adapter --> DB[(Database)]
    App --> UI[Screens, real start times]
```

The arrows show who knows whom. The core points to nobody.

| Task | Core | Adapter | Application |
|---|:---:|:---:|:---:|
| Create a schedule from formats and a seed | ✓ | | |
| Order games, with rest between them | ✓ | | |
| Record, correct and rank results | ✓ | | |
| Fill places in later groups | ✓ | | |
| Simulate, estimate the total time | ✓ | | |
| Turn the state into an array and back | ✓ | | |
| Store that array or map it to tables | | ✓ | |
| Two people saving at the same time | | ✓ | |
| Service registration, configuration, commands | | ✓ | |
| Events such as "group finished" | | ✓ | |
| Names, logos, players of a team | | | ✓ |
| Real start times and delays | | | ✓ |
| Screens, printing, translations | | | ✓ |
| Permissions, undo, syncing with other systems | | | ✓ |

### Tests for the boundary

Something belongs in the core only if all of these are true:

1. It's the same for every sport and every framework.
2. The same input always gives the same output.
3. It works without knowing a team's name. The core sees ids only.

If only one framework needs it, it goes into that adapter.

## Modules of the core

| Module | Question it answers | Main types |
|---|---|---|
| Plan | What is played? | `Plan`, `Place`, formats such as `RoundRobin`, `GamesPerTeam`, `SingleElimination` |
| Schedule | Who plays whom, in which order? | `Schedule`, `Game` |
| Results | What happened? | `Result`, `Adjustment` |
| Ranking | Who is where? | `Ranking`, `Standings` |
| Tournament | What is the state now? | `Tournament`, `TournamentState` |

Everything goes through `Tournament`. A format can also be used alone, when somebody only needs a schedule:

```php
$games = new RoundRobin()->schedule(['red', 'blue', 'green', 'gold'], seed: 7)->games;
```

An application adds its own format through one interface:

```php
interface Format
{
    /** @param list<Place|int|string> $entrants */
    public function schedule(array $entrants, int $seed) : Schedule;
}
```

PHP has its own seedable generator (`Random\Randomizer`), so a seed needs no dependency.

## Saved state

### What is saved

The rule: **save decisions and facts, calculate the rest.**

| Saved | Why |
|---|---|
| Version of the format | Old states can be converted later |
| Plan, seed, ranking rules and points | They're the rules the tournament started with |
| All games with their ids, places and order | A newer library version might draw differently from the same seed |
| Results, with the position if it was given | The facts |
| Manual changes: points, places, replaced or withdrawn teams | Decisions of people, which can't be calculated |
| Closed groups and who advanced | So that a late correction doesn't silently change a later group |

| Never saved | Calculated from |
|---|---|
| Tables, points and wins | Results, points and manual changes |
| Winner of a game | Its result |
| Whether a game or group is finished | Its results |
| Team names | The application has them |

Today the library keeps several of the calculated values as well, and they drift apart.

### What it looks like

Three teams play each other, the best two play a final. The first game is finished:

```json
{
  "version": 1,
  "seed": 2027,
  "ranking": ["points", "score", "headToHead"],
  "points": { "win": 3, "draw": 1, "loss": 0 },
  "groups": [
    {
      "id": "A",
      "format": { "type": "round-robin", "size": 2 },
      "entrants": ["red", 22, "green"],
      "closed": null
    },
    {
      "id": "final",
      "format": { "type": "round-robin", "size": 2 },
      "entrants": [{ "group": "A", "rank": 1 }, { "group": "A", "rank": 2 }],
      "closed": null
    }
  ],
  "games": [
    { "id": "A-1", "group": "A", "entrants": [0, 1] },
    { "id": "A-2", "group": "A", "entrants": [1, 2] },
    { "id": "A-3", "group": "A", "entrants": [2, 0] },
    { "id": "final-1", "group": "final", "entrants": [0, 1] }
  ],
  "results": {
    "A-1": [{ "position": 1, "score": 418 }, { "position": 2, "score": 365 }]
  },
  "changes": []
}
```

- Games refer to **places in the group** (0, 1, 2), not to teams. A replaced team changes one entry, and a final has stable places before its teams are known.
- Results are lists in the same order as the game's places. That also avoids array keys, so an id like `"22"` can't turn into a number (H2). The ids `22` and `"22"` stay as the caller gave them.
- `closed` holds the final order of a group once somebody has confirmed it.
- `changes` is a list in order of time, for example a replaced team:

```json
{ "type": "replace", "group": "A", "place": 2, "by": "gold", "results": "keep" }
```

### Continuing a tournament

```php
// Save: one value, the application chooses where
$json = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);

// Continue, perhaps days later and with a newer library version
$tournament = Tournament::fromState(TournamentState::fromArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR)));

foreach ($tournament->openGames() as $game) {
    echo $game->id, ': ', implode(' – ', $game->entrants), PHP_EOL;
}
```

Loading takes three steps:

1. Convert older versions of the format to the current one.
2. Check everything before building any object: known format types, existing places, no duplicate ids. Format types come from a fixed list, never from a class name in the file (H7).
3. Build the tournament. Tables and open games are calculated.

An application with its own tables doesn't need the JSON. It can fill `TournamentState` from its rows:

```php
$state = new TournamentState(
    plan: $plan,
    seed: $row->seed,
    games: array_map(static fn (GameRow $game) : Game => new Game($game->id, $game->group, $game->places), $rows),
    results: $results,
);
```

### Tests this makes possible

- Save and load at every point of a tournament gives an equal state.
- Playing a tournament in one go and playing it with a save and load after every game gives the same tables.
- A stored example of every format version stays loadable.

## What an adapter contains

Small on purpose. For Laravel, for example:

```php
interface TournamentStore
{
    public function load(string $id) : Tournament;

    /** @throws ConcurrentChange when somebody else saved in the meantime */
    public function save(string $id, Tournament $tournament, int $expectedRevision) : int;
}
```

| Framework | Adapter offers |
|---|---|
| Laravel | A store with migration, a cast for models, configuration, events |
| The owner's own framework | A store on its database layer, service registration |
| Symfony | A bundle with services and a store on Doctrine |

`TournamentStore` doesn't belong in the core as long as only one adapter exists. Start with one real adapter, and move shared parts only when the second one needs them.

## How this prevents today's bugs

| Bug | Why it can't happen this way |
|---|---|
| H1, H9, M6, M16 | Points aren't added up along the way. The table is calculated from the current results |
| H2 | Results refer to places, not to array keys made from ids |
| H3 | A simulation returns a new tournament |
| H4 | The second final is its own group with its own places, and it's played only when needed |
| H5 | One state class for saving and loading, tested in both directions |
| H6 | Game ids belong to the group and never change |
| M4 | One ranking decides the table and who advances |
| M9 | A place stays open until every group it depends on is finished |

M2, M3, M10 and M18 are mistakes in the formats themselves. They need better formats and tests for many team counts, whatever the structure is.

## Still open

- Whether a group is closed by itself after its last game or must be confirmed.
- What happens to results of a team that drops out: keep, delete, or count as lost.
- How the ranking treats a manual change of points: as a normal result or marked in the table.
- Whether several tournaments need a shared schedule, for example two age groups on one court. Today's `Category` hints at it, but the consuming application doesn't use it.
