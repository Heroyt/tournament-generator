<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TimelineEntrant;
use TournamentGenerator\TimelineGame;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;

/**
 * When the games of a tournament are played.
 *
 * @internal
 */
#[CoversNothing]
final class TimelineTest extends TestCase
{
    public function testEveryGameStartsAfterTheOneBeforeItAndItsBreak() : void {
        $timeline = self::day()->timeline(perGame: 10, betweenGames: 2, betweenRounds: 15);

        // The longer break comes instead of the shorter one before the second round
        self::assertSame(
            [['A-1', 0, 10], ['A-2', 12, 22], ['A-3', 24, 34], ['A-4', 36, 46], ['F-1', 61, 71]],
            self::times($timeline->games),
        );
        self::assertSame(71, $timeline->minutes);
        self::assertSame(71, self::day()->totalMinutes(10, 2, 15));
    }

    public function testSaysForEveryEntrantWhenTheyPlayAndHowLongTheyWait() : void {
        $timeline = self::day()->timeline(10, 2, 15);

        // ann plays A-1, A-2, A-4 and F-1: the longest wait is the break before the final, from 46 to 61
        // bob plays A-1 and F-1, with the three other games between
        self::assertSame(
            [
                ['ann', 0, 71, 15, 1, 2],
                ['bob', 0, 71, 51, 3, 1],
                ['cid', 12, 34, 2, 0, 2],
                ['dee', 24, 46, 2, 0, 2],
            ],
            array_map(self::figures(...), $timeline->entrants),
        );
        self::assertSame($timeline->entrants[2], $timeline->entrant('cid'));
        self::assertSame($timeline->entrants[2], $timeline->entrant($timeline->entrants[2]->entrant));
        self::assertNull($timeline->entrant('eve'));
    }

    public function testWhoPlaysOnceDoesNotWaitAndAnIdCanBeANumber() : void {
        $timeline = Tournament::start(new Plan(new Round(new Group('A', [7, 8], new RoundRobin()))))->timeline(10, 2);
        $seven = $timeline->entrant('7');

        self::assertNotNull($seven);
        self::assertSame([7, 0, 10, 0, 0, 1], self::figures($seven));
        self::assertSame($seven, $timeline->entrant(7));
    }

    public function testACancelledGameTakesNoTimeAndBreaksNoRun() : void {
        $tournament = self::day()->cancelGame('A-3', 'No time.');
        $timeline = $tournament->timeline(10, 2, 15);

        self::assertSame(
            [['A-1', 0, 10], ['A-2', 12, 22], ['A-4', 24, 34], ['F-1', 49, 59]],
            self::times($timeline->games),
        );
        self::assertSame($tournament->totalMinutes(10, 2, 15), $timeline->minutes);
        self::assertSame(['ann', 0, 59, 15, 0, 4], self::figures($timeline->entrants[0]));
        // dee only has the fourth game left of the two they had
        self::assertSame(['dee', 24, 34, 0, 0, 1], self::figures($timeline->entrant('dee') ?? self::fail()));
        self::assertSame(
            [['A-1', 0, 10], ['A-2', 12, 22], ['A-3', 24, 34], ['A-4', 36, 46], ['F-1', 61, 71]],
            self::times($tournament->restoreGame('A-3')->timeline(10, 2, 15)->games),
        );
    }

    public function testItIsThePlanFromTheStartWhateverHasBeenPlayed() : void {
        $tournament = self::day();
        $planned = $tournament->timeline(10, 2, 15);

        while ([] !== $tournament->playableGames()) {
            $tournament = self::play($tournament, $tournament->playableGames()[0]);
        }
        self::assertEquals(self::times($planned->games), self::times($tournament->timeline(10, 2, 15)->games));
        $tournament = self::play($tournament->finishRound(), 'F-1');

        self::assertEquals(self::times($planned->games), self::times($tournament->timeline(10, 2, 15)->games));
        self::assertEquals($planned->entrants, $tournament->timeline(10, 2, 15)->entrants);
    }

    public function testGamesWithOpenSpotsHaveATimeButOnlyKnownEntrantsAreListed() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round(new Group('F', [new Best(2, from: $a)], new RoundRobin()))));

        $timeline = $tournament->timeline(10, betweenRounds: 5);

        self::assertSame(['F-1', 35, 45], self::times($timeline->games)[3]);
        self::assertContainsOnlyInstancesOf(OpenSpot::class, $timeline->games[3]->game->entrants);
        self::assertCount(3, $timeline->entrants);
        foreach ($timeline->entrants as $one) {
            self::assertLessThanOrEqual(30, $one->end);
        }
        self::assertSame(45, $timeline->minutes);

        while ([] !== $tournament->playableGames()) {
            $tournament = self::play($tournament, $tournament->playableGames()[0]);
        }
        $finished = $tournament->finishRound()->timeline(10, betweenRounds: 5);

        self::assertSame(2, count(array_filter($finished->entrants, static fn (TimelineEntrant $one) : bool => 45 === $one->end)));
    }

    public function testTheGamesOfAnOpenGroupAreNotKnownBeforeItsRound() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $winners = new Group('W', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($winners)));

        self::assertCount(3, $tournament->timeline(10, 2, 15)->games);
        self::assertSame(34, $tournament->timeline(10, 2, 15)->minutes);

        while ([] !== $tournament->playableGames()) {
            $tournament = self::play($tournament, $tournament->playableGames()[0]);
        }
        $tournament = $tournament->finishRound();

        self::assertGreaterThan(3, count($tournament->timeline(10, 2, 15)->games));
        self::assertSame($tournament->totalMinutes(10, 2, 15), $tournament->timeline(10, 2, 15)->minutes);
    }

    public function testGamesThatAWithdrawalLeavesWithoutPlayTakeNoTime() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['ann', 'bob', 'cid', 'dee'], new RoundRobin()))));
        $first = $tournament->games()[0];
        $tournament = self::play($tournament, $first);
        [$leaver] = $first->entrants;
        self::assertInstanceOf(Entrant::class, $leaver);

        foreach (Withdrawal::cases() as $games) {
            $withdrawn = $tournament->withdraw($leaver, $games);
            $timeline = $withdrawn->timeline(10);

            $kept = Withdrawal::AllGamesDeleted === $games ? 3 : 4;
            self::assertCount($kept, $timeline->games);
            self::assertSame(10 * $kept, $timeline->minutes);
            self::assertSame($withdrawn->totalMinutes(10), $timeline->minutes);
            // Only the game they have played is still theirs
            self::assertSame(Withdrawal::AllGamesDeleted === $games ? null : 10, $timeline->entrant($leaver)?->end);
        }
    }

    public function testWhoHasWithdrawnFromAGameOfThreeDoesNotPlayIt() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['ann', 'bob', 'cid'], new RoundRobin(2, 3)))));

        $timeline = $tournament->withdraw('ann')->timeline(10, 2);

        self::assertSame(22, $timeline->minutes);
        self::assertNull($timeline->entrant('ann'));
        self::assertSame(['bob', 'cid'], array_map(static fn (TimelineEntrant $one) : int|string => $one->entrant->id(), $timeline->entrants));
    }

    /**
     * With categories in parallel, the games of a round that starts early are mixed with those of an earlier stage.
     */
    public function testTheLongerBreakComesOnceForEveryStageAlsoIfStagesAreMixed() : void {
        $quick = new Group('q', ['q1', 'q2'], new RoundRobin());
        $tournament = Tournament::start(new Plan(
            new Category('a', new Round($quick), new Round(new Group('f', [new Best(2, from: $quick)], new RoundRobin(3)))),
            new Category('b', new Round(new Group('s', ['s1', 's2', 's3', 's4'], new RoundRobin()))),
        )->withParallelCategories()->withGameOrder(new GroupAfterGroup()));
        $tournament = self::play($tournament, 'q-1')->finishRound('a');

        $timeline = $tournament->timeline(10, 2, 15);
        $groups = array_map(static fn (TimelineGame $timed) : int|string => $timed->game->group, $timeline->games);
        // The second stage starts, and then there's still a game of the first one
        self::assertLessThan(array_key_last(array_keys($groups, 's', true)), array_search('f', $groups, true));

        $breaks = array_map(
            static fn (TimelineGame $before, TimelineGame $after) : int => $after->start - $before->end,
            array_slice($timeline->games, 0, -1),
            array_slice($timeline->games, 1),
        );
        self::assertSame([8, 1], [array_count_values($breaks)[2], array_count_values($breaks)[15]]);
        self::assertSame($tournament->totalMinutes(10, 2, 15), $timeline->minutes);
    }

    /**
     * Whatever the organiser does, the timeline holds the games that take time, in their order, and ends when
     * totalMinutes() says.
     *
     * @param Closure():Plan $plan
     */
    #[DataProvider('plans')]
    public function testAgreesWithTheTotalTimeAfterEveryChange(Closure $plan) : void {
        foreach (range(1, 15) as $seed) {
            $random = new Randomizer(new Xoshiro256StarStar($seed));
            $tournament = Tournament::start($plan(), $seed);
            for ($step = 0; $step < 80 && !$tournament->isOver(); ++$step) {
                $tournament = self::change($tournament, $random);
                self::assertAgrees($tournament);
            }
        }
    }

    /**
     * @return iterable<string,array{Closure():Plan}>
     */
    public static function plans() : iterable {
        $categories = static function () : Plan {
            $a = new Group('A', ['a1', 'a2', 'a3', 'a4'], new RoundRobin());
            $b = new Group('B', ['b1', 'b2', 'b3', 'b4', 'b5'], new GamesPerEntrant(2, entrantsPerGame: 3));
            $c = new Group('C', ['c1', 'c2', 'c3', 'c4', 'c5'], new RoundRobin());
            $final = new Group('F', [new Best(2, from: $a), new Best(1, from: $b)], new RoundRobin());
            $winners = new Group('W', [Matching::all($final, Column::Wins->atLeast(1))], new RoundRobin());

            return new Plan(
                new Category('adults', new Round($a, $b), new Round($final), new Round($winners)),
                new Category('children', new Round($c), new Round(new Group('R', [new Rest($c)], new RoundRobin()))),
            );
        };

        yield 'categories one after another' => [$categories];

        yield 'categories in parallel' => [static fn () : Plan => $categories()->withParallelCategories()];
    }

    /**
     * @param list<int> $minutes
     */
    #[TestWith([[-1, 0, 0]])]
    #[TestWith([[10, -1, 0]])]
    #[TestWith([[10, 0, -1]])]
    #[TestWith([[1_000_001, 0, 0]])]
    public function testRefusesMinutesAsTheTotalTimeDoes(array $minutes) : void {
        $tournament = self::day();

        try {
            $unused = $tournament->totalMinutes(...$minutes);
            self::fail('The total time took the minutes.');
        } catch (TournamentException $e) {
            $this->expectException($e::class);
            $this->expectExceptionMessage($e->getMessage());
        }

        $unused = $tournament->timeline(...$minutes);
    }

    private static function assertAgrees(Tournament $tournament) : void {
        // The longer break between rounds, and once the shorter one
        foreach ([[101, 7, 1009], [101, 1009, 7]] as [$perGame, $betweenGames, $betweenRounds]) {
            $timeline = $tournament->timeline($perGame, $betweenGames, $betweenRounds);
            self::assertSame($tournament->totalMinutes($perGame, $betweenGames, $betweenRounds), $timeline->minutes);

            $end = null;
            foreach ($timeline->games as $timed) {
                self::assertSame($timed->start + $perGame, $timed->end);
                self::assertContains(null === $end ? 0 : $timed->start - $end, null === $end ? [0] : [$betweenGames, $betweenRounds]);
                $end = $timed->end;
            }
            self::assertSame($end ?? 0, $timeline->minutes);
        }

        $games = array_filter($tournament->games(), static fn (Game $game) : bool => $game->isInPlay());
        self::assertEquals(array_values($games), array_column($timeline->games, 'game'));
        $playing = [];
        foreach ($games as $game) {
            foreach ($game->entrants as $entrant) {
                if ($entrant instanceof Entrant && !in_array($entrant, $game->withdrawn, true)) {
                    $playing[$entrant->id()] = $entrant->id();
                }
            }
        }
        self::assertSame(
            array_values($playing),
            array_map(static fn (TimelineEntrant $one) : int|string => $one->entrant->id(), $timeline->entrants),
        );
    }

    /**
     * Something the organiser does. What the tournament refuses leaves it as it was.
     */
    private static function change(Tournament $tournament, Randomizer $random) : Tournament {
        $playable = $tournament->playableGames();
        $chance = $random->getInt(1, 100);
        $category = $tournament->plan->categories[$random->getInt(0, count($tournament->plan->categories) - 1)];

        try {
            if ([] === $playable || $chance <= 4) {
                return $tournament->finishRound($category, cancelOpenGames: 'The hall closes.');
            }
            $game = $playable[$random->getInt(0, count($playable) - 1)];
            $open = $tournament->openGames();
            $cancelled = $tournament->cancelledGames();

            return match (true) {
                $chance <= 8 => $tournament->cancelGame($game, 'No time.'),
                $chance <= 11 && [] !== $cancelled => $tournament->restoreGame($cancelled[0]),
                $chance <= 19 => $tournament->addGame($game->group, array_slice($game->entrants, 0, 2)),
                $chance <= 31 => $tournament->moveGame(
                    $open[$random->getInt(0, count($open) - 1)],
                    before: $open[$random->getInt(0, count($open) - 1)],
                ),
                $chance <= 35 => $tournament->addDecidingGame($game->group, $tournament->table($game->group)->ties()[0] ?? []),
                $chance <= 38 => $tournament->withdraw(
                    $game->entrants[0],
                    Withdrawal::cases()[$random->getInt(0, count(Withdrawal::cases()) - 1)],
                ),
                $chance <= 45 => $tournament->finishRound($category),
                default => self::play($tournament, $game),
            };
        } catch (TournamentException) {
            return $tournament;
        }
    }

    private static function play(Tournament $tournament, Game|string $game) : Tournament {
        $game = is_string($game)
            ? array_find($tournament->games(), static fn (Game $other) : bool => $other->id === $game)
            : $game;
        self::assertNotNull($game);
        $score = count($game->entrants);
        $results = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            if (!in_array($entrant, $game->withdrawn, true)) {
                $results[] = new SingleResult($entrant, score: $score--);
            }
        }

        return $tournament->record($game, new Result(...$results));
    }

    /**
     * One group of four in an order that's easy to follow, and a final between two of them.
     */
    private static function day() : Tournament {
        return Tournament::start(new Plan(
            new Round(new Group('A', ['ann', 'bob', 'cid', 'dee'], new FixedPairing([[0, 1], [0, 2], [2, 3], [0, 3]]))),
            new Round(new Group('F', ['ann', 'bob'], new RoundRobin())),
        )->withGameOrder(new GroupAfterGroup()));
    }

    /**
     * @param list<TimelineGame> $games
     *
     * @return list<array{string,int,int}>
     */
    private static function times(array $games) : array {
        return array_map(static fn (TimelineGame $timed) : array => [$timed->game->id, $timed->start, $timed->end], $games);
    }

    /**
     * @return array{int|string,int,int,int,int,int}
     */
    private static function figures(TimelineEntrant $one) : array {
        return [
            $one->entrant->id(),
            $one->firstStart,
            $one->end,
            $one->longestWait,
            $one->longestWaitGames,
            $one->mostInARow,
        ];
    }
}
