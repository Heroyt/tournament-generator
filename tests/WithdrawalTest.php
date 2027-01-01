<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Absence;
use TournamentGenerator\Category;
use TournamentGenerator\Departure;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CancellationRefusal;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\GameChangeRefusal;
use TournamentGenerator\Exception\InvalidCancellationException;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\ScorePerGame;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;

/**
 * Entrants who leave: withdrawing, undoing it and replacing.
 *
 * @internal
 */
#[CoversNothing]
final class WithdrawalTest extends TestCase
{
    public function testOpenGamesAreLostByDefaultAndPlayedOnesStay() : void {
        $tournament = self::group(['red', 'blue', 'green', 'yellow']);
        $played = self::between($tournament, 'red', 'blue');
        $tournament = self::score($tournament, $played, ['red' => 5, 'blue' => 2]);

        $withdrawn = self::reload($tournament->withdraw('red'));

        self::assertSame(self::ids($tournament->games()), self::ids($withdrawn->games()));
        self::assertEquals($tournament->result($played), $withdrawn->result($played));
        foreach (['green', 'yellow'] as $other) {
            $game = self::between($withdrawn, 'red', $other);
            self::assertSame(Absence::DecidedWithoutPlay, $game->absence);
            self::assertSame(['red'], self::names($game->withdrawn));
            $result = $withdrawn->result($game);
            self::assertNotNull($result);
            self::assertSame(1, $result->position($other));
            self::assertSame(2, $result->position('red'));
            self::assertNull($result->score($other));
            self::assertNull($result->score('red'));
        }
        self::assertCount(3, $withdrawn->openGames());
        self::assertCount(3, $withdrawn->playableGames());
        self::assertCount(3, $withdrawn->playedGames());
        // games, wins, losses, points, score, without play
        self::assertSame([3, 1, 2, 3, 5, 2], self::row($withdrawn, 'A', 'red'));
        self::assertSame([1, 1, 0, 3, 0, 1], self::row($withdrawn, 'A', 'green'));
        self::assertSame([1, 0, 1, 0, 2, 0], self::row($withdrawn, 'A', 'blue'));
        self::assertTrue(self::rowOf($withdrawn, 'A', 'red')->withdrawn);
        self::assertFalse(self::rowOf($withdrawn, 'A', 'green')->withdrawn);

        $decided = self::between($withdrawn, 'red', 'green');
        $refusal = self::refusal(InvalidResultException::class, static fn () => $withdrawn->record($decided, self::outcome(['green' => 1, 'red' => 0])));
        self::assertStringContainsString("'red' has withdrawn", $refusal->getMessage());
        self::assertSame(
            CancellationRefusal::Withdrawn,
            self::refusal(InvalidCancellationException::class, static fn () => $withdrawn->cancelGame($decided, 'Rain.'))->refusal,
        );
        self::assertSame(
            GameChangeRefusal::Withdrawn,
            self::refusal(InvalidGameChangeException::class, static fn () => $withdrawn->moveGame($decided))->refusal,
        );
        self::assertSame(
            GameChangeRefusal::Withdrawn,
            self::refusal(InvalidGameChangeException::class, static fn () => $withdrawn->addGame('A', ['red', 'blue']))->refusal,
        );
        // A correction of what was played is fine
        $corrected = $withdrawn->record($played, self::outcome(['red' => 1, 'blue' => 2]));
        self::assertSame(2, $corrected->result($played)?->position('red'));
        self::assertTrue(self::playOut($withdrawn)->isOver());
    }

    public function testAWinWithoutPlayDoesNotPullTheScorePerGameDown() : void {
        $play = static function (bool $lowestWins) : Tournament {
            $group = new Group('A', ['leaver', 'ann', 'bob', 'cid'], new RoundRobin(), lowestScoreWins: $lowestWins);
            $tournament = Tournament::start(new Plan(new Round($group)), 1);
            // Bob beat the leaver with a high score before it left, Ann never got to play it
            $tournament = self::score($tournament, self::between($tournament, 'bob', 'leaver'), $lowestWins ? ['bob' => 3, 'leaver' => 9] : ['bob' => 9, 'leaver' => 3]);
            $tournament = self::score($tournament, self::between($tournament, 'ann', 'cid'), ['ann' => 6, 'cid' => 6]);
            $tournament = self::score($tournament, self::between($tournament, 'bob', 'cid'), ['bob' => 6, 'cid' => 6]);

            return $tournament->withdraw('leaver');
        };

        foreach ([false, true] as $lowestWins) {
            $table = self::reload($play($lowestWins))->table('A');
            $ann = self::find($table->rows, 'ann');
            $bob = self::find($table->rows, 'bob');
            // Ann: one draw and one game without play; her average is that of the draw alone, 6
            self::assertSame([2, 4, 6, 1], [$ann->games, $ann->points, $ann->score, $ann->withoutPlay]);
            self::assertSame([2, 4, $lowestWins ? 9 : 15, 0], [$bob->games, $bob->points, $bob->score, $bob->withoutPlay]);
            // Both have 2 points per game, and Bob the better average: 7.5 against 6, or 4.5 where the lowest wins.
            // A walkover counted as a score of 0 would have made Ann's 3, which is better there
            self::assertLessThan($ann->rank, $bob->rank);
        }

        // Level on points per game: the score decides, and a walkover counted as a score of 0 would put Ann last
        foreach ([new ScorePerGame(), new TotalScore()] as $rule) {
            $group = new Group('A', ['leaver', 'ann', 'bob', 'cid', 'dan'], new RoundRobin(), rankingRules: [new PointsPerGame(), $rule]);
            $tournament = Tournament::start(new Plan(new Round($group)), 1);
            $tournament = self::score($tournament, self::between($tournament, 'ann', 'cid'), ['ann' => 8, 'cid' => 1]);
            $tournament = self::score($tournament, self::between($tournament, 'bob', 'leaver'), ['bob' => 5, 'leaver' => 1]);
            $tournament = self::score($tournament, self::between($tournament, 'bob', 'dan'), ['bob' => 5, 'dan' => 1]);
            $table = self::reload($tournament->withdraw('leaver'))->table('A');

            self::assertSame(['ann', 'bob'], [$table->rows[0]->entrant->id(), $table->rows[1]->entrant->id()], $rule::class);
            self::assertSame($rule::class, null === $table->rows[1]->separatedBy ? null : $table->rows[1]->separatedBy::class);
        }
    }

    public function testDeletingAllGamesTakesTheirResultsFromTheOthersAndKeepsIdsUsed() : void {
        $tournament = self::group(['red', 'blue', 'green', 'yellow']);
        $lost = self::between($tournament, 'red', 'blue');
        $tournament = self::score($tournament, $lost, ['red' => 1, 'blue' => 5]);
        $before = $tournament->toState();

        $deleted = self::reload($tournament->withdraw('red', Withdrawal::AllGamesDeleted));

        self::assertCount(3, $deleted->games());
        self::assertCount(0, $deleted->playedGames());
        self::assertSame([0, 0, 0, 0, 0, 0], self::row($deleted, 'A', 'blue'));
        self::assertSame([0, 0, 0, 0, 0, 0], self::row($deleted, 'A', 'red'));
        self::assertTrue(self::rowOf($deleted, 'A', 'red')->withdrawn);
        self::refusal(UnknownGameException::class, static fn () => $deleted->result($lost));
        self::refusal(UnknownGameException::class, static fn () => $deleted->record($lost, self::outcome(['red' => 1, 'blue' => 2])));
        self::assertSame([], self::names($deleted->playingFewer('A')));
        self::assertSame('A-7', self::ids($deleted->addGame('A', ['blue', 'green'])->games())[3]);
        self::assertSame(3 * 10, $deleted->totalMinutes(10));

        self::assertSame($before, $deleted->restoreEntrant('red')->toState());
    }

    public function testUnplayedGamesCountForNobody() : void {
        $tournament = self::group(['red', 'blue', 'green']);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'blue'), ['red' => 1, 'blue' => 0]);

        $withdrawn = self::reload($tournament->withdraw('red', Withdrawal::OpenGamesUnplayed));

        $game = self::between($withdrawn, 'red', 'green');
        self::assertSame(Absence::NotPlayed, $game->absence);
        self::assertNull($withdrawn->result($game));
        self::assertCount(1, $withdrawn->openGames());
        self::assertSame([1, 1, 0, 3, 1, 0], self::row($withdrawn, 'A', 'red'));
        self::assertSame([0, 0, 0, 0, 0, 0], self::row($withdrawn, 'A', 'green'));
        self::assertSame(['green'], self::names($withdrawn->playingFewer('A')));
        self::assertSame(2 * 10, $withdrawn->totalMinutes(10));
        self::assertTrue(self::playOut($withdrawn)->isOver());
    }

    public function testInGamesOfThreeTheOthersPlayAndWhoeverWithdrewIsLast() : void {
        $tournament = self::group(['red', 'blue', 'green'], new RoundRobin(2, 3));
        [$first, $second] = self::ids($tournament->games());

        $withdrawn = self::reload($tournament->withdraw('red'));

        $game = $withdrawn->games()[0];
        self::assertSame(Absence::OthersPlay, $game->absence);
        self::assertNull($withdrawn->result($first));
        self::assertCount(2, $withdrawn->openGames());
        $refusal = self::refusal(
            InvalidResultException::class,
            static fn () => $withdrawn->record($first, self::outcome(['red' => 9, 'blue' => 2, 'green' => 1])),
        );
        self::assertStringContainsString("'red' has withdrawn", $refusal->getMessage());

        $recorded = self::reload($withdrawn->record($first, self::outcome(['blue' => 2, 'green' => 7])));

        $result = $recorded->result($first);
        self::assertNotNull($result);
        self::assertSame([3, 2, 1], [$result->position('red'), $result->position('blue'), $result->position('green')]);
        self::assertNull($result->score('red'));
        // 3 for the first of three, 2 for the second, nothing for whoever left
        self::assertSame([1, 1, 0, 3, 7, 0], self::row($recorded, 'A', 'green'));
        self::assertSame([1, 0, 0, 2, 2, 0], self::row($recorded, 'A', 'blue'));
        self::assertSame(1, self::rowOf($recorded, 'A', 'blue')->seconds);
        self::assertSame([1, 0, 1, 0, 0, 1], self::row($recorded, 'A', 'red'));

        // With one left, the game is decided
        $alone = self::reload($recorded->withdraw('blue'));
        $game = $alone->games()[1];
        self::assertSame(Absence::DecidedWithoutPlay, $game->absence);
        self::assertSame(['blue', 'red'], self::sorted(self::names($game->withdrawn)));
        $result = $alone->result($second);
        self::assertNotNull($result);
        self::assertSame([2, 2, 1], [$result->position('red'), $result->position('blue'), $result->position('green')]);
        self::assertSame([2, 2, 0, 6, 7, 1], self::row($alone, 'A', 'green'));
        self::assertSame([2, 0, 2, 0, 0, 2], self::row($alone, 'A', 'red'));
        self::assertEquals($recorded->result($first), $alone->result($first));

        // Removing the result leaves a game that only the third one could play
        $removed = self::reload($alone->removeResult($first));
        self::assertSame(Absence::DecidedWithoutPlay, $removed->games()[0]->absence);
        self::assertTrue(self::playOut($removed)->isOver());
    }

    public function testInGamesOfThreeAllGamesOfTheEntrantAreDeletedForTheOthersToo() : void {
        $tournament = self::group(['red', 'blue', 'green', 'yellow'], new RoundRobin(1, 3));
        $game = array_find($tournament->games(), static fn (Game $game) : bool => in_array('red', self::names($game->entrants), true));
        self::assertNotNull($game);
        $others = array_values(array_diff(self::names($game->entrants), ['red']));
        $tournament = self::score($tournament, $game, ['red' => 3, $others[0] => 2, $others[1] => 1]);

        $deleted = self::reload($tournament->withdraw('red', Withdrawal::AllGamesDeleted));

        // Only the game without red is left, played and open ones with it are all gone
        self::assertCount(1, $deleted->games());
        self::assertCount(1, $deleted->openGames());
        foreach ($others as $other) {
            self::assertSame([0, 0, 0, 0, 0, 0], self::row($deleted, 'A', $other));
        }
    }

    public function testTheNextInTheTableMovesOnInsteadOfWhoeverHasWithdrawn() : void {
        $a = new Group('A', [1, 2, 3, 4], new RoundRobin());
        $b = new Group('B', [5, 6, 7, 8], new RoundRobin());
        $c = new Group('C', [9, 10, 11, 12], new RoundRobin());
        $from = [$a, $b, $c];
        $tournament = Tournament::start(new Plan(
            new Round($a, $b, $c),
            new Round(
                new Group('first', [Best::rank(1, $a), Best::rank(1, $b)], new RoundRobin()),
                new Group('second', [new BestAcross(2, 2, $from)], new RoundRobin()),
                new Group('two wins', [Matching::all($c, Column::Rank->atMost(2))], new RoundRobin()),
                new Group('rest', [new Rest($a, $b)], new RoundRobin()),
            ),
        ), 1);
        $tournament = self::playAll($tournament);

        // The winners of A and C and the second of B leave after their games
        $withdrawn = self::reload($tournament->withdraw(1)->withdraw(9)->withdraw(6));
        $finished = self::reload($withdrawn->finishRound());

        self::assertSame([2, 5], self::entrantsOf($finished, 'first'));
        // Of the second ones of those who are left, 3, 7 and 11, the two stronger ones
        self::assertSame([3, 7], self::entrantsOf($finished, 'second'));
        self::assertSame([10, 11], self::entrantsOf($finished, 'two wins'));
        // The rest of A and B is all who are left and taken by no rule: 4 and 8, and two places stay empty
        self::assertSame([4, 8], self::entrantsOf($finished, 'rest'));
        self::assertTrue(self::playOut($finished)->isOver());
        // The tables of the finished round stay as they were, only marked
        self::assertSame(1, $finished->table('A')->rows[0]->entrant->id());
        self::assertTrue($finished->table('A')->rows[0]->withdrawn);
    }

    public function testAPlaceThatNobodyCanTakeStaysEmptyAndItsGamesAreNotPlayed() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $b = new Group('B', [4, 5, 6], new RoundRobin());
        $winners = new Group('W', [new Best(2, $a), new Best(2, $b)], new RoundRobin());
        $final = new Group('F', [new Best(2, $winners)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($winners), new Round($final)), 1);

        // All but one of A leave before anybody played
        $withdrawn = self::reload($tournament->withdraw(2)->withdraw(3));
        $second = self::reload(self::playAll($withdrawn)->finishRound());

        self::assertSame([1, 4, 5], self::entrantsOf($second, 'W'));
        $empty = array_values(array_filter($second->games('W'), static fn (Game $game) : bool => !$game->allEntrantsKnown()));
        self::assertCount(3, $empty);
        foreach ($empty as $game) {
            self::assertSame(Absence::NotPlayed, $game->absence);
        }
        self::assertCount(3, $second->playableGames('W'));
        self::refusal(InvalidResultException::class, static fn () => $second->record($empty[0], self::outcome([1 => 2, 4 => 1])));
        self::assertCount(3, $second->table('W')->rows);

        // Withdrawing also from the round that's being played, until nobody is left: every round can be finished
        $third = self::reload($second->withdraw(1)->withdraw(4)->withdraw(5)->finishRound());
        self::assertSame([], self::entrantsOf($third, 'F'));
        self::assertSame([], $third->table('F')->rows);
        self::assertSame([], $third->openGames());
        self::assertTrue(self::reload($third->finishRound())->isOver());
    }

    public function testOneWhoIsLeftInAFinalGroupMovesOnAlone() : void {
        $a = new Group('A', [1, 2], new RoundRobin());
        $final = new Group('F', [new Best(2, $a)], new RoundRobin());
        $third = new Group('T', [new Best(1, $final), 9], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($final), new Round($third)), 1);

        $last = self::reload(self::reload($tournament->withdraw(1)->finishRound())->finishRound());

        self::assertSame([2, 9], self::entrantsOf($last, 'T'));
        self::assertTrue(self::playOut($last)->isOver());
    }

    public function testWithdrawingTakesEveryCurrentRoundAndEveryFixedSpotInLaterOnes() : void {
        $young = new Group('Y', ['ann', 'eva', 'ida'], new RoundRobin());
        $old = new Group('O', ['ann', 'bob', 'cid'], new RoundRobin());
        $later = new Group('L', ['ann', Best::rank(1, $old)], new RoundRobin());
        $plan = new Plan(
            new Category('young', new Round($young)),
            new Category('old', new Round($old), new Round($later)),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, 1);

        foreach (Withdrawal::cases() as $choice) {
            $withdrawn = self::reload($tournament->withdraw('ann', $choice));

            $expected = match ($choice) {
                Withdrawal::OpenGamesLost     => [Absence::DecidedWithoutPlay],
                Withdrawal::OpenGamesUnplayed => [Absence::NotPlayed],
                Withdrawal::AllGamesDeleted   => [],
            };
            foreach (['Y', 'O', 'L'] as $group) {
                $own = array_values(array_filter(
                    $withdrawn->games($group),
                    static fn (Game $game) : bool => in_array('ann', self::names($game->entrants), true),
                ));
                self::assertSame(
                    $expected,
                    array_values(array_unique(array_map(static fn (Game $game) : ?Absence => $game->absence, $own), SORT_REGULAR)),
                    "{$choice->value} {$group}",
                );
            }
            // The game of the later round has no result before its round starts
            if ([] !== $withdrawn->games('L')) {
                self::assertNull($withdrawn->result('L-1'));
            }
            $second = self::reload(self::playAll($withdrawn, 'old')->finishRound('old'));
            if (Withdrawal::OpenGamesLost === $choice) {
                self::assertSame(1, $second->result('L-1')?->position('bob'));
                self::assertSame([1, 1, 0, 3, 0, 1], self::row($second, 'L', 'bob'));
            }
            self::assertTrue(self::playOut($second)->isOver());
        }
    }

    public function testWithdrawingInTheLastRound() : void {
        $tournament = self::group(['ann', 'bob']);

        $withdrawn = self::reload($tournament->withdraw('ann'));

        self::assertSame('bob', $withdrawn->table('A')->rows[0]->entrant->id());
        self::assertSame([], $withdrawn->openGames());
        $over = self::reload($withdrawn->finishRound());
        self::assertSame(
            LineupRefusal::TournamentOver,
            self::refused(static fn () => $over->withdraw('bob'))->refusal,
        );
        self::assertSame(LineupRefusal::RoundFinished, self::refused(static fn () => $over->restoreEntrant('ann'))->refusal);
        self::assertSame(
            LineupRefusal::TournamentOver,
            self::refused(static fn () => $over->replace('bob', 'cid'))->refusal,
        );
    }

    public function testTiesAndOrdersByHandAreBetweenThoseWhoAreLeft() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [Best::rank(1, $a), 9], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($final)), 1);
        foreach ($tournament->playableGames('A') as $game) {
            $tournament = $tournament->record($game, new Result(
                new SingleResult($game->entrants[0], position: 1),
                new SingleResult($game->entrants[1], position: 1),
            ));
        }
        $ordered = $tournament->orderByHand('A', [3, 2, 1], 'Drawn.');
        $deciding = $tournament->addDecidingGame('A', [1, 2]);

        // The order by hand goes on to count for those who are left
        self::assertSame([3, 9], self::entrantsOf($ordered->withdraw(1)->finishRound(), 'F'));
        self::assertSame([], $ordered->withdraw(1)->ordersByHandNotCounting());
        $withdrawn = self::reload($ordered->withdraw(3));
        self::assertSame([2, 9], self::entrantsOf($withdrawn->finishRound(), 'F'));
        self::assertInstanceOf(Departure::class, $withdrawn->table('A')->rows[2]->separatedBy);

        // 1 and 2 were to decide; with 1 gone, its deciding game is decided and 2 and 3 are left to settle
        $withdrawn = self::reload($deciding->withdraw(1));
        self::refusal(InvalidSettlementException::class, static fn () => $withdrawn->orderByHand('A', [1, 2, 3], 'Drawn.'));
        self::refusal(InvalidSettlementException::class, static fn () => $withdrawn->addDecidingGame('A', [1, 2]));
        $refusal = self::refusal(CannotFinishRoundException::class, static fn () => $withdrawn->finishRound());
        self::assertNotNull($refusal->tie);
        self::assertSame([2, 3], self::names($refusal->tie->entrants));
        self::assertSame([3, 9], self::entrantsOf($withdrawn->orderByHand('A', [3, 2], 'Drawn.')->finishRound(), 'F'));
    }

    public function testADecidingGameOfThreeIsStillPlayedByTheOthersAndDecides() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin(), new Points(), rankingRules: [new PointsPerGame(), new DirectEncounter()]);
        $final = new Group('F', [Best::rank(1, $a), 9], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($final)), 1);
        foreach ($tournament->playableGames('A') as $game) {
            $tournament = $tournament->record($game, new Result(
                new SingleResult($game->entrants[0], position: 1),
                new SingleResult($game->entrants[1], position: 1),
            ));
        }
        $tournament = $tournament->addDecidingGame('A', [1, 2, 3])->withdraw(1);

        $game = $tournament->games('A')[3];
        self::assertSame(Absence::OthersPlay, $game->absence);
        self::assertSame([], $tournament->decidingGamesNotCounting());
        self::refusal(CannotFinishRoundException::class, static fn () => $tournament->finishRound());
        $decided = self::reload($tournament->record($game, self::outcome([2 => 0, 3 => 1])));

        self::assertContains(3, self::entrantsOf($decided->finishRound(), 'F'));
    }

    public function testRestoringIsRefusedOnceSomethingCameAfter() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin(1, 3));
        $b = new Group('B', [Best::rank(1, $a), 'x'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $withdrawn = $tournament->withdraw('red');
        self::assertSame($tournament->toState(), $withdrawn->restoreEntrant('red')->toState());
        self::assertSame(LineupRefusal::NotWithdrawn, self::refused(static fn () => $tournament->restoreEntrant('red'))->refusal);
        self::assertSame(LineupRefusal::Withdrawn, self::refused(static fn () => $withdrawn->withdraw('red'))->refusal);
        self::assertSame(LineupRefusal::UnknownEntrant, self::refused(static fn () => $tournament->withdraw('pink'))->refusal);

        $played = self::score($withdrawn, $withdrawn->games()[0], ['blue' => 1, 'green' => 0]);
        $refusal = self::refused(static fn () => $played->restoreEntrant('red'));
        self::assertSame(LineupRefusal::HasResult, $refusal->refusal);
        self::assertSame(['A-1'], self::ids($refusal->games));
        self::assertNull($refusal->group);

        $finished = $played->finishRound();
        $refusal = self::refused(static fn () => $finished->restoreEntrant('red'));
        self::assertSame(LineupRefusal::RoundFinished, $refusal->refusal);
        self::assertSame('A', $refusal->group);
        self::assertSame(['red'], $refusal->entrants);

        // Reopened, the withdrawal stays, and can be undone once the result is gone
        $reopened = self::reload($finished->reopenRound());
        self::assertTrue($reopened->table('A')->rows[2]->withdrawn);
        $restored = self::reload($reopened->removeResult('A-1')->restoreEntrant('red'));
        self::assertSame($tournament->toState(), $restored->toState());
    }

    public function testReopeningKeepsTheWithdrawalAndEmptiesTheSpotsAgain() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [new Best(3, $a), 9], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($final)), 1));

        // Withdrawn after the round was finished: it keeps its spot in the final, which is lost there
        $after = self::reload($tournament->finishRound()->withdraw(1));
        self::assertSame([1, 2, 3, 9], self::entrantsOf($after, 'F'));
        $reopened = self::reload($after->reopenRound());
        self::assertTrue($reopened->table('A')->rows[0]->withdrawn);
        self::assertSame([2, 3, 9], self::entrantsOf($reopened->finishRound(), 'F'));

        // Withdrawn before it was finished: reopening and finishing again gives the same
        $before = self::reload($tournament->withdraw(1)->finishRound());
        self::assertSame([2, 3, 9], self::entrantsOf($before, 'F'));
        self::assertSame($before->toState(), self::reload($before->reopenRound())->finishRound()->toState());
    }

    public function testResultsThatAWithdrawalDeletedInALaterRoundAreOnlyDroppedOnPurpose() : void {
        $a = new Group('A', [1, 2], new RoundRobin());
        $final = new Group('F', [new Best(2, $a), 9], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($final)), 1))->finishRound();
        $game = self::between($tournament, 1, 9, 'F');
        $tournament = self::reload(self::score($tournament, $game, [1 => 1, 9 => 0])->withdraw(9, Withdrawal::AllGamesDeleted));

        $refusal = self::refusal(CannotReopenRoundException::class, static fn () => $tournament->reopenRound());
        self::assertSame([$game->id], self::ids($refusal->playedGames));

        $reopened = self::reload($tournament->reopenRound(dropChanges: true));
        self::assertSame([], $reopened->playedGames('F'));
        self::assertNull($reopened->restoreEntrant(9)->result($game->id));
    }

    public function testANewEntrantTakesOverSpotsAndResults() : void {
        $a = new Group('A', [new Team('red', 'Red'), new Team('blue', 'Blue'), new Team('green', 'Green')], new RoundRobin());
        $b = new Group('B', [Best::rank(1, $a), new Team('x', 'X')], new RoundRobin());
        $c = new Group('C', [$a->entrants[0], new Team('y', 'Y')], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($b), new Round($c));
        $tournament = Tournament::start($plan, 1);
        $played = self::between($tournament, 'red', 'blue');
        $tournament = self::score($tournament, $played, ['red' => 4, 'blue' => 1]);
        $new = new Team('pink', 'Pink');

        $replaced = $tournament->replace('red', $new);

        self::assertSame(self::ids($tournament->games()), self::ids($replaced->games()));
        self::assertSame(1, $replaced->result($played)?->position('pink'));
        self::assertSame(4, $replaced->result($played)->score($new));
        self::assertContains($new, $replaced->games('A')[0]->entrants + $replaced->games('A')[1]->entrants);
        self::assertSame(['blue', 'green', 'pink'], self::sorted(self::names(array_column($replaced->table('A')->rows, 'entrant'))));
        $row = self::rowOf($replaced, 'A', 'pink');
        self::assertSame($new, $row->entrant);
        self::assertSame('red', $row->replaces?->id());
        self::assertFalse($row->withdrawn);
        self::assertNull($row->replacedBy);
        // The later round with its fixed spot
        self::assertSame(['pink', 'y'], self::entrantsOf($replaced, 'C'));

        // Loading takes every old and new object
        $objects = self::objects($plan, $new);
        $loaded = Tournament::fromState(self::throughJson($replaced->toState()), entrants: $objects);
        self::assertSame($replaced->toState(), $loaded->toState());
        self::assertSame($new, self::rowOf($loaded, 'A', 'pink')->entrant);
        $missing = self::refusal(
            InvalidStateException::class,
            static fn () => Tournament::fromState($replaced->toState(), entrants: self::objects($plan)),
        );
        self::assertSame(['pink'], $missing->missingEntrants);

        $finished = self::reload(self::playAll($replaced)->finishRound());
        self::assertSame(['pink', 'x'], self::entrantsOf($finished, 'B'));
        self::assertTrue(self::playOut($finished)->isOver());
    }

    public function testAFinishedRoundKeepsTheOldOneAndTheSpotThatMovedOnIsTheNewOnes() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [new Best(2, $a), 9], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($final)), 1))->finishRound();

        $replaced = self::reload($tournament->replace(1, 7));

        self::assertSame([1, 2, 3], self::names(array_column($replaced->table('A')->rows, 'entrant')));
        self::assertSame(7, self::rowOf($replaced, 'A', 1)->replacedBy?->id());
        self::assertFalse(self::rowOf($replaced, 'A', 1)->withdrawn);
        self::assertNotInstanceOf(Departure::class, self::rowOf($replaced, 'A', 2)->separatedBy);
        self::assertSame([2, 7, 9], self::entrantsOf($replaced, 'F'));

        // Reopened, the new one takes over the results of that round too, and moves on with them
        $reopened = self::reload($replaced->reopenRound());
        self::assertSame([7, 2, 3], self::names(array_column($reopened->table('A')->rows, 'entrant')));
        self::assertSame([2, 7, 9], self::entrantsOf($reopened->finishRound(), 'F'));
    }

    public function testStartingAtZeroLeavesThePlayedGamesWithTheOldOne() : void {
        $a = new Group('A', [1, 2, 3, 4], new RoundRobin());
        $final = new Group('F', [new Best(2, $a), 9], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($final)), 1);
        $played = self::between($tournament, 1, 2);
        $tournament = self::score($tournament, $played, [1 => 3, 2 => 0]);

        $replaced = self::reload($tournament->replace(1, 7, Replacement::StartsAtZero));

        self::assertSame(self::ids($tournament->games()), self::ids($replaced->games()));
        self::assertSame(1, $replaced->result($played)?->position(1));
        self::assertSame($played->id, self::between($replaced, 1, 2)->id);
        self::between($replaced, 7, 3);
        self::between($replaced, 7, 4);
        self::assertSame([1, 1, 0, 3, 3, 0], self::row($replaced, 'A', 1));
        self::assertSame([0, 0, 0, 0, 0, 0], self::row($replaced, 'A', 7));
        self::assertCount(5, $replaced->table('A')->rows);
        self::assertSame(7, self::rowOf($replaced, 'A', 1)->replacedBy?->id());
        self::assertSame(1, self::rowOf($replaced, 'A', 7)->replaces?->id());
        self::assertSame([7], self::names($replaced->playingFewer('A')));
        self::assertSame([], $replaced->playingMore('A'));

        // The old one has left: it's first in the table, but the next ones move on
        $finished = self::playAll($replaced)->finishRound();
        self::assertSame(1, $finished->table('A')->rows[0]->entrant->id());
        self::assertNotContains(1, self::entrantsOf($finished, 'F'));
        self::assertTrue(self::playOut($finished)->isOver());

        // Without its result, the game is the new one's like any other open one
        $removed = self::reload($replaced->removeResult($played));
        self::between($removed, 7, 2);
        self::assertCount(4, $removed->table('A')->rows);
    }

    public function testWhoeverHasWithdrawnCanBeReplaced() : void {
        $tournament = self::group([1, 2, 3], new RoundRobin());
        $tournament = self::score($tournament, self::between($tournament, 1, 2), [1 => 3, 2 => 0]);

        foreach (Replacement::cases() as $how) {
            foreach (Withdrawal::cases() as $choice) {
                $replaced = self::reload($tournament->withdraw(1, $choice)->replace(1, 7, $how));
                $label = "{$choice->value} {$how->value}";

                // The open game is open again, for the new one
                $open = self::between($replaced, 7, 3);
                self::assertNull($open->absence, $label);
                self::assertNull($replaced->result($open), $label);
                $takesOver = Replacement::TakesOverResults === $how && Withdrawal::AllGamesDeleted !== $choice;
                self::assertSame($takesOver ? 1 : 0, self::rowOf($replaced, 'A', 7)->games, $label);
                self::assertSame(Withdrawal::AllGamesDeleted === $choice ? 2 : 3, count($replaced->games()), $label);
                if (!$takesOver) {
                    $old = self::rowOf($replaced, 'A', 1);
                    self::assertTrue($old->withdrawn, $label);
                    self::assertSame(7, $old->replacedBy?->id(), $label);
                }
                self::assertSame(LineupRefusal::Replaced, self::refused(static fn () => $replaced->restoreEntrant(1))->refusal);
                self::assertTrue(self::playOut($replaced)->isOver());
            }
        }
    }

    public function testAReplacementCanBeReplacedAndTheReplacementsAreRefusedWithReasons() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $b = new Group('B', [4, 5, 6], new RoundRobin());
        $later = new Group('L', [new Best(1, $a), 8], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($later)), 1);
        $tournament = self::score($tournament, self::between($tournament, 1, 2), [1 => 1, 2 => 0]);

        $twice = self::reload($tournament->replace(1, 7, Replacement::StartsAtZero));
        $twice = self::score($twice, self::between($twice, 7, 3), [7 => 2, 3 => 0]);
        $twice = self::reload($twice->replace(7, 9, Replacement::StartsAtZero));

        self::assertSame(1, self::rowOf($twice, 'A', 1)->games);
        self::assertSame(1, self::rowOf($twice, 'A', 7)->games);
        self::assertSame(1, self::rowOf($twice, 'A', 7)->replaces?->id());
        self::assertSame(9, self::rowOf($twice, 'A', 7)->replacedBy?->id());
        self::assertSame(7, self::rowOf($twice, 'A', 9)->replaces?->id());

        $refusals = [
            [fn () => $tournament->replace(1, 4), LineupRefusal::AlreadyInRound],
            [fn () => $tournament->replace(1, '2'), LineupRefusal::AlreadyInRound],
            [fn () => $tournament->replace(1, 1), LineupRefusal::InvalidEntrant],
            [fn () => $tournament->replace(1, 8), LineupRefusal::InLaterRound],
            [fn () => $tournament->replace(77, 7), LineupRefusal::UnknownEntrant],
            [fn () => $tournament->withdraw(2)->replace(1, 2), LineupRefusal::Withdrawn],
            [fn () => $twice->replace(1, 10), LineupRefusal::Replaced],
            [fn () => $twice->withdraw(7), LineupRefusal::Replaced],
            // The old one still has a row in the group
            [fn () => $twice->replace(9, 1), LineupRefusal::AlreadyInRound],
            [fn () => $twice->addLateEntrant('B', 1), LineupRefusal::AlreadyInRound],
            [fn () => $tournament->replace(3, 7)->addLateEntrant('B', 3), LineupRefusal::Replaced],
            [fn () => $tournament->withdraw(8)->addLateEntrant('A', 8), LineupRefusal::Withdrawn],
        ];
        foreach ($refusals as $i => [$change, $why]) {
            self::assertSame($why, self::refused($change)->refusal, (string) $i);
        }
        self::assertSame([9], self::refused(static fn () => $twice->withdraw(7))->entrants);

        // A replacement made by mistake is undone by another one, as long as nothing stayed with the old one
        $back = self::reload($tournament->replace(3, 7)->replace(7, 3));
        self::assertNull(self::rowOf($back, 'A', 3)->replacedBy);
        self::assertTrue(self::playOut($back)->isOver());
    }

    public function testASpotThatStaysEmptyInAGameOfThreeLeavesItToTheOthers() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [new Best(3, $a), 9], new RoundRobin(1, 3));
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($final)), 1));

        $finished = self::reload($tournament->withdraw(1)->finishRound());

        self::assertCount(4, $finished->playableGames());
        foreach ($finished->playableGames() as $game) {
            self::assertNotContains('?', self::names($game->entrants));
        }
        $short = array_values(array_filter($finished->playableGames('F'), static fn (Game $game) : bool => 2 === count($game->entrants)));
        self::assertCount(3, $short);
        // The empty place is as if it were last: the second of three
        $recorded = self::reload($finished->record($short[0], new Result(
            new SingleResult($short[0]->entrants[0], position: 1),
            new SingleResult($short[0]->entrants[1], position: 2),
        )));
        self::assertSame(2, self::rowOf($recorded, 'F', $short[0]->entrants[1]->id())->points);
        self::assertTrue(self::playOut($recorded)->isOver());
    }

    public function testAnOpenGroupThatCantBePairedSaysHowToGoOn() : void {
        $a = new Group('A', [1, 2, 3, 4], new RoundRobin());
        $b = new Group('B', [Matching::all($a, Column::Games->atLeast(1))], new GamesPerEntrant(1));
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($b)), 1))->withdraw(1);

        $refusal = self::refusal(CannotFinishRoundException::class, static fn () => $tournament->finishRound());

        self::assertStringContainsString('restoreEntrant()', $refusal->getMessage());
        $finished = self::reload($tournament->restoreEntrant(1)->finishRound()->withdraw(1));
        self::assertTrue(self::playOut($finished)->isOver());
    }

    public function testAddedGamesAreTreatedLikeTheOthers() : void {
        $tournament = self::group([1, 2, 3])->addGame('A', [1, 2]);

        self::assertSame(Absence::DecidedWithoutPlay, self::reload($tournament->withdraw(1))->games()[3]->absence);
        self::assertCount(1, self::reload($tournament->withdraw(1, Withdrawal::AllGamesDeleted))->games());
        $replaced = self::reload($tournament->replace(1, 7));
        self::assertSame([7, 2], self::names($replaced->games()[3]->entrants));
        self::assertTrue(self::playOut($replaced->withdraw(7)->removeGame('A-4'))->isOver());
    }

    public function testADecidingGameOnlySeparatesOnceEveryoneWhoIsLeftHasPlayed() : void {
        $tournament = self::group([1, 2, 3, 4]);
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, new Result(
                new SingleResult($game->entrants[0], position: 1),
                new SingleResult($game->entrants[1], position: 1),
            ));
        }
        $tournament = $tournament->addDecidingGame('A', [1, 2, 3])->withdraw(1);

        $decided = self::reload($tournament->record('A-7', self::outcome([2 => 1, 3 => 0])));

        // 4 didn't play in it and is level with 2 and 3 as before
        self::assertSame([[2, 3, 4]], array_map(self::names(...), $decided->table('A')->ties()));
    }

    public function testWhoWasReplacedCanComeBackElsewhereAndStaysGoneWhereTheyWere() : void {
        $young = new Group('Y', [1, 2, 3], new RoundRobin());
        $old = new Group('O', [4, 5, 6], new RoundRobin());
        $plan = new Plan(
            new Category('young', new Round($young), new Round(new Group('Y2', [new Best(2, $young), 8], new RoundRobin()))),
            new Category('old', new Round($old), new Round(new Group('O2', [new Best(2, $old), 9], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, 1);
        $tournament = self::score($tournament, self::between($tournament, 1, 2), [1 => 5, 2 => 0]);

        $back = self::reload($tournament->replace(1, 7, Replacement::StartsAtZero)->replace(4, 1));

        self::assertSame(7, self::rowOf($back, 'Y', 1)->replacedBy?->id());
        self::assertSame(4, self::rowOf($back, 'O', 1)->replaces?->id());
        $finished = self::reload(self::playAll($back, 'young')->finishRound('young'));
        self::assertNotContains(1, self::entrantsOf($finished, 'Y2'));
        self::assertTrue(self::playOut($finished)->isOver());
    }

    public function testReopeningIsRefusedIfAReplacementWouldPutSomebodyTwiceIntoTheRound() : void {
        $a = new Group('A', [1, 2], new RoundRobin());
        $b = new Group('B', [3, 4], new RoundRobin());
        $later = new Group('L', [Best::rank(1, $a), 9], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a, $b), new Round($later)), 1))->finishRound();

        // 4 is out after round 1 and comes in for 1, who has moved on
        $replaced = self::reload($tournament->replace(1, 4));

        $refusal = self::refusal(CannotReopenRoundException::class, static fn () => $replaced->reopenRound());
        self::assertStringContainsString('the entrant 4 would be in round 1 twice', $refusal->getMessage());
    }

    public function testLateEntrantsWithdrawAndAreReplaced() : void {
        $tournament = self::group([1, 2, 3]);
        $late = $tournament->withdraw(1)->addLateEntrant('A', 4);

        // Everyone who is there wins against whoever has withdrawn, also who came late
        $game = self::between($late, 4, 1);
        self::assertSame(Absence::DecidedWithoutPlay, $game->absence);
        self::assertSame(1, self::reload($late)->result($game->id)?->position(4));

        $withdrawn = self::reload($late->withdraw(4, Withdrawal::AllGamesDeleted));
        self::assertSame(LineupRefusal::Withdrawn, self::refused(static fn () => $withdrawn->removeLateEntrant('A', 4))->refusal);
        $restored = self::reload($withdrawn->restoreEntrant(4)->removeLateEntrant('A', 4));
        self::assertSame($tournament->withdraw(1)->games()[0]->id, $restored->games()[0]->id);
        self::assertTrue(self::playOut($restored)->isOver());

        // A replaced late entrant's spot goes to the new one, also after somebody else joins
        $substituted = $tournament->addLateEntrant('A', 4)->replace(4, 5);
        self::assertSame(LineupRefusal::Replaced, self::refused(static fn () => $substituted->removeLateEntrant('A', 4))->refusal);
        $replaced = self::reload($substituted->addLateEntrant('A', 6));
        self::between($replaced, 5, 6);
        self::assertSame([], array_filter($replaced->games(), static fn (Game $game) : bool => in_array(4, self::names($game->entrants), true)));
        self::assertSame(LineupRefusal::NotLateEntrant, self::refused(static fn () => $replaced->removeLateEntrant('A', 5))->refusal);
        self::assertTrue(self::playOut($replaced)->isOver());
    }

    public function testForgedStatesAreRefusedWithThePathOfTheWrongValue() : void {
        $tournament = self::group([1, 2, 3], new RoundRobin(1, 3));
        $state = self::score($tournament->withdraw(1), $tournament->games()[0], [2 => 1, 3 => 0])
            ->replace(3, 4, Replacement::StartsAtZero)
            ->toState()
        ;
        self::assertIsArray($state['changes']);
        [$withdrawal, $replacement] = $state['changes'];
        self::assertIsArray($withdrawal);
        self::assertIsArray($replacement);
        self::assertIsArray($state['results']);
        $result = $state['results'][0];
        self::assertIsArray($result);
        self::assertSame([0], $result['absentSeats']);

        $forged = [
            'changes.0.entrant'    => ['changes' => [['entrant' => 9] + $withdrawal, $replacement]],
            'changes.0.gamesAre'   => ['changes' => [['gamesAre' => 'eaten'] + $withdrawal, $replacement]],
            'changes.0.finishedBefore.0' => ['changes' => [['finishedBefore' => [0]] + $withdrawal, $replacement]],
            'changes.1.entrant'    => ['changes' => [$withdrawal, ['entrant' => 9] + $replacement]],
            'changes.1.by'         => ['changes' => [$withdrawal, ['by' => 1] + $replacement]],
            'changes.1.resultsAre' => ['changes' => [$withdrawal, ['resultsAre' => 'some'] + $replacement]],
            'changes.1.keptGames.0' => ['changes' => [$withdrawal, ['keptGames' => ['A-9']] + $replacement]],
            'changes:'             => ['changes' => [$withdrawal, ['by' => 2] + $replacement]],
            'results.0.absentSeats.0' => ['results' => [['absentSeats' => [1]] + $result]],
            'results.0.positions'  => ['results' => [array_diff_key($result, ['absentSeats' => 0])]],
        ];
        foreach ($forged as $path => $changed) {
            $refusal = self::refusal(InvalidStateException::class, static fn () => Tournament::fromState(self::throughJson($changed + $state)));
            self::assertStringStartsWith(rtrim($path, ':') . ':', $refusal->getMessage());
        }
    }

    /**
     * Whatever happens in whatever order, the saved tournament is the same, and it always gets to its end.
     */
    #[DataProvider('events')]
    public function testAnyMixOfChangesGetsToTheEnd(int $seed) : void {
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', "leaving {$seed}", binary: true)));
        $tournament = self::reload(Tournament::start(self::randomPlan($random), $seed));
        $next = 100;

        for ($step = 0; $step < 60 && !$tournament->isOver(); ++$step) {
            $state = $tournament->toState();

            try {
                $tournament = self::randomChange($tournament, $random, $next);
            } catch (TournamentException $e) {
                self::assertSame($state, $tournament->toState(), $e->getMessage());

                continue;
            }
            $tournament = self::reload($tournament);
            $ids = self::ids($tournament->games());
            self::assertSame($ids, array_values(array_unique($ids)), "Seed {$seed}.");
            foreach ($tournament->games() as $game) {
                // A result names whoever plays, and everybody of the game who is known
                $result = $tournament->result($game);
                if (null !== $result) {
                    $named = array_map(static fn (SingleResult $single) : int|string => $single->entrant->id(), $result->results);
                    self::assertSame(
                        self::names(array_filter($game->entrants, static fn (Entrant|OpenSpot $one) : bool => $one instanceof Entrant)),
                        $named,
                        "Game {$game->id}, seed {$seed}.",
                    );
                }
            }
            foreach (array_keys($tournament->plan->groups) as $group) {
                $tournament->table($group);
                $tournament->playingFewer($group);
                $tournament->playingMore($group);
            }
            $tournament->tableOver();
        }

        self::assertTrue(self::reload(self::playOut($tournament))->isOver(), "Seed {$seed}.");
    }

    /**
     * @return iterable<int,array{int}>
     */
    public static function events() : iterable {
        for ($seed = 1; $seed <= 60; ++$seed) {
            yield $seed => [$seed];
        }
    }

    private static function randomChange(Tournament $tournament, Randomizer $random, int &$next) : Tournament {
        $categories = array_column($tournament->plan->categories, 'id') ?: [null];
        $current = [];
        foreach ($categories as $category) {
            $round = $tournament->currentRound($category);
            if (null !== $round) {
                $current[] = [$category, $round];
            }
        }
        [$category, $round] = $current[$random->getInt(0, count($current) - 1)];
        $group = $round->groups[$random->getInt(0, count($round->groups) - 1)]->id;
        $entrants = $withdrawn = [];
        foreach (array_keys($tournament->plan->groups) as $id) {
            foreach ($tournament->table($id)->rows as $row) {
                $entrants[(string) $row->entrant->id()] = $row->entrant->id();
                if ($row->withdrawn) {
                    $withdrawn[] = $row->entrant->id();
                }
            }
        }
        $entrant = self::pick(array_values($entrants), $random) ?? '';
        $open = $tournament->playableGames();
        $game = self::pick($open, $random);
        $choice = $random->getInt(0, 19);

        return match (true) {
            $choice < 3              => $tournament->withdraw($entrant, self::pick(Withdrawal::cases(), $random) ?? Withdrawal::OpenGamesLost),
            3 === $choice            => $tournament->restoreEntrant(self::pick($withdrawn, $random) ?? $entrant),
            $choice < 6              => $tournament->replace($entrant, $next++, self::pick(Replacement::cases(), $random) ?? Replacement::StartsAtZero),
            6 === $choice            => $tournament->addLateEntrant($group, $next++),
            7 === $choice            => $tournament->removeLateEntrant($group, $next - $random->getInt(1, 3)),
            8 === $choice && null !== $game  => $tournament->cancelGame($game, 'Time.'),
            9 === $choice && null !== $game  => $tournament->addGame($game->group, self::names(array_filter($game->entrants, static fn (Entrant $one) : bool => !in_array($one, $game->withdrawn, true)))),
            10 === $choice && null !== $game => $tournament->moveGame($game),
            11 === $choice           => $tournament->reopenRound($category, dropChanges: true),
            12 === $choice && null !== $game => $tournament->removeResult(self::pick($tournament->playedGames(), $random) ?? $game),
            13 === $choice           => self::settle($tournament, $category, $random),
            $choice < 16             => self::finish($tournament, $category, $random),
            null !== $game           => self::recordRandom($tournament, $game, $random),
            default                  => self::finish($tournament, $category, $random),
        };
    }

    /**
     * @template T
     *
     * @param list<T> $from
     *
     * @return null|T one of them, null if there are none
     */
    private static function pick(array $from, Randomizer $random) : mixed {
        return [] === $from ? null : $from[$random->getInt(0, count($from) - 1)];
    }

    private static function recordRandom(Tournament $tournament, Game $game, Randomizer $random) : Tournament {
        $results = [];
        foreach ($game->entrants as $entrant) {
            if (!in_array($entrant, $game->withdrawn, true) && $entrant instanceof Entrant) {
                $results[] = new SingleResult($entrant, score: $random->getInt(0, 3));
            }
        }

        return $tournament->record($game, new Result(...$results));
    }

    private static function settle(Tournament $tournament, int|string|null $category, Randomizer $random) : Tournament {
        $round = $tournament->currentRound($category);
        self::assertNotNull($round);
        foreach ($round->groups as $group) {
            $ties = $tournament->table($group)->ties();
            if ([] !== $ties) {
                return $random->getInt(0, 1)
                    ? $tournament->orderByHand($group, $ties[0], 'Drawn.')
                    : $tournament->addDecidingGame($group, $ties[0]);
            }
        }

        return $tournament;
    }

    /**
     * Finishing the round, settling what's in the way by hand.
     */
    private static function finish(Tournament $tournament, int|string|null $category, Randomizer $random) : Tournament {
        if (0 === $random->getInt(0, 3)) {
            return $tournament->finishRound($category, 'Time.');
        }
        $games = $tournament->playableGames($category);
        foreach ($games as $game) {
            $tournament = self::recordRandom($tournament, $game, $random);
        }

        return $tournament->finishRound($category);
    }

    private static function randomPlan(Randomizer $random) : Plan {
        $pairing = static fn () => 0 === $random->getInt(0, 2)
            ? new GamesPerEntrant($random->getInt(2, 3), 2)
            : new RoundRobin($random->getInt(1, 2), 0 === $random->getInt(0, 2) ? 3 : 2);
        $y = new Group('Y', range(1, $random->getInt(3, 5)), $pairing());
        $o = new Group('O', range(11, 10 + $random->getInt(3, 5)), $pairing());
        $categories = $random->getInt(0, 2);
        if (0 === $categories) {
            $w = new Group('W', [new Best(2, $y), new Best(2, $o)], new RoundRobin());
            $l = new Group('L', [new Rest($y, $o), 50], new RoundRobin());
            $f = new Group('F', [new BestAcross(2, 1, [$w, $l]), 50 + $random->getInt(1, 5)], new RoundRobin());

            return new Plan(new Round($y, $o), new Round($w, $l), new Round($f));
        }
        $w = new Group('W', [new Best(2, $y), 30], new RoundRobin());
        $l = new Group('L', [new Rest($o), 31], $pairing());
        $f = new Group('F', [Best::rank(1, $w), 32], new RoundRobin());
        $plan = new Plan(
            new Category('young', new Round($y), new Round($w), new Round($f)),
            new Category('old', new Round($o), new Round($l)),
        );

        return 1 === $categories ? $plan : $plan->withParallelCategories();
    }

    /**
     * Plays and finishes everything, ordering by hand whoever is level.
     */
    private static function playOut(Tournament $tournament) : Tournament {
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'end', binary: true)));
        for ($step = 0; !$tournament->isOver(); ++$step) {
            self::assertLessThan(60, $step, 'A round is blocked.');
            $categories = array_column($tournament->plan->categories, 'id') ?: [null];
            $category = array_find($categories, static fn (int|string|null $one) : bool => null !== $tournament->currentRound($one));
            foreach ($tournament->playableGames($category) as $game) {
                $tournament = self::recordRandom($tournament, $game, $random);
            }

            try {
                $tournament = $tournament->finishRound($category);
            } catch (CannotFinishRoundException $e) {
                self::assertNotNull($e->tie, $e->getMessage());
                $tournament = $tournament->orderByHand($e->tie->group ?? $category, $e->tie->entrants, 'Drawn.');
            }
        }

        return $tournament;
    }

    /**
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return list<int|string>
     */
    private static function names(array $entrants) : array {
        return array_values(array_map(
            static fn (Entrant|OpenSpot $entrant) : int|string => $entrant instanceof Entrant ? $entrant->id() : '?',
            $entrants,
        ));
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
     * @param array<int|string> $values
     *
     * @return list<int|string>
     */
    private static function sorted(array $values) : array {
        sort($values, SORT_NATURAL);

        return $values;
    }

    private static function playAll(Tournament $tournament, ?string $category = null) : Tournament {
        foreach ($tournament->playableGames($category) as $game) {
            $results = [];
            foreach ($game->entrants as $i => $entrant) {
                if (!in_array($entrant, $game->withdrawn, true)) {
                    // The smaller number wins, otherwise the stronger seed
                    $results[] = new SingleResult($entrant, score: 100 - (is_int($entrant->id()) ? $entrant->id() : $game->spots[$i]));
                }
            }
            $tournament = $tournament->record($game, new Result(...$results));
        }

        return $tournament;
    }

    /**
     * @param array<int|string> $entrants
     */
    private static function group(array $entrants, RoundRobin $pairing = new RoundRobin()) : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', $entrants, $pairing))), 1);
    }

    /**
     * @param array<int|string,int> $scores by entrant
     */
    private static function outcome(array $scores) : Result {
        $results = [];
        foreach ($scores as $entrant => $score) {
            $results[] = new SingleResult($entrant, score: $score);
        }

        return new Result(...$results);
    }

    /**
     * @param array<int|string,int> $scores by entrant
     */
    private static function score(Tournament $tournament, Game $game, array $scores) : Tournament {
        return $tournament->record($game, self::outcome($scores));
    }

    private static function between(Tournament $tournament, int|string $one, int|string $other, ?string $group = null) : Game {
        $game = array_find(
            $tournament->games($group),
            static fn (Game $game) : bool => in_array($one, self::names($game->entrants), true)
                && in_array($other, self::names($game->entrants), true),
        );
        self::assertNotNull($game, "No game between {$one} and {$other}.");

        return $game;
    }

    /**
     * @param list<TableRow> $rows
     */
    private static function find(array $rows, int|string $entrant) : TableRow {
        $row = array_find($rows, static fn (TableRow $row) : bool => $row->entrant->id() === $entrant);
        self::assertNotNull($row);

        return $row;
    }

    private static function rowOf(Tournament $tournament, string $group, int|string $entrant) : TableRow {
        return self::find($tournament->table($group)->rows, $entrant);
    }

    /**
     * @return array{int,int,int,int,int,int} games, wins, losses, points, score and games without play
     */
    private static function row(Tournament $tournament, string $group, int|string $entrant) : array {
        $row = self::rowOf($tournament, $group, $entrant);

        return [$row->games, $row->wins, $row->losses, $row->points, $row->score, $row->withoutPlay];
    }

    /**
     * @return array<int|string> the entrants in the table of the group, sorted
     */
    private static function entrantsOf(Tournament $tournament, string $group) : array {
        $ids = self::names(array_column($tournament->table($group)->rows, 'entrant'));

        return self::sorted($ids);
    }

    /**
     * @return list<Entrant> every team of the plan and those given, as new objects for the plan's ids
     */
    private static function objects(Plan $plan, Entrant ...$more) : array {
        $objects = [];
        foreach ($plan->rounds as $round) {
            foreach ($round->groups as $group) {
                foreach ($group->entries as $i => $entry) {
                    $object = $group->entrants[$i] ?? null;
                    if (is_string($entry) && $object instanceof Entrant) {
                        $objects[$entry] = $object;
                    }
                }
            }
        }

        return [...array_values($objects), ...array_values($more)];
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(self::throughJson($state));
        self::assertSame($state, $loaded->toState());
        // What isn't saved, but follows from what is
        self::assertSame(self::shown($tournament), self::shown($loaded));

        return $loaded;
    }

    /**
     * @return list<array{string,list<int|string>,?Absence,list<int|string>,?list<array{int|string,?int,?int}>}>
     */
    private static function shown(Tournament $tournament) : array {
        return array_map(
            static function (Game $game) use ($tournament) : array {
                $result = $tournament->result($game);

                return [
                    $game->id,
                    self::names($game->entrants),
                    $game->absence,
                    self::names($game->withdrawn),
                    null === $result ? null : array_map(
                        static fn (SingleResult $single) : array => [$single->entrant->id(), $single->score, $single->position],
                        $result->results,
                    ),
                ];
            },
            $tournament->games(),
        );
    }

    /**
     * @param array<mixed> $state
     */
    private static function throughJson(array $state) : mixed {
        return json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @template T of TournamentException
     *
     * @param class-string<T> $class
     * @param Closure():mixed $change
     *
     * @return T
     */
    private static function refusal(string $class, Closure $change) : TournamentException {
        try {
            $change();
        } catch (TournamentException $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());

            return $e;
        }
        self::fail('The change has to be refused.');
    }

    /**
     * @param Closure():mixed $change
     */
    private static function refused(Closure $change) : InvalidLineupChangeException {
        return self::refusal(InvalidLineupChangeException::class, $change);
    }
}
