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
use TournamentGenerator\Exception\CancellationRefusal;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidCancellationException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Cancelling games and stopping a round early.
 *
 * @internal
 */
#[CoversNothing]
final class CancellingTest extends TestCase
{
    public function testACancelledGameIsNotOpenAndTakesNoResult() : void {
        $tournament = self::two();
        $game = $tournament->games('A')[1];

        $cancelled = self::reload($tournament->cancelGame($game, reason: 'The power failed.'));

        self::assertSame(self::ids($tournament->games()), self::ids($cancelled->games()));
        self::assertSame('The power failed.', $cancelled->games('A')[1]->cancelReason);
        self::assertSame([$game->id], self::ids($cancelled->cancelledGames()));
        self::assertNotContains($game->id, self::ids($cancelled->openGames()));
        self::assertNotContains($game->id, self::ids($cancelled->playableGames()));
        self::assertSame([], $cancelled->playedGames());
        self::assertNull($cancelled->result($game));
        self::assertSame(self::ids($cancelled->games()), self::ids($cancelled->removeResult($game)->games()));
        // The one it was made from stays as it was
        self::assertContains($game->id, self::ids($tournament->openGames()));
        self::assertSame([], $tournament->cancelledGames());

        try {
            $cancelled = $cancelled->record($game, self::win($game, self::playing($game)[0]));
            self::fail('A cancelled game took a result.');
        } catch (InvalidResultException $e) {
            self::assertSame(
                "Game 'A-2' is cancelled, it takes no result. Bring it back with restoreGame() first.",
                $e->getMessage(),
            );
            self::assertSame($game->id, $e->cancelledGame?->id);
            self::assertSame('The power failed.', $e->cancelledGame->cancelReason);
        }
    }

    public function testAGameWithAResultHasToLoseItBeforeItCanBeCancelled() : void {
        $tournament = self::two();
        $game = $tournament->games('A')[0];
        $played = $tournament->record($game, self::win($game, self::playing($game)[0]));

        self::assertRefusal(
            static fn () => $played->cancelGame('A-1', reason: 'Too late.'),
            CancellationRefusal::HasResult,
            "Game 'A-1' has a result. To cancel the game, remove the result with removeResult() first.",
        );

        self::assertSame(['A-1'], self::ids($played->removeResult('A-1')->cancelGame('A-1', 'Too late.')->cancelledGames()));
    }

    public function testACancelledGameCanBeBroughtBackUntilTheRoundIsFinished() : void {
        $tournament = self::two();
        $cancelled = $tournament->cancelGame('A-1', reason: 'Too late.');

        $restored = self::reload($cancelled->restoreGame('A-1'));

        // As if it had never been cancelled
        self::assertSame($tournament->toState(), $restored->toState());

        $finished = self::reload(self::playAll($cancelled)->finishRound());
        self::assertRefusal(
            static fn () => $finished->restoreGame('A-1'),
            CancellationRefusal::RoundFinished,
            "Game 'A-1' is in round 1, which is finished: it can't be brought back anymore. "
            . 'If it was played after all, give its result with correction().',
        );
        self::assertSame(['A-1'], self::ids($finished->cancelledGames()));
    }

    public function testRefusesWhatCanNotBeCancelledOrBroughtBack() : void {
        $tournament = self::two();
        $cancelled = $tournament->cancelGame('A-1', reason: 'Too late.');

        $twice = self::assertRefusal(
            static fn () => $cancelled->cancelGame('A-1', reason: 'Again.'),
            CancellationRefusal::AlreadyCancelled,
            "Game 'A-1' is cancelled already, restoreGame() brings it back.",
        );
        self::assertSame('Too late.', $twice->game?->cancelReason);
        self::assertRefusal(
            static fn () => $cancelled->restoreGame('A-2'),
            CancellationRefusal::NotCancelled,
            "Game 'A-2' isn't cancelled, there's nothing to bring back.",
        );
        // The final has open spots, only games of the current round can be cancelled
        $later = self::assertRefusal(
            static fn () => $tournament->cancelGame('F-1', reason: 'Too late.'),
            CancellationRefusal::RoundNotStarted,
            "Game 'F-1' is in round 2, which hasn't started: round 1 has to be finished first. "
            . "Only games of a round that's being played can be cancelled.",
        );
        self::assertFalse($later->game?->allEntrantsKnown());
        $finished = self::playAll($tournament)->finishRound();
        self::assertRefusal(
            static fn () => $finished->cancelGame('A-1', reason: 'Too late.'),
            CancellationRefusal::RoundFinished,
            "Game 'A-1' is in round 1, which is finished: it can't be cancelled anymore. "
            . "If it wasn't played after all, correction() with null and the reason takes its result back.",
        );

        $this->expectException(UnknownGameException::class);
        $tournament = $tournament->cancelGame('A-99', reason: 'Too late.');
    }

    #[TestWith(['  ', 'a cancellation needs a reason.'])]
    #[TestWith(["M\xfcnze", 'the reason of a cancellation has to be valid UTF-8 text.'])]
    public function testACancellationNeedsAReason(string $reason, string $problem) : void {
        $tournament = self::two();

        $one = self::assertRefusal(
            static fn () => $tournament->cancelGame('A-1', $reason),
            CancellationRefusal::InvalidReason,
            "Game 'A-1': {$problem}",
        );
        self::assertSame('A-1', $one->game?->id);
        $all = self::assertRefusal(
            static fn () => $tournament->finishRound(cancelOpenGames: $reason),
            CancellationRefusal::InvalidReason,
            "Stopping round 1: {$problem}",
        );
        self::assertNull($all->game);
        // Also when there's nothing left to cancel
        $played = self::playAll($tournament);
        self::assertRefusal(
            static fn () => $played->finishRound(cancelOpenGames: $reason),
            CancellationRefusal::InvalidReason,
            "Stopping round 1: {$problem}",
        );
    }

    public function testARoundCanBeStoppedWithOpenGames() : void {
        $tournament = self::two();
        // Red leads A and gray leads B, whatever happens in the rest
        foreach (['red' => ['blue', 'green'], 'gray' => ['pink', 'cyan']] as $winner => $losers) {
            foreach ($losers as $loser) {
                $tournament = self::between($tournament, $winner, $loser);
            }
        }
        $tournament = self::between($tournament, 'blue', 'green');
        $tournament = self::between($tournament, 'pink', 'cyan');
        $open = self::ids($tournament->openGames());
        $order = self::ids($tournament->games());

        try {
            $tournament = $tournament->finishRound();
            self::fail('The round was finished with open games.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(array_slice($open, 0, 6), self::ids($e->openGames));
        }

        $stopped = self::reload($tournament->finishRound(cancelOpenGames: 'The hall closes.'));

        self::assertSame($order, self::ids($stopped->games()));
        self::assertSame(array_slice($open, 0, 6), self::ids($stopped->cancelledGames()));
        self::assertSame(
            array_fill(0, 6, 'The hall closes.'),
            array_column($stopped->cancelledGames(), 'cancelReason'),
        );
        self::assertSame(['F-1'], self::ids($stopped->openGames()));
        self::assertSame(['F-1'], self::ids($stopped->playableGames()));
        self::assertFalse($stopped->isOver());

        // The only game of the last round is cancelled too, and with it the tournament is over
        $over = self::reload($stopped->finishRound(cancelOpenGames: 'The power failed.'));
        self::assertTrue($over->isOver());
        self::assertSame([], $over->openGames());
        self::assertSame('The power failed.', $over->games('F')[0]->cancelReason);
        self::assertSame(array_column($stopped->table('A')->rows, 'points'), array_column($over->table('A')->rows, 'points'));
    }

    public function testACancelledGameCountsForNobodyAndNobodyIsBehindBecauseOfIt() : void {
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin()))),
            seed: 1,
        );
        // Red and blue both have two wins and 6 points, red in one game less
        $tournament = self::between($tournament, 'red', 'blue');
        $tournament = self::between($tournament, 'red', 'green');
        $tournament = self::between($tournament, 'blue', 'green');
        $tournament = self::between($tournament, 'blue', 'gold');
        $tournament = self::between($tournament, 'green', 'gold');
        $tournament = self::reload($tournament->finishRound(cancelOpenGames: 'Gold had to catch a train.'));

        $rows = $tournament->table('A')->rows;
        self::assertSame(['red', 'blue', 'green', 'gold'], self::entrantsOf($rows));
        self::assertSame([2, 3, 3, 2], array_column($rows, 'games'));
        self::assertSame([6, 6, 3, 0], array_column($rows, 'points'));
        self::assertSame([1, 2, 3, 4], array_column($rows, 'rank'));
        // Over several groups it's per game too
        self::assertSame(['red', 'blue', 'green', 'gold'], self::entrantsOf($tournament->tableOver()->rows));

        // Total points are total points: only the score, which is the same here too, is left to separate them
        $totals = Tournament::fromState(
            [...$tournament->toState(), 'rankingRules' => [['type' => new TotalPoints()::type()]]],
        );
        self::assertSame([1, 1, 3, 4], array_column($totals->table('A')->rows, 'rank'));
    }

    public function testATieThatOnlyCancellingMadeIsStillRefused() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'gray'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), seed: 5);
        $tournament = self::between($tournament, 'red', 'green');
        $tournament = self::between($tournament, 'blue', 'green');
        $state = $tournament->toState();

        try {
            $tournament = $tournament->finishRound(cancelOpenGames: 'Too late.');
            self::fail('Red and blue are level.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(
                "Round 1 can't be finished: 'red' and 'blue' are level in group 'A', and that decides who moves on or "
                . 'into which group. No game was cancelled: settle the tie first, with orderByHand() or '
                . 'addDecidingGame(), and stop the round again.',
                $e->getMessage(),
            );
            self::assertSame('A', $e->tie?->group);
            self::assertSame(['red', 'blue'], self::idsOfEntrants($e->tie->entrants));
        }
        self::assertSame($state, $tournament->toState());

        // The same after cancelling the game by itself
        $cancelled = $tournament->cancelGame(self::gameOf($tournament, 'red', 'blue'), reason: 'Too late.');

        try {
            $cancelled = $cancelled->finishRound();
            self::fail('Red and blue are level.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(['red', 'blue'], self::idsOfEntrants($e->tie->entrants ?? []));
        }

        $ordered = $tournament->orderByHand('A', ['blue', 'red'], 'Drawn at the desk.');
        $finished = self::reload($ordered->finishRound(cancelOpenGames: 'Too late.'));
        self::assertSame(['blue', 'gray'], self::playing($finished->games('F')[0]));
    }

    public function testAGroupInWhichNothingWasPlayedIsAllLevel() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), seed: 5);
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->cancelGame($game, reason: 'The power failed.');
        }
        $tournament = self::reload($tournament);

        self::assertSame([], $tournament->playableGames());
        self::assertSame([1, 1, 1, 1], array_column($tournament->table('A')->rows, 'rank'));
        self::assertSame([0, 0, 0, 0], array_column($tournament->table('A')->rows, 'games'));

        try {
            $tournament = $tournament->finishRound();
            self::fail('Two of the four have to move on.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(['red', 'blue', 'green', 'gold'], self::idsOfEntrants($e->tie->entrants ?? []));
        }

        $finished = self::reload(
            $tournament->orderByHand('A', ['gold', 'green', 'red', 'blue'], 'Drawn at the desk.')->finishRound()
        );
        self::assertSame(['gold', 'green'], self::playing($finished->games('F')[0]));
    }

    public function testStoppingTheLastRoundEndsTheTournamentAlsoIfNothingWasPlayed() : void {
        $group = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($group)), seed: 5);

        $over = self::reload($tournament->finishRound(cancelOpenGames: 'Nobody came.'));

        self::assertTrue($over->isOver());
        self::assertNull($over->currentRound());
        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($over->cancelledGames()));
        self::assertSame(0, $over->totalMinutes(10, 5, 20));
        self::assertSame([], $over->playingFewer('A'));
    }

    public function testAnOpenGroupGetsItsGamesAfterTheCancelledOnes() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $winners = new Group('W', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $others = new Group('O', [new Rest($a)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($winners, $others)), seed: 5);
        $tournament = self::playSeeded($tournament, $tournament->games()[2]->id);
        $tournament = self::playSeeded($tournament, $tournament->games()[3]->id);
        $order = self::ids($tournament->games());

        $stopped = self::reload($tournament->finishRound(cancelOpenGames: 'Too late.'));

        self::assertSame($order, array_slice(self::ids($stopped->games()), 0, 6));
        self::assertSame([$order[0], $order[1], $order[4], $order[5]], self::ids($stopped->cancelledGames()));
        self::assertSame(array_slice(self::ids($stopped->games()), 6), self::ids($stopped->playableGames()));
        self::assertNotSame([], $stopped->playableGames());
    }

    public function testADecidingGameOfTheNewRoundComesAfterItsGamesNotBeforeCancelledOnesOfTheLast() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $f = new Group('F', ['gray', 'pink', 'cyan'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), seed: 5);
        $tournament = self::playSeeded($tournament, $tournament->games()[0]->id);
        $stopped = $tournament->finishRound(cancelOpenGames: 'Too late.');

        $added = self::reload($stopped->addDecidingGame('F', ['gray', 'pink']));

        self::assertSame([...self::ids($stopped->games()), 'F-4'], self::ids($added->games()));
    }

    public function testTheTimeAndWhoPlaysFewerDoNotCountCancelledGames() : void {
        $tournament = self::two();
        // Two groups of four with six games each, and the final
        self::assertSame(13 * 10 + 11 * 2 + 20, $tournament->totalMinutes(10, 2, 20));

        $one = $tournament->cancelGame(self::gameOf($tournament, 'red', 'gold'), reason: 'Too late.');

        self::assertSame(12 * 10 + 10 * 2 + 20, $one->totalMinutes(10, 2, 20));
        self::assertSame(['red', 'gold'], self::idsOfEntrants($one->playingFewer('A')));
        self::assertSame([], $one->playingFewer('B'));

        // Without any game of the first round there's no break after it either
        foreach ($one->playableGames() as $game) {
            $one = $one->cancelGame($game, reason: 'Too late.');
        }
        self::assertSame(10, $one->totalMinutes(10, 2, 20));
    }

    public function testADecidingGameThatIsNotNeededAnymoreDoesNotStopAnything() : void {
        $tournament = self::level()->addDecidingGame('A', ['red', 'blue']);
        // With this one red and blue aren't level anymore
        $tournament = self::between($tournament, 'red', 'gold');
        self::assertSame(['A-7'], self::ids($tournament->decidingGamesNotCounting()));

        $stopped = self::reload($tournament->finishRound(cancelOpenGames: 'Too late.'));

        self::assertNotContains('A-7', self::ids($stopped->games()));
        // It was added by hand all the same, and reopening the round brings it back
        self::assertContains('decidingGame', array_column(self::changes($stopped), 'change'));
        self::assertContains('A-7', self::ids($stopped->reopenRound()->games()));
        self::assertSame(['red', 'gray'], self::playing($stopped->games('F')[0]));
    }

    public function testStoppingDoesNotSkipADecidingGameThatIsNeeded() : void {
        $tournament = self::level()->addDecidingGame('A', ['red', 'blue']);
        $state = $tournament->toState();

        try {
            $tournament = $tournament->finishRound(cancelOpenGames: 'Too late.');
            self::fail('The deciding game is needed.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(
                "Round 1 can't be stopped while deciding game 'A-7' is open and 'red' and 'blue' are still level. "
                . 'Play it, or cancel it with cancelGame() and settle the tie another way.',
                $e->getMessage(),
            );
            self::assertSame(['A-7'], self::ids($e->openGames));
            self::assertSame(['red', 'blue'], self::idsOfEntrants($e->tie->entrants ?? []));
        }
        self::assertSame($state, $tournament->toState());

        $cancelled = self::reload($tournament->cancelGame('A-7', reason: 'No time for it.'));
        self::assertSame([], $cancelled->decidingGamesNotCounting());

        try {
            $cancelled = $cancelled->finishRound(cancelOpenGames: 'Too late.');
            self::fail('The tie still decides who moves on.');
        } catch (CannotFinishRoundException $e) {
            self::assertSame(['red', 'blue'], self::idsOfEntrants($e->tie->entrants ?? []));
        }

        $ordered = $cancelled->orderByHand('A', ['blue', 'red'], 'Coin.');
        $finished = self::reload($ordered->finishRound(cancelOpenGames: 'Too late.'));

        // It stays as a cancelled game, and everything that was done by hand is there in its order
        $open = self::ids($tournament->openGames('A'));
        self::assertSame('A-7', array_pop($open));
        self::assertSame('No time for it.', $finished->cancelledGames()[2]->cancelReason);
        self::assertSame([...$open, 'A-7'], self::ids($finished->cancelledGames()));
        $kinds = [['decidingGame', 'A-7'], ['cancellation', 'A-7'], ['orderByHand', null]];
        foreach ($open as $id) {
            $kinds[] = ['cancellation', $id];
        }
        self::assertSame(
            $kinds,
            array_map(
                static fn (array $change) : array => [$change['change'], $change['game'] ?? null],
                self::changes($finished),
            ),
        );
        self::assertSame(['blue', 'gray'], self::playing($finished->games('F')[0]));
    }

    public function testACancelledDecidingGameCanBeBroughtBackOrRemoved() : void {
        $added = self::level()->addDecidingGame('A', ['red', 'blue']);
        $cancelled = $added->cancelGame('A-7', reason: 'No time for it.');

        self::assertSame($added->toState(), $cancelled->restoreGame('A-7')->toState());

        $removed = self::reload($cancelled->removeDecidingGame('A-7'));
        self::assertSame([], $removed->cancelledGames());
        self::assertSame([], self::changes($removed));
    }

    public function testStoppingARoundLeavesTheOtherCategoriesAlone() : void {
        $tournament = self::categories();
        $tournament = self::playSeeded($tournament, 'O-1');
        $tournament = $tournament->cancelGame($tournament->playableGames('old')[3], reason: 'A broken chair.');
        $old = self::positions($tournament, 'old');

        $stopped = self::reload($tournament->finishRound('young', cancelOpenGames: 'Bedtime.'));

        self::assertCount(1, $stopped->cancelledGames('old'));
        self::assertCount(2, $stopped->cancelledGames('young'));
        self::assertCount(5, [...$stopped->playedGames('old'), ...$stopped->playableGames('old')]);
        // Its cancelled game is where it was
        self::assertSame($old[$stopped->cancelledGames('old')[0]->id], self::positions($stopped, 'old')[$stopped->cancelledGames('old')[0]->id]);
        self::assertSame('O', $stopped->currentRound('old')?->groups[0]->id);
        self::assertSame('Y-final', $stopped->currentRound('young')?->groups[0]->id);
        self::assertFalse($stopped->isOver('young'));
    }

    public function testCancelledGamesKeepTheirPlaceWhenTheGamesAreOrderedAgain() : void {
        $tournament = self::categories();
        // Two of the category that goes on, with open games before and after them
        $games = $tournament->playableGames('old');
        $tournament = $tournament->cancelGame($games[1], reason: 'Late.')->cancelGame($games[4], reason: 'Late.');
        $positions = self::positions($tournament);

        $stopped = self::reload($tournament->finishRound('young', cancelOpenGames: 'Bedtime.'));

        foreach ($stopped->cancelledGames() as $game) {
            self::assertSame($positions[$game->id], self::positions($stopped)[$game->id], $game->id);
        }
    }

    public function testEveryRefusedSavedCancellationNamesTheWrongValue() : void {
        $tournament = self::level();
        $open = $tournament->openGames('A')[0]->id;
        $played = $tournament->playedGames('A')[0]->id;
        $state = $tournament->addDecidingGame('A', ['red', 'blue'])->cancelGame($open, reason: 'Late.')->toState();
        $cancellation = ['change' => 'cancellation', 'game' => $open, 'reason' => 'Late.'];
        $deciding = ['change' => 'decidingGame', 'game' => 'A-7'];
        self::assertSame([$deciding, $cancellation], $state['changes']);

        $refused = [
            'changes.0.change: there is no change of the kind \'x\'.'  => [['change' => 'x'], $cancellation],
            'changes.1.game: the state has no game \'A-9\'.'           => [$deciding, [...$cancellation, 'game' => 'A-9']],
            "changes.2.game: game '{$open}' is cancelled already."     => [$deciding, $cancellation, $cancellation],
            "changes.1.game: game '{$played}' has a result, so it can't be cancelled." => [$deciding, [...$cancellation, 'game' => $played]],
            'changes.1.game: game \'F-1\' is in round 2, which hasn\'t started.' => [$deciding, [...$cancellation, 'game' => 'F-1']],
            'changes.0.game: game \'A-7\' is a deciding one, the change that adds it has to come first.' => [
                [...$cancellation, 'game' => 'A-7'],
                $deciding,
            ],
            'changes.1.reason: a cancellation needs a reason.'           => [$deciding, [...$cancellation, 'reason' => ' ']],
            'changes.1.reason: the reason of a cancellation has to be valid UTF-8 text.' => [$deciding, [...$cancellation, 'reason' => "\xfc"]],
            'changes.1.extra: unknown key.'                              => [$deciding, [...$cancellation, 'extra' => 1]],
            "changes.0.game: game '{$open}' isn't a deciding one."     => [[...$deciding, 'game' => $open]],
            'changes.1.game: game \'A-7\' is added already.'           => [$deciding, $deciding],
            'changes: game \'A-7\' is a deciding one, but no change adds it.' => [$cancellation],
        ];
        foreach ($refused as $message => $changes) {
            try {
                Tournament::fromState([...$state, 'changes' => $changes]);
                self::fail("Loaded, not refused: {$message}");
            } catch (InvalidStateException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    /**
     * Random games are played, cancelled and brought back, deciding games are added and removed, and rounds are
     * stopped. Saving and loading after every step
     * ends like the tournament that was never saved.
     *
     * @param Closure():Tournament $start
     */
    #[DataProvider('randomEvents')]
    public function testAnEventWithRandomCancellationsCanAlwaysBePlayedToTheEnd(int $seed, Closure $start) : void {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $whole = $start();
        $saved = $start();
        $ids = self::ids($whole->games());
        for ($step = 0; !$whole->isOver(); ++$step) {
            self::assertLessThan(500, $step);
            $change = self::randomStep($whole, $random);
            $whole = $change($whole);
            $saved = self::reload($change($saved));

            self::assertSame($whole->toState(), $saved->toState());
            self::assertConsistent($saved);
        }

        self::assertSame([], $saved->openGames());
        // Games are only added, none is lost
        self::assertSame([], array_diff($ids, self::ids($saved->games())));
    }

    /**
     * @return iterable<string,array{int,Closure():Tournament}>
     */
    public static function randomEvents() : iterable {
        $groups = static function () : Plan {
            $a = new Group('A', ['a1', 'a2', 'a3', 'a4', 'a5'], new RoundRobin());
            $b = new Group('B', ['b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7'], new GamesPerEntrant(2, entrantsPerGame: 3));
            $final = new Group('F', [new Best(2, from: $a), new Best(1, from: $b)], new RoundRobin());
            $winners = new Group('W', [Matching::all($final, Column::Wins->atLeast(1))], new RoundRobin());

            return new Plan(new Round($a, $b), new Round($final), new Round($winners));
        };
        $categories = static function () : Plan {
            $a = new Group('A', ['a1', 'a2', 'a3', 'a4'], new RoundRobin());
            $b = new Group('B', ['b1', 'b2', 'b3'], new RoundRobin());
            $c = new Group('C', [new Best(2, from: $a)], new RoundRobin());
            $d = new Group('D', [new Best(2, from: $b), new Rest($a)], new RoundRobin());

            return new Plan(
                new Category('young', new Round($a), new Round($c)),
                new Category('old', new Round($b), new Round($d)),
            )->withParallelCategories();
        };
        for ($seed = 1; $seed <= 20; ++$seed) {
            yield "groups, seed {$seed}" => [$seed, static fn () : Tournament => Tournament::start($groups(), seed: $seed)];

            yield "categories, seed {$seed}" => [$seed, static fn () : Tournament => Tournament::start($categories(), seed: $seed)];
        }
    }

    /**
     * @return Closure(Tournament):Tournament the next thing the organiser does
     */
    private static function randomStep(Tournament $tournament, Randomizer $random) : Closure {
        $playable = $tournament->playableGames();
        $cancelled = array_values(
            array_filter(
                $tournament->cancelledGames(),
                static function (Game $game) use ($tournament) : bool {
                    try {
                        $restored = $tournament->restoreGame($game);

                        return true;
                    } catch (InvalidCancellationException) {
                        return false;
                    }
                },
            )
        );
        $chance = $random->getInt(1, 100);
        foreach ($tournament->plan->groups as $group) {
            $current = array_any(
                $playable,
                static fn (Game $game) : bool => $game->group === $group->id,
            );
            $tie = $tournament->table($group)->ties()[0] ?? null;
            if ($current && null !== $tie && $chance > 92) {
                $level = self::idsOfEntrants(array_slice($tie, 0, 2));

                return static fn (Tournament $t) : Tournament => $t->addDecidingGame($group, $level);
            }
        }
        $deciding = array_find($playable, static fn (Game $game) : bool => $game->deciding);
        if (null !== $deciding && $chance <= 5) {
            return static fn (Tournament $t) : Tournament => $t->removeDecidingGame($deciding->id);
        }
        if ([] !== $cancelled && $chance <= 12) {
            $game = $cancelled[$random->getInt(0, count($cancelled) - 1)];

            return static fn (Tournament $t) : Tournament => $t->restoreGame($game->id);
        }
        if ([] !== $playable && $chance <= 92) {
            $game = $playable[$random->getInt(0, count($playable) - 1)];
            if ($chance <= 40) {
                return static fn (Tournament $t) : Tournament => $t->cancelGame($game->id, "Step {$chance}.");
            }
            $winner = $game->entrants[$random->getInt(0, count($game->entrants) - 1)];

            return static fn (Tournament $t) : Tournament => $t->record($game->id, self::win($game, $winner->id()));
        }

        // The round is stopped, and if something is in the way, that's dealt with first
        $current = array_values(array_filter(
            $tournament->plan->categories,
            static fn (Category $category) : bool => null !== $tournament->currentRound($category),
        ));
        $category = [] === $current ? null : $current[$random->getInt(0, count($current) - 1)]->id;

        try {
            $stopped = $tournament->finishRound($category, cancelOpenGames: 'Time is up.');

            return static fn (Tournament $t) : Tournament => $t->finishRound($category, cancelOpenGames: 'Time is up.');
        } catch (CannotFinishRoundException $e) {
            $needed = $e->openGames[0] ?? null;
            if (null !== $needed) {
                return $chance % 2
                    ? static fn (Tournament $t) : Tournament => $t->cancelGame($needed->id, 'No time for it.')
                    : static fn (Tournament $t) : Tournament => $t->record($needed->id, self::win($needed, $needed->entrants[0]->id()));
            }
            $tie = $e->tie ?? throw $e;
            $ids = self::idsOfEntrants($random->shuffleArray($tie->entrants));

            return static fn (Tournament $t) : Tournament => $t->orderByHand($tie->group ?? $category, $ids, 'Lot.');
        }
    }

    private static function assertConsistent(Tournament $tournament) : void {
        $games = $tournament->games();
        self::assertSame(array_unique(self::ids($games)), self::ids($games));
        $cancelled = self::ids($tournament->cancelledGames());
        self::assertSame([], array_intersect($cancelled, self::ids($tournament->openGames())));
        self::assertSame([], array_intersect($cancelled, self::ids($tournament->playedGames())));
        self::assertCount(count($games), [...$cancelled, ...$tournament->openGames(), ...$tournament->playedGames()]);
        foreach ($tournament->plan->groups as $group) {
            $played = array_filter($tournament->playedGames($group), static fn (Game $game) : bool => !$game->deciding);
            self::assertSame(
                array_sum(array_map(static fn (Game $game) : int => count($game->entrants), $played)),
                array_sum(array_column($tournament->table($group)->rows, 'games')),
            );
        }
    }

    /**
     * Two groups of four, whose winners meet in a final.
     */
    private static function two() : Tournament {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan', 'lime'], new RoundRobin());
        $final = new Group('F', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());

        return Tournament::start(new Plan(new Round($a, $b), new Round($final)), seed: 2027);
    }

    /**
     * A group of four in which red and blue are level at the top, with their games against gold still open. The best one
     * meets gray in the next round.
     */
    private static function level() : Tournament {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'gray'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), seed: 5);
        $tournament = self::between($tournament, 'red', 'green');
        $tournament = self::between($tournament, 'blue', 'green');
        $tournament = self::between($tournament, 'green', 'gold');

        return self::between($tournament, 'red', 'blue', draw: true);
    }

    /**
     * Two categories side by side. In the young one, ann and bob are ahead whatever happens in their two open games.
     */
    private static function categories() : Tournament {
        $young = new Group('Y', ['ann', 'bob', 'cid', 'dan'], new RoundRobin());
        $old = new Group('O', ['eve', 'fay', 'gus', 'hal'], new RoundRobin());

        $tournament = Tournament::start(
            new Plan(
                new Category('young', new Round($young), new Round(new Group('Y-final', [new Best(2, from: $young)], new RoundRobin()))),
                new Category('old', new Round($old)),
            )->withParallelCategories(),
            seed: 5,
        );
        foreach (['ann', 'bob'] as $winner) {
            $tournament = self::between($tournament, $winner, 'cid');
            $tournament = self::between($tournament, $winner, 'dan');
        }

        return $tournament;
    }

    private static function gameOf(Tournament $tournament, string $first, string $second) : Game {
        $game = array_find(
            $tournament->games(),
            static fn (Game $game) : bool => !$game->deciding && $game->allEntrantsKnown()
                && [] === array_diff([$first, $second], self::playing($game)),
        );
        self::assertNotNull($game);

        return $game;
    }

    /**
     * Records the game of the two, which the first one wins or they draw.
     */
    private static function between(Tournament $tournament, string $first, string $second, bool $draw = false) : Tournament {
        $game = self::gameOf($tournament, $first, $second);

        return $tournament->record(
            $game,
            new Result(new SingleResult($first, score: 1), new SingleResult($second, score: $draw ? 1 : 0)),
        );
    }

    private static function win(Game $game, int|string $winner) : Result {
        $results = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $results[] = new SingleResult($entrant, score: $entrant->id() === $winner ? 1 : 0);
        }

        return new Result(...$results);
    }

    /**
     * The one with the better seed wins.
     */
    private static function playSeeded(Tournament $tournament, string $id) : Tournament {
        $game = array_find($tournament->playableGames(), static fn (Game $game) : bool => $game->id === $id);
        self::assertNotNull($game);
        // Who has the lowest spot of the group is seeded highest
        $seeded = self::playing($game);
        $spots = $game->spots;
        array_multisort($spots, $seeded);

        return $tournament->record($game, self::win($game, $seeded[0]));
    }

    private static function playAll(Tournament $tournament) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            $tournament = self::playSeeded($tournament, $game->id);
        }

        return $tournament;
    }

    /**
     * Through JSON, as an application would store it.
     */
    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @param Closure():mixed $refused
     */
    private static function assertRefusal(
        Closure $refused,
        CancellationRefusal $refusal,
        string $message,
    ) : InvalidCancellationException {
        try {
            $refused();
        } catch (InvalidCancellationException $e) {
            self::assertSame($refusal, $e->refusal);
            self::assertSame($message, $e->getMessage());

            return $e;
        }
        self::fail("Nothing was refused: {$message}");
    }

    /**
     * @return array<array<mixed>> as they're saved
     */
    private static function changes(Tournament $tournament) : array {
        $changes = $tournament->toState()['changes'];
        self::assertIsArray($changes);
        self::assertContainsOnlyArray($changes);

        return $changes;
    }

    /**
     * @param array<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_values(array_map(static fn (Game $game) : string => $game->id, $games));
    }

    /**
     * @param null|string $category only its games
     *
     * @return array<string,int> where each game is among all, by id
     */
    private static function positions(Tournament $tournament, ?string $category = null) : array {
        $positions = array_flip(self::ids($tournament->games()));

        return null === $category
            ? $positions
            : array_intersect_key($positions, array_flip(self::ids($tournament->games($category))));
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function idsOfEntrants(array $entrants) : array {
        return array_values(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants));
    }

    /**
     * @return list<int|string>
     */
    private static function playing(Game $game) : array {
        self::assertTrue($game->allEntrantsKnown());

        return self::idsOfEntrants($game->entrants);
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return list<int|string>
     */
    private static function entrantsOf(array $rows) : array {
        return array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $rows);
    }
}
