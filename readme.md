# Tournament Generator

A PHP library that plans a tournament, schedules its games and works out tables and who moves on. It only calculates: your application stores the data and shows it.

> [!WARNING]
> **1.0 is an alpha.** Names of classes and methods can still change before 1.0.0. A tournament saved by an alpha is meant to stay loadable by later versions.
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

// A tournament never changes: record() and finishRound() return a new one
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

## What it doesn't do

- **Storage:** you get a plain array and keep it where you want.
- **Clock times and courts:** `totalMinutes()` only adds up the minutes of games and breaks.
- **Names:** categories and groups have ids only. Names and everything else about entrants stay in your objects.
- **Output:** no HTML, pictures or exports of brackets and tables.

What the alpha is still missing is listed in the [changelog](CHANGELOG.md).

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
