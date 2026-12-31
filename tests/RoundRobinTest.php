<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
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
                self::assertCount(2, $game->entrants);
                [$first, $second] = $game->entrants;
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
            foreach ($game->entrants as $entrant) {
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

    public function testTheOrderOfTheEntrantsIsTheirSeeding() : void {
        self::assertSame(
            [['a', 'd'], ['b', 'c'], ['b', 'd'], ['a', 'c'], ['c', 'd'], ['a', 'b']],
            array_map(static fn (Game $game) : array => $game->entrants, self::games(['a', 'b', 'c', 'd'])),
        );
        self::assertSame(
            [['d', 'a'], ['c', 'b'], ['c', 'a'], ['d', 'b'], ['b', 'a'], ['d', 'c']],
            array_map(static fn (Game $game) : array => $game->entrants, self::games(['d', 'c', 'b', 'a'])),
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
     * @return list<Game>
     */
    private static function games(array $entrants, int $passes = 1) : array {
        $plan = new Plan(new Round(new Group('A', $entrants, new RoundRobin($passes))));

        return Tournament::start($plan, seed: 2027)->games();
    }
}
