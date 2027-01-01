# Tournament Generator

A PHP library that plans a tournament, schedules its games and works out tables and who moves on. It only calculates: your application stores the data and shows it.

> [!WARNING]
> **1.0 is an alpha.** Names of classes and methods can still change before 1.0.0. A tournament saved by an alpha stays loadable, see [Saved states](#saved-states).
>
> It doesn't run code written for 0.x. Until 1.0.0, use version 0.6 for real events. Its code and readme are on the branch [`master`](https://github.com/Heroyt/tournament-generator/tree/master).

## Installation

```shell
composer require heroyt/tournament-generator:^1.0@alpha
```

You need PHP 8.4 or newer and nothing else. `@alpha` allows the pre-release. A plain `composer require heroyt/tournament-generator` still installs 0.6.

## A tournament

Two groups of three, everyone against everyone, and the two winners meet in a final:

```php
<?php

require 'vendor/autoload.php';

use TournamentGenerator\{Group, Plan, Result, Round, SingleResult, Tournament};
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Progression\Best;

$a = new Group('A', ['Lions', 'Hawks', 'Foxes'], new RoundRobin());
$b = new Group('B', ['Bears', 'Wolves', 'Otters'], new RoundRobin());
$final = new Group('final', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
$tournament = Tournament::start(new Plan(new Round($a, $b), new Round($final)), seed: 2027);

// A tournament never changes: record(), finishRound() and every other change return a new one
$scores = [[3, 1], [0, 2], [2, 4], [1, 0], [4, 1], [2, 3]];
foreach ($tournament->playableGames() as $i => $game) {
    [$home, $away] = $game->entrants;
    $result = new Result(new SingleResult($home, score: $scores[$i][0]), new SingleResult($away, score: $scores[$i][1]));
    $tournament = $tournament->record($game, $result);
}
foreach ($tournament->table($a)->rows as $row) {
    echo "{$row->rank}. {$row->entrant->id()}: {$row->points} points, score {$row->score}\n";
}
$tournament = $tournament->finishRound();

// The state is a plain array, store it any way you like
$json = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
$tournament = Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

[$game] = $tournament->playableGames();
[$first, $second] = $game->entrants;
$tournament = $tournament->record($game, new Result(new SingleResult($first, score: 1), new SingleResult($second, score: 2)));
echo "Winner: {$tournament->table($final)->rows[0]->entrant->id()}\n";
```

It prints:

```text
1. Lions: 6 points, score 7
2. Foxes: 3 points, score 5
3. Hawks: 0 points, score 3
Winner: Wolves
```

The snippets below continue this example: add them to the end of the same file.

## Your own objects as entrants

A team or a player can be any object of yours that implements `Entrant`. The library only looks at `id()` and gives you your own objects back:

```php
use TournamentGenerator\Entrant;

final class Team implements Entrant
{
    public function __construct(private int $id, public string $name) {}

    public function id() : int {
        return $this->id;
    }
}

$teams = [new Team(1, 'Red Foxes'), new Team(2, 'Blue Bears'), new Team(3, 'Green Owls')];
$league = Tournament::start(new Plan(new Round(new Group('league', $teams, new RoundRobin()))), seed: 1);

// Positions instead of scores, if that's all a game has
[$game] = $league->playableGames();
[$home, $away] = $game->entrants;
$league = $league->record($game, new Result(new SingleResult($home, position: 1), new SingleResult($away, position: 2)));
echo $league->table('league')->rows[0]->entrant->name, " lead\n";
```

```text
Red Foxes lead
```

## Everyone plays N games

For an evening on which everyone should get the same number of games, not a game against everyone. If that doesn't work out, some entrants drawn by chance, one or several, play one game fewer:

```php
use TournamentGenerator\Pairing\GamesPerEntrant;

$group = new Group('evening', range(1, 7), new GamesPerEntrant(3));
$evening = Tournament::start(new Plan(new Round($group)), seed: 2027);
[$fewer] = $evening->playingFewer($group);
echo count($evening->games()), " games, one game fewer for entrant {$fewer->id()}\n";
```

```text
10 games, one game fewer for entrant 7
```

`new GamesPerEntrant(3, entrantsPerGame: 4)` puts four in one game, `strict: true` refuses a group in which it doesn't work out. `RoundRobin` takes `passes` and `entrantsPerGame` too.

## Progression rules

A rule stands in the entrant list of the group that receives the entrants:

```php
use TournamentGenerator\Progression\{BestAcross, Column, Matching, Rest};

// Both winners and the better of the two second-placed
$gold = new Group('gold', [new Best(1, from: $a), new Best(1, from: $b), new BestAcross(1, rank: 2, from: [$a, $b])], new RoundRobin());
// Everyone whom no other rule takes
$silver = new Group('silver', [new Rest($a, $b)], new RoundRobin());
$split = Tournament::start(new Plan(new Round($a, $b), new Round($gold, $silver)), seed: 1);
echo count($split->games($gold)), ' games in gold, ', count($split->games($silver)), " in silver\n";

// Everyone with two wins, however many that turns out to be
$unbeaten = new Group('unbeaten', [Matching::all($a, Column::Wins->is(2)), Matching::all($b, Column::Wins->is(2))], new RoundRobin());
$other = new Plan(new Round($a, $b), new Round($unbeaten));
```

```text
3 games in gold, 3 in silver
```

`Best::rank(2, from: $a)` takes only the second one, `Best::ranks(3, 4, from: $a)` the third and the fourth. Conditions can compare the rank too: level entrants share one, so such a condition takes or leaves them together.

## Ranking rules

By default a table is ordered by points and then by score, both per game. The rules can be chosen for the whole plan or for one group, and they apply one after another:

```php
use TournamentGenerator\Points;
use TournamentGenerator\Ranking\{DirectEncounter, TotalPoints, TotalScore};

// A race: 2 points for a win, the lowest score wins, the direct encounter decides between equal points
$race = new Group('race', ['ann', 'bob', 'cid'], new RoundRobin(), new Points(win: 2, draw: 1), lowestScoreWins: true, rankingRules: [new TotalPoints(), new DirectEncounter()]);

// For all groups of the plan that have none of their own
$plan = new Plan(new Round($race))->withRankingRules(new TotalPoints(), new TotalScore());
```

There are also `PointsPerGame`, `ScorePerGame`, `Wins`, `DrawingByLot` and `GotFurther`. `$tournament->tableOver()` gives one table over several groups, for example the final ranking of everyone.

## Ties

A round can't be finished while a tie decides who moves on:

```php
use TournamentGenerator\Exception\CannotFinishRoundException;

$t = new Group('T', ['ann', 'bob', 'cid'], new RoundRobin());
$playoff = new Group('playoff', [new Best(2, from: $t)], new RoundRobin());
$tied = Tournament::start(new Plan(new Round($t), new Round($playoff)), seed: 1);
foreach ($tied->playableGames() as $game) {
    [$home, $away] = $game->entrants;
    $tied = $tied->record($game, new Result(new SingleResult($home, score: 1), new SingleResult($away, score: 1)));
}

try {
    $tied = $tied->finishRound();
} catch (CannotFinishRoundException $e) {
    echo $e->getMessage(), "\n";
}
$tied = $tied->orderByHand($t, ['cid', 'ann', 'bob'], reason: 'drawn at the desk')->finishRound();
```

```text
Round 1 can't be finished: 'ann' and 'bob' and 'cid' are level in group 'T', and that decides who moves on or into which group. Set their order with orderByHand(), or add a deciding game with addDecidingGame().
```

Instead of an order by hand, add a deciding game with `addDecidingGame()`, or end the ranking rules with `DrawingByLot`.

## Categories

Parts of one event with their own rounds. They're played one after another, or at the same time:

```php
use TournamentGenerator\Category;

$juniors = new Category('juniors', new Round(new Group('J', ['red', 'blue', 'gold'], new RoundRobin())));
$seniors = new Category('seniors', new Round(new Group('S', ['green', 'gray', 'pink'], new RoundRobin())));
$day = Tournament::start(new Plan($juniors, $seniors)->withParallelCategories(), seed: 1);
echo count($day->playableGames($seniors)), " games of the seniors can be played now\n";
```

```text
3 games of the seniors can be played now
```

A category can take entrants from another one with a progression rule.

## Your own rules

Pairings, progression rules, ranking rules and the order of games are small interfaces that you can implement. For example, fewer lost games rank higher:

```php
use TournamentGenerator\Ranking\LevelEntrants;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

final class FewestLosses implements RankingRule
{
    // Saved states keep this name, so never change it
    public static function type() : string {
        return 'fewest-losses';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        return static fn (TableRow $x, TableRow $y) : int => $x->losses <=> $y->losses;
    }
}
```

## Saving with your objects and rules

Entrants are saved as their ids and rules as their type names, so pass your objects and your rule classes when you load:

```php
$club = Tournament::start(new Plan(new Round(new Group('club', $teams, new RoundRobin(), rankingRules: [new FewestLosses(), new TotalPoints()]))), seed: 7);
[$game] = $club->playableGames();
[$home, $away] = $game->entrants;
$club = $club->record($game, new Result(new SingleResult($home, score: 1), new SingleResult($away, score: 4)));
$json = json_encode($club->toState(), JSON_THROW_ON_ERROR);

$club = Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR), rules: [FewestLosses::class], entrants: $teams);
echo $club->table('club')->rows[0]->entrant->name, " lead\n";
```

```text
Green Owls lead
```

## Saved states

`toState()` gives everything there is to a tournament as a plain array. What you can rely on:

- Every 1.x version loads the states of all earlier 1.x versions, also of the alphas, with the same games, results and tables. With the same seed, `DrawingByLot` draws the same order in all of them.
- An older version can't load the state of a newer one. It refuses it with an `InvalidStateException`.
- The array belongs to the library. Editing it by hand isn't supported: read and change a tournament through its methods. A damaged state is refused with the path of the wrong value.

## The day of the event

Somebody comes late, somebody leaves, the power fails, a result was written down wrong. The organiser changes the running tournament, and games, tables and who moves on follow. `record()` and every other method that changes something **returns a new tournament** and leaves the one you called it on as it was: keep what it returns, and save that. A change that can't be made throws a `TournamentException` and changes nothing.

### Open, playable and played games

`openGames()` still have to be played, `playableGames()` are those of them that can be played now, `playedGames()` have a result. Games of later rounds have open spots until the entrants are known:

```php
use TournamentGenerator\OpenSpot;

// The two groups and the final of the first example, on the evening itself
$night = Tournament::start(new Plan(new Round($a, $b), new Round($final)), seed: 2027);
echo count($night->openGames()), ' open, ', count($night->playableGames()), ' to play now, ', count($night->playedGames()), " played\n";

$label = static function (Entrant|OpenSpot $one) : string {
    if ($one instanceof Entrant) {
        return (string) $one->id();
    }
    $rank = null === $one->rank ? '' : ([1 => '1st', 2 => '2nd', 3 => '3rd'][$one->rank] ?? "{$one->rank}th") . ' of ';

    return $rank . 'group ' . implode(' or ', array_map(static fn (Group $from) : int|string => $from->id, $one->from));
};
[$last] = $night->games($final);
echo implode(' - ', array_map($label, $last->entrants)), "\n";
```

```text
7 open, 6 to play now, 0 played
1st of group A - 1st of group B
```

### Late, gone, replaced, cancelled

```php
use TournamentGenerator\Withdrawal;

// Joins group A and gets a game against everyone there. removeLateEntrant() undoes it
$night = $night->addLateEntrant('A', 'Lynxes');
// Leaves for good: the open games are lost, or see Withdrawal. restoreEntrant() undoes it
$night = $night->withdraw('Otters', Withdrawal::OpenGamesLost);
// Somebody else takes over the spot, the games and the results, or starts at zero, see Replacement
$night = $night->replace('Hawks', 'Eagles');

[$first, $second] = $night->playableGames();
// A cancelled game counts for nobody, restoreGame() brings it back
$night = $night->cancelGame($first, 'The power failed.')->restoreGame($first);
// A game moves forward, addGame() adds one that counts
$night = $night->moveGame($second, before: $first)->addGame('A', ['Lions', 'Foxes']);
// Points added or taken, with the reason. removeAdjustment() takes them back
$night = $night->adjustPoints('A', 'Lions', -1, 'Started late.');
echo count($night->playableGames()), " to play now\n";
```

```text
8 to play now
```

### Changing what's ahead

Groups, rules, settings and whole rounds that haven't started can be changed. Make the new plan from `$night->plan`: `withGroup()` changes a group, `Group::with()` one setting of it, `withRounds()` adds and removes rounds.

```php
// There's time after all: the final is played twice
$final2 = $night->plan->group('final')->with(pairing: new RoundRobin(2));
$night = $night->changePlan($night->plan->withGroup($final2));
echo count($night->games('final')), " finals\n";
```

```text
2 finals
```

### Finishing early, and refusals in your own language

`finishRound()` can stop a round: with a reason it cancels the open games. A tie that decides who moves on is never skipped, settle it with `addDecidingGame()` or `orderByHand()`. Every refusal has a `$refusal` to match on and the ids it's about, so you can say it in your own words:

```php
use TournamentGenerator\Exception\FinishRefusal;

// All but the last game are played
foreach (array_slice($night->playableGames(), 0, -1) as $game) {
    [$home, $away] = $game->entrants;
    $night = $night->record($game, new Result(new SingleResult($home, score: 2), new SingleResult($away, score: 1)));
}
try {
    $night = $night->finishRound();
} catch (CannotFinishRoundException $e) {
    echo match ($e->refusal) {
        FinishRefusal::OpenGames => 'Ještě se nehrálo: ' . implode(', ', array_column($e->openGames, 'id')),
        default                  => $e->getMessage(),
    }, "\n";
}
$night = $night->finishRound(cancelOpenGames: 'The hall closes.');
echo implode(' - ', array_map($label, $night->playableGames('final')[0]->entrants)), "\n";
```

```text
Ještě se nehrálo: A-7
Lions - Bears
```

### Correcting a result

While the round is being played, `record()` replaces a result and `removeResult()` takes it back. After it, `reopenRound()` steps back as long as nothing later has a result. `correction()` works also then: it says what a new result would change, through all later rounds, and `correct()` applies it:

```php
use TournamentGenerator\LaterRounds;

// It was the other way round: the Eagles won that one
$correction = $night->correction('A-3', new Result(new SingleResult('Lions', score: 0), new SingleResult('Eagles', score: 9)));
foreach ($correction->spotChanges as $change) {
    echo "{$change->in?->id()} instead of {$change->out?->id()} in the {$change->group}\n";
}
// Or LaterRounds::Keep: only the table is corrected
$night = $night->correct($correction, LaterRounds::MoveEntrants);
```

```text
Eagles instead of Lions in the final
```

To show this on one page and apply it after a click, save `$correction->fingerprint()`, calculate the correction again in the next request and apply it only if the fingerprint is the same.

### How long it takes

```php
$timeline = $night->timeline(perGame: 10, betweenGames: 2, betweenRounds: 5);
echo "Over after {$timeline->minutes} minutes, the longest wait of the Lions is {$timeline->entrant('Lions')?->longestWait}\n";

// Without a tournament: how many games each of 7 can play in an hour, three in a game
$fit = GamesPerEntrant::mostThatFit(60, entrants: 7, perGame: 15, entrantsPerGame: 3);
echo "{$fit?->gamesPerEntrant} games each\n";
```

```text
Over after 109 minutes, the longest wait of the Lions is 14
2 games each
```

### The log of changes

`changes()` lists everything that was done by hand and still applies, in the order of time, with one class for each kind:

```php
use TournamentGenerator\{AddedDecidingGame, AddedGame, CancelledGame, CorrectedResult, LateEntrant, MovedGame, OrderByHand, PlanChange, PointsAdjustment, ReplacedEntrant, WithdrawnEntrant};

foreach ($night->changes() as $change) {
    echo match (true) {
        $change instanceof LateEntrant       => "{$change->entrant->id()} came late",
        $change instanceof WithdrawnEntrant  => "{$change->entrant->id()} left",
        $change instanceof ReplacedEntrant   => "{$change->by->id()} plays for {$change->entrant->id()}",
        $change instanceof CancelledGame     => "{$change->game->id} cancelled: {$change->reason}",
        $change instanceof AddedGame         => "{$change->game->id} added",
        $change instanceof MovedGame         => "{$change->game->id} moved",
        $change instanceof PointsAdjustment  => "{$change->points} for {$change->entrant->id()}: {$change->reason}",
        $change instanceof PlanChange        => 'plan changed: ' . implode(', ', $change->changedGroups),
        $change instanceof CorrectedResult   => "{$change->game->id} corrected",
        $change instanceof AddedDecidingGame => "{$change->game->id} decides a tie",
        $change instanceof OrderByHand       => "order set by hand: {$change->reason}",
    }, "\n";
}
```

```text
Lynxes came late
Otters left
Eagles plays for Hawks
A-5 moved
A-7 added
-1 for Lions: Started late.
plan changed: final
A-7 cancelled: The hall closes.
A-3 corrected
```

`finishedRounds()` says who moved on from where to where. For a method of your own that takes one change, type it as `AnyChange<Team>`, imported with `@phpstan-import-type AnyChange from \TournamentGenerator\Change`. Every method is described in the doc comments of [`Tournament`](src/TournamentGenerator/Tournament.php), the words in the [glossary](https://github.com/Heroyt/tournament-generator/blob/1.x/GLOSSARY.md).

## What it doesn't do

- **Storage:** you get a plain array and keep it where you want.
- **Clock times and courts:** `totalMinutes()` only adds up the minutes of games and breaks.
- **Names:** categories and groups have ids only. Names and everything else about entrants stay in your objects.
- **Output:** no HTML, pictures or exports of brackets and tables.

What the alpha is still missing and its known limits are listed in the [changelog](CHANGELOG.md#whats-still-missing).

## Design

- [What 1.0 will do](https://github.com/Heroyt/tournament-generator/issues/10)
- [Design](https://github.com/Heroyt/tournament-generator/blob/1.x/docs/dev/design-1.0.md) and [decision records](https://github.com/Heroyt/tournament-generator/tree/1.x/docs/adr)
- [Glossary](https://github.com/Heroyt/tournament-generator/blob/1.x/GLOSSARY.md)

## Working on 1.0

You need PHP 8.4 or newer.

```shell
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan at its highest level
composer cs        # code style, "composer cbf" fixes it
```

GitHub Actions runs the same three checks on every push to `1.x` and on every pull request against it. A test runs the PHP code of this readme, compares what it prints and checks it with PHPStan at its highest level.

## License

[MIT](LICENSE)
