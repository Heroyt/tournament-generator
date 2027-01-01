<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Round;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class RoundRobinTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testEveryoneMeetsEveryoneOnceInEveryPass(int $entrants, int $passes) : void {
        $games = self::games(range(1, $entrants), $passes);
        $pairs = max(1, intdiv($entrants * ($entrants - 1), 2));

        self::assertCount($passes * $pairs, $games);
        foreach (array_chunk($games, $pairs) as $pass) {
            $met = [];
            foreach ($pass as $game) {
                // With an odd number somebody has a break, which is not a game
                self::assertCount(2, $game);
                [$first, $second] = $game;
                self::assertNotSame($first, $second);
                $met[min($first, $second) . ' and ' . max($first, $second)] = true;
            }
            self::assertCount($pairs, $met);
        }
    }

    /**
     * The guaranteed rest also holds over the border of two passes,
     * so from 5 entrants on nobody plays twice in a row there either.
     */
    #[DataProvider('sizes')]
    public function testEveryoneGetsTheGuaranteedRest(int $entrants, int $passes) : void {
        $guaranteed = max(0, (int) floor(($entrants - 3) / 2));

        $previous = [];
        $tooSoon = [];
        foreach (self::games(range(1, $entrants), $passes) as $number => $game) {
            foreach ($game as $entrant) {
                if (isset($previous[$entrant]) && $number - $previous[$entrant] - 1 < $guaranteed) {
                    $tooSoon[] = "Entrant {$entrant} plays again too soon, in game " . ($number + 1) . '.';
                }
                $previous[$entrant] = $number;
            }
        }

        self::assertSame([], $tooSoon);
    }

    /**
     * @return iterable<string,array{int,int}>
     */
    public static function sizes() : iterable {
        foreach (range(2, 20) as $entrants) {
            foreach ([1, 2, 3] as $passes) {
                yield "{$entrants} entrants, {$passes} passes" => [$entrants, $passes];
            }
        }
    }

    #[DataProvider('largerSizes')]
    public function testEveryCombinationPlaysOnceInEveryPass(int $entrants, int $perGame, int $passes) : void {
        $games = self::games(range(1, $entrants), $passes, $perGame);
        // n choose k
        $combinations = 1;
        for ($i = 1; $i <= $perGame; ++$i) {
            $combinations = intdiv($combinations * ($entrants - $perGame + $i), $i);
        }

        self::assertCount($passes * $combinations, $games);
        foreach (array_chunk($games, max(1, $combinations)) as $pass) {
            $met = [];
            foreach ($pass as $game) {
                self::assertCount($perGame, array_unique($game));
                sort($game);
                $met[implode(' ', $game)] = true;
            }
            self::assertCount($combinations, $met);
        }
    }

    /**
     * What the order of larger games guarantees: whoever plays twice in a row couldn't be spared, because every
     * game that was left in the pass had one of those who had just played.
     */
    #[DataProvider('largerSizes')]
    public function testSomebodyPlaysTwiceInARowOnlyIfEveryGameLeftWouldDoTheSame(
        int $entrants,
        int $perGame,
        int $passes,
    ) : void {
        $games = self::games(range(1, $entrants), $passes, $perGame);
        $inPass = intdiv(count($games), $passes);

        $avoidable = [];
        for ($number = 1; $number < count($games); ++$number) {
            if ([] === array_intersect($games[$number - 1], $games[$number])) {
                continue;
            }
            $leftInPass = array_slice($games, $number, $inPass - $number % $inPass);
            if (array_any($leftInPass, static fn (array $game) : bool => [] === array_intersect($games[$number - 1], $game))) {
                $avoidable[] = 'Game ' . ($number + 1) . ' could have been another one.';
            }
        }

        self::assertSame([], $avoidable);
    }

    /**
     * @param positive-int $entrants
     */
    #[DataProvider('largerSizes')]
    public function testNobodyFallsFarBehindInTheOrderOfLargerGames(int $entrants, int $perGame, int $passes) : void {
        $played = array_fill(1, $entrants, 0);
        $furthest = 0;
        foreach (self::games(range(1, $entrants), $passes, $perGame) as $game) {
            foreach ($game as $entrant) {
                ++$played[$entrant];
            }
            $furthest = max($furthest, max($played) - min($played));
        }

        self::assertLessThanOrEqual(3, $furthest);
    }

    /**
     * @return iterable<string,array{int,int,int}>
     */
    public static function largerSizes() : iterable {
        foreach ([3, 4] as $perGame) {
            foreach (range($perGame, 12) as $entrants) {
                foreach ([1, 2, 3] as $passes) {
                    yield "{$entrants} entrants, {$perGame} per game, {$passes} passes" => [$entrants, $perGame, $passes];
                }
            }
        }
        foreach (range(5, 8) as $entrants) {
            yield "{$entrants} entrants, 5 per game" => [$entrants, 5, 1];
        }
    }

    /**
     * Nobody plays three games in a row, unless every three of the games share an entrant, so that no order of these
     * games has none. With two per game, that's never so from 3 entrants on.
     */
    #[DataProvider('smallSizes')]
    public function testNobodyPlaysThreeGamesInARowIfThatCanBeAvoided(int $entrants, int $perGame, int $passes) : void {
        $games = self::games(range(1, $entrants), $passes, $perGame);

        $inARow = [];
        for ($number = 2; $number < count($games); ++$number) {
            if ([] !== array_intersect($games[$number - 2], $games[$number - 1], $games[$number])) {
                $inARow[] = $number + 1;
            }
        }
        if (2 !== $perGame && [] !== $inARow) {
            foreach ($games as $first) {
                foreach ($games as $second) {
                    foreach ($games as $third) {
                        if ($first !== $second && $first !== $third && $second !== $third) {
                            self::assertNotSame([], array_intersect($first, $second, $third), 'There could be an order.');
                        }
                    }
                }
            }

            return;
        }

        self::assertSame([], $inARow);
    }

    /**
     * @return iterable<string,array{int,int,int}>
     */
    public static function smallSizes() : iterable {
        foreach ([2, 3] as $perGame) {
            foreach (range(3, 8) as $entrants) {
                foreach ([1, 2, 3] as $passes) {
                    yield "{$entrants} entrants, {$perGame} per game, {$passes} passes" => [$entrants, $perGame, $passes];
                }
            }
        }

        // Hundreds of games, of which only the last ones have to be ordered anew
        yield '12 entrants, 5 per game' => [12, 5, 1];

        yield '12 entrants, 5 per game, 2 passes' => [12, 5, 2];
    }

    public function testThreeEntrantsMeetInTheSameOrderInEveryPass() : void {
        self::assertSame(
            [[1, 3], [2, 3], [1, 2], [1, 3], [2, 3], [1, 2]],
            self::games([1, 2, 3], passes: 2),
        );
    }

    #[TestWith([8])]
    #[TestWith([9])]
    #[TestWith([10])]
    #[TestWith([11])]
    #[TestWith([12])]
    public function testFromEightEntrantsNobodyPlaysTwoGamesOfThreeInARow(int $entrants) : void {
        $games = self::games(range(1, $entrants), 2, 3);

        $previous = [];
        foreach ($games as $game) {
            self::assertSame([], array_intersect($previous, $game));
            $previous = $game;
        }
    }

    public function testLargerGamesStartWithTheStrongestAndThenThoseWhoHaveNotPlayed() : void {
        self::assertSame(
            [['a', 'b', 'c'], ['d', 'e', 'f']],
            array_slice(self::games(['a', 'b', 'c', 'd', 'e', 'f'], perGame: 3), 0, 2),
        );
    }

    public function testTheOrderOfTheEntrantsIsTheirSeeding() : void {
        self::assertSame(
            [['a', 'd'], ['b', 'c'], ['b', 'd'], ['a', 'c'], ['c', 'd'], ['a', 'b']],
            self::games(['a', 'b', 'c', 'd']),
        );
        self::assertSame(
            [['d', 'a'], ['c', 'b'], ['c', 'a'], ['d', 'b'], ['b', 'a'], ['d', 'c']],
            self::games(['d', 'c', 'b', 'a']),
        );
    }

    public function testTheSeedShufflesNothing() : void {
        $plan = new Plan(new Round(new Group('A', range(1, 7), new RoundRobin())));

        self::assertEquals(
            Tournament::start($plan, seed: 1)->games(),
            Tournament::start($plan, seed: 2)->games(),
        );
    }

    /**
     * @param list<int|string> $entrants
     *
     * @return list<list<int|string>> the ids of who meets in each game
     */
    private static function games(array $entrants, int $passes = 1, int $perGame = 2) : array {
        $points = new Points(largerGames: [[4, 3, 2, 1, 0]]);
        $plan = new Plan(new Round(new Group('A', $entrants, new RoundRobin($passes, $perGame), $points)));

        return array_map(static function (Game $game) : array {
            self::assertTrue($game->allEntrantsKnown());

            return array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->entrants);
        }, Tournament::start($plan, seed: 2027)->games());
    }
}
