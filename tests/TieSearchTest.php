<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Comparison;
use TournamentGenerator\Progression\Condition;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Which ties decide who moves on, checked against all orders of those who are level.
 *
 * A rule of a random plan is written down as its kind and what it takes, so that the test can work it out itself.
 *
 * @phpstan-type Spec array{'rest',list<string>}|array{'cross',list<string>}|array{'best',string,int}|array{'matching',string,Condition}|array{'across',int,int,list<string>}
 *
 * @internal
 */
#[CoversNothing]
final class TieSearchTest extends TestCase
{
    /**
     * @param list<list<string>> $orders
     */
    #[TestWith([[['A2', 'B2', 'C2']], 'A2', 'A2'])]
    #[TestWith([[['C2', 'B2', 'A2']], 'C2', 'B2'])]
    #[TestWith([[['A2', 'B2', 'C2'], ['B2', 'A2']], 'A2', 'B2'])]
    #[TestWith([[['B2', 'A2'], ['C2', 'A2', 'B2']], 'C2', 'B2'])]
    public function testTiesAcrossGroupsThatOverlapAreSettled(array $orders, string $s, string $t) : void {
        $tournament = self::overlapping(0);

        foreach ($orders as $order) {
            $tournament = $tournament->orderByHand(null, $order, 'Coin.');
        }

        self::assertSame([], $tournament->ordersByHandNotCounting());
        $finished = self::reload($tournament->finishRound());
        self::assertSame([$s, 'x'], self::members($finished, 'S'));
        self::assertSame([$t, 'y'], self::members($finished, 'T'));
    }

    public function testAnOrderStopsOrderingASmallerTieOnceItsOwnIsBroken() : void {
        $tournament = self::overlapping(0)->orderByHand(null, ['B2', 'A2', 'C2'], 'Coin.');
        // C2 loses by more, so it isn't level with the other two anymore
        $tournament = self::overlapping(3, $tournament);

        $refusal = self::refusal($tournament);

        self::assertSame(['A2', 'B2'], self::ids($refusal->tie->entrants ?? []));
        self::assertSame(['B2', 'A2', 'C2'], self::ids($tournament->ordersByHandNotCounting()[0]->entrants));
    }

    public function testATieThatDecidesIsNoticedWhateverTheOrderOfTheGroupsInTheRule() : void {
        $f = new Group('F', ['f1', 'f2'], new RoundRobin());
        $o = new Group('O', ['o1', 'o2'], new RoundRobin());
        $m = new Group('M', ['m1', 'm2'], new RoundRobin());
        foreach ([[$f, $o, $m], [$f, $m, $o], [$o, $f, $m], [$o, $m, $f], [$m, $f, $o], [$m, $o, $f]] as $from) {
            $c = new Group('C', [new BestAcross(1, 1, $from), new Rest($f, $o)], new RoundRobin());
            $tournament = self::win(Tournament::start(new Plan(new Round($f, $o, $m), new Round($c)), 1));

            $refusal = self::refusal($tournament);

            self::assertNotNull($refusal->tie);
            self::assertNull($refusal->tie->group);
            self::assertEqualsCanonicalizing(['f1', 'm1', 'o1'], self::ids($refusal->tie->entrants));
            $finished = $tournament->orderByHand(null, ['m1', 'f1', 'o1'], 'Coin.')->finishRound();
            self::assertSame(['f1', 'f2', 'm1', 'o1', 'o2'], self::members($finished, 'C'));
        }
    }

    public function testAnEntrantWhoWouldMoveTwiceByATieIsNamedAndTheOtherOrderWorks() : void {
        $tournament = self::takenTwice(['a1' => 1, 'b1' => 1]);

        $refusal = self::refusal($tournament);

        self::assertStringContainsString("'a1'", $refusal->getMessage());
        self::assertSame(['a1', 'b1'], self::ids($refusal->tie->entrants ?? []));
        // The organiser chooses the order that doesn't work, and is told which tie to order anew
        $wrong = $tournament->orderByHand(null, ['a1', 'b1'], 'Coin.');
        $again = self::refusal($wrong);
        self::assertStringContainsString("the entrant 'a1' would move into group 'C' twice", $again->getMessage());
        self::assertSame(['a1', 'b1'], self::ids($again->tie->entrants ?? []));

        $finished = $wrong->orderByHand(null, ['b1', 'a1'], 'The other way.')->finishRound();

        self::assertSame(['a1', 'a2', 'b1', 'b2'], self::members($finished, 'C'));
    }

    public function testAnEntrantWhoWouldMoveTwiceIsNamed() : void {
        $refusal = self::refusal(self::takenTwice(['a1' => 3, 'b1' => 1]));

        self::assertNull($refusal->tie);
        self::assertStringContainsString("the entrant 'a1' would move into group 'C' twice", $refusal->getMessage());
    }

    public function testEveryTieThatDecidesIsRefused() : void {
        $checked = $refused = $finished = 0;
        // The last seed is one with a tie that only shows if an order by hand is tried as it really works
        foreach ([...range(1, 600), 10244] as $seed) {
            $random = new Randomizer(new Mt19937($seed));
            $plan = self::randomPlan($random, rounds: 1, own: 0 === $seed % 3);
            if (null === $plan) {
                continue;
            }
            [$plan, $groups, $receivers] = $plan;
            $tournament = self::playRandomly(Tournament::start($plan, $seed), $random);
            // What orders by hand can lead to, and what choosing for every rule by itself could
            $byHand = self::outcomes($tournament, $groups, $receivers, true);
            $any = self::outcomes($tournament, $groups, $receivers, false);
            ++$checked;

            try {
                $done = $tournament->finishRound();
                ++$finished;
                // Nothing else is possible: rules can choose alike only where no order by hand can make them
                unset($byHand[self::outcomeOf($done, $receivers)], $byHand['impossible']);
                self::assertSame([], array_keys($byHand), "seed {$seed}: a tie decides");
            } catch (CannotFinishRoundException $e) {
                ++$refused;
                if (null === $e->tie) {
                    self::assertSame(['impossible'], array_keys($byHand), "seed {$seed}: {$e->getMessage()}");

                    continue;
                }
                if (1 === count($any)) {
                    // Nothing can be chosen among the tables as they are, but an order by hand leaves nobody level, which
                    // conditions on the rank see
                    self::assertSame(['impossible'], array_keys($any), "seed {$seed}: refused although nothing decides");
                    self::assertTrue(self::canBeSettled($tournament, $random), "seed {$seed}: {$e->getMessage()}");
                }
                // The tie can be settled
                self::assertNotSame($tournament, $tournament->orderByHand($e->tie->group, $e->tie->entrants, 'Coin.'));
            }
        }

        self::assertGreaterThan(300, $checked);
        self::assertGreaterThan(50, $refused);
        self::assertGreaterThan(50, $finished);
    }

    public function testSettlingEveryNamedTieEndsInAFinishedRound() : void {
        $finished = 0;
        // The last seeds are plans in which settling went round in circles, or ended without a tie being named
        foreach ([...range(1, 240), 1802, 1967, 100295] as $seed) {
            $random = new Randomizer(new Mt19937($seed));
            $plan = self::randomPlan($random, rounds: 3, own: false);
            if (null === $plan) {
                continue;
            }
            [$plan, $groups, $receivers] = $plan;
            $tournament = Tournament::start($plan, $seed);
            foreach ($tournament->playableGames() as $game) {
                $tournament = $tournament->record($game, self::scores($game, [1, 1]));
            }
            $started = $tournament;

            for ($step = 0; $step < 60; ++$step) {
                try {
                    self::assertNotSame($tournament, $tournament->finishRound());
                    ++$finished;

                    continue 2;
                } catch (CannotFinishRoundException $e) {
                    if (null === $e->tie) {
                        // No order of anybody could have helped
                        $possible = self::outcomes($started, $groups, $receivers, true);
                        self::assertSame(['impossible'], array_keys($possible), "seed {$seed}: {$e->getMessage()}");

                        continue 2;
                    }
                    $tournament = $tournament->orderByHand($e->tie->group, $random->shuffleArray($e->tie->entrants), 'Coin.');
                }
            }
            self::fail("seed {$seed}: not finished after settling 60 ties");
        }

        self::assertGreaterThan(120, $finished);
    }

    /**
     * @return bool whether settling every tie that's named, each in some order, finishes the round
     */
    private static function canBeSettled(Tournament $tournament, Randomizer $random) : bool {
        for ($step = 0; $step < 60; ++$step) {
            try {
                $finished = $tournament->finishRound();

                return $finished->isOver() || [] !== $finished->playableGames();
            } catch (CannotFinishRoundException $e) {
                if (null === $e->tie) {
                    return false;
                }
                $tournament = $tournament->orderByHand($e->tie->group, $random->shuffleArray($e->tie->entrants), 'Coin.');
            }
        }

        return false;
    }

    /**
     * Three groups of two whose seconds are level, and two rules that compare overlapping sets of them.
     */
    private static function overlapping(int $c, ?Tournament $tournament = null) : Tournament {
        $groups = [];
        foreach (['A', 'B', 'C'] as $name) {
            $groups[] = new Group($name, ["{$name}1", "{$name}2"], new RoundRobin());
        }
        $tournament ??= Tournament::start(new Plan(
            new Round(...$groups),
            new Round(new Group('S', [new BestAcross(1, 2, $groups), 'x'], new RoundRobin())),
            new Round(new Group('T', [new BestAcross(1, 2, [$groups[0], $groups[1]]), 'y'], new RoundRobin())),
        ), 1);
        foreach ([...$tournament->games('A'), ...$tournament->games('B'), ...$tournament->games('C')] as $game) {
            [$first] = $game->entrants;
            self::assertInstanceOf(Entrant::class, $first);
            // The second of group C loses with a score of his own, if it's given
            $tournament = $tournament->record($game, self::scores($game, 'C1' === $first->id() ? [1 + $c, $c] : [1, 0]));
        }

        return $tournament;
    }

    /**
     * The winner of group A is taken by two rules into one group, the rest of the groups by a third.
     *
     * @param array<string,int> $scores of the winners of the two games
     */
    private static function takenTwice(array $scores) : Tournament {
        $a = new Group('A', ['a1', 'a2'], new RoundRobin());
        $b = new Group('B', ['b1', 'b2'], new RoundRobin());
        $c = new Group('C', [new BestAcross(1, 1, [$a, $b]), new Best(1, from: $a), new Rest($a, $b)], new RoundRobin());

        return self::scored(Tournament::start(new Plan(new Round($a, $b), new Round($c)), 1), $scores);
    }

    /**
     * @return Tournament every playable game has a result, the first entrant of each won 1:0
     */
    private static function win(Tournament $tournament) : Tournament {
        return self::scored($tournament, []);
    }

    /**
     * @param array<string,int> $scores those with a score beat the other one by it, everyone else 1:0 for the first
     */
    private static function scored(Tournament $tournament, array $scores) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            [$first] = $game->entrants;
            self::assertInstanceOf(Entrant::class, $first);
            $tournament = $tournament->record($game, self::scores($game, [$scores[$first->id()] ?? 1, 0]));
        }

        return $tournament;
    }

    /**
     * @param array{int,int} $scores
     */
    private static function scores(Game $game, array $scores) : Result {
        $singles = [];
        foreach ($game->entrants as $i => $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $singles[] = new SingleResult($entrant, $scores[$i]);
        }

        return new Result(...$singles);
    }

    private static function playRandomly(Tournament $tournament, Randomizer $random) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            $scores = [[1, 0], [2, 0], [0, 1], [1, 1], [0, 0]][$random->getInt(0, 4)];
            $tournament = $tournament->record($game, self::scores($game, $scores));
        }

        return $tournament;
    }

    /**
     * Small groups in the first round, and groups of later rounds that take from them by random rules.
     *
     * @return null|array{Plan,array<string,Group>,array<string,array{int,list<Spec>}>} null if the plan is
     *                                                                                  refused; the plan, its first groups, and of every other group its round and rules
     */
    private static function randomPlan(Randomizer $random, int $rounds, bool $own) : ?array {
        $groups = self::randomGroups($random, $rounds > 1 ? 4 : 3);
        $names = array_keys($groups);
        $some = static fn (int $count) : array => array_slice($random->shuffleArray($names), 0, $count);
        $receivers = $byRound = [];
        $rested = [];
        foreach (range(0, $random->getInt(0, 2)) as $r) {
            $round = $rounds > 1 ? $random->getInt(1, $rounds) : 1;
            $specs = [];
            foreach (range(0, $random->getInt(0, 1)) as $ignored) {
                $kind = $random->getInt(0, $own ? 5 : 4);
                $from = $some($random->getInt(2, count($names)));
                if (0 === $kind && array_intersect($from, $rested)) {
                    $kind = 1;
                }
                if (0 === $kind) {
                    array_push($rested, ...$from);
                }
                $specs[] = match ($kind) {
                    0       => ['rest', $from],
                    1, 2    => ['across', $random->getInt(1, count($from) - 1), $random->getInt(1, 2), $from],
                    3       => ['best', $from[0], $random->getInt(1, 2)],
                    4       => ['matching', $from[0], new Condition(
                        [Column::Wins, Column::Score, Column::Rank][$random->getInt(0, 2)],
                        $random->getInt(0, 1) ? Comparison::AtLeast : Comparison::AtMost,
                        1,
                    )],
                    default => ['cross', $from],
                };
            }
            $receivers["r{$r}"] = [$round, $specs];
        }
        foreach ($receivers as $id => [$round, $specs]) {
            $entries = array_map(
                static fn (array $spec) : ProgressionRule => match ($spec[0]) {
                    'rest'     => new Rest(...array_map(static fn (string $name) : Group => $groups[$name], $spec[1])),
                    'across'   => new BestAcross($spec[1], $spec[2], array_map(static fn (string $name) : Group => $groups[$name], $spec[3])),
                    'best'     => Best::rank($spec[2], $groups[$spec[1]]),
                    'matching' => Matching::all($groups[$spec[1]], $spec[2]),
                    default    => new CrossOver(...array_map(static fn (string $name) : Group => $groups[$name], $spec[1])),
                },
                $specs,
            );
            $byRound[$round][] = new Group($id, [...$entries, "{$id}x", "{$id}y"], new RoundRobin());
        }
        ksort($byRound);

        try {
            $plan = new Plan(new Round(...array_values($groups)), ...array_map(
                static fn (array $own) : Round => new Round(...$own),
                array_values($byRound),
            ));
        } catch (InvalidPlanException) {
            return null;
        }

        return [$plan, $groups, $receivers];
    }

    /**
     * @return array<string,Group> two or three groups of the first round, by their ids
     */
    private static function randomGroups(Randomizer $random, int $largest) : array {
        $groups = [];
        $number = 0;
        $ids = $random->shuffleArray(range(10, 40));
        foreach (range(0, $random->getInt(1, 2)) as $g) {
            $entrants = [];
            foreach (range(1, $random->getInt(2, $largest)) as $i) {
                $entrants[] = $ids[$number++];
            }
            // Those who are level by the rules of their group can still differ across groups
            $ranking = [null, null, [new TotalPoints()], [new Wins()]][$random->getInt(0, 3)];
            $groups["g{$g}"] = new Group("g{$g}", $entrants, new RoundRobin(), rankingRules: $ranking);
        }

        return $groups;
    }

    /**
     * Everything that any order of those who are level can lead to, worked out here: the orders of the level entrants of
     * each group, and for each rule that compares across groups every choice among those who are level there.
     *
     * @param array<string,Group>                 $groups
     * @param array<string,array{int,list<Spec>}> $receivers
     * @param bool                                $byHand    whether rules that compare the same level entrants
     *                                                       have to choose alike, as an order by hand makes them
     *
     * @return array<string,true> by the outcome, see key()
     */
    private static function outcomes(Tournament $tournament, array $groups, array $receivers, bool $byHand) : array {
        $orders = [[]];
        foreach ($groups as $name => $group) {
            $blocks = [];
            foreach ($tournament->table($group)->rows as $row) {
                $blocks[$row->rank][] = $row;
            }
            $tables = [[]];
            foreach ($blocks as $block) {
                $next = [];
                foreach ($tables as $table) {
                    foreach (self::permutations($block) as $permutation) {
                        $next[] = [...$table, ...$permutation];
                    }
                }
                $tables = $next;
            }
            $next = [];
            foreach ($orders as $chosen) {
                foreach ($tables as $table) {
                    $next[] = $chosen + [$name => $table];
                }
            }
            $orders = $next;
        }

        $outcomes = [];
        foreach ($orders as $tables) {
            // What every rule but the rest takes for sure, and from whom it takes how many more
            $rules = [];
            foreach ($receivers as $id => [, $specs]) {
                foreach ($specs as $spec) {
                    if ('rest' !== $spec[0]) {
                        $rules[] = [$id, ...self::selection($spec, $tables)];
                    }
                }
            }
            // Every choice among those who are level: by the set of them with an order by hand, by the rule without
            $choices = [[]];
            $seen = [];
            foreach ($rules as $n => [, , $level, $need]) {
                if (0 === $need) {
                    continue;
                }
                $key = $byHand ? implode(' ', self::sorted($level)) : "rule {$n}";
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $next = [];
                foreach ($choices as $chosen) {
                    foreach (self::permutations($level) as $permutation) {
                        $next[] = $chosen + [$key => $permutation];
                    }
                }
                $choices = $next;
            }
            foreach ($choices as $chosen) {
                $taken = $moved = [];
                foreach ($rules as $n => [$id, $sure, $level, $need]) {
                    $key = $byHand ? implode(' ', self::sorted($level)) : "rule {$n}";
                    $selected = [...$sure, ...array_slice($chosen[$key] ?? [], 0, $need)];
                    $moved[$id] ??= [];
                    array_push($moved[$id], ...$selected);
                    array_push($taken, ...$selected);
                }
                foreach ($receivers as $id => [, $specs]) {
                    $moved[$id] ??= [];
                    foreach ($specs as $spec) {
                        if ('rest' !== $spec[0]) {
                            continue;
                        }
                        foreach ($spec[1] as $name) {
                            foreach ($tables[$name] as $row) {
                                if (!in_array($row->entrant->id(), $taken, true)) {
                                    $moved[$id][] = $row->entrant->id();
                                }
                            }
                        }
                    }
                }
                $rounds = [];
                foreach ($moved as $id => $ids) {
                    array_push($rounds, ...array_map(static fn (int|string $entrant) => "{$receivers[$id][0]} {$entrant}", $ids));
                }
                $outcomes[count($rounds) !== count(array_unique($rounds)) ? 'impossible' : self::key($moved)] = true;
            }
        }

        return $outcomes;
    }

    /**
     * @param Spec                         $spec
     * @param array<string,list<TableRow>> $tables
     *
     * @return array{list<int|string>,list<int|string>,int} who the rule takes for sure, who are level for the places
     *                                                      that are left, and how many of them it takes
     */
    private static function selection(array $spec, array $tables) : array {
        $id = static fn (TableRow $row) : int|string => $row->entrant->id();
        if ('best' === $spec[0]) {
            $row = $tables[$spec[1]][$spec[2] - 1] ?? null;

            return [null === $row ? [] : [$id($row)], [], 0];
        }
        if ('matching' === $spec[0]) {
            return [array_map($id, array_values(array_filter($tables[$spec[1]], $spec[2]->isMet(...)))), [], 0];
        }
        if ('cross' === $spec[0]) {
            $winners = array_map(static fn (string $name) : int|string => $id($tables[$name][0]), $spec[1]);
            $sorted = self::sorted($winners);

            return [[$id($tables[$spec[1][0]][$sorted === $winners ? 0 : 1])], [], 0];
        }
        if ('across' !== $spec[0]) {
            self::fail("The rule {$spec[0]} takes nobody by itself.");
        }
        [, $count, $rank, $from] = $spec;
        $rows = [];
        foreach ($from as $name) {
            if (isset($tables[$name][$rank - 1])) {
                $rows[] = $tables[$name][$rank - 1];
            }
        }
        // By points per game, then score per game
        $compare = static fn (TableRow $a, TableRow $b) : int => ($b->points * max(1, $a->games) <=> $a->points * max(1, $b->games))
            ?: ($b->score * max(1, $a->games) <=> $a->score * max(1, $b->games));
        usort($rows, $compare);
        if (count($rows) <= $count) {
            return [array_map($id, $rows), [], 0];
        }
        $last = $rows[$count - 1];
        $sure = array_values(array_filter($rows, static fn (TableRow $row) : bool => $compare($row, $last) < 0));
        $level = array_values(array_filter($rows, static fn (TableRow $row) : bool => 0 === $compare($row, $last)));

        return [array_map($id, $sure), array_map($id, $level), $count - count($sure)];
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int|string>
     */
    private static function sorted(array $ids) : array {
        sort($ids);

        return $ids;
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<list<T>>
     */
    private static function permutations(array $items) : array {
        if (count($items) < 2) {
            return [$items];
        }
        $permutations = [];
        foreach ($items as $i => $item) {
            $others = $items;
            array_splice($others, $i, 1);
            foreach (self::permutations($others) as $permutation) {
                $permutations[] = [$item, ...$permutation];
            }
        }

        return $permutations;
    }

    /**
     * @param array<string,list<int|string>> $moved who moves into each group
     */
    private static function key(array $moved) : string {
        ksort($moved);
        foreach ($moved as &$ids) {
            sort($ids);
        }

        return (string) json_encode($moved);
    }

    /**
     * @param array<string,array{int,list<Spec>}> $receivers
     */
    private static function outcomeOf(Tournament $finished, array $receivers) : string {
        $moved = [];
        foreach (array_keys($receivers) as $id) {
            $moved[$id] = array_values(array_diff(self::members($finished, $id), ["{$id}x", "{$id}y"]));
        }

        return self::key($moved);
    }

    /**
     * @return list<int|string> who plays in the games of the group, sorted
     */
    private static function members(Tournament $tournament, string $group) : array {
        $ids = [];
        foreach ($tournament->games($group) as $game) {
            foreach ($game->entrants as $entrant) {
                self::assertInstanceOf(Entrant::class, $entrant);
                $ids[(string) $entrant->id()] = $entrant->id();
            }
        }
        $ids = array_values($ids);
        sort($ids);

        return $ids;
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), array_values($entrants));
    }

    private static function refusal(Tournament $tournament) : CannotFinishRoundException {
        try {
            $finished = $tournament->finishRound();
        } catch (CannotFinishRoundException $e) {
            return $e;
        }
        self::fail(sprintf('The round was finished, %d games are open.', count($finished->openGames())));
    }

    private static function reload(Tournament $tournament) : Tournament {
        return Tournament::fromState($tournament->toState(), [CrossOver::class]);
    }
}
