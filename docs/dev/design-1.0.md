# Design of 1.0

Decided from 29 to 31 December 2026. The words are defined in `GLOSSARY.md`, the reasons for the larger decisions are in `docs/adr/`. Where `options-2026-12.md` or `core-sketch-2026-12.md` differ, this page counts.

## How it looks

A sketch, names can still change:

```php
$a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
$b = new Group('B', ['gray', 'pink', 'cyan', 'lime'], new RoundRobin());
$final = new Group('final', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());

$plan = new Plan(new Round($a, $b), new Round($final));

$tournament = Tournament::start($plan, seed: 2027);
$tournament = $tournament->record($gameId, new Result(
    new SingleResult('red', score: 5),
    new SingleResult('blue', score: 3),
));
$tournament->table($a);
$tournament = $tournament->finishRound();
```

## Structure

- Tournament → category → round → group → game. Categories are optional.
- Rounds are strict steps. Categories run one after another by default, or in parallel if the tournament says so. A category that takes entrants from another one always waits for it.
- With parallel categories, the application says which round it finishes.
- Categories, rounds, groups and entrants have ids and no names.
- An entrant is an object of the application with an id, or a plain id. Games, tables and results always give entrants back as objects, the application's own where it passed them.
- An entrant can't move from one tournament to another. The application starts the next one with the table of the first.

## Rules are strategy objects

Pairings, progression rules, ranking rules, conditions of groups and the order of games are all objects behind small interfaces. The application can write its own.

A progression rule stands in the entrant list of the group that receives the entrants. It refers to its source as a group object, not as an id. So a group exists before another one can take entrants from it, and a circle is impossible. The plan finds the source by its id, so a rule can hold another object of the group, as after the plan of a running tournament was changed.

```php
interface ProgressionRule
{
    /** The groups it needs, all of one round */
    public function sources() : array;

    /** How many will move, or null if that depends on the results */
    public function count() : ?int;

    /** Where the $number-th of those who move will come from, for the open spot in the games */
    public function openSpot(int $number) : OpenSpot;

    /** Who moves, in order */
    public function select(Tables $tables) : array;
}
```

- Built-in rules: by rank, by condition (everyone with 2 wins), the rest, and the best across several groups.
- "The rest" is everyone from the named groups whom no other rule has taken.
- An entrant can move on into several groups, but not into two of the same round. The plan is refused if that's clear at the start, otherwise finishing the round is.
- Any group can have a condition. If it isn't met, the group is skipped and doesn't count as unfinished.

## Games

- Games have 2 or more entrants.
- They're created as early as possible. If the number of entrants is fixed, they exist from the start with open spots. Otherwise they're created once the entrants are known, and the plan shows the group as open.
- Ids are made from the group's id and a number, for example `A-3`. They never change and are never used again.
- The order is one list. Groups take turns, and inside a group everyone gets as much rest as possible. Nobody plays three games in a row if that can be avoided.
- The total time and the start of every game are small calculations from minutes per game and breaks. One more says how many games each fit into a given time. The core knows no courts and no clock.

## Seeding and chance

- The order of the entrants is the seeding, strongest first. Nothing is shuffled unless asked for. A helper splits entrants fairly into groups.
- The seed is optional. Without one, the core picks it and saves it.

## Pairings and presets

- **Everyone against everyone**, also several times. With 3 per game, every possible group of three plays.
- **Everyone plays N games.** If it doesn't work out, some entrants drawn with the seed play one game fewer, and the schedule says who. A strict option refuses instead. It's always refused if somebody would play no game at all.
- **Single elimination**, with an optional game for third place. **Double elimination**, with a second final under a condition. A bye means that the entrant joins in the second round, and the best seeds get them.
- **2 rounds to groups**, for any number of entrants from 4. With an odd number, one has a bye in each of the two rounds, which counts as a win without a score. The best seed gets the first one, and nobody gets two.
- **Swiss system**: one round after another with one group each. A pair never repeats as long as that's possible. By default there are just enough rounds for a single unbeaten entrant. A bye counts as a win without a score, and nobody gets a second one while others had none.

## Results and tables

- A result has one object per entrant, with a score, a position, or both.
- Positions decide a game. They're given directly or worked out from the scores, highest first unless the group says lowest first. Equal scores share a position.
- Scores and points are whole numbers.
- Default points: 3 and 0 for two entrants with 1 for a draw, 3, 2, 0 for three, 3, 2, 1, 0 for four. Above that they have to be given. They can be changed per group.
- From three entrants up, a shared position earns the average of the positions it fills, rounded up. A shared first place in a game of three gives 3, 3, 0. A group can be set to give everybody the points of the shared position instead.
- The default ranking is points, then score. If entrants in a table have played different numbers of games, both count per game.
- A table over several groups is calculated on request. A ranking rule "whoever got further" replaces the points for progressing.
- A later group always starts at zero. Earlier results aren't taken over in 1.0.

## While it runs

- Finishing a round is one explicit call.
- It's refused if a tie decides who moves on or into which group. The application then sets the order by hand, adds a deciding game, or uses a ranking rule that draws by lot.
- If a tie only affects the order of entrants who all move on, the seeding counts, and the result names the tie.
- A correction in a finished round reports its effect, and the application decides. As long as nothing later has been played, the round can also be reopened.
- A withdrawal counts the open games as lost by default. The application can also delete all games of the entrant or leave the open ones unplayed.
- A replacement takes over the results by default, or starts at zero.
- Rounds that haven't started can be changed freely. In a running round, results can be corrected, entrants replaced or withdrawn, and points added or taken with a reason. Games can be added, moved and cancelled, a late entrant can join, and a round can be finished although games are open if the organiser says so. The points of a single game can't be overwritten: points added or taken with a reason do the same and stay visible.
- Everything that was decided or changed by hand can be read back in order of time.
- A simulation plays the rest with random results from a seed and returns a new tournament. Who wins how often can be a strategy object.

## Saving

- The state is plain data with a version number. The application stores it as JSON or in its own tables.
- Entrants are saved as ids only. The application passes its objects when loading, either none or all of them. If one is missing, loading is refused.
- Every 1.x version loads the states of all earlier ones. An older version can't load a newer state.
- Rules are saved with a type name and never with a class name.
- 1.0 doesn't read exports of 0.x. The upgrade guide shows how to finish running tournaments on 0.6 and how to move a setup over.

## Way to 1.0

1. **alpha 1:** plan, categories, rounds, groups, "everyone against everyone", "everyone plays N games", results, tables, progressions, saving and loading.
2. **alpha 2:** the day of the event: cancelled, added and moved games, reopened rounds, late entrants, withdrawals, replacements, corrections, changes while running, timeline.
3. **alpha 3:** single and double elimination, "2 rounds to groups", conditions for groups, Swiss system, simulation.
4. **beta:** guide, upgrade guide, examples. Then 1.0.0.

The work happens on the branch `1.x`; `master` stays at 0.6 until the beta. Package name and namespace stay the same. PHPStan runs at the highest level without exceptions, tests run on PHP 8.4 to 8.6, and the bug proofs become normal tests where they still apply.
