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
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\GameChangeRefusal;
use TournamentGenerator\Exception\InvalidCancellationException;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;

/**
 * Adding games to a running round, removing them again and moving games.
 *
 * @internal
 */
#[CoversNothing]
final class AddingAndMovingTest extends TestCase
{
    public function testAnAddedGameCountsLikeOneOfThePairingAndIsPlayedLast() : void {
        $tournament = self::two();
        $added = self::reload($tournament->addGame('A', ['ann', 'bob']));

        $game = self::last($added->games('A'));
        self::assertSame('A-7', $game->id);
        self::assertTrue($game->added);
        self::assertFalse($game->deciding);
        self::assertSame(['ann', 'bob'], self::entrants($game));
        // After the other games of the round, before those of the next one
        self::assertSame('A-7', self::last($added->playableGames())->id);
        self::assertSame(self::ids($tournament->playableGames()), array_slice(self::ids($added->playableGames()), 0, -1));

        $played = self::playAll($added);
        $rows = $played->table('A')->rows;
        self::assertSame(['ann', 4, 12], [$rows[0]->entrant->id(), $rows[0]->games, $rows[0]->points]);
        self::assertSame(['bob', 4, 6], [$rows[1]->entrant->id(), $rows[1]->games, $rows[1]->points]);

        try {
            $finished = self::playAll($tournament)->addGame('A', ['ann', 'bob'])->finishRound();
            self::fail('The round was finished without the added game.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(['A-7'], self::ids($e->openGames));
        }
    }

    public function testAnAddedGameOfOthersNeverMakesSomebodyPlayFewer() : void {
        $tournament = self::two()->addGame('A', ['ann', 'bob']);
        self::assertSame([], $tournament->playingFewer('A'));

        // Ann gets another game in place of the cancelled one, cid doesn't
        $cancelled = self::between($tournament, 'ann', 'cid')->id;
        $changed = self::reload($tournament->cancelGame($cancelled, 'Cid is late.')->addGame('A', ['ann', 'dan']));

        self::assertSame(['cid'], self::names($changed->playingFewer('A')));
    }

    public function testAnAddedGameMakesUpForOneThatDidNotWorkOut() : void {
        $group = new Group('G', ['a', 'b', 'c', 'd', 'e', 'f', 'g'], new GamesPerEntrant(3));
        $tournament = Tournament::start(new Plan(new Round($group)), seed: 2027);
        [$fewer] = self::names($tournament->playingFewer('G'));

        $other = 'a' === $fewer ? 'b' : 'a';
        $tournament = $tournament->addGame('G', [$fewer, $other]);

        self::assertSame([], $tournament->playingFewer('G'));
    }

    public function testMayHaveAnotherNumberOfEntrantsIfThePointsAllowIt() : void {
        $five = new Group('F', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
        $six = new Group(
            'S',
            ['f', 'g', 'h', 'i', 'j'],
            new RoundRobin(),
            new Points(largerGames: [[5, 4, 3, 2, 1]]),
        );
        $tournament = Tournament::start(new Plan(new Round($five, $six)), seed: 1);

        $three = $tournament->addGame('F', ['a', 'b', 'c']);
        self::assertCount(3, self::last($three->games('F'))->entrants);
        self::assertCount(5, self::last($tournament->addGame('S', ['f', 'g', 'h', 'i', 'j'])->games('S'))->entrants);

        try {
            $refused = $tournament->addGame('F', ['a', 'b', 'c', 'd', 'e']);
            self::fail('A game without points was added.');
        } catch (InvalidGameChangeException $e) {
            self::assertSame(GameChangeRefusal::GameSize, $e->refusal);
            self::assertSame('F', $e->group);
            self::assertStringContainsString('no points for a game of 5 entrants', $e->getMessage());
        }
    }

    /**
     * @param list<string> $entrants
     * @param list<string> $wrong
     */
    #[TestWith(['A', ['ann', 'eve'], GameChangeRefusal::ForeignEntrant, "Group 'A' has no entrant 'eve', who is in group 'B'.", ['eve']])]
    #[TestWith(['A', ['ann', 'zed'], GameChangeRefusal::ForeignEntrant, "Group 'A' has no entrant 'zed'.", ['zed']])]
    #[TestWith(['A', ['ann', 'bob', 'ann'], GameChangeRefusal::EntrantTwice, "the entrant 'ann' is named twice", ['ann']])]
    #[TestWith(['A', ['ann'], GameChangeRefusal::TooFewEntrants, 'two or more of its entrants, not 1', ['ann']])]
    #[TestWith(['A', [], GameChangeRefusal::TooFewEntrants, 'two or more of its entrants, not 0', []])]
    #[TestWith(['F', ['ann', 'bob'], GameChangeRefusal::RoundNotStarted, "Group 'F' is in round 2, which hasn't started: round 1 has to be finished first.", []])]
    public function testRefusesAGameThatCannotBe(
        string $group,
        array $entrants,
        GameChangeRefusal $refusal,
        string $message,
        array $wrong,
    ) : void {
        try {
            $added = self::two()->addGame($group, $entrants);
            self::fail('The game was added.');
        } catch (InvalidGameChangeException $e) {
            self::assertSame($refusal, $e->refusal);
            self::assertSame($group, $e->group);
            self::assertSame($wrong, $e->entrants);
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testRefusesAGameInAFinishedRound() : void {
        $finished = self::playAll(self::two())->finishRound();

        try {
            $added = $finished->addGame('A', ['ann', 'bob']);
            self::fail('The game was added.');
        } catch (InvalidGameChangeException $e) {
            self::assertSame(GameChangeRefusal::RoundFinished, $e->refusal);
            self::assertStringContainsString('round 1, which is finished', $e->getMessage());
        }
    }

    public function testRefusesAnUnknownGroup() : void {
        $this->expectException(UnknownGroupException::class);

        $added = self::two()->addGame('Z', ['ann', 'bob']);
    }

    public function testTheIdOfARemovedGameIsNotUsedAgain() : void {
        $tournament = self::two()->addGame('A', ['ann', 'bob']);
        $removed = self::reload($tournament->removeGame('A-7'));

        self::assertSame(self::ids(self::two()->games()), self::ids($removed->games()));
        self::assertSame([], self::listed($removed, 'changes'));
        self::assertSame('A-8', self::last($removed->addGame('A', ['ann', 'bob'])->games('A'))->id);
    }

    public function testACancelledAddedGameIsKeptUntilItIsRemoved() : void {
        $cancelled = self::reload(self::two()->addGame('A', ['ann', 'bob'])->cancelGame('A-7', 'No time.'));

        self::assertSame(['A-7'], self::ids($cancelled->cancelledGames()));
        self::assertTrue($cancelled->cancelledGames()[0]->added);
        self::assertTrue($cancelled->restoreGame('A-7')->games('A')[6]->added);

        $removed = self::reload($cancelled->removeGame('A-7'));
        self::assertSame([], $removed->cancelledGames());
        self::assertSame([], self::listed($removed, 'changes'));

        $this->expectException(UnknownGameException::class);

        $again = $removed->restoreGame('A-7');
    }

    public function testRefusesToRemoveAGameThatWasNotAddedOrHasAResult() : void {
        $tournament = self::two()->addGame('A', ['ann', 'bob']);
        $played = $tournament->record('A-7', new Result(
            new SingleResult('ann', position: 1),
            new SingleResult('bob', position: 2),
        ));
        $finished = self::playAll($tournament)->finishRound();

        foreach (
            [
                [$tournament, 'A-1', GameChangeRefusal::NotAdded, 'cancel it with cancelGame()'],
                [$played, 'A-7', GameChangeRefusal::HasResult, 'removeResult() first'],
                [$finished, 'A-7', GameChangeRefusal::RoundFinished, 'round 1, which is finished'],
            ] as [$from, $id, $refusal, $message]
        ) {
            try {
                $removed = $from->removeGame($id);
                self::fail("Game {$id} was removed.");
            } catch (InvalidGameChangeException $e) {
                self::assertSame($refusal, $e->refusal);
                self::assertSame($id, $e->game?->id);
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectException(InvalidSettlementException::class);
        $this->expectExceptionMessage('removeGame() removes it');

        $removed = $tournament->removeDecidingGame('A-7');
    }

    public function testMovesBeforeAnotherGameOrToTheEndOfWhatTheRoundsAllow() : void {
        $tournament = self::two();
        $order = self::ids($tournament->playableGames());

        $moved = self::reload($tournament->moveGame($order[4], before: $order[1]));
        self::assertSame(
            [$order[0], $order[4], $order[1], $order[2], $order[3]],
            array_slice(self::ids($moved->games()), 0, 5),
        );
        self::assertSame(self::sorted($tournament->games()), self::sorted($moved->games()));

        $last = self::reload($moved->moveGame($order[0]));
        self::assertSame($order[0], self::last($last->playableGames())->id);
        // The next round waits for this one, so its games stay behind
        self::assertSame(['F', 'F', 'F'], array_map(
            static fn (Game $game) : int|string => $game->group,
            array_slice($last->games(), -3),
        ));

        // A game is added at the end, also behind one that was moved there
        self::assertSame('A-7', self::last($last->addGame('A', ['ann', 'bob'])->playableGames())->id);
    }

    public function testGamesOfLaterRoundsAreMovedAmongThemselvesButNeverPastTheRoundTheyWaitFor() : void {
        $tournament = self::two();
        [$first, $second, $third] = self::ids($tournament->games('F'));
        $current = self::ids($tournament->playableGames());

        $moved = self::reload($tournament->moveGame($third, before: $first));
        self::assertSame([$third, $first, $second], self::ids($moved->games('F')));
        // Before the first game of the next round is as late as a game of this one can be
        $moved = $moved->moveGame($current[0], before: $third);
        self::assertSame($current[0], self::last($moved->playableGames())->id);

        try {
            $refused = $tournament->moveGame($first, before: $current[2]);
            self::fail('A game was moved before the round it waits for.');
        } catch (InvalidGameChangeException $e) {
            self::assertSame(GameChangeRefusal::WaitsForRound, $e->refusal);
            self::assertSame($first, $e->game?->id);
            self::assertSame(self::last($tournament->playableGames())->id, $e->otherGame?->id);
            self::assertStringContainsString('round 2, which is played after round 1', $e->getMessage());
        }

        try {
            $refused = $tournament->moveGame($current[0], before: $second);
            self::fail('A game was moved behind a round that waits for it.');
        } catch (InvalidGameChangeException $e) {
            self::assertSame(GameChangeRefusal::RoundWaitsForIt, $e->refusal);
            self::assertSame($first, $e->otherGame?->id);
            self::assertStringContainsString('the game has to come before game', $e->getMessage());
        }
    }

    public function testRefusesToMoveWhatIsOverOrCancelledAndBeforeWhatIsOver() : void {
        $tournament = self::two();
        $order = self::ids($tournament->playableGames());
        $played = self::record($tournament, $order[1]);
        $cancelled = $tournament->cancelGame($order[1], 'No time.');
        $finished = self::playAll($tournament)->finishRound();

        foreach (
            [
                [$played, $order[1], null, GameChangeRefusal::HasResult, 'has a result'],
                [$played, $order[2], $order[1], GameChangeRefusal::TargetOver, 'which is over'],
                [$cancelled, $order[1], null, GameChangeRefusal::Cancelled, 'restoreGame()'],
                [$finished, $order[1], null, GameChangeRefusal::RoundFinished, 'round 1, which is finished'],
                [$finished, 'F-2', $order[1], GameChangeRefusal::TargetOver, 'which is over'],
                [$tournament, $order[1], $order[1], GameChangeRefusal::BeforeItself, 'before itself'],
            ] as [$from, $game, $before, $refusal, $message]
        ) {
            try {
                $moved = $from->moveGame($game, before: $before);
                self::fail("Game {$game} was moved.");
            } catch (InvalidGameChangeException $e) {
                self::assertSame($refusal, $e->refusal);
                self::assertSame($game, $e->game?->id);
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectException(UnknownGameException::class);

        $moved = $tournament->moveGame($order[1], before: 'A-99');
    }

    public function testNeitherAddingNorDecidingGamesOrderAnythingAnew() : void {
        $tournament = self::two();
        $order = self::ids($tournament->playableGames());
        $moved = $tournament->moveGame($order[8], before: $order[0]);
        $games = self::ids($moved->games());

        $more = $moved->addGame('B', ['eve', 'fay'])->addDecidingGame('A', ['ann', 'bob']);

        self::assertSame($games, array_values(array_intersect(self::ids($more->games()), $games)));
    }

    public function testMovesAreRepeatedWhenAParallelCategoryFinishesARound() : void {
        $tournament = self::categories();
        $old = self::ids($tournament->playableGames('old'));
        // As late as it can be, and, at once, the last one of the old category first
        $moved = $tournament->moveGame($old[0])->moveGame($old[5], before: $old[1]);
        $added = $moved->addGame('O', ['k', 'l']);

        $finished = self::reload(self::playAll($added, 'young')->finishRound('young'));

        $order = self::ids($finished->playableGames('old'));
        self::assertSame(array_search($old[1], $order, true) - 1, array_search($old[5], $order, true));
        // Behind the games of the round that started, too, which were ordered after the moved one
        self::assertSame($old[0], self::last($finished->playableGames())->id);
        self::assertSame([], $finished->movedGamesNotCounting());
    }

    public function testMovesAreRepeatedWhenOpenGroupsGetTheirGames() : void {
        $tournament = self::withOpenGroup();
        [$first, $second] = self::ids($tournament->games('F'));
        $moved = $tournament->moveGame($second, before: $first);
        self::assertSame([], $moved->games('W'));

        $finished = self::reload(self::playAll($moved)->finishRound());

        self::assertNotSame([], $finished->games('W'));
        self::assertSame([$second, $first], array_slice(self::ids($finished->games('F')), 0, 2));
    }

    public function testNoRestIsEnforcedOnMovedGames() : void {
        $tournament = self::two();
        $ann = self::ids(array_filter(
            $tournament->playableGames(),
            static fn (Game $game) : bool => in_array('ann', self::entrants($game), true),
        ));

        $moved = $tournament->moveGame($ann[1], before: $ann[0]);

        $order = self::ids($moved->games());
        self::assertSame(array_search($ann[0], $order, true) - 1, array_search($ann[1], $order, true));
    }

    public function testAMoveBeforeAGameThatIsGoneNoLongerCounts() : void {
        $tournament = self::two()->addGame('A', ['ann', 'bob']);
        $order = self::ids($tournament->playableGames());
        $moved = $tournament->moveGame($order[3], before: 'A-7')->moveGame($order[4], before: $order[5]);

        $removed = self::reload($moved->removeGame('A-7'));
        self::assertSame([$order[3]], self::ids($removed->movedGamesNotCounting()));
        // It stays where it is
        self::assertSame(
            array_values(array_diff(self::ids($moved->games()), ['A-7'])),
            self::ids($removed->games()),
        );

        // A result of the game it was put before ends the wish too
        self::assertEqualsCanonicalizing(
            [$order[3], $order[4]],
            self::ids(self::record($removed, $order[5])->movedGamesNotCounting()),
        );
    }

    public function testFinishingAndReopeningKeepsWhatWasAddedAndMovedInTheRound() : void {
        $before = self::two()->addGame('A', ['ann', 'bob']);
        $order = self::ids($before->playableGames());
        $before = $before->moveGame('A-7', before: $order[0])->moveGame('F-3', before: 'F-1');
        // Played out, and one more that stopping cancels
        $before = self::playAll($before)->addGame('B', ['eve', 'fay']);
        $stopped = self::reload($before->finishRound(cancelOpenGames: 'Time is up.'));

        $reopened = self::reload($stopped->reopenRound());

        self::assertSame($before->toState(), $reopened->toState());
        self::assertSame(['F-3', 'F-1', 'F-2'], self::ids($reopened->games('F')));
    }

    public function testGamesAddedAndMovedInALaterRoundAreOnlyDroppedIfToldTo() : void {
        $before = self::playAll(self::two());
        $finished = $before->finishRound();
        $changed = self::reload($finished->addGame('F', self::names(self::last($finished->games('F'))->entrants))
            ->moveGame('F-3', before: 'F-1'));

        try {
            $reopened = $changed->reopenRound();
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertSame(['F-4'], self::ids($e->addedGames));
            self::assertSame(['F-3'], self::ids($e->movedGames));
            self::assertStringContainsString("added game 'F-4', the move of game 'F-3'", $e->getMessage());
        }

        $reopened = self::reload($changed->reopenRound(dropChanges: true));

        self::assertSame($before->games()[0]->id, $reopened->games()[0]->id);
        self::assertSame($before->toState()['games'], $reopened->toState()['games']);
        self::assertSame([], self::listed($reopened, 'changes'));
        // Its id is gone for good
        $again = $reopened->finishRound();
        self::assertSame('F-5', self::last($again->addGame('F', self::names(self::last($again->games('F'))->entrants))->games('F'))->id);
    }

    public function testAMoveInALaterRoundFromBeforeItWasFinishedSurvivesReopening() : void {
        $before = self::playAll(self::two()->moveGame('F-3', before: 'F-1'));
        $changed = self::reload($before->finishRound()->moveGame('F-2', before: 'F-3'));
        self::assertSame(['F-2', 'F-3', 'F-1'], self::ids($changed->games('F')));

        $reopened = self::reload($changed->reopenRound(dropChanges: true));

        self::assertSame($before->toState(), $reopened->toState());
    }

    public function testMovesMadeAfterwardsInAnotherCategoryStayWhenARoundIsReopened() : void {
        $before = self::playAll(self::categories(), 'young');
        $old = self::ids($before->playableGames('old'));
        $before = $before->moveGame($old[3], before: $old[0]);
        $finished = self::reload($before->finishRound('young'));
        $moved = self::reload($finished->moveGame($old[5], before: $old[3]));

        $reopened = self::reload($moved->reopenRound('young'));

        self::assertSame(
            [$old[5], $old[3], $old[0], $old[1], $old[2], $old[4]],
            self::ids($reopened->playableGames('old')),
        );
        self::assertSame([], self::listed($reopened, 'finishedRounds'));
        // And they're still there after the round is finished again
        $again = self::reload($reopened->finishRound('young'));
        self::assertSame(
            self::ids($moved->playableGames('old')),
            self::ids($again->playableGames('old')),
        );
    }

    #[DataProvider('damagedChanges')]
    public function testRefusesDamagedAddedAndMovedGames(string $path, mixed $value, string $message) : void {
        $state = self::two()->addGame('A', ['ann', 'bob'])->moveGame('A-7', before: 'A-1')->toState();
        $damaged = $state;
        $target = &$damaged;
        foreach (explode('.', $path) as $key) {
            self::assertIsArray($target);
            $target = &$target[$key];
        }
        $target = $value;
        unset($target);

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage($message);

        $loaded = Tournament::fromState($damaged);
    }

    /**
     * @return iterable<string,array{string,mixed,string}>
     */
    public static function damagedChanges() : iterable {
        $add = ['type' => 'addedGame', 'game' => 'A-7'];
        $move = ['type' => 'movedGame', 'game' => 'A-7', 'beforeGame' => 'A-1', 'finishedBefore' => []];

        yield 'added twice' => ['changes', [$add, $add], "changes.1.game: game 'A-7' is added already."];

        yield 'moved before it is added' => ['changes', [$move, $add], 'the change that adds it has to come first'];

        yield 'added in a later round' => ['changes.0.game', 'F-1', "game 'F-1' is in round 2, which hasn't started."];

        yield 'an added game nobody has' => ['changes.0.game', 'A-9', "changes.0.game: the state has no game 'A-9'."];

        yield 'no number of the group' => ['gameNumbers', [], "game 'A-7' is an added one, but the number of its group is missing."];

        yield 'moved before itself' => ['changes.1.beforeGame', 'A-7', "changes.1.beforeGame: a game isn't moved before itself."];

        yield 'moved before nothing' => ['changes.1.beforeGame', 'A-9', "changes.1.beforeGame: the state has no game 'A-9'."];

        yield 'a round that is not finished' => ['changes.1.finishedBefore', [0], 'changes.1.finishedBefore.0: 0 has to be a different finished round.'];

        yield 'an unknown value' => ['changes.1.extra', 1, 'changes.1'];
    }

    /**
     * Whatever is added, removed, moved, cancelled, finished and reopened, the state can be saved and loaded, finishing
     * and reopening give back what there was, ids of games added by hand are never used again, and no open game comes
     * before one of a round it waits for. A game that was cancelled keeps its place when the others are ordered anew, so
     * it's left out of the last check.
     *
     * @param Closure():Tournament $start
     */
    #[DataProvider('randomDays')]
    public function testRandomDaysStayInOrder(int $seed, Closure $start) : void {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $tournament = $start();
        $byHand = $cancelled = [];

        for ($step = 0; $step < 150 && !$tournament->isOver(); ++$step) {
            $chance = $random->getInt(1, 100);
            if ($chance <= 60) {
                $tournament = self::change($tournament, $random, $byHand);
            } elseif ($chance <= 85) {
                $tournament = self::finish($tournament, $random);
            } else {
                $tournament = self::reopen($tournament, $random);
            }
            $tournament = self::reload($tournament);
            $ids = self::ids($tournament->games());
            self::assertSame($ids, array_values(array_unique($ids)));
            $cancelled += array_fill_keys(self::ids($tournament->cancelledGames()), true);
            self::assertRoundsInOrder($tournament, $cancelled);
        }
    }

    /**
     * @return iterable<string,array{int,Closure():Tournament}>
     */
    public static function randomDays() : iterable {
        $plans = [
            'open groups'            => static function () : Plan {
                $a = new Group('A', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
                $b = new Group('B', ['f', 'g', 'h', 'i'], new RoundRobin());
                $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
                $l = new Group('L', [new Rest($a)], new RoundRobin());
                $c = new Group('C', [new Best(3, from: $b)], new RoundRobin());
                $f = new Group('F', [new Best(2, from: $c), 'z'], new RoundRobin());

                return new Plan(new Round($a, $b), new Round($w, $l, $c), new Round($f));
            },
            'categories'             => static fn () : Plan => self::randomCategories(),
            'categories in parallel' => static fn () : Plan => self::randomCategories()->withParallelCategories(),
        ];
        foreach ($plans as $name => $plan) {
            for ($seed = 1; $seed <= 25; ++$seed) {
                yield "{$name}, seed {$seed}" => [$seed, static fn () : Tournament => Tournament::start($plan(), seed: $seed)];
            }
        }
    }

    private static function randomCategories() : Plan {
        $y = new Group('Y', ['a', 'b', 'c', 'd'], new RoundRobin());
        $yf = new Group('Yf', [new Best(2, from: $y), 'q'], new RoundRobin());
        $o = new Group('O', ['k', 'l', 'm', 'n'], new RoundRobin());
        $p = new Group('P', [new Best(2, from: $o), 'r'], new RoundRobin());
        $s = new Group('S', [new Rest($y), 's'], new RoundRobin());

        return new Plan(
            new Category('young', new Round($y), new Round($yf)),
            new Category('old', new Round($o), new Round($p), new Round($s)),
        );
    }

    /**
     * Something the organiser does within the current rounds.
     *
     * @param array<string,true> $byHand the ids of all games ever added by hand
     */
    private static function change(Tournament $tournament, Randomizer $random, array &$byHand) : Tournament {
        $playable = $tournament->playableGames();
        $open = $tournament->openGames();
        $chance = $random->getInt(1, 100);
        if ($chance <= 15 && [] !== $playable) {
            $group = $playable[$random->getInt(0, count($playable) - 1)]->group;
            $known = [];
            foreach ($tournament->games($group) as $game) {
                foreach ($game->entrants as $entrant) {
                    self::assertInstanceOf(Entrant::class, $entrant);
                    $known[$entrant->id()] = $entrant->id();
                }
            }
            $size = min(count($known), $random->getInt(2, 3));
            $added = $tournament->addGame($group, array_slice($random->shuffleArray(array_values($known)), 0, $size));
            $new = array_values(array_diff(self::ids($added->games()), self::ids($tournament->games())));
            self::assertCount(1, $new);
            self::assertArrayNotHasKey($new[0], $byHand);
            $byHand[$new[0]] = true;

            return $added;
        }
        if ($chance <= 25) {
            $removable = array_values(array_filter(
                $tournament->games(),
                static fn (Game $game) : bool => $game->added && null === $tournament->result($game),
            ));
            foreach ($random->shuffleArray($removable) as $game) {
                try {
                    return $tournament->removeGame($game);
                } catch (InvalidGameChangeException $e) {
                    self::assertSame(GameChangeRefusal::RoundFinished, $e->refusal);
                }
            }

            return $tournament;
        }
        if ($chance <= 50 && count($open) > 1) {
            $game = $open[$random->getInt(0, count($open) - 1)];
            $before = $random->getInt(1, 3) > 1 ? $open[$random->getInt(0, count($open) - 1)] : null;

            try {
                return $tournament->moveGame($game, $before);
            } catch (InvalidGameChangeException $e) {
                self::assertContains($e->refusal, [
                    GameChangeRefusal::BeforeItself,
                    GameChangeRefusal::WaitsForRound,
                    GameChangeRefusal::RoundWaitsForIt,
                ]);

                return $tournament;
            }
        }
        if ([] === $playable) {
            return $tournament;
        }
        $game = $playable[$random->getInt(0, count($playable) - 1)];
        if ($chance <= 57) {
            return $tournament->cancelGame($game, 'No time.');
        }
        $cancelled = $tournament->cancelledGames();
        if ($chance <= 62 && [] !== $cancelled) {
            try {
                return $tournament->restoreGame($cancelled[$random->getInt(0, count($cancelled) - 1)]);
            } catch (InvalidCancellationException) {
                return $tournament;
            }
        }
        if ($chance <= 66) {
            $tie = $tournament->table($game->group)->ties()[0] ?? null;

            if (null === $tie) {
                return $tournament;
            }
            $added = $tournament->addDecidingGame($game->group, array_slice($tie, 0, 2));
            foreach (array_diff(self::ids($added->games()), self::ids($tournament->games())) as $id) {
                self::assertArrayNotHasKey($id, $byHand);
                $byHand[$id] = true;
            }

            return $added;
        }

        return $tournament->record($game, self::win($game, $game->entrants[$random->getInt(0, count($game->entrants) - 1)]));
    }

    /**
     * Plays and finishes a current round, and checks that reopening it gives back what there was.
     */
    private static function finish(Tournament $tournament, Randomizer $random) : Tournament {
        $categories = array_values(array_filter(
            $tournament->plan->categories,
            static fn (Category $category) : bool => null !== $tournament->currentRound($category),
        ));
        $category = [] === $categories ? null : $categories[$random->getInt(0, count($categories) - 1)];
        if ($random->getInt(1, 2) > 1) {
            $tournament = self::playAll($tournament, $category);
        }

        try {
            $finished = $tournament->finishRound($category, cancelOpenGames: 'Time is up.');
        } catch (CannotFinishRoundException) {
            return $tournament;
        }
        $reopened = self::reload($finished)->reopenRound($category);
        self::assertSame($tournament->toState(), $reopened->toState());
        self::assertSame($finished->toState(), $reopened->finishRound($category, cancelOpenGames: 'Time is up.')->toState());

        return $finished;
    }

    private static function reopen(Tournament $tournament, Randomizer $random) : Tournament {
        $categories = $tournament->plan->categories;
        $category = [] === $categories ? null : $categories[$random->getInt(0, count($categories) - 1)];

        try {
            return $tournament->reopenRound($category);
        } catch (CannotReopenRoundException $e) {
            if ([] === $e->cancelledGames && [] === $e->decidingGames && [] === $e->orders
                && [] === $e->addedGames && [] === $e->movedGames
            ) {
                return $tournament;
            }

            return $tournament->reopenRound($category, dropChanges: true);
        }
    }

    /**
     * @param array<string,true> $skip ids of games
     */
    private static function assertRoundsInOrder(Tournament $tournament, array $skip) : void {
        $round = [];
        foreach ($tournament->plan->rounds as $number => $groups) {
            foreach ($groups->groups as $group) {
                $round[$group->id] = $number;
            }
        }
        $category = [];
        foreach ($tournament->plan->categories as $of) {
            foreach ($of->rounds as $rounds) {
                foreach ($rounds->groups as $group) {
                    $category[$group->id] = $of->id;
                }
            }
        }
        $latest = [];
        foreach ($tournament->openGames() as $game) {
            if (isset($skip[$game->id])) {
                continue;
            }
            $number = $round[$game->group];
            // One after the other, rounds come in the order of the plan; in parallel, those of one category do
            $key = $tournament->plan->parallelCategories ? $category[$game->group] : '';
            self::assertGreaterThanOrEqual($latest[$key] ?? 0, $number, "Game {$game->id} comes too late.");
            $latest[$key] = $number;
        }
    }

    /**
     * A: ann, bob, cid and dan; B: eve, fay and gil; F: the first two of A and the winner of B.
     */
    private static function two() : Tournament {
        $a = new Group('A', ['ann', 'bob', 'cid', 'dan'], new RoundRobin());
        $b = new Group('B', ['eve', 'fay', 'gil'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), new Best(1, from: $b)], new RoundRobin());

        return Tournament::start(new Plan(new Round($a, $b), new Round($f)), seed: 1);
    }

    /**
     * Everyone with a win or more gets into W: with the better seed winning, those are three of five.
     */
    private static function withOpenGroup() : Tournament {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $b = new Group('B', ['e', 'f', 'g'], new RoundRobin());
        $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $b), 'z'], new RoundRobin());

        return Tournament::start(new Plan(new Round($a, $b), new Round($w, $f)), seed: 2);
    }

    private static function categories() : Tournament {
        $y = new Group('Y', ['a', 'b', 'c'], new RoundRobin());
        $yf = new Group('Yf', [new Best(2, from: $y), 'q'], new RoundRobin());
        $o = new Group('O', ['k', 'l', 'm', 'n'], new RoundRobin());
        $p = new Group('P', [new Best(2, from: $o), 'r'], new RoundRobin());

        return Tournament::start(
            new Plan(
                new Category('young', new Round($y), new Round($yf)),
                new Category('old', new Round($o), new Round($p)),
            )->withParallelCategories(),
            seed: 4,
        );
    }

    /**
     * Records all open games of the current round, of the category if one is named: the better seed wins.
     */
    private static function playAll(Tournament $tournament, Category|string|null $category = null) : Tournament {
        foreach ($tournament->playableGames($category) as $game) {
            $tournament = self::record($tournament, $game->id);
        }

        return $tournament;
    }

    private static function record(Tournament $tournament, string $id) : Tournament {
        $game = array_find($tournament->playableGames(), static fn (Game $game) : bool => $game->id === $id);
        self::assertNotNull($game);

        return $tournament->record($game, self::win($game, $game->entrants[(int) ($game->spots[0] > $game->spots[1])]));
    }

    private static function win(Game $game, mixed $winner) : Result {
        $results = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $results[] = new SingleResult($entrant, score: $entrant === $winner ? 1 : 0);
        }

        return new Result(...$results);
    }

    private static function between(Tournament $tournament, string $first, string $second) : Game {
        $game = array_find(
            $tournament->playableGames(),
            static fn (Game $game) : bool => !$game->added && [] === array_diff([$first, $second], self::entrants($game)),
        );
        self::assertNotNull($game);

        return $game;
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @return list<array<mixed>> the list of the saved state at the key
     */
    private static function listed(Tournament $tournament, string $key) : array {
        $list = $tournament->toState()[$key];
        self::assertIsArray($list);
        self::assertTrue(array_is_list($list));
        self::assertContainsOnlyArray($list);

        return $list;
    }

    /**
     * @param array<Game<Entrant|OpenSpot>> $games
     *
     * @return Game<Entrant|OpenSpot>
     */
    private static function last(array $games) : Game {
        $last = array_last($games);
        self::assertNotNull($last);

        return $last;
    }

    /**
     * @param Game<Entrant|OpenSpot> $game
     *
     * @return list<int|string>
     */
    private static function entrants(Game $game) : array {
        return self::names($game->entrants);
    }

    /**
     * @param array<mixed> $entrants
     *
     * @return list<int|string>
     */
    private static function names(array $entrants) : array {
        $names = [];
        foreach ($entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $names[] = $entrant->id();
        }

        return $names;
    }

    /**
     * @param array<Game<Entrant|OpenSpot>> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_values(array_map(static fn (Game $game) : string => $game->id, $games));
    }

    /**
     * @param array<Game<Entrant|OpenSpot>> $games
     *
     * @return list<string>
     */
    private static function sorted(array $games) : array {
        $ids = self::ids($games);
        sort($ids);

        return $ids;
    }
}
