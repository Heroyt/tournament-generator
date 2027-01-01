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
use TournamentGenerator\Correction;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\CorrectionRefusal;
use TournamentGenerator\Exception\InvalidCorrectionException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\OpenSpot;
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
use TournamentGenerator\SpotChange;
use TournamentGenerator\Table;
use TournamentGenerator\TableDifference;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Correcting a result of a finished round.
 *
 * @internal
 */
#[CoversNothing]
final class CorrectionTest extends TestCase
{
    public function testTheEffectIsShownWithoutChangingAnything() : void {
        $tournament = self::story();
        $before = $tournament->toState();

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        self::assertSame($before, $tournament->toState());
        self::assertTrue($correction->needsChoice());
        self::assertNull($correction->tie);
        self::assertNull($correction->cannotMove);
        self::assertSame(['F.0 blue for red', 'T.0 red for blue'], self::spots($correction));
        self::assertSame(['F-1'], self::ids($correction->lostResults));
        self::assertSame([], $correction->unfinishedRounds);
        self::assertSame(1, $correction->result?->position('blue'));
    }

    public function testWithTheEntrantsMovedItIsAsIfTheResultHadBeenRightFromTheStart() : void {
        $tournament = self::story();
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));

        self::assertSame(['blue', 'cyan'], self::entrants($moved, 'F-1'));
        self::assertSame(['red', 'pink'], self::entrants($moved, 'T-1'));
        self::assertNull($moved->result('F-1'));
        self::assertSame(['F-1', 'T-1'], self::ids($moved->playableGames()));
        self::assertSame([], $moved->differencesFromTables());
    }

    public function testWithTheLaterRoundsKeptOnlyTheTableChangesAndTheDifferenceIsRemembered() : void {
        $tournament = self::story();
        $game = self::gameOf($tournament, 'A', 'red', 'blue');
        $correction = $tournament->correction($game, self::winner('blue', 'red'));

        $kept = self::reload($tournament->correct($correction, LaterRounds::Keep));

        self::assertSame(['red', 'cyan'], self::entrants($kept, 'F-1'));
        self::assertEquals($tournament->result('F-1'), $kept->result('F-1'));
        self::assertSame('blue', $kept->table('A')->rows[0]->entrant->id());
        self::assertSame(['F: red, not blue', 'T: blue, not red'], self::differences($kept));

        // Ranked by what was played: red won the final
        $played = self::reload($kept->record('T-1', self::winner('blue', 'pink'))->finishRound());
        self::assertSame(
            ['red', 'cyan', 'blue', 'pink'],
            array_slice(self::order($played->tableOver()), 0, 4),
        );

        // A later correction that makes them agree clears the difference, with nothing to choose
        $back = $kept->correction($game, self::winner('red', 'blue'));
        self::assertFalse($back->needsChoice());
        self::assertSame([], $kept->correct($back)->differencesFromTables());
    }

    public function testAKeptRoundCanBeReopenedAndCorrectedAgain() : void {
        $tournament = self::story();
        $game = self::gameOf($tournament, 'A', 'red', 'blue');
        $kept = $tournament->correct($tournament->correction($game, self::winner('blue', 'red')), LaterRounds::Keep);

        // The kept correction can still be followed by moving the entrants
        $again = $kept->correction($game, self::winner('blue', 'red'));
        self::assertTrue($again->needsChoice());
        self::assertSame([], self::reload($kept->correct($again, LaterRounds::MoveEntrants))->differencesFromTables());

        $reopened = self::reload($kept->removeResult('F-1')->reopenRound());
        self::assertSame([], $reopened->differencesFromTables());
        $finished = self::reload($reopened->finishRound());
        self::assertSame(['blue', 'cyan'], self::entrants($finished, 'F-1'));
        self::assertSame([], $finished->differencesFromTables());

        $next = $finished->correct($finished->correction($game, self::winner('red', 'blue')), LaterRounds::Keep);
        self::assertSame(['F: blue, not red', 'T: red, not blue'], self::differences(self::reload($next)));
    }

    public function testWithoutAChangeForLaterRoundsNoChoiceIsNeeded() : void {
        $tournament = self::story();
        $game = self::gameOf($tournament, 'A', 'red', 'blue');

        $correction = $tournament->correction($game, new Result(new SingleResult('red', score: 7), new SingleResult('blue', score: 2)));

        self::assertFalse($correction->needsChoice());
        self::assertSame([], $correction->spotChanges);
        self::assertSame([], $correction->lostResults);
        $corrected = self::reload($tournament->correct($correction));
        self::assertSame(7, $corrected->result($game)?->score('red'));
        self::assertEquals($tournament->games(), $corrected->games());
        self::assertSame([], $corrected->differencesFromTables());
    }

    public function testRecordAndRemoveResultPointToTheCorrection() : void {
        $tournament = self::story();

        try {
            $changed = $tournament->record('A-1', self::winner('red', 'blue'));
            self::fail('A finished round took a result.');
        } catch (InvalidResultException $e) {
            self::assertStringContainsString('correction()', $e->getMessage());
        }

        try {
            $changed = $tournament->reopenRound();
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertStringContainsString('correction()', $e->getMessage());
        }

        $this->expectException(InvalidResultException::class);
        $this->expectExceptionMessage('correction() with null');
        $changed = $tournament->removeResult('A-1');
    }

    public function testAChoiceHasToBeMade() : void {
        $tournament = self::story();
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        $refused = self::refused(static fn () => $tournament->correct($correction));

        self::assertSame(CorrectionRefusal::ChoiceNeeded, $refused->refusal);
    }

    public function testAnEffectFromBeforeAnotherChangeCantBeApplied() : void {
        $tournament = self::story();
        $game = self::gameOf($tournament, 'A', 'red', 'blue');
        $correction = $tournament->correction($game, self::winner('blue', 'red'));
        // Across two requests the same fingerprint says that it's still the same effect
        $loaded = self::reload($tournament);
        $calculated = $loaded->correction($game, self::winner('blue', 'red'));
        self::assertSame($correction->fingerprint(), $calculated->fingerprint());
        self::assertNotSame($correction->fingerprint(), $loaded->correction($game, self::winner('red', 'blue'))->fingerprint());

        $changed = $tournament->record('T-1', self::winner('blue', 'pink'));

        $refused = self::refused(static fn () => $changed->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(CorrectionRefusal::Stale, $refused->refusal);
        self::assertNotSame(
            $correction->fingerprint(),
            $changed->correction($game, self::winner('blue', 'red'))->fingerprint(),
        );
        $applied = $changed->correct($changed->correction($game, self::winner('blue', 'red')), LaterRounds::MoveEntrants);
        // What was recorded in between is still there, as far as it still fits
        self::assertSame(['blue', 'cyan'], self::entrants($applied, 'F-1'));
    }

    public function testOnlyResultsOfFinishedRoundsAreCorrected() : void {
        $tournament = self::story();

        $refused = self::refused(static fn () => $tournament->correction('F-1', self::winner('red', 'cyan')));

        self::assertSame(CorrectionRefusal::RoundNotFinished, $refused->refusal);
        self::assertStringContainsString('record()', $refused->getMessage());
    }

    public function testACancelledGameCanHaveBeenPlayedAndAPlayedOneNot() : void {
        $tournament = Tournament::start(self::twoGroups(), seed: 1);
        $cancelled = self::gameOf($tournament, 'A', 'red', 'green');
        $tournament = self::reload(self::playAll($tournament->cancelGame($cancelled, 'Rain.'))->finishRound());

        $played = self::reload($tournament->correct($tournament->correction($cancelled, self::winner('red', 'green'))));
        self::assertSame([], $played->cancelledGames());
        self::assertSame(1, $played->result($cancelled)?->position('red'));

        $refused = self::refused(static fn () => $played->correction($cancelled, null));
        self::assertSame(CorrectionRefusal::InvalidReason, $refused->refusal);
        $removed = self::reload($played->correct($played->correction($cancelled, null, 'They never showed up.')));
        self::assertNull($removed->result($cancelled));
        self::assertSame(['They never showed up.'], array_column($removed->cancelledGames(), 'cancelReason'));

        $nothing = self::refused(static fn () => $removed->correction($cancelled, null, 'Again.'));
        self::assertSame(CorrectionRefusal::NothingToCorrect, $nothing->refusal);
    }

    public function testAGameOfAStoppedRoundCanHaveBeenPlayed() : void {
        $tournament = Tournament::start(self::twoGroups(), seed: 1);
        $open = self::gameOf($tournament, 'A', 'red', 'green');
        foreach ($tournament->playableGames() as $game) {
            if ($game->id !== $open) {
                $tournament = $tournament->record($game, self::better($game));
            }
        }
        $stopped = self::reload($tournament->finishRound(cancelOpenGames: 'Time is up.'));

        $corrected = self::reload($stopped->correct($stopped->correction($open, self::winner('red', 'green'))));

        self::assertSame([], $corrected->cancelledGames());
        // Reopening leaves it played
        self::assertNotNull($corrected->reopenRound()->result($open));
    }

    public function testEveryLaterRoundIsPartOfTheEffect() : void {
        $tournament = self::playAll(Tournament::start(self::knockout(), seed: 2));
        $tournament = self::playAll($tournament->finishRound());
        $tournament = self::reload(self::playAll($tournament->finishRound())->finishRound());
        self::assertTrue($tournament->isOver());

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        self::assertSame(['S1-1', 'S2-1', 'F-1', 'P-1'], self::ids($correction->lostResults));
        self::assertSame(array_slice($tournament->plan->rounds, 1), $correction->unfinishedRounds);
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(['S1-1', 'S2-1'], self::ids($moved->playableGames()));
        self::assertSame([], $moved->playedGames('F'));
        self::assertFalse($moved->games('F')[0]->allEntrantsKnown());

        // The same rounds again
        $finished = self::reload(self::playAll($moved)->finishRound());
        self::assertSame(['F-1', 'P-1'], self::ids($finished->playableGames()));
    }

    public function testARoundThatLosesNoResultStaysFinishedAndGamesGoWithTheirEntrants() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $b = new Group('G', [new Best(3, from: $a)], new RoundRobin());
        $c = new Group('H', [new Best(1, from: $b), 'z'], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($b), new Round($c)), seed: 3));
        $tournament = self::playAll($tournament->finishRound());
        $tournament = self::reload($tournament->finishRound());
        $results = self::played($tournament, 'G');

        // b was better than a
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'a', 'b'), self::winner('b', 'a'));

        self::assertFalse($correction->needsChoice());
        self::assertSame(['G.0 b for a', 'G.1 a for b'], self::spots($correction));
        $moved = self::reload($tournament->correct($correction));
        self::assertSame($results, self::played($moved, 'G'));
        self::assertSame($tournament->table('G')->rows[0]->entrant->id(), $moved->table('G')->rows[0]->entrant->id());
        self::assertSame(['H-1'], self::ids($moved->playableGames()));
    }

    public function testAnOpenGroupThatGrowsKeepsTheGamesOfThoseWhoStay() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
        $l = new Group('L', [new Rest($a)], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($w, $l)), seed: 4));
        $tournament = self::reload(self::playAll($tournament->finishRound())->finishRound());
        $between = self::scores($tournament, 'W-1');

        // With c beating a, three have two wins
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'a', 'c'), self::winner('c', 'a'));

        self::assertSame(['L-1'], self::ids($correction->lostResults));
        self::assertSame([$tournament->plan->rounds[1]], $correction->unfinishedRounds);
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame($between, self::scores($moved, 'W-1'));
        self::assertSame(['W-2', 'W-3'], self::ids($moved->playableGames()));
        self::assertSame([], $moved->games('L'));

        // And shrinking again, the ids of the games that are gone aren't used again
        $done = self::reload(self::playAll($moved)->finishRound());
        $back = $done->correct($done->correction(self::gameOf($done, 'A', 'a', 'c'), self::winner('a', 'c')), LaterRounds::MoveEntrants);
        self::assertSame(['W-1'], self::ids(self::reload($back)->games('W')));
        self::assertSame(['L-2'], self::ids($back->games('L')));
    }

    public function testATieThatDecidesWhoMovesOnHasToBeSettledFirst() : void {
        $tournament = self::story();
        $game = self::gameOf($tournament, 'A', 'red', 'green');

        // Now everybody in the group has beaten one other
        $correction = $tournament->correction($game, self::winner('green', 'red'));

        self::assertSame('A', $correction->tie?->group);
        self::assertSame(['red', 'blue', 'green'], self::names($correction->tie->entrants));
        self::assertTrue($correction->needsChoice());
        foreach ([LaterRounds::MoveEntrants, LaterRounds::Keep] as $choice) {
            $refused = self::refused(static fn () => $tournament->correct($correction, $choice));
            self::assertSame(CorrectionRefusal::Tie, $refused->refusal);
            self::assertSame($correction->tie, $refused->tie);
        }

        $settled = $correction->settle('A', ['green', 'red', 'blue'], 'Coin toss.');

        self::assertNull($settled->tie);
        self::assertSame(['F.0 green for red', 'T.0 red for blue'], self::spots($settled));
        $moved = self::reload($tournament->correct($settled, LaterRounds::MoveEntrants));
        self::assertSame(['green', 'cyan'], self::entrants($moved, 'F-1'));
        self::assertSame('green', $moved->table('A')->rows[0]->entrant->id());
        $kept = self::reload($tournament->correct($settled, LaterRounds::Keep));
        self::assertSame('green', $kept->table('A')->rows[0]->entrant->id());
        self::assertSame(['F: red, not green', 'T: blue, not red'], self::differences($kept));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testACorrectionInTheBeginnersReachesTheAdvanced(bool $parallel) : void {
        $young = new Group('Y', ['ann', 'bob', 'cid'], new RoundRobin());
        $old = new Group('O', ['eve', 'fay', 'gus'], new RoundRobin());
        $final = new Group('F', [new Best(1, from: $young), new Best(1, from: $old)], new RoundRobin());
        $plan = new Plan(new Category('young', new Round($young)), new Category('old', new Round($old), new Round($final)));
        $tournament = Tournament::start($parallel ? $plan->withParallelCategories() : $plan, seed: 5);
        $tournament = self::playAll($tournament)->finishRound('young');
        $tournament = self::playAll($tournament)->finishRound('old');
        $tournament = self::reload(self::playAll($tournament)->finishRound('old'));

        $correction = $tournament->correction(self::gameOf($tournament, 'Y', 'ann', 'bob'), self::winner('bob', 'ann'));

        self::assertSame(['F.0 bob for ann'], self::spots($correction));
        self::assertSame(['F-1'], self::ids($correction->lostResults));
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(['F-1'], self::ids($moved->playableGames()));
        self::assertSame(['bob', 'eve'], self::entrants($moved, 'F-1'));
        // What was played in the advanced and didn't depend on it stays
        self::assertSame(self::played($tournament, 'O'), self::played($moved, 'O'));
    }

    public function testChangesByHandOfThoseWhoLeaveTheGroupAreDropped() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'z'], new RoundRobin());
        $g = new Group('G', [new Rest($a)], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f, $g)), seed: 6))->finishRound();
        $cancelled = self::gameOf($tournament, 'F', 'b', 'z');
        $tournament = $tournament->cancelGame($cancelled, 'Late.')->addGame('F', ['a', 'b']);
        $added = self::gameOf($tournament, 'F', 'a', 'b', last: true);
        $tournament = self::reload($tournament->record(self::gameOf($tournament, 'G', 'c', 'd'), self::winner('c', 'd')));

        // c was second, not b
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'b', 'c'), self::winner('c', 'b'));

        self::assertSame(['F.1 c for b', 'G.0 b for c'], self::spots($correction));
        self::assertSame([$cancelled], self::ids($correction->cancelledGames));
        self::assertSame([$added], self::ids($correction->addedGames));
        self::assertSame(['G-1'], self::ids($correction->lostResults));
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame([], $moved->cancelledGames());
        self::assertSame(['F-1', 'F-2', 'F-3'], self::ids($moved->games('F')));
        self::assertSame(['G-1'], self::ids($moved->games('G')));
    }

    public function testOrdersByHandOfAnotherTableAndDecidingGamesOfThoseWhoLeftAreDropped() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $f = new Group('F', [new Best(3, from: $a)], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f)), seed: 6))->finishRound();
        // Everybody beats one other
        foreach ($tournament->playableGames() as $i => $game) {
            $tournament = $tournament->record($game, self::winner(...match ($game->id) {
                self::gameOf($tournament, 'F', 'a', 'b') => ['a', 'b'],
                self::gameOf($tournament, 'F', 'b', 'c') => ['b', 'c'],
                default                                  => ['c', 'a'],
            }));
        }
        $tournament = self::reload(
            $tournament->orderByHand('F', ['a', 'b', 'c'], 'Lot.')->addDecidingGame('F', ['a', 'c'])
        );

        // d was third, not c
        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'c', 'd'), self::winner('d', 'c'));

        self::assertCount(1, $correction->decidingGames);
        self::assertCount(1, $correction->orders);
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame([], $moved->ordersByHandNotCounting());
        self::assertSame(['F-1', 'F-2', 'F-3'], self::ids($moved->games('F')));
        // The game between the two who stay keeps its result
        self::assertSame([self::gameOf($moved, 'F', 'a', 'b')], self::ids($moved->playedGames('F')));
    }

    public function testALateEntrantWhoMovesInByTheCorrectionIsNoLongerLate() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $g = new Group('G', ['x', 'y'], new RoundRobin());
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f, $g)), seed: 7))->finishRound();
        $tournament = self::reload($tournament->addLateEntrant('G', 'c'));

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'b', 'c'), self::winner('c', 'b'));

        self::assertCount(1, $correction->lateEntrants);
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(['a', 'c'], self::entrants($moved, 'F-1'));
        self::assertSame(['G-1'], self::ids($moved->games('G')));
        // With the later round kept, the late entrant stays
        self::assertCount(3, self::reload($tournament->correct($correction, LaterRounds::Keep))->table('G')->rows);
    }

    public function testALateEntrantOfARoundThatHasntStartedAnymoreIsDropped() : void {
        $tournament = self::playAll(Tournament::start(self::knockout(), seed: 2))->finishRound();
        $tournament = self::playAll($tournament)->finishRound();
        $tournament = self::reload($tournament->addLateEntrant('P', 'late'));

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        self::assertCount(1, $correction->lateEntrants);
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertCount(2, $moved->games('P')[0]->entrants);
        self::assertSame(['P-1'], self::ids($moved->games('P')));
    }

    public function testWithdrawalsAndReplacementsStay() : void {
        $tournament = self::story();
        $tournament = self::reload($tournament->withdraw('blue')->replace('cyan', 'sub'));
        self::assertSame(['red', 'sub'], self::entrants($tournament, 'F-1'));

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'red', 'blue'), self::winner('blue', 'red'));

        // Blue won the group after all, but has left since and moves nowhere new: the final stays. It isn't second
        // anymore either, so the next one takes the place it had
        self::assertSame(['T.0 green for blue'], self::spots($correction));
        $moved = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(['red', 'sub'], self::entrants($moved, 'F-1'));
        self::assertSame(['green', 'pink'], self::entrants($moved, 'T-1'));
    }

    public function testWhereTheEntrantsCantMoveTheLaterRoundsCanOnlyBeKept() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        // Everyone plays one game: three can't be paired like this
        $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new GamesPerEntrant(1));
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($w)), seed: 8))->finishRound();
        $tournament = self::reload($tournament);

        $correction = $tournament->correction(self::gameOf($tournament, 'A', 'a', 'c'), self::winner('c', 'a'));

        self::assertNotNull($correction->cannotMove);
        self::assertTrue($correction->needsChoice());
        self::assertSame(['W.2 c for '], self::spots($correction));
        $refused = self::refused(static fn () => $tournament->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame(CorrectionRefusal::CannotMove, $refused->refusal);
        $kept = self::reload($tournament->correct($correction, LaterRounds::Keep));
        self::assertSame(['W: , not c'], self::differences($kept));
    }

    /**
     * Correcting and moving the entrants gives the tournament in which the corrected result was recorded from the
     * start, as far as the same games were played; keeping the later rounds changes only the result.
     *
     * @param Closure():Plan<string> $plan
     */
    #[DataProvider('randomDays')]
    public function testACorrectionMatchesHavingBeenRightFromTheStart(int $seed, Closure $plan) : void {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $results = [];
        $tournament = self::day(Tournament::start($plan(), seed: $seed), $seed, $results, $random->getInt(1, 3));
        $finished = array_values(array_filter(
            $tournament->playedGames(),
            static fn (Game $game) : bool => self::isFinished($tournament, $game),
        ));
        if ([] === $finished) {
            self::markTestSkipped('No round was finished.');
        }
        $game = $finished[$random->getInt(0, count($finished) - 1)];
        $loser = null;
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            if (1 !== $tournament->result($game)?->position($entrant)) {
                $loser = (string) $entrant->id();
            }
        }
        self::assertNotNull($loser);
        $results[self::pair($game)] = $loser;
        $before = self::reload($tournament);
        $correction = $before->correction($game, self::won($game, $loser));
        while (null !== $correction->tie) {
            $ids = self::names($correction->tie->entrants);
            sort($ids);
            $correction = $correction->settle($correction->tie->group, $ids, 'Lot.');
        }

        $kept = self::reload($before->correct($correction, LaterRounds::Keep));
        $old = $before->toState();
        $new = $kept->toState();
        self::assertSame($old['games'], $new['games']);
        self::assertSame($old['finishedRounds'], $new['finishedRounds']);
        foreach ($before->playedGames() as $other) {
            if ($other->id !== $game->id) {
                self::assertEquals($before->result($other), $kept->result($other->id));
            }
        }
        if ([] === $correction->spotChanges) {
            self::assertSame([], $kept->differencesFromTables());
        }
        if ([] !== $kept->differencesFromTables()) {
            self::assertTrue($correction->needsChoice());
        }
        if (null !== $correction->cannotMove) {
            return;
        }

        $moved = self::reload($before->correct($correction, LaterRounds::MoveEntrants));
        self::assertSame([], $moved->differencesFromTables());
        // Nothing that was said to be lost is there, nothing else is gone
        $lost = self::ids($correction->lostResults);
        foreach ($before->playedGames() as $other) {
            if ($other->id !== $game->id) {
                self::assertSame(
                    in_array($other->id, $lost, true),
                    !in_array($other->id, self::ids($moved->playedGames()), true),
                    "Game {$other->id}",
                );
            }
        }

        $expected = Tournament::start($plan(), seed: $seed);
        $expected = self::replay($expected, $moved, $results);
        self::assertSame(self::summary($expected), self::summary($moved));

        // And on it goes
        $end = self::day($moved, $seed, $results, 10);
        self::assertTrue($end->isOver());
    }

    /**
     * @return iterable<string,array{int,Closure():Plan<string>}>
     */
    public static function randomDays() : iterable {
        $plans = [
            'rounds'                 => static fn () : Plan => self::knockout(),
            'open groups'            => static function () : Plan {
                $a = new Group('A', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
                $b = new Group('B', ['f', 'g', 'h'], new RoundRobin());
                $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
                $l = new Group('L', [new Rest($a)], new RoundRobin());
                $c = new Group('C', [new Best(2, from: $b), 'z'], new RoundRobin());
                $x = new Group('X', [new Best(1, from: $w), new Best(1, from: $c)], new RoundRobin());
                $y = new Group('Y', [new Best(1, from: $l), new Best(1, from: $c, first: 2)], new RoundRobin());

                return new Plan(new Round($a, $b), new Round($w, $l, $c), new Round($x, $y));
            },
            'categories'             => static fn () : Plan => self::categories(),
            'categories in parallel' => static fn () : Plan => self::categories()->withParallelCategories(),
        ];
        foreach ($plans as $name => $plan) {
            for ($seed = 1; $seed <= 40; ++$seed) {
                yield "{$name}, seed {$seed}" => [$seed, $plan];
            }
        }
    }

    /**
     * @return Plan<string>
     */
    private static function categories() : Plan {
        $y = new Group('Y', ['a', 'b', 'c', 'd'], new RoundRobin());
        $yf = new Group('Yf', [new Best(2, from: $y)], new RoundRobin());
        $o = new Group('O', ['k', 'l', 'm'], new RoundRobin());
        $p = new Group('P', [new Best(2, from: $o), new Best(1, from: $yf)], new RoundRobin());
        $s = new Group('S', [new Best(2, from: $p), 's'], new RoundRobin());

        return new Plan(
            new Category('young', new Round($y), new Round($yf)),
            new Category('old', new Round($o), new Round($p), new Round($s)),
        );
    }

    /**
     * Plays with the results of the pairs until so many rounds are finished, and then half of the next one.
     *
     * @param array<string,string> $results the winner of every pair, filled as they meet
     */
    private static function day(Tournament $tournament, int $seed, array &$results, int $rounds) : Tournament {
        for ($i = 0; $i < $rounds && !$tournament->isOver(); ++$i) {
            $category = self::current($tournament)[0];
            $tournament = self::playWith($tournament, $seed, $results, $category);
            $tournament = self::finish($tournament, $category);
        }
        if ($rounds < 10) {
            $games = $tournament->playableGames();
            foreach (array_slice($games, 0, intdiv(count($games), 2)) as $game) {
                $tournament = $tournament->record($game, self::decided($game, $seed, $results));
            }
        }

        return $tournament;
    }

    /**
     * @return non-empty-list<null|string> the categories with a current round, null without categories
     */
    private static function current(Tournament $tournament) : array {
        if ([] === $tournament->plan->categories) {
            return [null];
        }
        $current = [];
        foreach ($tournament->plan->categories as $category) {
            if (null !== $tournament->currentRound($category)) {
                $current[] = (string) $category->id;
            }
        }
        self::assertNotEmpty($current);

        return $current;
    }

    /**
     * @param array<string,string> $results
     */
    private static function playWith(Tournament $tournament, int $seed, array &$results, ?string $category) : Tournament {
        foreach ($tournament->playableGames($category) as $game) {
            $tournament = $tournament->record($game, self::decided($game, $seed, $results));
        }

        return $tournament;
    }

    private static function finish(Tournament $tournament, ?string $category) : Tournament {
        for ($i = 0; $i < 10; ++$i) {
            try {
                return $tournament->finishRound($category);
            } catch (CannotFinishRoundException $e) {
                self::assertNotNull($e->tie, $e->getMessage());
                $ids = self::names($e->tie->entrants);
                sort($ids);
                $tournament = $tournament->orderByHand($e->tie->group ?? $category, $ids, 'Lot.');
            }
        }
        self::fail('The round is never finished.');
    }

    /**
     * @param array<string,string> $results
     */
    private static function decided(Game $game, int $seed, array &$results) : Result {
        $key = self::pair($game);
        $ids = explode(' ', substr($key, (int) strpos($key, ' ') + 1));
        $results[$key] ??= $ids[hexdec(substr(hash('xxh32', "{$seed} {$key}"), 0, 4)) % 2];

        return self::won($game, $results[$key]);
    }

    private static function pair(Game $game) : string {
        $ids = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $ids[] = (string) $entrant->id();
        }
        sort($ids);

        return $game->group . ' ' . implode(' ', $ids);
    }

    private static function won(Game $game, string $winner) : Result {
        $results = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $results[] = new SingleResult($entrant, score: (string) $entrant->id() === $winner ? 1 : 0);
        }

        return new Result(...$results);
    }

    /**
     * A tournament with the same rounds finished and the same games played as the given one.
     *
     * @param array<string,string> $results
     */
    private static function replay(Tournament $tournament, Tournament $like, array $results) : Tournament {
        $done = count(self::listed($like, 'finishedRounds'));
        $finishedGroups = [];
        foreach ($like->plan->rounds as $round) {
            foreach ($round->groups as $group) {
                $finishedGroups[$group->id] = [] !== $like->games($group->id)
                    && self::isFinished($like, $like->games($group->id)[0]);
            }
        }
        $finished = static fn (?string $category) : int => count(array_filter(
            self::listed($like, 'finishedRounds'),
            static fn (array $entry) : bool => ($entry['category'] ?? null) === $category,
        ));
        $mine = [];
        for ($i = 0; $i < $done;) {
            foreach (self::current($tournament) as $category) {
                if (($mine[$category ?? ''] ?? 0) >= $finished($category)) {
                    continue;
                }
                foreach ($tournament->playableGames($category) as $game) {
                    $tournament = $tournament->record($game, self::won($game, $results[self::pair($game)]));
                }
                $tournament = self::finish($tournament, $category);
                $mine[$category ?? ''] = ($mine[$category ?? ''] ?? 0) + 1;
                ++$i;

                break;
            }
        }
        $played = array_map(self::pair(...), $like->playedGames());
        foreach ($tournament->playableGames() as $game) {
            if (in_array(self::pair($game), $played, true)) {
                $tournament = $tournament->record($game, self::won($game, $results[self::pair($game)]));
            }
        }

        // And what was set by hand in the rounds that are being played
        foreach (self::listed($like, 'changes') as $change) {
            if ('orderByHand' !== $change['type'] || !is_string($change['group'])) {
                continue;
            }
            $current = array_any(
                $tournament->plan->categories ?: [null],
                static fn (?Category $category) : bool => array_any(
                    $tournament->currentRound($category)->groups ?? [],
                    static fn (Group $group) : bool => $group->id === $change['group'],
                ),
            );
            if ($current) {
                self::assertIsArray($change['entrants']);
                self::assertContainsOnlyString($change['entrants']);
                $tournament = $tournament->orderByHand($change['group'], $change['entrants'], 'Lot.');
            }
        }

        return $tournament;
    }

    /**
     * @return array<mixed> everything but the ids and the order of the games
     */
    private static function summary(Tournament $tournament) : array {
        $games = [];
        foreach ($tournament->games() as $game) {
            $entrants = [];
            foreach ($game->entrants as $entrant) {
                $entrants[] = $entrant instanceof Entrant ? (string) $entrant->id() : '?';
            }
            sort($entrants);
            $result = $tournament->result($game);
            $winner = '';
            foreach ($result->results ?? [] as $single) {
                $winner .= 1 === $single->position ? $single->id : '';
            }
            $games[] = $game->group . ': ' . implode(' ', $entrants) . " {$winner} {$game->cancelReason}";
        }
        sort($games);
        $tables = [];
        foreach ($tournament->plan->groups as $group) {
            $tables[$group->id] = self::order($tournament->table($group));
        }
        $current = [];
        foreach ($tournament->plan->categories ?: [null] as $category) {
            $current[] = array_map(
                static fn (Group $group) : int|string => $group->id,
                $tournament->currentRound($category)->groups ?? [],
            );
        }

        return [$games, $tables, $current, self::order($tournament->tableOver())];
    }

    private static function isFinished(Tournament $tournament, Game $game) : bool {
        $categories = $tournament->plan->categories ?: [null];
        foreach ($tournament->plan->rounds as $round) {
            foreach ($round->groups as $group) {
                if ($group->id !== $game->group) {
                    continue;
                }
                foreach ($categories as $category) {
                    $rounds = null === $category ? $tournament->plan->rounds : $category->rounds;
                    $position = array_search($round, $rounds, true);
                    if (false !== $position) {
                        $done = count(array_filter(
                            self::listed($tournament, 'finishedRounds'),
                            static fn (array $entry) : bool => ($entry['category'] ?? null) === $category?->id,
                        ));

                        return $position < $done;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Two groups of three, the first two of each play for the places. The better seed wins every game, red has won the
     * final.
     */
    private static function story() : Tournament {
        $tournament = self::playAll(Tournament::start(self::twoGroups(), seed: 1))->finishRound();

        return self::reload($tournament->record('F-1', self::winner('red', 'cyan')));
    }

    /**
     * @return Plan<string>
     */
    private static function twoGroups() : Plan {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $b = new Group('B', ['cyan', 'pink', 'gray'], new RoundRobin());
        $final = new Group('F', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
        $third = new Group('T', [new Best(1, from: $a, first: 2), new Best(1, from: $b, first: 2)], new RoundRobin());

        return new Plan(new Round($a, $b), new Round($final, $third));
    }

    /**
     * Groups, semifinals and finals.
     *
     * @return Plan<string>
     */
    private static function knockout() : Plan {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $b = new Group('B', ['cyan', 'pink', 'gray'], new RoundRobin());
        $s1 = new Group('S1', [new Best(1, from: $a), new Best(1, from: $b, first: 2)], new RoundRobin());
        $s2 = new Group('S2', [new Best(1, from: $b), new Best(1, from: $a, first: 2)], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $s1), new Best(1, from: $s2)], new RoundRobin());
        $p = new Group('P', [new Rest($s1), new Rest($s2)], new RoundRobin());

        return new Plan(new Round($a, $b), new Round($s1, $s2), new Round($f, $p));
    }

    /**
     * Records all games that can be played: the better seed wins.
     */
    private static function playAll(Tournament $tournament) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, self::better($game));
        }

        return $tournament;
    }

    private static function better(Game $game) : Result {
        $entrant = $game->entrants[(int) ($game->spots[0] > $game->spots[1])];
        self::assertInstanceOf(Entrant::class, $entrant);

        return self::won($game, (string) $entrant->id());
    }

    private static function winner(string $winner, string $loser) : Result {
        return new Result(new SingleResult($winner, score: 1), new SingleResult($loser, score: 0));
    }

    private static function gameOf(Tournament $tournament, string $group, string $one, string $other, bool $last = false) : string {
        $games = array_values(array_filter(
            $tournament->games($group),
            static fn (Game $game) : bool => [] === array_diff([$one, $other], array_map(
                static fn (Entrant|OpenSpot $entrant) : string => $entrant instanceof Entrant ? (string) $entrant->id() : '',
                $game->entrants,
            )),
        ));
        self::assertNotEmpty($games);

        return $games[$last ? count($games) - 1 : 0]->id;
    }

    /**
     * @return list<string>
     */
    private static function entrants(Tournament $tournament, string $id) : array {
        $game = array_find($tournament->games(), static fn (Game $game) : bool => $game->id === $id);
        self::assertNotNull($game);
        $entrants = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $entrants[] = (string) $entrant->id();
        }

        return $entrants;
    }

    /**
     * @return array<string,string> the results of the group, by the pair that played
     */
    private static function played(Tournament $tournament, string $group) : array {
        $played = [];
        foreach ($tournament->playedGames($group) as $game) {
            $played["{$game->id} " . self::pair($game)] = self::scores($tournament, $game->id);
        }
        ksort($played);

        return $played;
    }

    private static function scores(Tournament $tournament, string $game) : string {
        $result = $tournament->result($game);
        self::assertNotNull($result);
        $singles = array_map(static fn (SingleResult $single) : string => "{$single->id}:{$single->score}", $result->results);
        sort($singles);

        return implode(' ', $singles);
    }

    /**
     * @return list<string>
     */
    private static function spots(Correction $correction) : array {
        return array_map(
            static fn (SpotChange $change) : string => "{$change->group}.{$change->spot} {$change->in?->id()} for {$change->out?->id()}",
            $correction->spotChanges,
        );
    }

    /**
     * @return list<string>
     */
    private static function differences(Tournament $tournament) : array {
        return array_map(
            static fn (TableDifference $one) : string => sprintf(
                '%s: %s, not %s',
                $one->group,
                implode(' ', self::names($one->entrants)),
                implode(' ', self::names($one->instead)),
            ),
            $tournament->differencesFromTables(),
        );
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<string>
     */
    private static function names(array $entrants) : array {
        return array_values(array_map(static fn (Entrant $entrant) : string => (string) $entrant->id(), $entrants));
    }

    /**
     * @return list<string>
     */
    private static function order(Table $table) : array {
        return array_map(static fn (TableRow $row) : string => (string) $row->entrant->id(), $table->rows);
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
     * @param Closure():mixed $change
     */
    private static function refused(Closure $change) : InvalidCorrectionException {
        try {
            $change();
        } catch (InvalidCorrectionException $e) {
            return $e;
        }
        self::fail('It was not refused.');
    }

    /**
     * @return list<array<mixed>> the list of the saved state at the key
     */
    private static function listed(Tournament $tournament, string $key) : array {
        $list = $tournament->toState()[$key];
        self::assertIsList($list);
        self::assertContainsOnlyArray($list);

        return $list;
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }
}
