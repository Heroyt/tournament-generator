<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\Category;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Exception\InvalidCorrectionException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Exception\ReopenRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;

/**
 * Changes of a running tournament that meet earlier ones: each is fine on its own.
 *
 * @internal
 *
 * @coversNothing
 */
final class LaterChangesTest extends TestCase
{
    public function testPointsGivenToSomebodyWhoCameBackAreTheirs() : void {
        // Red leaves, and comes back in for blue
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'green'], new RoundRobin()))), 1)
            ->replace('red', 'joker')
            ->replace('blue', 'red')
            ->adjustPoints('A', 'red', -3, 'Late.')
        ;

        self::assertSame(['joker' => 0, 'green' => 0, 'red' => -3], self::adjustments(self::reload($tournament), 'A'));
    }

    public function testAnOrderByHandNamesThoseWhoSwappedGroups() : void {
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin()), new Group('B', ['d', 'e', 'f'], new RoundRobin()))),
            1,
        )
            ->replace('a', 'stand-in')
            ->replace('d', 'a')
            ->replace('stand-in', 'd')
        ;
        $tournament = self::playAll($tournament, static fn () : array => [1, 1]);

        $ordered = self::reload($tournament->orderByHand('B', ['f', 'e', 'a'], 'Drawn.'));

        self::assertTrue($ordered->ordersByHand()[0]->counts);
        self::assertSame(['f', 'e', 'a'], self::rows($ordered, 'B'));
        // The same three again, now the other way round: it takes the place of the first
        $again = self::reload($ordered->orderByHand('B', ['a', 'e', 'f'], 'Drawn again.'));
        self::assertCount(1, $again->ordersByHand());
        self::assertSame(['a', 'e', 'f'], self::rows($again, 'B'));
    }

    public function testWhoMovesOnAfterComingBackIsThemselvesInTheNextRound() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round(new Group('F', [new Best(3, from: $a)], new RoundRobin()))), 1)
            ->replace('a', 'x')
        ;
        $tournament = self::playAll($tournament, self::inOrder('x', 'b', 'c', 'd'))->finishRound();
        // A comes back for c, who is gone by then, in the next round
        $tournament = self::reload($tournament->replace('c', 'a')->adjustPoints('F', 'a', -3, 'Late.'));

        self::assertSame(['x' => 0, 'b' => 0, 'a' => -3], self::adjustments($tournament, 'F'));
    }

    public function testWhoMovedOnAfterSwappingGroupsIsNotReplacedAgain() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $d = new Group('D', ['d', 'e', 'f'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), new Best(1, from: $d)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $d), new Round($f)), 1)
            ->replace('a', 'stand-in')
            ->replace('d', 'a')
            ->replace('stand-in', 'd')
        ;

        $final = self::reload(self::playAll($tournament, self::inOrder('a', 'd', 'b', 'c', 'e', 'f'))->finishRound());

        // "a" plays in group D by now, and wins it
        self::assertSame(['d', 'a'], self::entrants($final->games('F')[0]));
    }

    public function testWhoWasReplacedDoesNotMoveOnAlsoAfterComingBack() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'y'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), 1);
        $tournament = $tournament->record(self::gameOf($tournament, 'a', 'b'), self::scored('a', 1, 'b', 0));
        // "a" leaves the group with its win, and comes back for "y" in the next round
        $tournament = $tournament->replace('a', 's', Replacement::StartsAtZero)->replace('y', 'a');

        // b scores the most of those who are level
        $tournament = self::playAll(
            $tournament,
            static fn (string $first, string $second) : array => match (true) {
                'b' === $first  => [5, 0],
                'b' === $second => [0, 5],
                's' === $first  => [0, 1],
                default         => [1, 0],
            },
        );

        $final = self::reload($tournament->finishRound());

        self::assertSame(['b', 'a'], self::entrants($final->games('F')[0]));
    }

    public function testAReplacementBeforeAPlanNamedSomebodyDoesNotApplyToThem() : void {
        // Red leaves the first group and comes back in for gray, then a new round names red itself
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, new Group('B', ['gray', 'gold'], new RoundRobin()))), 1)
            ->replace('red', 'joker')
            ->replace('gray', 'red')
        ;
        $plan = $tournament->plan->withRounds(
            $tournament->plan->rounds[0],
            new Round(new Group('N', ['red', 'z'], new RoundRobin())),
        );

        $changed = self::reload($tournament->changePlan($plan));

        self::assertSame(['red', 'z'], self::entrants($changed->games('N')[0]));
    }

    public function testAnOrderAcrossGroupsWhoseRuleIsGoneDoesNotCount() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $b = new Group('B', ['d', 'e', 'f'], new RoundRobin());
        $final = static fn (Best|BestAcross ...$more) : Group => new Group('F', [new Best(1, from: $a), new Best(1, from: $b), ...$more], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($final(new BestAcross(1, rank: 2, from: [$a, $b])))), 1);
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c', 'd', 'e', 'f'))->orderByHand(null, ['b', 'e'], 'Lot.');

        // It's late: only the winners play the final
        $changed = self::reload($tournament->changePlan($tournament->plan->withGroup($final())));

        self::assertSame(['Lot.'], array_column($changed->ordersByHandNotCounting(), 'reason'));
        self::assertSame(['a', 'd'], self::entrants(self::reload($changed->finishRound())->games('F')[0]));
    }

    public function testACorrectionThatWouldPutSomebodyIntoARoundTwiceSaysSo() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $f = new Group('F', [new Best(3, from: $a)], new RoundRobin());
        $z = new Group('Z', [new Best(1, from: $f), 'x'], new RoundRobin());
        $win = self::inOrder('a', 'b', 'c', 'd');
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f), new Round($z)), 1);
        $tournament = self::playAll(self::playAll($tournament, $win)->finishRound(), $win)->finishRound()->replace('a', 'b');
        // D was third, not c, which undoes the final: b would have its own spot in it and that of a
        $correction = $tournament->correction(self::gameOf($tournament, 'c', 'd'), self::scored('c', 0, 'd', 1));

        self::assertSame(FinishRefusal::EntrantTwice, self::refusalOf($correction->cannotMove));
        self::assertStringContainsString('LaterRounds::Keep', $correction->cannotMove?->getMessage() ?? '');

        try {
            $refused = $tournament->correct($correction, LaterRounds::MoveEntrants);
            self::fail(sprintf('Corrected into %d games.', count($refused->games())));
        } catch (InvalidCorrectionException) {
            self::reload($tournament->correct($correction, LaterRounds::Keep));
        }
    }

    public function testTheCorrectionOfAGameThatAChangedPlanDropsGoesWithIt() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f)), 1),
            self::inOrder('a', 'b', 'c'),
        )->finishRound();
        $tournament = $tournament->record('F-1', self::scored('a', 1, 'b', 0))->finishRound();
        $tournament = $tournament->correct($tournament->correction('F-1', self::scored('a', 2, 'b', 0)));
        $tournament = $tournament->reopenRound()->removeResult('F-1')->reopenRound();

        $changed = $tournament->changePlan($tournament->plan->withRounds(
            $tournament->plan->rounds[0],
            new Round(new Group('gold', [new Best(2, from: $a)], new RoundRobin(2))),
        ));

        self::assertCount(1, $changed->changes());
        self::assertSame([], $changed->differencesFromTables());
        self::reload($changed->finishRound());
    }

    public function testTheSpotOfSomebodyWhoCameBackCanBeLeftOutOfThePlan() : void {
        // X leaves, and comes back in for a
        $tournament = Tournament::start(new Plan(
            new Round(new Group('A', ['a', 'b'], new RoundRobin())),
            new Round(new Group('N', ['x', 'y', 'w'], new RoundRobin())),
        ), 1)
            ->replace('x', 'z')
            ->replace('a', 'x')
        ;

        $changed = self::reload($tournament->changePlan($tournament->plan->withGroup(new Group('N', ['y', 'w'], new RoundRobin()))));

        self::assertSame(['x', 'b'], self::entrants($changed->games('A')[0]));
    }

    public function testSomebodyWhoJoinedLateAndCameBackCanBeLeftOutOfThePlan() : void {
        $b = new Group('B', ['c', 'd'], new RoundRobin());
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round(new Group('A', ['a', 'b'], new RoundRobin())), new Round(new Group('N', ['x', 'y', 'w'], new RoundRobin()))),
            new Category('q', new Round($b)),
        )->withParallelCategories(), 1)
            ->replace('x', 'z')
            ->replace('a', 'x')
            ->addLateEntrant('B', 'x')
        ;
        $plan = $tournament->plan->withGroup(new Group('N', ['y', 'w'], new RoundRobin()));

        self::assertCount(3, self::reload($tournament->changePlan($plan))->table('B')->rows);
    }

    public function testAGameWhoseResultIsRemovedIsPlayedByWhoHasTheSpotNow() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin()))), 1);
        $game = self::gameOf($tournament, 'a', 'b');
        $tournament = $tournament->record($game, self::scored('a', 2, 'b', 0))
            ->replace('a', 'new', Replacement::StartsAtZero)
            ->removeResult($game)
        ;

        $played = self::reload($tournament->record($game->id, self::scored('new', 5, 'b', 1)));

        self::assertSame(['new', 'b'], self::entrants(self::gameOf($played, 'new', 'b')));
    }

    public function testADecidingGameThatFinishingDroppedLoadsAsItWas() : void {
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin()))), 1),
            static fn () : array => [1, 1],
        )->addDecidingGame('A', ['a', 'b', 'c']);
        // A result was wrong: nobody is level anymore, and the deciding game is dropped
        $game = self::gameOf($tournament, 'a', 'b');
        $finished = $tournament->record($game, self::scored('a', 1, 'b', 0))
            ->withdraw('c', Withdrawal::OpenGamesLost)
            ->finishRound()
        ;
        $absence = static fn (Tournament $one) : array => array_map(
            static fn (object $change) : ?string => $change instanceof AddedDecidingGame ? $change->game->absence?->name : null,
            $one->changes(),
        );

        self::assertSame($absence($finished), $absence(self::reload($finished)));
    }

    public function testTheSpotThatALateEntrantJoinedWithIsNotRemovedOnceItIsSomebodyElses() : void {
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round(new Group('A', ['a', 'b'], new RoundRobin()))),
            new Category('q', new Round(new Group('B', ['c', 'd'], new RoundRobin()))),
        )->withParallelCategories(), 1)
            ->addLateEntrant('A', 'late')
            ->replace('late', 'w')
            // Back for another one, in the other category
            ->replace('c', 'late')
        ;

        try {
            $refused = $tournament->removeLateEntrant('A', 'late');
            self::fail(sprintf('Removed, %d games left.', count($refused->games())));
        } catch (InvalidLineupChangeException $e) {
            self::assertSame(LineupRefusal::Replaced, $e->refusal);
            self::assertSame(['w'], $e->entrants);
        }
        self::reload($tournament);
    }

    public function testAKeptEntrantIsNotKeptOnceTheyAreGoneFromTheGroupTheyCameFrom() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $f = new Group('F', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $g = new Group('G', [new Best(1, from: $f), 'y'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f), new Round($g)), 1);
        // A has one win, against d
        $tournament = self::playAll($tournament, static fn (string $x, string $y) : array => match (true) {
            'a' === $x && 'd' === $y => [1, 0],
            'd' === $x && 'a' === $y => [0, 1],
            default                  => self::inOrder('b', 'c', 'a', 'd')($x, $y),
        })->finishRound();
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c'))->finishRound();
        // B beat a after all, but the later rounds are kept: a stays in G
        $tournament = $tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'a', 'b', 'F'), self::scored('a', 0, 'b', 1)),
            LaterRounds::Keep,
        );

        // And d didn't lose to a: a doesn't even get into F
        $game = self::gameOf($tournament, 'a', 'd', 'A');
        $corrected = self::reload($tournament->correct(
            $tournament->correction($game, self::scored('a', 0, 'd', 0)),
            LaterRounds::MoveEntrants,
        ));

        self::assertSame(['b', 'y'], self::entrants($corrected->games('G')[0]));
    }

    public function testGamesThatAreNotPlayedStayInFrontOfTheLaterRoundsOfTheirCategory() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round($a), new Round(new Group('P', [new Best(2, from: $a)], new RoundRobin()))),
            new Category('q', new Round(new Group('B', ['e', 'f', 'g'], new RoundRobin()))),
        )->withParallelCategories()->withRankingRules(new DrawingByLot()), 1);
        $cancelled = $tournament->games('A')[3]->id;

        // Stopping cancels the open games of p, which moves the games of its next round up
        $stopped = self::reload($tournament->cancelGame($cancelled, 'Late.')->finishRound('p', 'Time.'));

        self::assertSame(['A', 'A', 'A', 'A', 'A', 'A', 'P'], self::groupsOf($stopped, 'p'));
        $played = self::playGame($stopped, $stopped->playableGames('B')[0], 1, 0);
        $restored = self::reload($played->reopenRound('p')->restoreGame($cancelled));
        self::assertSame(['A', 'A', 'A', 'A', 'A', 'A', 'P'], self::groupsOf($restored, 'p'));
    }

    #[DataProvider('ways')]
    public function testNobodyComesInWhoIsCertainToReachALaterRoundTwice(Closure $comeIn) : void {
        // "a" gets into S by the results, which the plan can't know, and everybody of S and B meets in the last round
        $a = new Group('A', ['a', 'w', 'z'], new RoundRobin());
        $s = new Group('S', [new Best(2, from: $a)], new RoundRobin());
        $b = new Group('B', ['c', 'd'], new RoundRobin());
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round($a), new Round($s)),
            new Category('q', new Round($b)),
            new Category('r', new Round(new Group('all', [new Rest($s), new Rest($b)], new RoundRobin()))),
        )->withParallelCategories(), 1);
        $tournament = self::playAll($tournament, self::inOrder('a', 'w', 'z', 'c', 'd'))->finishRound('p');

        try {
            $comeIn($tournament);
            self::fail('Let in.');
        } catch (InvalidLineupChangeException $e) {
            self::assertSame(LineupRefusal::InLaterRound, $e->refusal);
            self::assertSame('S', $e->otherGroup);
            self::assertStringContainsString('changePlan()', $e->getMessage());
        }
    }

    /**
     * @return iterable<string,array{Closure(Tournament):Tournament}>
     */
    public static function ways() : iterable {
        yield 'as a substitute' => [static fn (Tournament $tournament) : Tournament => $tournament->replace('c', 'a')];

        yield 'late' => [static fn (Tournament $tournament) : Tournament => $tournament->addLateEntrant('B', 'a')];
    }

    public function testWhoMayReachALaterRoundTwiceIsLetInAndTheRefusalNamesChangingThePlan() : void {
        $a = new Group('A', ['a', 'b'], new RoundRobin());
        $b = new Group('B', ['c', 'd'], new RoundRobin());
        $final = static fn (Best ...$rules) : Category => new Category('r', new Round(new Group('F', [...$rules], new RoundRobin())));
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round($a)),
            new Category('q', new Round($b)),
            $final(new Best(1, from: $a), new Best(1, from: $b)),
        )->withParallelCategories(), 1)->replace('c', 'a');
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'd'))->finishRound('p');

        try {
            $refused = $tournament->finishRound('q');
            self::fail(sprintf('Finished with %d games.', count($refused->games())));
        } catch (CannotFinishRoundException $e) {
            self::assertSame(FinishRefusal::EntrantTwice, $e->refusal);
            self::assertStringContainsString('changePlan()', $e->getMessage());
        }
        $plan = $tournament->plan->withRounds(
            $tournament->plan->categories[0],
            $tournament->plan->categories[1],
            $final(new Best(1, from: $a), Best::rank(2, from: $b)),
        );

        $final = self::reload($tournament->changePlan($plan)->finishRound('q'));

        self::assertSame(['a', 'd'], self::entrants($final->games('F')[0]));
    }

    public function testEntrantsThatAPairingCannotTakeAreFixedByChangingThePlan() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $winners = static fn (int $games) : Group => new Group('W', [Matching::all($a, Column::Wins->atLeast(1))], new GamesPerEntrant($games));
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($winners(1))), 1),
            self::inOrder('a', 'b', 'c', 'd'),
        );

        try {
            $refused = $tournament->finishRound();
            self::fail(sprintf('Finished with %d games.', count($refused->games())));
        } catch (CannotFinishRoundException $e) {
            self::assertSame(FinishRefusal::Pairing, $e->refusal);
            self::assertStringContainsString('with changePlan()', $e->getMessage());
        }

        self::assertCount(3, self::reload($tournament->changePlan($tournament->plan->withGroup($winners(2)))->finishRound())->games('W'));
    }

    public function testAGroupThatStopsBeingOpenWhileItIsPlayedKeepsItsNumbers() : void {
        // How many are in F, the rest of A, is only certain while no later group takes from A by a condition
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $e = new Group('E', [new Best(2, from: $a)], new RoundRobin());
        $f = new Group('F', [new Rest($a)], new RoundRobin());
        $h = static fn (Best|Matching $rule) : Group => new Group('H', [$rule, 'y'], new RoundRobin());
        $win = self::inOrder('a', 'b', 'c', 'd');
        $tournament = self::playAll(
            Tournament::start(new Plan(
                new Round($a),
                new Round($e, $f),
                new Round($h(Matching::all($a, Column::Wins->atLeast(3)))),
            ), 1),
            $win,
        )->finishRound();
        // The number of a removed game stays used, also while the open group is paired again
        $tournament = $tournament->addGame('F', ['c', 'd'])->removeGame('F-2')->reopenRound()->finishRound();

        $certain = self::reload($tournament->changePlan($tournament->plan->withGroup($h(new Best(1, from: $e)))));

        self::assertSame([], $certain->openGroups());
        self::assertSame(['F-1', 'F-3'], self::ids($certain->addGame('F', ['c', 'd'])->games('F')));
    }

    public function testAGroupMovedToAnotherRoundIsListedAsChanged() : void {
        $tournament = Tournament::start(new Plan(
            new Round(new Group('A', ['a', 'b'], new RoundRobin())),
            new Round(new Group('B', ['c', 'd'], new RoundRobin())),
            new Round(new Group('C', ['e', 'f'], new RoundRobin())),
        ), 1);
        [$first, $second, $third] = $tournament->plan->rounds;

        $changed = $tournament->changePlan($tournament->plan->withRounds($first, new Round(...$second->groups, ...$third->groups)));

        $change = $changed->changes()[0];
        self::assertInstanceOf(PlanChange::class, $change);
        self::assertSame(['C'], $change->changedGroups);
    }

    public function testOfTwoOrdersThatBecameAlikeOnlyTheLaterOneCounts() : void {
        // D loses everything, so the other three are level
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin()))), 1),
            static fn (string $first, string $second) : array => [(int) ('d' !== $first), (int) ('d' !== $second)],
        )
            ->orderByHand('A', ['a', 'b', 'c'], 'First.')
        ;
        // Those results were wrong, all four are level
        foreach ($tournament->games() as $game) {
            [$first, $second] = self::entrants($game);
            if ('d' === $first || 'd' === $second) {
                $tournament = $tournament->record($game, self::scored($first, 1, $second, 1));
            }
        }
        $tournament = $tournament->orderByHand('A', ['d', 'c', 'b', 'a'], 'Second.');

        $left = self::reload($tournament->withdraw('d', Withdrawal::AllGamesDeleted));

        self::assertSame(['First.'], array_column($left->ordersByHandNotCounting(), 'reason'));
        self::assertSame(['c', 'b', 'a', 'd'], self::rows($left, 'A'));
    }

    public function testEverybodyWhoJoinedAfterALateEntrantWhoHasToGoIsRemovedWithThem() : void {
        // "z" joins the second round late, then "w". A correction moves "z" there by the rules
        $a = new Group('A', ['a', 'b', 'z'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'x'], new RoundRobin());
        $other = new Group('O', ['m', 'n'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f, $other)), 1),
            self::inOrder('a', 'b', 'z'),
        )->finishRound();
        $tournament = self::reload($tournament->addLateEntrant('O', 'z')->addLateEntrant('O', 'w'));

        $corrected = self::reload($tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'b', 'z'), self::scored('b', 0, 'z', 1)),
            LaterRounds::MoveEntrants,
        ));

        self::assertSame(['m', 'n'], self::rows($corrected, 'O'));
        self::assertSame(['a', 'z', 'x'], self::rows($corrected, 'F'));
    }

    /**
     * @param list<string> $expected who is in "F" once "b" is second again
     */
    #[TestWith([Replacement::TakesOverResults, ['a', 's', 'x']])]
    #[TestWith([Replacement::StartsAtZero, ['a', 'c', 'x']])]
    public function testAReplacedEntrantsSpotGoesToWhoTookOverTheirResultsAndElseToTheNext(
        Replacement $replacement,
        array $expected,
    ) : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'x'], new RoundRobin());
        $win = self::inOrder('a', 'b', 'c', 'x');
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f)), 1), $win)->finishRound();
        $game = self::gameOf($tournament, 'b', 'x', 'F');
        // B loses to x and is replaced
        $tournament = $tournament->record($game, self::scored('b', 0, 'x', 1))->replace('b', 's', $replacement);

        // C was second after all
        $other = self::reload($tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'b', 'c', 'A'), self::scored('b', 0, 'c', 1)),
            LaterRounds::MoveEntrants,
        ));
        // And then it turns out that b was second, who has left and holds no spot by now
        $correction = $other->correction(self::gameOf($other, 'b', 'c', 'A'), self::scored('b', 1, 'c', 0));
        $back = self::reload($other->correct(
            $correction,
            $correction->needsChoice() ? LaterRounds::MoveEntrants : null,
        ));

        self::assertSame($expected, self::rows($back, 'F'));
        $open = self::gameOf($back, $expected[1], 'x', 'F');
        self::reload($back->record($open, self::scored($expected[1], 1, 'x', 0)));
    }

    /**
     * The rules by which "F" and "G" take from "A", whose entrants end up in the order a, b, c, d; then one of them
     * withdraws and "b" turns out to have beaten "a".
     *
     * @param list<string> $f who is in "F" then
     * @param list<string> $g and in "G"
     */
    #[TestWith(['rank', 'b', ['a', 'x'], ['c', 'y']])]
    #[TestWith(['rank', 'a', ['b', 'x'], ['c', 'y']])]
    #[TestWith(['across', 'b', ['a', 'x'], ['c', 'y']])]
    #[TestWith(['matching', 'b', ['x'], ['c', 'y']])]
    #[TestWith(['rest', 'b', ['a', 'x'], ['c', 'd', 'y']])]
    #[TestWith(['rest', 'a', ['b', 'x'], ['c', 'd', 'y']])]
    public function testACorrectionGivesNoSpotToSomebodyWhoHasLeft(string $rules, string $leaves, array $f, array $g) : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        [$first, $second] = match ($rules) {
            'rank'     => [Best::rank(1, from: $a), Best::rank(2, from: $a)],
            'across'   => [new BestAcross(1, rank: 1, from: [$a]), new BestAcross(1, rank: 2, from: [$a])],
            'matching' => [Matching::all($a, Column::Wins->atLeast(3)), Best::rank(3, from: $a)],
            default    => [Best::rank(1, from: $a), new Rest($a)],
        };
        $tournament = Tournament::start(new Plan(
            new Round($a),
            new Round(new Group('F', [$first, 'x'], new RoundRobin()), new Group('G', [$second, 'y'], new RoundRobin())),
        ), 1);
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c', 'd'))->finishRound()->withdraw($leaves);

        $game = self::gameOf($tournament, 'a', 'b', 'A');
        $correction = $tournament->correction($game, self::scored('a', 0, 'b', 9));
        $corrected = self::reload($tournament->correct(
            $correction,
            $correction->needsChoice() ? LaterRounds::MoveEntrants : null,
        ));

        self::assertEqualsCanonicalizing($f, self::rows($corrected, 'F'));
        self::assertEqualsCanonicalizing($g, self::rows($corrected, 'G'));
        // The result it has already changes nothing
        $again = $corrected->correction($game, self::scored('a', 0, 'b', 9));
        self::assertSame([[], [], false], [$again->spotChanges, $again->lostResults, $again->needsChoice()]);
    }

    public function testWhoTheTableStillPutsIntoTheRestStaysThereWhileAnotherRulePassesThem() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round(
            new Group('F', [new Best(1, from: $a), 'x'], new RoundRobin()),
            new Group('G', [new Rest($a), 'y'], new RoundRobin()),
        )), 1);
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c'))->finishRound()
            ->withdraw('b')->withdraw('c')
        ;

        // Now "b" won, "c" is second and "a" is last: "F" passes both of those who left
        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 9));
        $corrected = $tournament->correct($correction, LaterRounds::MoveEntrants);
        $correction = $corrected->correction(self::gameOf($corrected, 'a', 'c', 'A'), self::scored('a', 0, 'c', 9));
        $corrected = self::reload($corrected->correct($correction, LaterRounds::MoveEntrants));

        self::assertEqualsCanonicalizing(['a', 'x'], self::rows($corrected, 'F'));
        self::assertEqualsCanonicalizing(['c', 'y'], self::rows($corrected, 'G'));
    }

    public function testANewRuleStillCountsWhoHasLeftAfterMovingOnByAnother() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'x'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f)), 1),
            self::inOrder('a', 'b', 'c', 'd'),
        )->finishRound()->withdraw('a');
        $t = new Group('T', [Best::rank(2, from: $a), 'y'], new RoundRobin());

        // "a" is still first, so the second one is "b"
        $changed = self::reload(
            $tournament->changePlan($tournament->plan->withRounds(...$tournament->plan->rounds, ...[new Round($t)]))
        );
        $correction = $changed->correction(self::gameOf($changed, 'c', 'd', 'A'), self::scored('c', 9, 'd', 0));

        self::assertSame(['b', 'y'], self::rows($changed, 'T'));
        self::assertSame([[], false], [$correction->spotChanges, $correction->needsChoice()]);
    }

    public function testATieWithSomebodyWhoHasLeftDecidesNothing() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round(new Group('F', [new Best(1, from: $a), 'x'], new RoundRobin()))), 1),
            self::inOrder('a', 'b', 'c'),
        )->finishRound()->withdraw('b');

        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 1, 'b', 1));

        self::assertNull($correction->tie);
        self::assertFalse($correction->needsChoice());
    }

    public function testFinishingAReopenedRoundAgainMovesNobodyWhoHasLeft() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'x'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f)), 1),
            self::inOrder('a', 'b', 'c'),
        )->finishRound()->withdraw('b');

        $again = self::reload($tournament->reopenRound()->finishRound());

        self::assertSame(['a', 'c', 'x'], self::rows($again, 'F'));
    }

    public function testResultsOfGamesThatGoWithALateEntrantsRemovalAreForgotten() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a)), 1)->addLateEntrant('A', 'd');
        $game = self::gameOf($tournament, 'a', 'd');
        // Deleted with the withdrawal of a: hidden, but recorded
        $tournament = $tournament->record($game, self::scored('a', 1, 'd', 0))->withdraw('a', Withdrawal::AllGamesDeleted);

        $removed = self::reload($tournament->removeLateEntrant('A', 'd'));

        self::assertSame(['a', 'b', 'c'], self::rows($removed->restoreEntrant('a'), 'A'));
    }

    public function testACorrectionThatOnlyDropsAnOrderByHandStillAsksAboutTheLaterRounds() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'x'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f)), 1),
            self::inOrder('a', 'b', 'c'),
        )->finishRound();
        // Nothing is played in the next round yet, and its entrants only change places: the order goes all the same
        $tournament = $tournament->orderByHand('F', ['x', 'b', 'a'], 'Early.');

        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 1));

        self::assertSame(['Early.'], array_column($correction->orders, 'reason'));
        $this->expectException(InvalidCorrectionException::class);
        $refused = $tournament->correct($correction);
        self::fail(sprintf('Corrected into %d games.', count($refused->games())));
    }

    /**
     * @return list<int|string> the group of every game of the category, in the order of games
     */
    private static function groupsOf(Tournament $tournament, string $category) : array {
        return array_column($tournament->games($category), 'group');
    }

    private static function playGame(Tournament $tournament, Game $game, int $first, int $second) : Tournament {
        [$one, $two] = self::entrants($game);

        return $tournament->record($game, self::scored($one, $first, $two, $second));
    }

    public function testTheOnePlaceThatARuleHasGivenALateEntrantIsNoSecondOne() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $rest = static fn (int $passes) : Group => new Group('B', [new Rest($a)], new RoundRobin($passes));
        $tournament = Tournament::start(new Plan(
            new Round($a),
            new Round(new Group('X', ['x', 'y'], new RoundRobin())),
            new Round($rest(1)),
        ), 1)->addLateEntrant('A', 'late');
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c', 'late'))->finishRound();

        $unchanged = self::reload($tournament->changePlan($tournament->plan));
        $changed = self::reload($tournament->changePlan($tournament->plan->withGroup($rest(2))));

        self::assertSame($tournament->toState(), $unchanged->toState());
        self::assertCount(12, $changed->games('B'));
    }

    public function testAnUnchangedPlanIsAcceptedWhateverCouldStillGoWrongWithIt() : void {
        // "late" may or may not get into the last round a second time, which the plan as it is allows
        $a = new Group('A', ['a', 'b'], new RoundRobin());
        $b = new Group('B', ['c', 'd'], new RoundRobin());
        $tournament = Tournament::start(new Plan(
            new Category('p', new Round($a)),
            new Category('q', new Round($b)),
            new Category('r', new Round(new Group('F', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin()))),
        )->withParallelCategories(), 1)->addLateEntrant('A', 'late')->addLateEntrant('B', 'late');
        $tournament = self::playAll($tournament, self::inOrder('late', 'a', 'b', 'c', 'd'))->finishRound('p');

        self::assertSame($tournament->toState(), self::reload($tournament->changePlan($tournament->plan))->toState());
    }

    public function testAGameAddedByHandGoesWhereItsEntrantsGo() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'zed'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), 1);
        $tournament = self::playAll($tournament, self::inOrder('ann', 'bob', 'cid'))->finishRound()->addGame('F', ['bob', 'zed']);
        $added = $tournament->games('F')[3]->id;

        // Bob won the group: the first two change places
        $swapped = self::reload($tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'ann', 'bob', 'A'), self::scored('ann', 0, 'bob', 9)),
        ));
        // And here cid gets in instead of bob, so their game is gone
        $without = $tournament->correction(self::gameOf($tournament, 'bob', 'cid', 'A'), self::scored('bob', 0, 'cid', 9));

        $game = array_values(array_filter($swapped->games('F'), static fn (Game $game) : bool => $game->added));
        self::assertSame([$added], self::ids($game));
        self::assertSame(['bob', 'zed'], self::entrants($game[0]));
        self::assertSame([$added], array_column($without->addedGames, 'id'));
        $corrected = self::reload($tournament->correct($without, LaterRounds::MoveEntrants));
        self::assertNotContains($added, self::ids($corrected->games('F')));
    }

    public function testADecidingGameGoesWhereItsEntrantsGo() : void {
        // Both of "F" move on: a correction swaps their places, and their deciding game stays theirs
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a), 'zed'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f)), 1),
            self::inOrder('ann', 'bob', 'cid'),
        )->finishRound();
        // Before a game is played everybody is level
        $tournament = $tournament->addDecidingGame('F', ['bob', 'zed', 'ann']);

        $swapped = self::reload($tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'ann', 'bob', 'A'), self::scored('ann', 0, 'bob', 9)),
        ));

        $deciding = array_values(array_filter($swapped->games('F'), static fn (Game $game) : bool => $game->deciding));
        self::assertSame(['bob', 'zed', 'ann'], self::entrants($deciding[0]));
    }

    public function testANewRuleGivesNoSpotToSomebodyWhoHasLeft() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round(new Group('B', ['x', 'y'], new RoundRobin()))), 1),
            self::inOrder('a', 'b', 'c'),
        )->finishRound()->withdraw('a');
        $rounds = static fn (Group ...$groups) : Plan => $tournament->plan->withRounds(...$tournament->plan->rounds, ...[new Round(...$groups)]);

        $next = self::reload($tournament->changePlan($rounds(new Group('C', [new Best(1, from: $a), 'z'], new RoundRobin()))));
        // Fewer than it takes, and the rest: neither gets who has left
        $short = self::reload($tournament->changePlan($rounds(new Group('C', [new Best(3, from: $a), 'z'], new RoundRobin()))));
        $rest = self::reload($tournament->changePlan($rounds(new Group('C', [new Rest($a), 'z'], new RoundRobin()))));

        self::assertSame(['b', 'z'], self::rows($next, 'C'));
        self::assertEqualsCanonicalizing(['b', 'c', 'z'], self::rows($short, 'C'));
        self::assertEqualsCanonicalizing(['b', 'c', 'z'], self::rows($rest, 'C'));
        // Coming back gives no spot either, and the state still loads
        self::reload($short->restoreEntrant('a'));
        self::reload($rest->restoreEntrant('a'));
    }

    public function testMovesStayWhenALaterRuleOfTheirRoundGoesAlsoAgainstTheTable() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $g = new Group('G', [Best::rank(3, from: $a), 'y'], new RoundRobin());
        $tournament = self::playAll(
            Tournament::start(new Plan(new Round($a), new Round($f), new Round($g)), 1),
            self::inOrder('a', 'c', 'b'),
        )->finishRound();
        // "a" takes the place of "b" in the last round. Then it turns out that "b" was second, and the rounds are kept:
        // by the table "a" would now be in "F" twice, as itself and as who came in for "b"
        $tournament = $tournament->replace('b', 'a');
        $tournament = $tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'b', 'c'), self::scored('b', 1, 'c', 0)),
            LaterRounds::Keep,
        );

        $changed = self::reload($tournament->changePlan($tournament->plan->withRounds(...array_slice($tournament->plan->rounds, 0, 2))));

        self::assertSame(['a', 'c'], self::entrants($changed->games('F')[0]));
    }

    public function testATableOverChosenGroupsPutsWhoHasLeftBehindThoseLevel() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['a', 'b'], new RoundRobin()))), 1);
        $tournament = $tournament->record('A-1', self::scored('a', 1, 'b', 1))->withdraw('a');

        self::assertSame(['b', 'a'], array_map(static fn ($row) => $row->entrant->id(), $tournament->tableOver('A')->rows));
    }

    public function testAReplacementStartingAtZeroThatWasAMistakeCanBeTakenBack() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin()))), 1);
        $game = self::gameOf($tournament, 'a', 'b');
        $tournament = $tournament->record($game, self::scored('a', 2, 'b', 0))->replace('a', 'new', Replacement::StartsAtZero);

        try {
            $refused = $tournament->replace('new', 'a');
            self::fail(sprintf('Taken back with %d games.', count($refused->games())));
        } catch (InvalidLineupChangeException $e) {
            self::assertSame([$game->id], self::ids($e->games));
            self::assertStringContainsString('removeResult()', $e->getMessage());
        }
        $back = $tournament->removeResult($game)->replace('new', 'a')->record($game->id, self::scored('a', 2, 'b', 0));

        self::assertSame(['a', 'b', 'c'], self::rows(self::reload($back), 'A'));
        self::assertSame([1, 1, 0], array_column($back->table('A')->rows, 'games'));
    }

    public function testTakingOutALateEntrantKeepsWhatIsRecordedAboutOthers() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = static fn (string $named) : Group => new Group('F', [new Best(1, from: $a), $named], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f('old'))), 1)->replace('old', 'new');
        // The plan names the substitute now, so nothing names the one they came in for
        $tournament = $tournament->changePlan($tournament->plan->withGroup($f('new')));
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c'))->finishRound()->addLateEntrant('F', 'b');

        // "b" won after all and gets in by the rule, so it isn't a late entrant anymore
        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 9));
        $corrected = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));

        self::assertSame(['b', 'new'], self::rows($corrected, 'F'));
        self::assertNotSame([], array_filter($corrected->changes(), static fn ($change) => $change instanceof ReplacedEntrant));
    }

    public function testAResultOfADeletedGameDoesNotOutliveTheAbsenceInIt() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin(1, 3)))), 1);
        // "a" and "b" play without "c", then "b" withdraws and takes the game with them
        $tournament = $tournament->withdraw('c')->record('A-1', self::scored('a', 1, 'b', 0))
            ->withdraw('b', Withdrawal::AllGamesDeleted)
        ;

        $back = self::reload($tournament->restoreEntrant('c'));
        $both = self::reload($back->restoreEntrant('b'));

        self::assertNull($both->result('A-1'));
        self::assertSame(['A-1'], self::ids($both->playableGames()));
    }

    public function testARoundIsNotReopenedWhereSomebodyWouldHavePlayedAGameTwice() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin(1, 3));
        $tournament = Tournament::start(
            new Plan(new Round($a), new Round(new Group('F', [new Best(2, from: $a), 'x'], new RoundRobin()))),
            1,
        );
        // The game stays with "b", whose spot is "z"'s, and later "b" comes in for "a" and takes over their results
        $tournament = $tournament
            ->record('A-1', new Result(new SingleResult('a', 3), new SingleResult('b', 2), new SingleResult('c', 1)))
            ->replace('b', 'z', Replacement::StartsAtZero)
            ->finishRound()
            ->replace('a', 'b')
        ;

        try {
            $reopened = $tournament->reopenRound();
            self::fail(sprintf('Reopened with %d games.', count($reopened->games())));
        } catch (CannotReopenRoundException $e) {
            self::assertSame(ReopenRefusal::EntrantTwice, $e->refusal);
            self::assertSame(['b'], $e->entrants);
        }
        self::reload($tournament->replace('b', 'a')->reopenRound());
    }

    /**
     * @param Closure(Tournament):Tournament $return "b" comes back, or somebody comes in for them
     */
    #[DataProvider('returns')]
    public function testASpotOfTheRestLostWhileAwayIsNotGivenBack(Closure $return) : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        // "b" has a spot of their own in the last round, so there is one to take over
        $tournament = Tournament::start(new Plan(new Round($a), new Round(
            new Group('F', [new Best(1, from: $a), 'x'], new RoundRobin()),
            new Group('G', [new Rest($a), 'y'], new RoundRobin()),
        ), new Round(new Group('H', ['b', 'z'], new RoundRobin()))), 1);
        $tournament = self::playAll($tournament, self::inOrder('a', 'b', 'c'))->finishRound()->withdraw('b');
        // "b" won after all and isn't in the rest anymore, but has left and moves nowhere else
        $tournament = $tournament->correct(
            $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 9)),
            LaterRounds::MoveEntrants,
        );

        $back = self::reload($return($tournament));

        self::assertEqualsCanonicalizing(['c', 'y'], self::rows($back, 'G'));
        self::assertEqualsCanonicalizing(['a', 'x'], self::rows($back, 'F'));
    }

    /**
     * @return iterable<string,array{Closure(Tournament):Tournament}>
     */
    public static function returns() : iterable {
        yield 'restored' => [static fn (Tournament $tournament) : Tournament => $tournament->restoreEntrant('b')];

        yield 'replaced' => [static fn (Tournament $tournament) : Tournament => $tournament->replace('b', 'new')];
    }

    public function testACorrectionOfALateEntrantWhomAnotherCorrectionTakesOutIsForgotten() : void {
        $a = new Group('A', ['a', 'b'], new RoundRobin());
        $e = new Group('E', [new Best(1, from: $a), 'w'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $e), 'x'], new RoundRobin());
        $g = new Group('G', [new Best(1, from: $f), 'y'], new RoundRobin());
        // "z" joins the third round, wins it and moves on into the last one
        $win = self::inOrder('z', 'a', 'b', 'w', 'x', 'y');
        $tournament = Tournament::start(new Plan(new Round($a), new Round($e), new Round($f), new Round($g)), 1);
        $tournament = self::playAll(self::playAll($tournament, $win)->finishRound(), $win)->finishRound();
        $tournament = self::playAll($tournament->addLateEntrant('F', 'z'), $win)->finishRound();
        $tournament = self::playAll($tournament, $win)->finishRound();
        $tournament = $tournament->correct($tournament->correction('G-1', self::scored('z', 5, 'y', 0)));

        // The second round is played again with somebody else, so "z" has no round to have joined
        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 9));
        $corrected = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));

        self::assertSame(['z'], array_map(static fn (LateEntrant $late) : int|string => $late->entrant->id(), $correction->lateEntrants));
        // Only the correction of "A" is left
        self::assertCount(1, array_filter($corrected->changes(), static fn ($change) => $change instanceof CorrectedResult));
    }

    public function testAFinishedRoundGetsNobodyWhoHasBeenReplacedSinceItWasFinished() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'x'], new RoundRobin());
        $g = new Group('G', ['b', 'z'], new RoundRobin());
        $win = self::inOrder('a', 'b', 'c', 'x');
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f), new Round($g)), 1), $win)
            ->finishRound()
        ;
        $tournament = self::playAll($tournament, $win)->finishRound()->replace('b', 'new');

        // "b" won "A" after all. "new" takes their place from now on, but "F" was played before they came in, so a spot
        // there would stay with "b", who has left
        $correction = $tournament->correction(self::gameOf($tournament, 'a', 'b', 'A'), self::scored('a', 0, 'b', 9));

        self::assertSame([], $correction->spotChanges);
    }

    public function testAGameAddedByHandGoesWhereOneOfItsEntrantsHasComeInForTheOther() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $g = new Group('G', [new Best(1, from: $f), 'y'], new RoundRobin());
        $win = self::inOrder('a', 'b', 'c', 'y');
        $tournament = self::playAll(Tournament::start(new Plan(new Round($a), new Round($f), new Round($g)), 1), $win)
            ->finishRound()
            ->addDecidingGame('F', ['a', 'b'])
        ;
        $tournament = self::playAll($tournament, $win)->finishRound()->replace('a', 'b');

        // "c" was second, so "b" is out of "F" and, as that round has to be played again, takes the spot of "a" there
        $correction = $tournament->correction(self::gameOf($tournament, 'b', 'c', 'A'), self::scored('b', 0, 'c', 9));
        $corrected = self::reload($tournament->correct($correction, LaterRounds::MoveEntrants));

        self::assertSame([], array_filter($corrected->games('F'), static fn (Game $game) : bool => $game->deciding));
        self::assertCount(1, $correction->decidingGames);
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
        $loaded = Tournament::fromState(json_decode($state, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($state, json_encode($loaded->toState(), JSON_THROW_ON_ERROR));

        return $loaded;
    }

    private static function scored(string $first, int $one, string $second, int $two) : Result {
        return new Result(new SingleResult($first, $one), new SingleResult($second, $two));
    }

    /**
     * @return Closure(string,string):array{int,int} the earlier of the two in this order wins
     */
    private static function inOrder(string ...$order) : Closure {
        return static fn (string $first, string $second) : array => array_search($first, $order, true) < array_search($second, $order, true)
            ? [1, 0]
            : [0, 1];
    }

    /**
     * @param Closure(string,string):array{int,int} $scores
     */
    private static function playAll(Tournament $tournament, Closure $scores) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            [$first, $second] = self::entrants($game);
            [$one, $two] = $scores($first, $second);
            $tournament = $tournament->record($game, self::scored($first, $one, $second, $two));
        }

        return $tournament;
    }

    private static function gameOf(Tournament $tournament, string $first, string $second, ?string $group = null) : Game {
        $game = array_find(
            $tournament->games($group),
            static fn (Game $game) : bool => [] === array_diff([$first, $second], self::entrants($game)),
        );
        self::assertNotNull($game);

        return $game;
    }

    /**
     * @return list<string>
     */
    private static function entrants(Game $game) : array {
        return array_map(static function ($entrant) : string {
            self::assertInstanceOf(Entrant::class, $entrant);

            return (string) $entrant->id();
        }, $game->entrants);
    }

    /**
     * @param array<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_column($games, 'id');
    }

    /**
     * @return list<int|string>
     */
    private static function rows(Tournament $tournament, string $group) : array {
        return array_map(static fn ($row) => $row->entrant->id(), $tournament->table($group)->rows);
    }

    /**
     * @return array<int|string,int> the points added by hand, by entrant, of those who still play in the group
     */
    private static function adjustments(Tournament $tournament, string $group) : array {
        $points = [];
        foreach ($tournament->table($group)->rows as $row) {
            if (null === $row->replacedBy) {
                $points[$row->entrant->id()] = $row->adjustment;
            }
        }

        return $points;
    }

    private static function refusalOf(mixed $refusal) : ?FinishRefusal {
        return $refusal instanceof CannotFinishRoundException ? $refusal->refusal : null;
    }
}
