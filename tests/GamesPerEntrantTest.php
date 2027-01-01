<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class GamesPerEntrantTest extends TestCase
{
    /**
     * For two per game: everyone plays as often as asked, how often any two meet differs by at most one, and the rest
     * is the one that everyone against everyone guarantees.
     */
    #[DataProvider('sizesOfTwo')]
    public function testGamesOfTwo(int $entrants, int $games) : void {
        // So from 5 entrants on nobody plays twice in a row
        $guaranteed = max($entrants < 5 ? 0 : 1, intdiv($entrants - 3, 2));

        foreach ([2027, 1] as $seed) {
            $tournament = self::start($entrants, $games, 2, $seed);
            $meetings = self::meetings($tournament);
            self::assertEveryoneGetsTheGames($tournament, $entrants, $games, 2);

            $met = self::timesMet($meetings, $entrants);
            self::assertLessThanOrEqual(1, max($met) - min($met));
            // So nobody meets the same opponent twice as long as there are enough others
            if ($games <= $entrants - 1) {
                self::assertLessThanOrEqual(1, max($met));
            }

            $previous = [];
            $tooSoon = [];
            foreach ($meetings as $number => $game) {
                foreach ($game as $entrant) {
                    if (isset($previous[$entrant]) && $number - $previous[$entrant] - 1 < $guaranteed) {
                        $tooSoon[] = "Entrant {$entrant} plays again too soon, in game " . ($number + 1) . '.';
                    }
                    $previous[$entrant] = $number;
                }
            }
            self::assertSame([], $tooSoon);
        }
    }

    /**
     * Every size up to 40, with few games and, for two per game, about as many as there are opponents and more than
     * twice as many. Larger games take longer to make, so only some of the big sizes have that many.
     *
     * @return iterable<string,array{int,int}>
     */
    public static function sizesOfTwo() : iterable {
        foreach (range(2, 40) as $entrants) {
            foreach (self::numbersOfGames($entrants, 2, true) as $games) {
                yield "{$entrants} entrants, {$games} games" => [$entrants, $games];
            }
        }
    }

    /**
     * For three or four per game: everyone plays as often as asked, two meet at most once more often than can't be
     * avoided, and whoever plays twice in a row couldn't be spared: every game that was left had one of those who had
     * just played.
     */
    #[DataProvider('largerSizes')]
    public function testLargerGames(int $entrants, int $perGame, int $games) : void {
        // Somebody meets the others games * (perGame - 1) times, so some two have to meet so often, rounded up
        $unavoidable = intdiv($games * ($perGame - 1) + $entrants - 2, $entrants - 1);

        foreach ([2027, 1] as $seed) {
            $tournament = self::start($entrants, $games, $perGame, $seed);
            $meetings = self::meetings($tournament);
            self::assertEveryoneGetsTheGames($tournament, $entrants, $games, $perGame);
            self::assertLessThanOrEqual($unavoidable + 1, max(self::timesMet($meetings, $entrants)));

            $avoidable = [];
            for ($number = 1; $number < count($meetings); ++$number) {
                $previous = $meetings[$number - 1];
                if ([] === array_intersect($previous, $meetings[$number])) {
                    continue;
                }
                $left = array_slice($meetings, $number);
                if (array_any($left, static fn (array $game) : bool => [] === array_intersect($previous, $game))) {
                    $avoidable[] = 'Game ' . ($number + 1) . ' could have been another one.';
                }
            }
            self::assertSame([], $avoidable);
        }
    }

    /**
     * @return iterable<string,array{int,int,int}>
     */
    public static function largerSizes() : iterable {
        foreach ([3, 4] as $perGame) {
            foreach (range($perGame, 40) as $entrants) {
                foreach (self::numbersOfGames($entrants, $perGame, in_array($entrants, [13, 22, 40], true)) as $games) {
                    yield "{$entrants} entrants, {$games} games of {$perGame}" => [$entrants, $perGame, $games];
                }
            }
        }
    }

    /**
     * @return list<int> every number for the small sizes, without 1 where that leaves somebody without a game
     */
    private static function numbersOfGames(int $entrants, int $perGame, bool $many) : array {
        $numbers = match (true) {
            $entrants <= 8 => range(1, 2 * $entrants + 3),
            $many          => [1, 2, 3, $entrants - 2, $entrants - 1, $entrants, 2 * $entrants + 1],
            default        => [1, 2, 3, 5],
        };

        return array_values(
            array_filter($numbers, static fn (int $games) : bool => $games > 1 || 0 === $entrants % $perGame)
        );
    }

    /**
     * Whatever chance draws: nobody plays three games in a row, unless every three of the games share an entrant, so
     * that no order of these games has none. And two games in a row share an entrant only if every game left does.
     */
    #[DataProvider('smallSizes')]
    public function testNobodyPlaysThreeGamesInARowIfThatCanBeAvoided(int $entrants, int $perGame) : void {
        $broken = [];
        foreach (range(1, 6) as $games) {
            if (1 === $games && 0 !== $entrants % $perGame) {
                continue;
            }
            foreach (range(1, 100) as $seed) {
                $meetings = self::meetings(self::start($entrants, $games, $perGame, $seed));
                if (self::hasThreeInARow($meetings) && !self::everyThreeShareAnEntrant($meetings)) {
                    $broken[] = "{$games} games, seed {$seed}: somebody plays three games in a row.";
                }
                // The order with two per game has its own rest, see testGamesOfTwo()
                for ($number = 1; 2 !== $perGame && $number < count($meetings); ++$number) {
                    $previous = $meetings[$number - 1];
                    if (
                        [] !== array_intersect($previous, $meetings[$number])
                        && array_any(
                            array_slice($meetings, $number),
                            static fn (array $game) : bool => [] === array_intersect($previous, $game),
                        )
                    ) {
                        $broken[] = "{$games} games, seed {$seed}: game " . ($number + 1) . ' could have been another one.';
                    }
                }
            }
        }

        self::assertSame([], $broken);
    }

    /**
     * @return iterable<string,array{int,int}>
     */
    public static function smallSizes() : iterable {
        foreach ([2, 3] as $perGame) {
            foreach (range(3, 10) as $entrants) {
                yield "{$entrants} entrants, {$perGame} per game" => [$entrants, $perGame];
            }
        }
    }

    /**
     * In larger groups too many games to draw them all, and an order that has to change near its end.
     */
    #[TestWith([9, 3, 7])]
    #[TestWith([12, 4, 13])]
    #[TestWith([20, 4, 13])]
    public function testNobodyPlaysThreeGamesInARowInLargerGroups(int $entrants, int $perGame, int $games) : void {
        foreach (range(1, 20) as $seed) {
            self::assertFalse(
                self::hasThreeInARow(self::meetings(self::start($entrants, $games, $perGame, $seed))),
                "Seed {$seed}.",
            );
        }
    }

    #[TestWith([5, 3, 2])]
    #[TestWith([4, 3, 1])]
    #[TestWith([3, 2, 1])]
    #[TestWith([11, 4, 3])]
    public function testRefusesIfSomebodyWouldPlayNoGame(int $entrants, int $perGame, int $without) : void {
        $plan = new Plan(new Round(new Group('A', range(1, $entrants), new GamesPerEntrant(1, $perGame))));

        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage(
            "Group 'A': {$without} of {$entrants} entrants would play no game, with 1 game each and {$perGame} in one "
            . 'game. 2 or more games each would work.'
        );

        Tournament::start($plan);
    }

    public function testOneGameEachWorksIfItWorksOutAndSoDoTwoOtherwise() : void {
        self::assertCount(2, self::start(6, 1, 3)->games());
        self::assertSame([], self::start(6, 1, 3)->playingFewer('A'));
        // Five play two games of three: three games, and two play one of them
        self::assertCount(3, self::start(5, 2, 3)->games());
        self::assertCount(1, self::start(5, 2, 3)->playingFewer('A'));
    }

    public function testSeveralEntrantsCanPlayOneGameFewer() : void {
        self::assertCount(2, self::start(5, 4, 3)->playingFewer('A'));
    }

    public function testWithFiveEntrantsAndThreeGamesOnePlaysTwo() : void {
        $tournament = self::start(5, 3);

        self::assertCount(7, $tournament->games());
        self::assertCount(1, $tournament->playingFewer('A'));
    }

    public function testWhoPlaysOneFewerIsDrawnWithTheSeed() : void {
        $drawn = [];
        foreach (range(1, 40) as $seed) {
            foreach ([2 => 3, 3 => 2] as $perGame => $games) {
                [$fewer] = self::ids(self::start(5, $games, $perGame, $seed)->playingFewer('A'));
                $drawn[$perGame][$fewer] = true;
            }
        }

        self::assertCount(5, $drawn[2]);
        self::assertCount(5, $drawn[3]);
    }

    public function testNamesWhoPlaysFewerWithTheObjectsOfTheApplication() : void {
        $teams = array_map(static fn (int $id) : Team => new Team($id, "Team {$id}"), range(1, 5));
        $group = new Group('A', $teams, new GamesPerEntrant(3));
        $tournament = Tournament::start(new Plan(new Round($group)), seed: 2027);

        $fewer = $tournament->playingFewer($group);

        self::assertCount(1, $fewer);
        self::assertContains($fewer[0], $teams);
        self::assertSame($fewer, $tournament->playingFewer('A'));
    }

    public function testNamesWhoPlaysFewerInTheGamesOfAnOwnPairing() : void {
        $plan = new Plan(new Round(new Group(7, ['red', 'blue', 'gold', 'gray'], new FixedPairing([[0, 3], [0, 1], [2, 3]]))));

        self::assertSame(['blue', 'gold'], self::ids(Tournament::start($plan)->playingFewer(7)));
    }

    public function testNamesNobodyIfEveryonePlaysTheSame() : void {
        self::assertSame([], self::start(6, 3)->playingFewer('A'));
    }

    public function testRefusesToNameWhoPlaysFewerInAnUnknownGroup() : void {
        $tournament = self::start(5, 3);

        $this->expectException(UnknownGroupException::class);
        $this->expectExceptionMessage("The tournament has no group 'B'.");

        $tournament->playingFewer('B');
    }

    public function testTheSameSeedGivesTheSameGames() : void {
        foreach ([2, 3, 4] as $perGame) {
            self::assertEquals(
                self::start(11, 5, $perGame, 2027)->games(),
                self::start(11, 5, $perGame, 2027)->games(),
            );
        }
    }

    public function testDifferentSeedsGiveOtherGames() : void {
        foreach ([2, 3, 4] as $perGame) {
            $schedules = [];
            foreach (range(1, 10) as $seed) {
                $schedules[serialize(self::meetings(self::start(11, 5, $perGame, $seed)))] = true;
            }

            self::assertCount(10, $schedules, "Games of {$perGame}.");
        }
    }

    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function testAnotherGroupInThePlanDoesNotChangeTheGamesOfAGroup(int $perGame) : void {
        $group = new Group('A', range(1, 9), new GamesPerEntrant(5, $perGame));
        $other = new Group('B', range(10, 18), new GamesPerEntrant(5, $perGame));
        $alone = Tournament::start(new Plan(new Round($group)), seed: 2027);
        $together = Tournament::start(new Plan(new Round($other, $group)), seed: 2027);

        self::assertEquals($alone->games('A'), $together->games('A'));
        // And two groups don't get the same draw
        self::assertNotSame(
            array_column($together->games('A'), 'spots'),
            array_column($together->games('B'), 'spots'),
        );
    }

    #[TestWith([5, 3, 2, "5 entrants can't all play 3 games when 2 play in one. 2 or 4 games each would work."])]
    #[TestWith([5, 1, 2, "5 entrants can't all play 1 game when 2 play in one. 2 games each would work."])]
    #[TestWith([4, 5, 3, "4 entrants can't all play 5 games when 3 play in one. 3 or 6 games each would work."])]
    #[TestWith([10, 7, 4, "10 entrants can't all play 7 games when 4 play in one. 6 or 8 games each would work."])]
    public function testStrictRefusesUnevenNumbersAndNamesTheNearestThatWork(
        int $entrants,
        int $games,
        int $perGame,
        string $message,
    ) : void {
        $plan = new Plan(new Round(new Group('A', range(1, $entrants), new GamesPerEntrant($games, $perGame, strict: true))));

        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage("Group 'A': {$message}");

        Tournament::start($plan);
    }

    public function testStrictAllowsExactlyTheNumbersThatWorkOutEvenly() : void {
        foreach ([2, 3, 4] as $perGame) {
            foreach ([...range($perGame, 12), 39, 40] as $entrants) {
                foreach (range(1, 6) as $games) {
                    $plan = new Plan(new Round(
                        new Group('A', range(1, $entrants), new GamesPerEntrant($games, $perGame, strict: true))
                    ));

                    try {
                        Tournament::start($plan, seed: 2027);
                        $refused = false;
                    } catch (InvalidPlanException) {
                        $refused = true;
                    }

                    self::assertSame(
                        0 !== $entrants * $games % $perGame,
                        $refused,
                        "{$entrants} entrants, {$games} games of {$perGame}.",
                    );
                }
            }
        }
    }

    #[TestWith([0, 2, 'Everyone has to play at least one game, not 0.'])]
    #[TestWith([-3, 2, 'Everyone has to play at least one game, not -3.'])]
    #[TestWith([3, 1, 'A game needs at least two entrants, not 1.'])]
    public function testRefusesSettingsThatMakeNoGames(int $games, int $perGame, string $message) : void {
        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage($message);

        new GamesPerEntrant($games, $perGame);
    }

    public function testRefusesAGroupSmallerThanOneGame() : void {
        $plan = new Plan(new Round(new Group('A', [1, 2, 3], new GamesPerEntrant(2, 4))));

        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage("Group 'A': One game needs 4 entrants, there are only 3.");

        Tournament::start($plan);
    }

    /**
     * Five entrants with three games: one plays two. If every game is drawn, everyone has one point per game.
     */
    public function testTheTableCountsPerGameSoFewerGamesAreNoDisadvantage() : void {
        $tournament = self::start(5, 3);

        foreach ($tournament->games() as $game) {
            $tournament = $tournament->record($game, self::resultWonBy($game, null));
            $played = array_filter($tournament->table('A')->rows, static fn (TableRow $row) : bool => $row->games > 0);

            self::assertSame([1], array_values(array_unique(array_column($played, 'rank'))));
        }
        self::assertCount(1, $tournament->table('A')->ties());
    }

    /**
     * The one who plays fewer wins everything and leads from the first game on, also at the end, when others have as
     * many points or more from their three games.
     */
    public function testTheTableRanksByPointsPerGameInTheMiddleOfTheRoundAndAtItsEnd() : void {
        $tournament = self::start(5, 3);
        [$short] = self::ids($tournament->playingFewer('A'));
        // Somebody else, who wins everything the short one isn't part of
        $busy = 1 === $short ? 2 : 1;

        $shortHasPlayed = false;
        foreach ($tournament->games() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            $ids = self::ids($game->entrants);
            $shortHasPlayed = $shortHasPlayed || in_array($short, $ids, true);
            $winner = in_array($short, $ids, true) ? $short : (in_array($busy, $ids, true) ? $busy : $ids[0]);
            $tournament = $tournament->record($game, self::resultWonBy($game, $winner, $winner === $short ? 5 : 1));
            if ($shortHasPlayed) {
                self::assertSame($short, $tournament->table('A')->rows[0]->entrant->id());
            }
        }

        [$first, $second] = $tournament->table('A')->rows;
        self::assertSame([$short, 2, 6], [$first->entrant->id(), $first->games, $first->points]);
        self::assertSame([$busy, 3], [$second->entrant->id(), $second->games]);
        self::assertGreaterThanOrEqual($first->points, $second->points);
    }

    /**
     * @param list<list<int|string>> $meetings
     */
    private static function hasThreeInARow(array $meetings) : bool {
        for ($i = 2; $i < count($meetings); ++$i) {
            if ([] !== array_intersect($meetings[$i - 2], $meetings[$i - 1], $meetings[$i])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<list<int|string>> $meetings
     */
    private static function everyThreeShareAnEntrant(array $meetings) : bool {
        foreach ($meetings as $i => $first) {
            foreach (array_slice($meetings, $i + 1, preserve_keys: true) as $j => $second) {
                foreach (array_slice($meetings, $j + 1) as $third) {
                    if ([] === array_intersect($first, $second, $third)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private static function assertEveryoneGetsTheGames(Tournament $tournament, int $entrants, int $games, int $perGame) : void {
        $played = array_fill(1, $entrants, 0);
        $broken = [];
        foreach (self::meetings($tournament) as $number => $game) {
            if ($perGame !== count(array_unique($game))) {
                $broken[] = $number + 1;
            }
            foreach ($game as $entrant) {
                ++$played[$entrant];
            }
        }
        self::assertSame([], $broken, "Games without {$perGame} different entrants.");

        // As few as possible play one game fewer, and they're named
        $short = $entrants * $games % $perGame;
        $fewer = array_keys($played, $games - 1, true);
        self::assertCount(intdiv($entrants * $games, $perGame), $tournament->games());
        self::assertCount($entrants - $short, array_keys($played, $games, true));
        self::assertCount($short, $fewer);
        self::assertSame($fewer, self::ids($tournament->playingFewer('A')));
    }

    /**
     * @param null|int|string $winner null for a draw
     */
    private static function resultWonBy(Game $game, int|string|null $winner, int $score = 1) : Result {
        self::assertTrue($game->allEntrantsKnown());

        return new Result(...array_map(
            static fn (Entrant $entrant) : SingleResult => new SingleResult(
                $entrant,
                score: null === $winner || $entrant->id() === $winner ? $score : 0,
            ),
            $game->entrants,
        ));
    }

    private static function start(int $entrants, int $games, int $perGame = 2, int $seed = 2027) : Tournament {
        $plan = new Plan(new Round(new Group('A', range(1, $entrants), new GamesPerEntrant($games, $perGame))));

        return Tournament::start($plan, seed: $seed);
    }

    /**
     * @return list<list<int|string>> the ids of who meets in each game
     */
    private static function meetings(Tournament $tournament) : array {
        return array_map(static function (Game $game) : array {
            self::assertTrue($game->allEntrantsKnown());

            return self::ids($game->entrants);
        }, $tournament->games());
    }

    /**
     * @param list<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants);
    }

    /**
     * @param list<list<int|string>> $meetings
     *
     * @return non-empty-list<int> how often each two of the entrants 1 to n meet
     */
    private static function timesMet(array $meetings, int $entrants) : array {
        $met = [];
        for ($a = 1; $a < $entrants; ++$a) {
            for ($b = $a + 1; $b <= $entrants; ++$b) {
                $met["{$a} {$b}"] = 0;
            }
        }
        foreach ($meetings as $game) {
            sort($game);
            foreach ($game as $i => $first) {
                foreach (array_slice($game, $i + 1) as $second) {
                    ++$met["{$first} {$second}"];
                }
            }
        }
        self::assertNotEmpty($met);

        return array_values($met);
    }
}
