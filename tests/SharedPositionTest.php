<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Category;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SharedPosition;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class SharedPositionTest extends TestCase
{
    /** Points that tell every position apart, also after averaging */
    private const array OWN = [
        'win'         => 10,
        'draw'        => 4,
        'loss'        => 0,
        'second'      => 6,
        'third'       => 2,
        'largerGames' => [[20, 12, 8, 4, 0]],
    ];

    /**
     * @param array{win?:int,draw?:int,loss?:int,second?:int,third?:int,largerGames?:list<list<int>>} $points    arguments of Points
     * @param list<int>                                                                               $positions of the entrants of one game
     * @param list<int>                                                                               $average   what each of them earns by default
     * @param list<int>                                                                               $best      and with the points of the shared position
     */
    #[DataProvider('games')]
    public function testEarnsThePointsOfASharedPosition(array $points, array $positions, array $average, array $best) : void {
        foreach ([[new Points(...$points), $average], [new Points(...$points, sharedPosition: SharedPosition::Best), $best]] as [$setting, $expected]) {
            $entrants = array_slice(['a', 'b', 'c', 'd', 'e'], 0, count($positions));
            $group = new Group('A', $entrants, new RoundRobin(entrantsPerGame: count($entrants)), $setting);
            $results = array_map(
                static fn (string $entrant, int $position) : SingleResult => new SingleResult($entrant, position: $position),
                $entrants,
                $positions,
            );

            $tournament = Tournament::start(new Plan(new Round($group)), seed: 1)->record('A-1', new Result(...$results));

            self::assertSame(array_combine($entrants, $expected), self::points($tournament->table('A')));
            $loaded = self::reload($tournament);
            self::assertSame(array_combine($entrants, $expected), self::points($loaded->table('A')));
            self::assertSame($tournament->toState(), $loaded->toState());
        }
    }

    /**
     * @return iterable<string,array{array<string,int|list<list<int>>>,list<int>,list<int>,list<int>}>
     */
    public static function games() : iterable {
        yield 'two, a winner' => [[], [1, 2], [3, 0], [3, 0]];

        yield 'two, a draw' => [[], [1, 1], [1, 1], [1, 1]];

        yield 'two, a draw with own points' => [self::OWN, [1, 1], [4, 4], [4, 4]];

        yield 'three, nobody shares' => [[], [2, 1, 3], [2, 3, 0], [2, 3, 0]];

        yield 'three, a shared first position' => [[], [1, 1, 3], [3, 3, 0], [3, 3, 0]];

        yield 'three, a shared last position' => [[], [1, 2, 2], [3, 1, 1], [3, 2, 2]];

        yield 'three, all level' => [[], [1, 1, 1], [2, 2, 2], [3, 3, 3]];

        yield 'three, own points, a shared first position' => [self::OWN, [1, 1, 3], [8, 8, 0], [10, 10, 0]];

        yield 'three, own points, a shared last position' => [self::OWN, [1, 2, 2], [10, 3, 3], [10, 6, 6]];

        yield 'four, a shared second position' => [self::OWN, [1, 2, 2, 4], [10, 4, 4, 0], [10, 6, 6, 0]];

        yield 'four, three share the first position' => [[], [1, 1, 1, 4], [2, 2, 2, 0], [3, 3, 3, 0]];

        yield 'four, two shared positions' => [self::OWN, [1, 1, 3, 3], [8, 8, 1, 1], [10, 10, 2, 2]];

        yield 'five, a shared first position' => [self::OWN, [1, 1, 3, 4, 5], [16, 16, 8, 4, 0], [20, 20, 8, 4, 0]];

        yield 'five, a shared second position' => [self::OWN, [1, 2, 2, 2, 5], [20, 8, 8, 8, 0], [20, 12, 12, 12, 0]];

        yield 'five, a shared last position' => [self::OWN, [1, 2, 3, 4, 4], [20, 12, 8, 2, 2], [20, 12, 8, 4, 4]];

        yield 'five, all level' => [self::OWN, [1, 1, 1, 1, 1], [9, 9, 9, 9, 9], [20, 20, 20, 20, 20]];
    }

    public function testEqualScoresShareThePositionToo() : void {
        $group = new Group('A', ['a', 'b', 'c'], new RoundRobin(entrantsPerGame: 3), new Points(sharedPosition: SharedPosition::Best));

        $tournament = Tournament::start(new Plan(new Round($group)), seed: 1)->record(
            'A-1',
            new Result(new SingleResult('a', score: 9), new SingleResult('b', score: 4), new SingleResult('c', score: 4)),
        );

        self::assertSame(['a' => 3, 'b' => 2, 'c' => 2], self::points($tournament->table('A')));
    }

    /**
     * Two groups of one round that differ only in the setting, in a category beside another one, with a table over
     * both and a later group that takes by points.
     */
    public function testEveryGroupHasItsOwnSettingAlsoForTablesAndProgressions() : void {
        $average = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin(entrantsPerGame: 3));
        $best = new Group('B', ['dan', 'eve', 'fay'], new RoundRobin(entrantsPerGame: 3), new Points(sharedPosition: SharedPosition::Best));
        $final = new Group(
            'final',
            [Matching::all($average, Column::Points->atLeast(2)), Matching::all($best, Column::Points->atLeast(2))],
            new RoundRobin(),
        );
        $plan = new Plan(
            new Category('young', new Round($average, $best), new Round($final)),
            new Category('old', new Round(new Group('C', ['gus', 'hal'], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 2027);

        foreach (['A-1' => ['ann', 'bob', 'cid'], 'B-1' => ['dan', 'eve', 'fay']] as $game => [$first, $second, $third]) {
            $tournament = self::reload($tournament->record($game, new Result(
                new SingleResult($first, position: 1),
                new SingleResult($second, position: 2),
                new SingleResult($third, position: 2),
            )));
        }

        self::assertSame(
            ['ann' => 3, 'bob' => 1, 'cid' => 1, 'dan' => 3, 'eve' => 2, 'fay' => 2],
            self::points($tournament->tableOver(['A', 'B'])),
        );

        $tournament = self::reload($tournament->finishRound('young'));

        $entrants = array_keys(self::points($tournament->table('final')));
        sort($entrants);
        self::assertSame(['ann', 'dan', 'eve', 'fay'], $entrants);
    }

    #[TestWith([',"sharedPosition":"better"', "has to be 'average' or 'best', not 'better'."])]
    #[TestWith([',"sharedPosition":1', 'has to be a text, not 1.'])]
    #[TestWith([',"sharedPosition":null', 'has to be a text, not null.'])]
    #[TestWith(['', 'is missing.'])]
    public function testRefusesADamagedSetting(string $saved, string $problem) : void {
        $plan = new Plan(new Round(new Group('A', ['a', 'b'], new RoundRobin())));
        $json = json_encode(Tournament::start($plan)->toState(), JSON_THROW_ON_ERROR);
        $damaged = str_replace(',"sharedPosition":"average"', $saved, $json);

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage("rounds.0.groups.0.points.sharedPosition: {$problem}");

        Tournament::fromState(json_decode($damaged, true, flags: JSON_THROW_ON_ERROR));
    }

    private static function reload(Tournament $tournament) : Tournament {
        $json = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);

        return Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int> the points by entrant
     */
    private static function points(Table $table) : array {
        $points = [];
        foreach ($table->rows as $row) {
            $points[$row->entrant->id()] = $row->points;
        }
        // The order of the rows is the business of the ranking rules, but the expected arrays are by entrant
        uksort($points, static fn (int|string $a, int|string $b) : int => strcmp((string) $a, (string) $b));

        return $points;
    }
}
