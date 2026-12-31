<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Rows are compared as [entrant, rank, games, wins, draws, losses, points, score].
 *
 * @internal
 */
#[CoversNothing]
final class TableTest extends TestCase
{
    public function testHasARowForEveryEntrantBeforeTheFirstGame() : void {
        $table = self::start(['red', 'blue', 'gold'])->table('A');

        self::assertSame(
            [
                ['red', 1, 0, 0, 0, 0, 0, 0],
                ['blue', 1, 0, 0, 0, 0, 0, 0],
                ['gold', 1, 0, 0, 0, 0, 0, 0],
            ],
            self::rows($table),
        );
        self::assertSame([['red', 'blue', 'gold']], self::ties($table));
    }

    public function testCountsTheGamesAndSortsByPointsThenScore() : void {
        $tournament = self::start(['red', 'blue', 'gold']);
        $tournament = self::play($tournament, 'red', 2, 'blue', 1);
        $tournament = self::play($tournament, 'red', 1, 'gold', 1);
        $tournament = self::play($tournament, 'blue', 0, 'gold', 3);

        $table = $tournament->table('A');

        // The default points are 3 for a win, 1 for a draw and 0 for a loss
        self::assertSame(
            [
                ['gold', 1, 2, 1, 1, 0, 4, 4],
                ['red', 2, 2, 1, 1, 0, 4, 3],
                ['blue', 3, 2, 0, 0, 2, 0, 1],
            ],
            self::rows($table),
        );
        self::assertSame([], $table->ties());
    }

    public function testEveryGroupCanHaveItsOwnPoints() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin(), new Points(win: 2, draw: 5, loss: -1));
        $tournament = Tournament::start(new Plan(new Round($a, $b)));
        $tournament = self::play($tournament, 'red', 1, 'blue', 0);
        $tournament = self::play($tournament, 'red', 1, 'gold', 0);
        $tournament = self::play($tournament, 'gold', 0, 'blue', 0);
        $tournament = self::play($tournament, 'gray', 1, 'pink', 0);
        $tournament = self::play($tournament, 'cyan', 0, 'pink', 0);
        $tournament = self::play($tournament, 'gray', 0, 'cyan', 0);

        self::assertSame([6, 1, 1], array_column($tournament->table($a)->rows, 'points'));
        // Draws are worth more than wins here
        self::assertSame(['cyan', 'gray', 'pink'], self::ids(array_column($tournament->table($b)->rows, 'entrant')));
        self::assertSame([10, 7, 4], array_column($tournament->table($b)->rows, 'points'));
    }

    public function testEveryGroupOfARoundHasItsOwnTableAndSettings() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink'], new RoundRobin(2), new Points(win: 10, loss: -2), lowestScoreWins: true);
        $start = Tournament::start(new Plan(new Round($a, $b)));

        $tournament = self::play($start, 'gray', 7, 'pink', 3);

        // Nothing of the result shows in the other group
        self::assertSame(
            [['red', 1, 0, 0, 0, 0, 0, 0], ['blue', 1, 0, 0, 0, 0, 0, 0], ['gold', 1, 0, 0, 0, 0, 0, 0]],
            self::rows($tournament->table($a)),
        );
        // Here the lower score wins and they meet twice
        self::assertSame([['pink', 1, 1, 1, 0, 0, 10, 3], ['gray', 2, 1, 0, 0, 1, -2, 7]], self::rows($tournament->table($b)));
        self::assertCount(2, $tournament->games($b));
        self::assertCount(3, $tournament->games($a));

        $tournament = self::play($tournament, 'red', 7, 'blue', 3);

        // The same scores, the other winner and the usual points
        self::assertSame(
            [['red', 1, 1, 1, 0, 0, 3, 7], ['blue', 2, 1, 0, 0, 1, 0, 3], ['gold', 3, 0, 0, 0, 0, 0, 0]],
            self::rows($tournament->table($a)),
        );
    }

    public function testTheLowerScoreRanksHigherWhereTheLowestScoreWins() : void {
        $group = new Group('A', ['red', 'blue', 'gold'], new RoundRobin(), lowestScoreWins: true);
        $tournament = Tournament::start(new Plan(new Round($group)));
        // Everyone wins once, so the score decides
        $tournament = self::play($tournament, 'red', 10, 'blue', 20);
        $tournament = self::play($tournament, 'blue', 11, 'gold', 12);
        $tournament = self::play($tournament, 'gold', 13, 'red', 30);

        self::assertSame(
            [
                ['gold', 1, 2, 1, 0, 1, 3, 25],
                ['blue', 2, 2, 1, 0, 1, 3, 31],
                ['red', 3, 2, 1, 0, 1, 3, 40],
            ],
            self::rows($tournament->table($group)),
        );
    }

    public function testLevelEntrantsShareARankAndAreListedInTheOrderOfTheSeeding() : void {
        $tournament = self::start(['pink', 'gold', 'red', 'cyan', 'blue', 'gray']);
        $tournament = self::play($tournament, 'red', 1, 'gold', 0);
        $tournament = self::play($tournament, 'blue', 1, 'pink', 0);

        $table = $tournament->table('A');

        self::assertSame(['red', 'blue', 'pink', 'gold', 'cyan', 'gray'], self::ids(array_column($table->rows, 'entrant')));
        self::assertSame([1, 1, 3, 3, 3, 3], array_column($table->rows, 'rank'));
        // Those without a game have 0 per game, and so have those who only lost without scoring
        self::assertSame([['red', 'blue'], ['pink', 'gold', 'cyan', 'gray']], self::ties($table));
    }

    public function testCountsPointsPerGameAsSoonAsSomebodyPlayedLess() : void {
        $tournament = self::start(['blue', 'red', 'gold', 'pink']);
        $tournament = self::play($tournament, 'red', 1, 'pink', 0);
        $tournament = self::play($tournament, 'blue', 1, 'gold', 0);
        $tournament = self::play($tournament, 'blue', 0, 'pink', 0);

        // Blue has more points, but red has more per game
        self::assertSame(
            [
                ['red', 1, 1, 1, 0, 0, 3, 1],
                ['blue', 2, 2, 1, 1, 0, 4, 1],
            ],
            array_slice(self::rows($tournament->table('A')), 0, 2),
        );
    }

    public function testCountsTheScorePerGameAsSoonAsSomebodyPlayedLess() : void {
        $tournament = self::start(['blue', 'red', 'gold', 'pink']);
        $tournament = self::play($tournament, 'red', 5, 'pink', 0);
        $tournament = self::play($tournament, 'blue', 4, 'gold', 0);
        $tournament = self::play($tournament, 'blue', 4, 'pink', 0);

        // Blue has the higher score, but red has more per game
        self::assertSame(
            [
                ['red', 1, 1, 1, 0, 0, 3, 5],
                ['blue', 2, 2, 2, 0, 0, 6, 8],
            ],
            array_slice(self::rows($tournament->table('A')), 0, 2),
        );
    }

    public function testEqualAveragesAreLevel() : void {
        $tournament = self::start(['blue', 'red', 'gold', 'pink']);
        $tournament = self::play($tournament, 'red', 5, 'pink', 0);
        $tournament = self::play($tournament, 'blue', 5, 'gold', 0);
        $tournament = self::play($tournament, 'blue', 5, 'pink', 0);

        self::assertSame([['blue', 'red']], array_slice(self::ties($tournament->table('A')), 0, 1));
    }

    public function testComparesAveragesExactly() : void {
        // As floats, both averages would be 2 to the power of 53
        $tournament = self::start(['blue', 'red', 'gold', 'pink']);
        $tournament = self::play($tournament, 'red', 9_007_199_254_740_993, 'pink', 0);
        $tournament = self::play($tournament, 'blue', 9_007_199_254_740_992, 'gold', 0);
        $tournament = self::play($tournament, 'blue', 9_007_199_254_740_992, 'pink', 0);

        $rows = $tournament->table('A')->rows;

        self::assertSame(['red', 'blue'], [$rows[0]->entrant->id(), $rows[1]->entrant->id()]);
        self::assertSame([1, 2], [$rows[0]->rank, $rows[1]->rank]);
    }

    public function testAnEntrantWithoutAGameCountsAsZeroPerGame() : void {
        $tournament = self::start(['blue', 'gold', 'red']);
        $tournament = self::play($tournament, 'red', 1, 'blue', -2);

        self::assertSame(
            [
                ['red', 1, 1, 1, 0, 0, 3, 1],
                ['gold', 2, 0, 0, 0, 0, 0, 0],
                ['blue', 3, 1, 0, 0, 1, 0, -2],
            ],
            self::rows($tournament->table('A')),
        );
    }

    public function testACorrectedResultLeavesNoTrace() : void {
        $start = self::start(['red', 'blue', 'gold']);

        $wrong = self::play($start, 'red', 7, 'blue', 0);
        $corrected = self::play($wrong, 'red', 1, 'blue', 2);

        $right = self::play($start, 'red', 1, 'blue', 2);
        self::assertSame(self::rows($right->table('A')), self::rows($corrected->table('A')));
    }

    #[DataProvider('sizes')]
    public function testTheTableAddsUpAfterAnyNumberOfCorrections(int $entrants) : void {
        $random = new Randomizer(new Mt19937(2027 + $entrants));
        $start = self::start(range(1, $entrants));

        $corrected = $start;
        $right = $start;
        foreach ($start->games() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            [$first, $second] = $game->entrants;
            $wrong = new Result(
                new SingleResult($first, score: $random->getInt(0, 3)),
                new SingleResult($second, score: $random->getInt(0, 3)),
            );
            $final = new Result(
                new SingleResult($first, score: $random->getInt(0, 3)),
                new SingleResult($second, score: $random->getInt(0, 3)),
            );
            $corrected = $corrected->record($game, $wrong)->record($game, $final);
            $right = $right->record($game, $final);
        }
        $rows = $corrected->table('A')->rows;

        self::assertSame(self::rows($right->table('A')), self::rows($corrected->table('A')));
        self::assertCount($entrants, $rows);
        self::assertSame(array_sum(array_column($rows, 'wins')), array_sum(array_column($rows, 'losses')));
        foreach ($rows as $i => $row) {
            self::assertSame($entrants - 1, $row->games);
            self::assertSame($row->games, $row->wins + $row->draws + $row->losses);
            self::assertSame(3 * $row->wins + $row->draws, $row->points);
            if (0 === $i) {
                self::assertSame(1, $row->rank);

                continue;
            }
            $above = $rows[$i - 1];
            if ([$above->points, $above->score] === [$row->points, $row->score]) {
                self::assertSame($above->rank, $row->rank);
                // The ids are numbered in the order of the seeding
                self::assertGreaterThan($above->entrant->id(), $row->entrant->id());

                continue;
            }
            self::assertGreaterThan([$row->points, $row->score], [$above->points, $above->score]);
            self::assertSame($i + 1, $row->rank);
        }
    }

    /**
     * @return iterable<int,array{int}>
     */
    public static function sizes() : iterable {
        for ($entrants = 2; $entrants <= 16; ++$entrants) {
            yield $entrants => [$entrants];
        }
    }

    /**
     * @param non-empty-list<int> $positions
     * @param list<int>           $points    what the entrant of each position earns
     */
    #[TestWith([[1, 2, 3], [3, 2, 0]])]
    #[TestWith([[1, 1, 3], [3, 3, 0]])]
    #[TestWith([[1, 2, 2], [3, 1, 1]])]
    #[TestWith([[1, 1, 1], [2, 2, 2]])]
    #[TestWith([[1, 2, 3, 4], [3, 2, 1, 0]])]
    #[TestWith([[1, 1, 3, 4], [3, 3, 1, 0]])]
    #[TestWith([[1, 2, 2, 4], [3, 2, 2, 0]])]
    #[TestWith([[1, 2, 3, 3], [3, 2, 1, 1]])]
    #[TestWith([[1, 1, 3, 3], [3, 3, 1, 1]])]
    #[TestWith([[1, 1, 1, 4], [2, 2, 2, 0]])]
    #[TestWith([[1, 2, 2, 2], [3, 1, 1, 1]])]
    #[TestWith([[1, 1, 1, 1], [2, 2, 2, 2]])]
    public function testThoseWhoShareAPositionEarnTheAverageOfThePositionsTheyFillRoundedUp(
        array $positions,
        array $points,
    ) : void {
        self::assertSame($points, self::pointsOfOneGame($positions, new Points()));
    }

    /**
     * @param non-empty-list<int> $positions
     * @param list<int>           $points
     */
    // Fourths and halves below zero are rounded up too, towards zero
    #[TestWith([[1, 2, 3], [-1, -2, -4]])]
    #[TestWith([[1, 1, 3], [-1, -1, -4]])]
    #[TestWith([[1, 2, 2], [-1, -3, -3]])]
    #[TestWith([[1, 1, 1], [-2, -2, -2]])]
    public function testRoundsUpNegativePointsToo(array $positions, array $points) : void {
        self::assertSame($points, self::pointsOfOneGame($positions, new Points(win: -1, second: -2, loss: -4)));
    }

    /**
     * @param non-empty-list<int> $positions
     * @param list<int>           $points
     */
    #[TestWith([[1, 2, 3], [7, 4, 1]])]
    #[TestWith([[1, 2, 3, 4], [7, 4, 2, 1]])]
    #[TestWith([[1, 1, 3, 4], [6, 6, 2, 1]])]
    #[TestWith([[1, 2, 3, 4, 5], [10, 7, 5, 2, -3]])]
    #[TestWith([[1, 1, 1, 4, 4], [8, 8, 8, 0, 0]])]
    #[TestWith([[1, 2, 3, 4, 5, 6], [8, 6, 4, 3, 2, 1]])]
    public function testAGroupCanSetThePointsOfEveryPosition(array $positions, array $points) : void {
        $own = new Points(
            win: 7,
            second: 4,
            third: 2,
            loss: 1,
            largerGames: [[10, 7, 5, 2, -3], [8, 6, 4, 3, 2, 1]],
        );

        self::assertSame($points, self::pointsOfOneGame($positions, $own));
    }

    public function testAnOwnPairingCanMixGamesOfDifferentSizes() : void {
        $pairing = new FixedPairing([[0, 1], [2, 3, 4], [0, 1, 2, 3], [0, 1, 2, 3, 4]]);
        $group = new Group(
            'A',
            ['red', 'blue', 'gold', 'gray', 'pink'],
            $pairing,
            new Points(largerGames: [[9, 6, 4, 2, 0]]),
        );
        $tournament = Tournament::start(new Plan(new Round($group)));

        // A draw of two, then a shared position in every other game
        $tournament = $tournament
            ->record('A-1', self::positions(['red' => 1, 'blue' => 1]))
            ->record('A-2', self::positions(['gold' => 1, 'gray' => 1, 'pink' => 3]))
            ->record('A-3', self::positions(['red' => 1, 'blue' => 2, 'gold' => 2, 'gray' => 4]))
            ->record('A-4', self::positions(['red' => 1, 'blue' => 2, 'gold' => 3, 'gray' => 4, 'pink' => 4]))
        ;

        $points = [];
        foreach ($tournament->table('A')->rows as $row) {
            $points[$row->entrant->id()] = $row->points;
        }
        self::assertEquals(
            ['red' => 1 + 3 + 9, 'blue' => 1 + 2 + 6, 'gold' => 3 + 2 + 4, 'gray' => 3 + 0 + 1, 'pink' => 0 + 1],
            $points,
        );
    }

    #[DataProvider('gameSizes')]
    public function testEveryGameCountsOnceInTheRowOfAnEntrant(int $entrants, int $perGame) : void {
        $random = new Randomizer(new Mt19937(2027 + 100 * $perGame + $entrants));
        $group = new Group(
            'A',
            range(1, $entrants),
            new RoundRobin(entrantsPerGame: $perGame),
            new Points(largerGames: [[5, 4, 3, 2, 0], [6, 5, 4, 3, 2, 0]]),
        );
        $tournament = Tournament::start(new Plan(new Round($group)));

        $counted = [];
        foreach ($tournament->games() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            // Positions that follow from random scores, so that they're often shared
            $scores = array_map(static fn () : int => $random->getInt(0, $perGame), $game->entrants);
            $results = [];
            foreach ($game->entrants as $i => $entrant) {
                $results[] = new SingleResult($entrant, score: $scores[$i]);
                $better = count(array_filter($scores, static fn (int $score) : bool => $score > $scores[$i]));
                $counter = match (true) {
                    count(array_keys($scores, $scores[$i], true)) > 1 => 'draws',
                    0 === $better                                     => 'wins',
                    $better === $perGame - 1                          => 'losses',
                    1 === $better                                     => 'seconds',
                    2 === $better                                     => 'thirds',
                    default                                           => 'losses',
                };
                $counted[$entrant->id()][] = $counter;
            }
            $tournament = $tournament->record($game, new Result(...$results));
        }

        foreach ($tournament->table('A')->rows as $row) {
            $counters = [
                'wins'    => $row->wins,
                'seconds' => $row->seconds,
                'thirds'  => $row->thirds,
                'draws'   => $row->draws,
                'losses'  => $row->losses,
            ];
            $none = ['wins' => 0, 'seconds' => 0, 'thirds' => 0, 'draws' => 0, 'losses' => 0];
            self::assertSame([...$none, ...array_count_values($counted[$row->entrant->id()])], $counters);
            self::assertSame($row->games, array_sum($counters));
        }
    }

    /**
     * @return iterable<string,array{int,int}>
     */
    public static function gameSizes() : iterable {
        foreach (range(2, 6) as $perGame) {
            foreach (range($perGame, 8) as $entrants) {
                yield "{$entrants} entrants, {$perGame} per game" => [$entrants, $perGame];
            }
        }
    }

    public function testCountsSecondAndThirdPositions() : void {
        $group = new Group('A', ['red', 'blue', 'gold', 'gray'], new RoundRobin(entrantsPerGame: 4));
        $tournament = Tournament::start(new Plan(new Round($group)))
            ->record('A-1', self::positions(['red' => 1, 'blue' => 2, 'gold' => 3, 'gray' => 4]))
        ;

        $counters = [];
        foreach ($tournament->table('A')->rows as $row) {
            $counters[$row->entrant->id()] = [$row->wins, $row->seconds, $row->thirds, $row->losses];
        }
        self::assertSame(
            ['red' => [1, 0, 0, 0], 'blue' => [0, 1, 0, 0], 'gold' => [0, 0, 1, 0], 'gray' => [0, 0, 0, 1]],
            $counters,
        );
    }

    public function testRanksPointsPerGameInLargerGames() : void {
        $tournament = Tournament::start(new Plan(new Round(
            new Group('A', ['red', 'blue', 'gold', 'gray'], new RoundRobin(entrantsPerGame: 3)),
        )));
        // red, blue, gold, then red, blue, gray
        $tournament = $tournament
            ->record('A-1', self::positions(['red' => 2, 'blue' => 1, 'gold' => 3]))
            ->record('A-2', self::positions(['red' => 2, 'blue' => 3, 'gray' => 1]))
        ;

        $rows = [];
        foreach ($tournament->table('A')->rows as $row) {
            $rows[] = [$row->entrant->id(), $row->rank, $row->games, $row->points];
        }

        // gray has 3 per game, red 2 although it has more points, blue 1.5
        self::assertSame([['gray', 1, 1, 3], ['red', 2, 2, 4], ['blue', 3, 2, 3], ['gold', 4, 1, 0]], $rows);
    }

    /**
     * @param non-empty-list<int> $positions
     *
     * @return list<int> what each earns in a group that plays one game, in the order of the positions given
     */
    private static function pointsOfOneGame(array $positions, Points $points) : array {
        $entrants = range(1, count($positions));
        $group = new Group('A', $entrants, new RoundRobin(entrantsPerGame: count($positions)), $points);
        $results = array_map(
            static fn (int $entrant, int $position) : SingleResult => new SingleResult($entrant, position: $position),
            $entrants,
            $positions,
        );

        $table = Tournament::start(new Plan(new Round($group)))->record('A-1', new Result(...$results))->table('A');

        $earned = [];
        foreach ($table->rows as $row) {
            $earned[$row->entrant->id()] = $row->points;
        }
        ksort($earned);

        return array_values($earned);
    }

    /**
     * @param array<string,int> $positions by entrant
     */
    private static function positions(array $positions) : Result {
        $results = [];
        foreach ($positions as $entrant => $position) {
            $results[] = new SingleResult($entrant, position: $position);
        }

        return new Result(...$results);
    }

    /**
     * @param array<int|string> $entrants
     */
    private static function start(array $entrants) : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', $entrants, new RoundRobin()))));
    }

    /**
     * Records the scores of the game in which the two meet.
     */
    private static function play(
        Tournament $tournament,
        string $first,
        int $firstScore,
        string $second,
        int $secondScore,
    ) : Tournament {
        foreach ($tournament->games() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            if ([] === array_diff([$first, $second], self::ids($game->entrants))) {
                return $tournament->record($game, new Result(
                    new SingleResult($first, score: $firstScore),
                    new SingleResult($second, score: $secondScore),
                ));
            }
        }
        self::fail("{$first} and {$second} don't meet.");
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_values(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants));
    }

    /**
     * @return list<list<int|string>>
     */
    private static function ties(Table $table) : array {
        return array_map(self::ids(...), $table->ties());
    }

    /**
     * @return list<list<int|string>>
     */
    private static function rows(Table $table) : array {
        return array_map(
            static fn (TableRow $row) : array => [
                $row->entrant->id(),
                $row->rank,
                $row->games,
                $row->wins,
                $row->draws,
                $row->losses,
                $row->points,
                $row->score,
            ],
            $table->rows,
        );
    }
}
