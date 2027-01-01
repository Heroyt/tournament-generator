<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\GamesThatFit;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Plan;
use TournamentGenerator\Round;
use TournamentGenerator\Tournament;

/**
 * How many games everyone can play in a given time, asked without a tournament.
 *
 * @internal
 */
#[CoversNothing]
final class GamesThatFitTest extends TestCase
{
    private const int PER_GAME = 10;
    private const int BREAK = 2;

    public function testAnswersForAnHourWithSevenEntrantsInGamesOfThree() : void {
        $fit = GamesPerEntrant::mostThatFit(60, entrants: 7, perGame: 15, entrantsPerGame: 3);

        // Four games of three are 12 places: five entrants play twice, two play once
        self::assertEquals(new GamesThatFit(gamesPerEntrant: 2, games: 4, minutes: 60, playingFewer: 2), $fit);
        self::assertNull(GamesPerEntrant::mostThatFit(59, entrants: 7, perGame: 15, entrantsPerGame: 3));
    }

    /**
     * The answer is what a tournament of the pairing really has, and one game more for everybody doesn't fit.
     */
    #[DataProvider('sizes')]
    public function testAgreesWithTheGamesThatAreReallyMade(int $size) : void {
        foreach (range($size, 20) as $entrants) {
            $played = [];
            foreach ([0, 9, 10, 22, 34, 58, 130, 250] as $minutes) {
                $fit = GamesPerEntrant::mostThatFit($minutes, $entrants, self::PER_GAME, self::BREAK, $size);
                $case = "{$entrants} entrants, {$minutes} minutes";

                if (null === $fit) {
                    foreach ([1, 2] as $each) {
                        $tournament = $played[$each] ??= self::played($entrants, $each, $size);
                        self::assertTrue(
                            null === $tournament || $tournament->totalMinutes(self::PER_GAME, self::BREAK) > $minutes,
                            "{$case}: {$each} games each fit.",
                        );
                    }

                    continue;
                }
                $each = $fit->gamesPerEntrant;
                $tournament = $played[$each] ??= self::played($entrants, $each, $size);
                self::assertNotNull($tournament, $case);
                self::assertCount($fit->games, $tournament->games(), $case);
                self::assertCount($fit->playingFewer, $tournament->playingFewer('A'), $case);
                self::assertSame($tournament->totalMinutes(self::PER_GAME, self::BREAK), $fit->minutes, $case);
                self::assertLessThanOrEqual($minutes, $fit->minutes, $case);

                $games = [];
                foreach ($tournament->games() as $game) {
                    foreach ($game->entrants as $entrant) {
                        self::assertInstanceOf(Entrant::class, $entrant);
                        $games[$entrant->id()] = ($games[$entrant->id()] ?? 0) + 1;
                    }
                }
                self::assertCount($entrants, $games, $case);
                self::assertSame([], array_diff($games, [$each, $each - 1]), $case);

                $more = $played[$each + 1] ??= self::played($entrants, $each + 1, $size);
                self::assertNotNull($more, $case);
                self::assertGreaterThan($minutes, $more->totalMinutes(self::PER_GAME, self::BREAK), $case);
            }
        }
    }

    /**
     * @return iterable<string,array{int}>
     */
    public static function sizes() : iterable {
        foreach ([2, 3, 4] as $size) {
            yield "{$size} in one game" => [$size];
        }
    }

    public function testWithoutTimePerGameOnlyTheLimitsOfTheLibraryEndIt() : void {
        self::assertSame(1000, GamesPerEntrant::mostThatFit(0, 4, 0)?->gamesPerEntrant);
        // 60000 places in the games of one group are 15000 games of four
        self::assertSame(15_000, GamesPerEntrant::mostThatFit(0, 100, 0, entrantsPerGame: 4)?->games);
    }

    #[TestWith([60, 2, 10, 0, 3, 'One game needs 3 entrants, there are only 2.'])]
    #[TestWith([60, 4, 10, 0, 1, 'A game needs at least two entrants, not 1.'])]
    #[TestWith([60, 1001, 10, 0, 3, 'a group has at most 1000 entrants'])]
    #[TestWith([-1, 4, 10, 0, 2, "Minutes can't be negative: -1 available, 10 per game, 0 between games."])]
    #[TestWith([60, 4, 10, -2, 2, "Minutes can't be negative"])]
    #[TestWith([60, 4, 1_000_001, 0, 2, 'Minutes are at most 1000000'])]
    public function testRefusesWhatNoGroupCanHave(
        int $minutes,
        int $entrants,
        int $perGame,
        int $betweenGames,
        int $size,
        string $message,
    ) : void {
        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage($message);
        GamesPerEntrant::mostThatFit($minutes, $entrants, $perGame, $betweenGames, $size);
    }

    /**
     * @return null|Tournament null if the pairing refuses it
     */
    private static function played(int $entrants, int $each, int $size) : ?Tournament {
        try {
            return Tournament::start(
                new Plan(new Round(new Group('A', range(1, $entrants), new GamesPerEntrant($each, $size)))),
                seed: 2027,
            );
        } catch (InvalidPlanException) {
            return null;
        }
    }
}
