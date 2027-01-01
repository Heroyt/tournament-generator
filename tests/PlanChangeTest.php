<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Category;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidPointsAdjustmentException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\PlanChangeRefusal;
use TournamentGenerator\Exception\PointsRefusal;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\Points;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;

/**
 * Changing what hasn't started of a running tournament.
 *
 * @internal
 */
#[CoversNothing]
final class PlanChangeTest extends TestCase
{
    public function testOneGroupOfALaterRoundIsChangedAndGamesBetweenTheSameSpotsKeepTheirIds() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $c = new Group('C', [new Best(2, $a), new Best(2, $b)], new RoundRobin());
        $final = new Group('F', [new Best(2, $c), 'lime'], new RoundRobin());
        $tournament = self::reload(Tournament::start(new Plan(new Round($a, $b), new Round($c), new Round($final)), 1));
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold']);

        // The group of round 3 still refers to the old group C, which is found by its id
        $changed = self::reload(
            $tournament->changePlan(
                $tournament->plan->withGroup(new Group('C', [new Best(2, $a), new Best(2, $b)], new RoundRobin(2))),
            )
        );

        self::assertSame(
            ['C-1', 'C-2', 'C-3', 'C-4', 'C-5', 'C-6', 'C-7', 'C-8', 'C-9', 'C-10', 'C-11', 'C-12'],
            self::sorted(self::ids($changed->games('C'))),
        );
        self::assertEquals($tournament->games('A'), $changed->games('A'));
        self::assertSame(self::ids($tournament->games('F')), self::ids($changed->games('F')));
        foreach ($tournament->games('C') as $game) {
            self::assertSame($game->spots, self::game($changed, $game->id)->spots);
        }
        // Results are still there, and the round after it isn't before round 2
        self::assertCount(3, $changed->playedGames());
        self::assertSame(['F'], array_values(array_unique(array_column(array_slice($changed->games(), -3), 'group'))));

        $changes = $changed->changes();
        self::assertCount(1, $changes);
        self::assertInstanceOf(PlanChange::class, $changes[0]);
        self::assertSame(['C'], $changes[0]->changedGroups);
        self::assertSame([[], []], [$changes[0]->addedGroups, $changes[0]->removedGroups]);

        self::assertTrue(self::playOut($changed)->isOver());
    }

    public function testTheSamePlanChangesNothing() : void {
        $tournament = self::twoRounds();

        $same = $tournament->changePlan($tournament->plan);

        self::assertSame($tournament->toState(), $same->toState());
        self::assertSame([], $same->changes());
        // Also built anew, with other objects of the same groups, and rules that refer to them
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $other = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $first = Tournament::start(new Plan(new Round($a), new Round(new Group('F', [new Best(2, $a)], new RoundRobin()))), 1);
        $anew = new Plan(new Round($other), new Round(new Group('F', [new Best(2, $a)], new RoundRobin())));
        self::assertSame($first->toState(), $first->changePlan($anew)->toState());
    }

    public function testALoadedTournamentsPlanIsChangedFromItsOwnParts() : void {
        $loaded = self::reload(self::win(self::twoRounds(), 'A', ['red', 'blue', 'gold']));
        $plan = $loaded->plan;
        $finished = $plan->rounds[0]->groups[0];

        $changed = self::reload($loaded->changePlan(
            $plan->withGroup(new Group('B', [...$plan->rounds[1]->groups[0]->entrants, Best::rank(1, $finished)], new RoundRobin())),
        ));

        self::assertCount(3, $changed->games('B'));
        self::assertSame(['gray', 'pink', 'red'], self::members(self::reload($changed->finishRound()), 'B'));
    }

    public function testARestAfterAKeptCorrectionIsEverybodyElse() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'lime'], new RoundRobin());
        $w = new Group('W', [Best::rank(1, $a), 'x'], new RoundRobin());
        $rest = new Group('R', [new Rest($a)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($w), new Round($rest)), 1);
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold', 'lime'])->finishRound();
        $correction = $tournament->correction(self::between($tournament, 'red', 'blue'), self::outcome(['blue' => 1, 'red' => 0]));
        $tournament = self::reload($tournament->correct($correction, LaterRounds::Keep));

        $with = static fn (int $rank) : Plan => $tournament->plan->withRounds(
            ...[...$tournament->plan->rounds, new Round(new Group('N', [Best::rank($rank, $a), 'y'], new RoundRobin()))],
        );
        // A rule that's new takes by the corrected table, so the rest is who's left of both
        $changed = self::reload($tournament->changePlan($with(4)));
        self::assertEqualsCanonicalizing(['red', 'x'], self::members($changed, 'W'));
        self::assertTrue(self::playOut($changed)->isOver());
        // By the corrected table the kept one and the new one aren't the same, and the rest doesn't fit both
        $refusal = self::refusal(InvalidPlanChangeException::class, static fn () => $tournament->changePlan($with(1)));
        self::assertSame(PlanChangeRefusal::FinishedRound, $refusal->refusal);
    }

    public function testEntrantsOfALaterGroupAreRemovedAddedAndSwapped() : void {
        $teams = [];
        foreach (['red', 'blue', 'x', 'y', 'z', 'w'] as $id) {
            $teams[$id] = new Team($id, ucfirst($id));
        }
        $a = new Group('A', [$teams['red'], $teams['blue']], new RoundRobin());
        $b = new Group('B', [$teams['x'], $teams['y'], $teams['z'], $teams['w']], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $pairs = self::pairs($tournament, 'B');

        $less = self::reload($tournament->changePlan($tournament->plan->withGroup(
            new Group('B', [$teams['x'], $teams['z'], $teams['w']], new RoundRobin()),
        )), $teams);

        // Who stays keeps the games against each other, although their spots are numbered anew
        foreach (self::pairs($less, 'B') as $pair => $id) {
            self::assertSame($pairs[$pair], $id, $pair);
        }
        self::assertCount(3, $less->games('B'));

        $new = new Team('v', 'Victory');
        $more = self::reload($less->changePlan($less->plan->withGroup(
            new Group('B', [$teams['x'], $teams['z'], $teams['w'], $new], new RoundRobin()),
        )), [...$teams, 'v' => $new]);

        $all = self::ids($more->games('B'));
        self::assertCount(6, $all);
        // The numbers of the three games that y took with it aren't used again
        self::assertSame(['B-7', 'B-8', 'B-9'], self::sorted(array_values(array_diff($all, self::ids($less->games('B'))))));
        $victory = array_values(array_filter($more->games('B'), static fn (Game $game) : bool => in_array($new, $game->entrants, true)));
        self::assertCount(3, $victory);
        self::assertContains($new, array_column($more->table('B')->rows, 'entrant'));

        // Somebody else at the same place takes the games over
        $u = new Team('u', 'Union');
        $swapped = self::reload($more->changePlan($more->plan->withGroup(
            new Group('B', [$teams['x'], $teams['z'], $u, $new], new RoundRobin()),
        )), [...$teams, 'v' => $new, 'u' => $u]);

        self::assertSame(self::ids($more->games('B')), self::ids($swapped->games('B')));
        self::assertNotContains($teams['w'], array_column($swapped->table('B')->rows, 'entrant'));
        self::assertContains($u, array_column($swapped->table('B')->rows, 'entrant'));
        self::assertTrue(self::playOut($swapped)->isOver());
    }

    public function testNewEntrantsComeWithTheirObjectsAndKnownOnesKeepTheirs() : void {
        $red = new Team('red', 'Red');
        $tournament = Tournament::start(
            new Plan(
                new Round(new Group('A', [$red, new Team('blue', 'Blue')], new RoundRobin())),
                new Round(new Group('B', [$red, new Team('gold', 'Gold')], new RoundRobin())),
            ),
            1,
        );
        $tournament = self::win($tournament, 'A', ['red', 'blue']);
        $newcomer = new Team('pink', 'Pink');

        $changed = $tournament->changePlan($tournament->plan->withGroup(
            new Group('B', [new Team('red', 'Another object'), 'gold', $newcomer], new RoundRobin()),
        ));

        self::assertSame($red, $changed->table('B')->rows[0]->entrant);
        self::assertContains($red, $changed->games('B')[0]->entrants);
        self::assertContains($newcomer, array_column($changed->table('B')->rows, 'entrant'));
    }

    public function testIdsOfRemovedGroupsAreNeverUsedAgain() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $d = new Group('D', ['dan', 'eva', 'fay'], new RoundRobin());
        $b = new Group('B', [new Best(2, $a), 'gray'], new RoundRobin());
        $c = new Group('C', ['pink', 'cyan', 'lime'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $d), new Round($b, $c)), 1);

        $removed = self::reload($tournament->changePlan($tournament->plan->withRounds(new Round($a, $d), new Round($b))));

        self::assertCount(0, array_filter($removed->games(), static fn (Game $game) : bool => 'C' === $game->group));
        $change = $removed->changes()[0];
        self::assertInstanceOf(PlanChange::class, $change);
        self::assertSame(['C'], $change->removedGroups);
        $back = self::reload($removed->changePlan($removed->plan->withRounds(new Round($a, $d), new Round($b, $c))));
        self::assertSame(['C-4', 'C-5', 'C-6'], self::sorted(self::ids($back->games('C'))));

        // Also when it comes back as an open group, whose games are only made when its round starts
        $open = new Group('C', [Matching::all($d, Column::Points->atLeast(0))], new RoundRobin());
        $waiting = self::reload($back->changePlan($back->plan->withGroup($open)));
        self::assertSame([], $waiting->games('C'));
        self::assertCount(1, $waiting->openGroups());
        $waiting = self::win($waiting, 'A', ['red', 'blue', 'gold']);
        $started = self::reload(self::win($waiting, 'D', ['dan', 'eva', 'fay'])->finishRound());
        self::assertSame(['C-7', 'C-8', 'C-9'], self::sorted(self::ids($started->games('C'))));

        // Reopened and finished again, it's the same
        $again = self::reload(self::reload($started->reopenRound())->finishRound());
        self::assertSame($started->toState()['games'], $again->toState()['games']);
    }

    public function testRoundsAreAddedAndRemovedAlsoWhenTheTournamentIsOver() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a)), 1);
        $over = self::win($tournament, 'A', ['blue', 'gold', 'red'])->finishRound();
        self::assertTrue($over->isOver());
        $final = new Round(new Group('F', [new Best(2, $a)], new RoundRobin(2)));

        $extended = self::reload($over->changePlan($over->plan->withRounds($over->plan->rounds[0], $final)));

        self::assertFalse($extended->isOver());
        self::assertSame(['F-1', 'F-2'], self::ids($extended->playableGames()));
        self::assertSame(['blue', 'gold'], self::names($extended->playableGames()[0]->entrants));
        // Reopening keeps the round that was added
        $reopened = self::reload($extended->reopenRound());
        self::assertSame(['F-1', 'F-2'], self::ids($reopened->games('F')));
        self::assertInstanceOf(OpenSpot::class, $reopened->games('F')[0]->entrants[0]);
        self::assertSame($extended->toState()['games'], self::reload($reopened->finishRound())->toState()['games']);

        // And it can be taken out again while it hasn't started
        $shorter = self::reload($reopened->changePlan($reopened->plan->withRounds($reopened->plan->rounds[0])));
        self::assertCount(3, $shorter->games());
        self::assertTrue(self::reload($shorter->finishRound())->isOver());
    }

    public function testRulesThatAreNewTakeFromAFinishedRoundAndThoseThatStayKeepWhomTheyMoved() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'lime'], new RoundRobin());
        $b = new Group('B', [Best::rank(1, $a), 'gray'], new RoundRobin());
        $c = new Group('C', [Best::rank(2, $a), 'pink'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b), new Round($c)), 1);
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold', 'lime'])->finishRound();
        // The correction is only for the table: blue moved on, gold is second now
        $correction = $tournament->correction(self::between($tournament, 'blue', 'gold'), self::outcome(['gold' => 1, 'blue' => 0]));
        $tournament = self::reload($tournament->correct($correction, LaterRounds::Keep));
        $correction = $tournament->correction(self::between($tournament, 'blue', 'lime'), self::outcome(['lime' => 1, 'blue' => 0]));
        $tournament = self::reload($tournament->correct($correction, LaterRounds::Keep));
        self::assertNotSame([], $tournament->differencesFromTables());

        $changed = self::reload($tournament->changePlan($tournament->plan->withRounds(
            $tournament->plan->rounds[0],
            $tournament->plan->rounds[1],
            $tournament->plan->rounds[2],
            new Round(new Group('D', [new Best(2, $a)], new RoundRobin())),
        )));
        // New rules go by the table
        self::assertSame(['red', 'gold'], self::members($changed, 'D'));
        // The kept ones keep their entrant
        self::assertSame(['blue', 'pink'], self::members($changed, 'C'));
    }

    public function testTheRestOfAStartedGroupCantChange() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'lime'], new RoundRobin());
        $rest = new Group('R', [new Rest($a)], new RoundRobin());
        $tournament = Tournament::start(
            new Plan(new Round($a), new Round($rest), new Round(new Group('Z', ['x', 'y'], new RoundRobin()))),
            1,
        );
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold', 'lime'])->finishRound();
        $plan = $tournament->plan->withGroup(new Group('Z', [Best::rank(1, $a), 'y'], new RoundRobin()));

        $refusal = self::refusal(InvalidPlanChangeException::class, static fn () => $tournament->changePlan($plan));

        self::assertSame(PlanChangeRefusal::StartedRound, $refusal->refusal);
        self::assertSame(['R'], $refusal->groups);
    }

    public function testATieThatDecidesANewRuleHasToBeSettledByReopening() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a)), 1);
        // Everyone wins once
        $tournament = self::score($tournament, self::between($tournament, 'red', 'blue'), ['red' => 1, 'blue' => 0]);
        $tournament = self::score($tournament, self::between($tournament, 'blue', 'gold'), ['blue' => 1, 'gold' => 0]);
        $tournament = self::score($tournament, self::between($tournament, 'gold', 'red'), ['gold' => 1, 'red' => 0]);
        $tournament = $tournament->finishRound();
        $plan = $tournament->plan->withRounds($tournament->plan->rounds[0], new Round(new Group('F', [new Best(2, $a)], new RoundRobin())));

        $refusal = self::refusal(InvalidPlanChangeException::class, static fn () => $tournament->changePlan($plan));

        self::assertSame(PlanChangeRefusal::FinishedRound, $refusal->refusal);
        self::assertStringContainsString('reopenRound()', $refusal->getMessage());
        self::assertSame(['red', 'blue', 'gold'], $refusal->entrants);
        $reopened = $tournament->reopenRound()->changePlan($plan);
        $settled = self::reload($reopened->orderByHand('A', ['gold', 'red', 'blue'], 'Lots.')->finishRound());
        self::assertSame(['gold', 'red'], self::members($settled, 'F'));
    }

    /**
     * @param Closure(Tournament):Plan $change
     */
    #[DataProvider('startedChanges')]
    public function testWhatHasStartedHasToStayAsItIs(Closure $change, string $group) : void {
        $tournament = self::twoRounds();
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();
        $before = $tournament->toState();
        $plan = $change($tournament);

        $refusal = self::refusal(InvalidPlanChangeException::class, static fn () => $tournament->changePlan($plan));

        self::assertSame(PlanChangeRefusal::StartedRound, $refusal->refusal);
        self::assertContains($group, $refusal->groups);
        self::assertStringContainsString("'{$group}'", $refusal->getMessage());
        self::assertSame($before, $tournament->toState());
    }

    /**
     * @return iterable<string,array{Closure(Tournament):Plan,string}>
     */
    public static function startedChanges() : iterable {
        $group = static fn (string $id, Group $with) : Closure => static fn (Tournament $tournament) : Plan => $tournament->plan->withGroup($with);

        yield 'an entrant of a finished group' => [$group('A', new Group('A', ['red', 'blue', 'pink'], new RoundRobin())), 'A'];

        yield 'the pairing of a finished group' => [$group('A', new Group('A', ['red', 'blue', 'gold'], new RoundRobin(2))), 'A'];

        yield 'the points of a finished group' => [
            $group('A', new Group('A', ['red', 'blue', 'gold'], new RoundRobin(), new Points(2))),
            'A',
        ];

        yield 'an entrant of a current group' => [$group('B', new Group('B', ['gray', 'lime'], new RoundRobin())), 'B'];

        yield 'a finished round taken out' => [
            static fn (Tournament $tournament) : Plan => $tournament->plan->withRounds(
                new Round(new Group('B', ['gray', 'pink'], new RoundRobin())),
                $tournament->plan->rounds[2],
            ),
            'A',
        ];

        yield 'a round before the current one' => [
            static fn (Tournament $tournament) : Plan => $tournament->plan->withRounds(
                $tournament->plan->rounds[0],
                new Round(new Group('N', ['x', 'y'], new RoundRobin())),
                $tournament->plan->rounds[1],
            ),
            'B',
        ];

        yield 'another group in the current round' => [
            static fn (Tournament $tournament) : Plan => $tournament->plan->withRounds(
                $tournament->plan->rounds[0],
                new Round($tournament->plan->rounds[1]->groups[0], new Group('N', ['x', 'y'], new RoundRobin())),
            ),
            'N',
        ];
    }

    public function testAChangedPlanIsCheckedLikeANewOne() : void {
        $tournament = self::twoRounds();
        $a = $tournament->plan->rounds[0]->groups[0];

        // The plan refuses a rule whose group it doesn't have
        self::refusal(
            InvalidPlanException::class,
            static fn () => $tournament->plan->withRounds($tournament->plan->rounds[1], new Round(new Group('F', [new Best(2, $a)], new RoundRobin()))),
        );
        self::refusal(
            InvalidPlanException::class,
            static fn () => $tournament->plan->withGroup(new Group('C', [new Best(4, $a)], new RoundRobin())),
        );
        self::refusal(
            InvalidPlanException::class,
            static fn () => $tournament->plan->withGroup(new Group('missing', ['x', 'y'], new RoundRobin())),
        );
        // What only the tournament can say: the points don't fit the games the pairing makes
        $refusal = self::refusal(
            InvalidPlanChangeException::class,
            static fn () => $tournament->changePlan($tournament->plan->withGroup(
                new Group('C', ['x', 'y', 'z', 'v', 'w'], new RoundRobin(entrantsPerGame: 5)),
            )),
        );
        self::assertSame(PlanChangeRefusal::Pairing, $refusal->refusal);
    }

    public function testTheRankingRulesCanChangeUntilARoundIsFinished() : void {
        $tournament = self::twoRounds();
        $plan = $tournament->plan->withRankingRules(new TotalPoints(), new DirectEncounter());

        $early = self::reload($tournament->changePlan($plan));
        $change = $early->changes()[0];
        self::assertInstanceOf(PlanChange::class, $change);
        self::assertTrue($change->rankingRules);

        $finished = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();
        $refusal = self::refusal(
            InvalidPlanChangeException::class,
            static fn () => $finished->changePlan($finished->plan->withRankingRules(new TotalPoints())),
        );
        self::assertSame(PlanChangeRefusal::RankingRules, $refusal->refusal);
    }

    public function testTheOrderOfGamesCanAlwaysChange() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round(new Group('C', ['x', 'y'], new RoundRobin()))), 1);
        $first = $tournament->games()[0];
        $tournament = self::score($tournament, $first->id, [self::names($first->entrants)[0] => 1, self::names($first->entrants)[1] => 0]);

        $changed = self::reload($tournament->changePlan($tournament->plan->withGameOrder(new GroupAfterGroup())));

        self::assertSame(['A-1', 'A-2', 'A-3', 'B-1', 'B-2', 'B-3', 'C-1'], self::ids($changed->games()));
    }

    public function testCategoriesCanBeAddedAndRemovedAndStartRunningInParallel() : void {
        $y = new Group('Y', ['ann', 'bob', 'cid'], new RoundRobin());
        $o = new Group('O', ['dan', 'eva'], new RoundRobin());
        $young = new Category('young', new Round($y), new Round(new Group('W', [new Best(2, $y)], new RoundRobin())));
        $old = new Category('old', new Round($o));
        $tournament = Tournament::start(new Plan($young, $old), 1);

        $parallel = self::reload($tournament->changePlan($tournament->plan->withParallelCategories()));
        self::assertSame(['Y', 'O'], self::playableGroups($parallel));
        $change = $parallel->changes()[0];
        self::assertInstanceOf(PlanChange::class, $change);
        self::assertTrue($change->parallelCategories);

        // A category that's added starts at once
        $kids = new Category('kids', new Round(new Group('K', ['fay', 'gus'], new RoundRobin())));
        $more = self::reload($parallel->changePlan($parallel->plan->withRounds($young, $old, $kids)));
        self::assertSame(['Y', 'O', 'K'], self::playableGroups($more));

        // One that has started can't go
        $refusal = self::refusal(
            InvalidPlanChangeException::class,
            static fn () => $more->changePlan($more->plan->withRounds($young, $kids)),
        );
        self::assertSame(PlanChangeRefusal::StartedRound, $refusal->refusal);
        // Another round of a finished category starts at once too
        $finished = self::win($more, 'O', ['eva', 'dan'])->finishRound('old');
        $again = new Category('old', new Round($o), new Round(new Group('O2', [new Best(2, $o)], new RoundRobin())));
        $longer = self::reload($finished->changePlan($finished->plan->withRounds($young, $again, $kids)));
        self::assertEqualsCanonicalizing(['Y', 'O2', 'K'], self::playableGroups($longer));
        self::assertSame(['eva', 'dan'], self::members($longer, 'O2'));
        self::assertTrue(self::playOut($longer)->isOver());

        // Back to one after the other only while nothing would have to wait
        $refusal = self::refusal(
            InvalidPlanChangeException::class,
            static fn () => $longer->changePlan(new Plan($young, $again, $kids)),
        );
        self::assertSame(PlanChangeRefusal::StartedRound, $refusal->refusal);
    }

    public function testWhatWasDoneByHandStaysWhenRoundsAreAddedBeforeIt() : void {
        $p = new Group('P', ['ann', 'bob'], new RoundRobin());
        $q = new Group('Q', ['q1', 'q2'], new RoundRobin());
        $r = new Group('R', ['r1', 'r2'], new RoundRobin());
        $s = new Group('S', [new BestAcross(1, 1, [$q, $r]), 'zed'], new RoundRobin());
        $t = new Group('T', ['t1', 't2'], new RoundRobin());
        $first = new Category('first', new Round($p));
        $second = new Category('second', new Round($q, $r, $t), new Round($s));
        $tournament = Tournament::start(new Plan($first, $second)->withParallelCategories(), 1);
        $tournament = self::win($tournament, 'Q', ['q1', 'q2']);
        $tournament = self::win($tournament, 'R', ['r1', 'r2']);
        $tournament = self::score($tournament, 'T-1', ['t1' => 1, 't2' => 1]);
        $tournament = $tournament->addDecidingGame('T', ['t1', 't2']);
        $tournament = $tournament->orderByHand(null, ['r1', 'q1'], 'Lots.');
        $tournament = self::win($tournament, 'P', ['bob', 'ann'])->finishRound('first')->withdraw('q2');
        $tournament = self::reload($tournament->moveGame('T-2')->adjustPoints('T', 't2', 1, 'Fair play.'));

        // A round added to the first category shifts where the rounds of the second one are
        $longer = new Category('first', new Round($p), new Round(new Group('P2', [new Best(2, $p)], new RoundRobin())));
        $changed = self::reload($tournament->changePlan($tournament->plan->withRounds($longer, $second)));

        self::assertSame([], $changed->ordersByHandNotCounting());
        self::assertSame(['bob', 'ann'], self::members($changed, 'P2'));
        self::assertContains('T-2', self::ids($changed->games('T')));
        $finished = self::reload(self::win($changed, 'T', ['t2', 't1'])->finishRound('second'));
        self::assertSame(['r1', 'zed'], self::members($finished, 'S'));
        // Reopening the round of before keeps the round that was added after it
        $reopened = self::reload($changed->reopenRound('first'));
        self::assertTrue(self::playOut(self::reload($reopened->finishRound('first')))->isOver());
    }

    public function testMovesByHandAreRepeatedAndNamedWhenTheirGamesGo() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $c = new Group('C', ['x', 'y'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b, $c)), 1);
        $tournament = self::reload($tournament->moveGame('C-1', before: 'B-1')->moveGame('B-3', before: 'C-1'));

        $kept = self::reload($tournament->changePlan($tournament->plan->withGroup(new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin(2)))));
        $ids = self::ids($kept->games());
        self::assertLessThan(array_search('C-1', $ids, true), array_search('B-3', $ids, true));
        self::assertLessThan(array_search('B-1', $ids, true), array_search('C-1', $ids, true));

        $plan = $tournament->plan->withRounds(new Round($a), new Round($b));
        $refusal = self::refusal(InvalidPlanChangeException::class, static fn () => $tournament->changePlan($plan));
        self::assertSame(PlanChangeRefusal::ChangedByHand, $refusal->refusal);
        self::assertSame(['C-1'], self::ids($refusal->movedGames));
        self::assertStringContainsString('dropChanges: true', $refusal->getMessage());

        $dropped = self::reload($tournament->changePlan($plan, dropChanges: true));
        self::assertNotContains('C-1', self::ids($dropped->games()));
        // The move before the removed game is kept and listed as not counting
        self::assertSame(['B-3'], self::ids($dropped->movedGamesNotCounting()));
        self::refusal(InvalidGameChangeException::class, static fn () => $dropped->removeGame('B-1'));
    }

    public function testWhoHasLeftGetsNoNewSpot() : void {
        $teams = [];
        foreach (['red', 'blue', 'gold', 'x', 'y', 'z', 'pink'] as $id) {
            $teams[$id] = new Team($id, ucfirst($id));
        }
        $a = new Group('A', [$teams['red'], $teams['blue'], $teams['gold']], new RoundRobin());
        $b = new Group('B', [$teams['x'], $teams['y'], $teams['z']], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $tournament = $tournament->withdraw('x')->replace('y', $teams['pink']);

        // The group keeps them where they were, also with another pairing
        $changed = self::reload(
            $tournament->changePlan($tournament->plan->withGroup(new Group('B', ['x', 'y', 'z'], new RoundRobin(2)))),
            $teams,
        );
        self::assertCount(6, $changed->games('B'));

        foreach (['x' => 'restoreEntrant()', 'y' => "'pink'"] as $id => $hint) {
            $refusal = self::refusal(
                InvalidPlanChangeException::class,
                static fn () => $changed->changePlan($changed->plan->withRounds(
                    $changed->plan->rounds[0],
                    $changed->plan->rounds[1],
                    new Round(new Group('C', [$id, 'z'], new RoundRobin())),
                )),
            );
            self::assertSame(PlanChangeRefusal::EntrantLeft, $refusal->refusal);
            self::assertSame([$id], $refusal->entrants);
            self::assertStringContainsString($hint, $refusal->getMessage());
        }

        // Taking their spots out keeps what happened: it's saved, and restoring them works
        $without = self::reload(
            $changed->changePlan($changed->plan->withGroup(new Group('B', [$teams['pink'], $teams['z']], new RoundRobin()))),
            $teams,
        );
        self::assertSame(['pink', 'z'], self::members($without, 'B'));
        $restored = self::reload($without->restoreEntrant('x'), $teams);
        self::assertTrue(self::playOut($restored)->isOver());
        $refusal = self::refusal(InvalidStateException::class, static fn () => Tournament::fromState($without->toState(), entrants: array_diff_key($teams, ['x' => 1])));
        self::assertSame(['x'], $refusal->missingEntrants);
    }

    public function testLateEntrantsStayAndNoSecondPlaceIsAllowed() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', [new Rest($a), 'x'], new RoundRobin());
        $best = new Group('B', [new Best(1, $a), 'late'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $tournament = self::reload($tournament->addLateEntrant('A', 'late'));

        $changed = self::reload($tournament->changePlan($tournament->plan->withGroup(new Group('B', [new Rest($a), 'x', 'y'], new RoundRobin()))));
        // Four of the rest, x and y
        self::assertCount(15, $changed->games('B'));
        self::assertSame($changed->toState()['games'], self::reload($changed)->toState()['games']);

        $refusal = self::refusal(
            InvalidPlanChangeException::class,
            static fn () => $changed->changePlan($changed->plan->withGroup($best)),
        );
        self::assertSame(PlanChangeRefusal::EntrantTwice, $refusal->refusal);
        self::assertSame(['late'], $refusal->entrants);

        $removed = self::reload($changed->removeLateEntrant('A', 'late'));
        self::assertCount(10, $removed->games('B'));
        self::assertTrue(self::playOut($removed)->isOver());
    }

    public function testReopeningAfterAPlanChangeKeepsTheChangedPlan() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['x', 'y', 'z'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();
        $changed = self::reload($tournament->changePlan($tournament->plan->withRounds(
            $tournament->plan->rounds[0],
            $tournament->plan->rounds[1],
            new Round(new Group('F', [new Best(2, $a)], new RoundRobin())),
        )));

        $reopened = self::reload($changed->reopenRound());

        self::assertSame(['F'], array_values(array_unique(array_column($reopened->games('F'), 'group'))));
        self::assertCount(3, $reopened->plan->rounds);
        self::assertCount(1, $reopened->changes());
        $finished = self::reload($reopened->finishRound());
        self::assertSame(self::sorted(self::ids($changed->games())), self::sorted(self::ids($finished->games())));
        self::assertTrue(self::playOut($finished)->isOver());
    }

    public function testPointsTakenPutSomebodyBehindARivalTheyLedByLessThanThat() : void {
        $tournament = self::group(['red', 'blue', 'gold']);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'gold'), ['red' => 1, 'gold' => 0]);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'blue'), ['red' => 1, 'blue' => 1]);
        $tournament = self::score($tournament, self::between($tournament, 'blue', 'gold'), ['blue' => 1, 'gold' => 1]);
        // red 4, blue 2, both with two games
        self::assertSame(['red', 'blue', 'gold'], self::ranked($tournament, 'A'));

        $penalised = self::reload($tournament->adjustPoints('A', 'red', -3, 'Played with a player too many.'));

        self::assertSame(['blue', 'red', 'gold'], self::ranked($penalised, 'A'));
        $row = $penalised->table('A')->rows[1];
        self::assertSame([1, -3, 2], [$row->points, $row->adjustment, $row->games]);
        self::assertSame(0, $penalised->table('A')->rows[0]->adjustment);
        $adjustment = $penalised->changes()[0];
        self::assertInstanceOf(PointsAdjustment::class, $adjustment);
        self::assertSame(['A', 'red', -3, 'Played with a player too many.'], [
            $adjustment->group,
            $adjustment->entrant->id(),
            $adjustment->points,
            $adjustment->reason,
        ]);

        $back = self::reload($penalised->removeAdjustment($adjustment));
        self::assertSame($tournament->toState(), $back->toState());
    }

    public function testPointsCountInTablesOverGroupsAndDecideWhoMovesOn() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', [new Best(3, $a)], new RoundRobin());
        $final = new Group('F', [Matching::all($b, Column::Points->atLeast(4))], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b), new Round($final)), 1);
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold'])->adjustPoints('A', 'gold', 2, 'Fair play.');
        $tournament = self::reload($tournament->finishRound());
        $tournament = self::win($tournament, 'B', ['red', 'blue', 'gold']);
        $tournament = self::reload($tournament->adjustPoints('B', 'red', -3, 'Late.'));

        // 6 points per group, less 3, and 2 more for gold
        $over = $tournament->tableOver(['A', 'B']);
        self::assertSame(
            ['red' => [9, -3], 'blue' => [6, 0], 'gold' => [2, 2]],
            array_column(array_map(static fn ($row) : array => [$row->entrant->id(), [$row->points, $row->adjustment]], $over->rows), 1, 0),
        );
        // red is left with 3 points in group B, too few for the final
        $tournament = $tournament->adjustPoints('B', 'blue', 1, 'Referee.')->adjustPoints('B', 'gold', 4, 'Referee.');
        $done = self::reload($tournament->finishRound());
        self::assertEqualsCanonicalizing(['blue', 'gold'], self::ranked($done, 'F'));
    }

    public function testPointsPerGameDividesThePointsByTheGames() : void {
        $tournament = self::group(['red', 'blue', 'gold', 'lime']);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'blue'), ['red' => 1, 'blue' => 0]);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'gold'), ['red' => 1, 'gold' => 0]);
        $tournament = self::score($tournament, self::between($tournament, 'blue', 'gold'), ['blue' => 1, 'gold' => 0]);
        // red has 6 in two games, blue 3 in two: 4 points taken leave red 1 per game, less than blue's 1.5
        $penalised = $tournament->adjustPoints('A', 'red', -4, 'Late.');
        self::assertSame(['blue', 'red'], array_slice(self::ranked($penalised, 'A'), 0, 2));
        // Without a game the points count as they are
        $fresh = self::group(['red', 'blue'])->adjustPoints('A', 'red', -1, 'Late.');
        self::assertSame(['blue', 'red'], self::ranked($fresh, 'A'));

        $total = self::group(['red', 'blue', 'gold'], new RoundRobin(), [new TotalPoints()]);
        $total = self::score($total, self::between($total, 'red', 'blue'), ['red' => 1, 'blue' => 0]);
        $total = $total->adjustPoints('A', 'blue', 4, 'Fair play.');
        self::assertSame(['blue', 'red', 'gold'], self::ranked($total, 'A'));
    }

    public function testPointsCanMakeAndBreakTies() : void {
        $tournament = self::group(['red', 'blue', 'gold']);
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold']);
        $level = $tournament->adjustPoints('A', 'red', -3, 'Late.');
        self::assertSame(['red', 'blue'], self::names($level->table('A')->ties()[0]));
        $ordered = self::reload($level->orderByHand('A', ['blue', 'red'], 'Coin.'));
        self::assertSame(['blue', 'red', 'gold'], self::ranked($ordered, 'A'));

        $apart = $ordered->adjustPoints('A', 'red', 1, 'Fair play.');
        self::assertSame(['red', 'blue', 'gold'], self::ranked($apart, 'A'));
        self::assertCount(1, self::reload($apart)->ordersByHandNotCounting());
    }

    public function testPointsOfWhoHasLeftOrBeenReplaced() : void {
        $tournament = self::group(['red', 'blue', 'gold']);
        $tournament = self::score($tournament, self::between($tournament, 'red', 'blue'), ['red' => 1, 'blue' => 0]);
        $tournament = $tournament->adjustPoints('A', 'red', -2, 'Late.')->adjustPoints('A', 'blue', 1, 'Fair play.');

        $withdrawn = self::reload($tournament->withdraw('red'));
        $row = self::row($withdrawn, 'A', 'red');
        self::assertSame([-2, true], [$row->adjustment, $row->withdrawn]);
        $withdrawn = self::reload($withdrawn->adjustPoints('A', 'red', -1, 'Still.'));
        self::assertSame(-3, self::row($withdrawn, 'A', 'red')->adjustment);

        // The points go with the results
        $taken = self::reload($tournament->replace('red', 'pink'));
        self::assertSame(-2, self::row($taken, 'A', 'pink')->adjustment);
        self::assertSame(1, self::row($taken, 'A', 'pink')->points);
        $zero = self::reload($tournament->replace('red', 'pink', Replacement::StartsAtZero));
        self::assertSame(-2, self::row($zero, 'A', 'red')->adjustment);
        self::assertSame(0, self::row($zero, 'A', 'pink')->adjustment);
    }

    public function testPointsOfAFinishedRoundNeedItReopened() : void {
        $tournament = self::twoRounds();
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();

        foreach ([
            [PointsRefusal::RoundFinished, ['A', 'red', -1, 'Late.'], 'reopenRound()'],
            [PointsRefusal::RoundNotStarted, ['C', 'x', -1, 'Late.'], 'being played'],
            [PointsRefusal::NotInGroup, ['B', 'red', -1, 'Late.'], "'red'"],
            [PointsRefusal::InvalidPoints, ['B', 'gray', 0, 'Late.'], '0'],
            [PointsRefusal::InvalidReason, ['B', 'gray', 1, ' '], 'reason'],
        ] as [$refused, $arguments, $hint]) {
            $refusal = self::refusal(
                InvalidPointsAdjustmentException::class,
                static fn () => $tournament->adjustPoints(...$arguments),
            );
            self::assertSame($refused, $refusal->refusal);
            self::assertStringContainsString($hint, $refusal->getMessage());
        }
    }

    public function testReopeningDropsPointsOfLaterRoundsOnlyWhenAsked() : void {
        $tournament = self::twoRounds();
        $tournament = $tournament->adjustPoints('A', 'red', 1, 'Fair play.');
        $tournament = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();
        $tournament = self::reload($tournament->adjustPoints('B', 'gray', -1, 'Late.'));

        $refusal = self::refusal(CannotReopenRoundException::class, static fn () => $tournament->reopenRound());
        self::assertCount(1, $refusal->adjustments);
        self::assertSame('gray', $refusal->adjustments[0]->entrant->id());

        $reopened = self::reload($tournament->reopenRound(dropChanges: true));
        // Those of the reopened round stay
        self::assertCount(1, $reopened->changes());
        self::assertSame(1, self::row($reopened, 'A', 'red')->adjustment);
    }

    public function testALateEntrantWithPointsIsRemovedAfterThemAndACorrectionSaysWhatItDrops() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', [Best::rank(1, $a), 'x'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $late = self::reload($tournament->addLateEntrant('A', 'late')->adjustPoints('A', 'late', 2, 'Came far.'));
        $refusal = self::refusal(InvalidLineupChangeException::class, static fn () => $late->removeLateEntrant('A', 'late'));
        self::assertStringContainsString('removeAdjustment()', $refusal->getMessage());

        $finished = self::win($tournament, 'A', ['red', 'blue', 'gold'])->finishRound();
        $finished = self::reload($finished->adjustPoints('B', 'red', 2, 'Fair play.'));
        $correction = $finished->correction(self::between($finished, 'red', 'blue'), self::outcome(['blue' => 1, 'red' => 0]));

        self::assertSame(['red'], array_map(static fn (PointsAdjustment $one) : int|string => $one->entrant->id(), $correction->adjustments));
        self::assertTrue($correction->needsChoice());
        $moved = self::reload($finished->correct($correction, LaterRounds::MoveEntrants));
        // The points are gone with the spot, only the correction is left
        self::assertContainsOnlyInstancesOf(CorrectedResult::class, $moved->changes());
        self::assertSame(['blue', 'x'], self::members($moved, 'B'));
    }

    /**
     * @param Closure(array<mixed>):array<mixed> $damage
     */
    #[DataProvider('damaged')]
    public function testRefusesADamagedState(Closure $damage, string $path, string $message) : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['x', 'y'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)), 1);
        $tournament = $tournament->changePlan($tournament->plan->withRounds(new Round($a)));
        $state = $damage($tournament->adjustPoints('A', 'red', 1, 'Fair play.')->toState());

        $refusal = self::refusal(InvalidStateException::class, static fn () => Tournament::fromState($state));

        self::assertStringStartsWith("{$path}: ", $refusal->getMessage());
        self::assertStringContainsString($message, $refusal->getMessage());
    }

    /**
     * @return iterable<string,array{Closure(array<mixed>):array<mixed>,string,string}>
     */
    public static function damaged() : iterable {
        $set = static fn (string $list, int $place, string $key, mixed $value) : Closure => static function (array $state) use ($list, $place, $key, $value) : array {
            $entries = $state[$list];
            self::assertIsArray($entries);
            $entry = $entries[$place];
            self::assertIsArray($entry);
            $state[$list] = array_replace($entries, [$place => [...$entry, $key => $value]]);

            return $state;
        };

        yield 'points of an entrant the group does not have' => [$set('changes', 1, 'entrant', 'x'), 'changes.1.entrant', 'no entrant'];

        yield 'points of an unknown group' => [$set('changes', 1, 'group', 'B'), 'changes.1.group', 'no group'];

        yield 'no points' => [$set('changes', 1, 'addedPoints', 0), 'changes.1.addedPoints', 'not 0'];

        yield 'no reason' => [$set('changes', 1, 'reason', ''), 'changes.1.reason', 'reason'];

        yield 'a finished round that is none' => [$set('changes', 0, 'finishedBefore', [0]), 'changes.0.finishedBefore.0', 'finished round'];

        yield 'a removed group that the plan has' => [$set('gameNumbers', 0, 'group', 'A'), 'gameNumbers.0.groupRemoved', 'has the group'];

        yield 'a removed group without games' => [$set('gameNumbers', 0, 'last', 0), 'gameNumbers.0.last', 'not 0'];
    }

    #[DataProvider('seeds')]
    public function testChangedPlansBetweenOtherChangesStayPlayable(int $seed) : void {
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', "plan {$seed}", binary: true)));
        $next = 100;
        $tournament = self::reload(Tournament::start(self::randomPlan($random, $next), $seed));
        $removed = [];

        for ($step = 0; $step < 30 && !$tournament->isOver(); ++$step) {
            try {
                if ($random->getInt(0, 2) > 0) {
                    $changed = $tournament->changePlan(
                        self::randomPlanOf($tournament, $random, $next),
                        dropChanges: 0 === $random->getInt(0, 1),
                    );
                    // What had started is as it was; with categories in parallel more can have started
                    $started = self::started($tournament);
                    self::assertSame($started, array_intersect_key(self::started($changed), $started), "Seed {$seed}, step {$step}.");
                    $removed += array_flip(array_diff(self::ids($tournament->games()), self::ids($changed->games())));
                    $tournament = $changed;
                } else {
                    $tournament = self::randomChange($tournament, $random, $next);
                }
            } catch (TournamentException) {
                continue;
            }
            $tournament = self::reload($tournament);
            // Ids of games that a change of the plan removed don't come back
            self::assertSame([], array_intersect_key($removed, array_flip(self::ids($tournament->games()))), "Seed {$seed}, step {$step}.");
        }

        self::assertTrue(self::reload(self::playOut($tournament))->isOver(), "Seed {$seed}.");
    }

    /**
     * @return iterable<int,array{int}>
     */
    public static function seeds() : iterable {
        for ($seed = 1; $seed <= 60; ++$seed) {
            yield $seed => [$seed];
        }
    }

    /**
     * @return array<string,mixed> the games of the rounds that are being played or finished, by id
     */
    private static function started(Tournament $tournament) : array {
        $finished = $tournament->toState()['finishedRounds'];
        self::assertIsArray($finished);
        $groups = [];
        foreach ($tournament->plan->categories ?: [null] as $category) {
            $count = count(array_filter($finished, static fn (mixed $round) : bool => is_array($round) && ($round['category'] ?? null) === $category?->id));
            $count += null === $tournament->currentRound($category) ? 0 : 1;
            foreach (array_slice($category->rounds ?? $tournament->plan->rounds, 0, $count) as $round) {
                foreach ($round->groups as $group) {
                    $groups[$group->id] = true;
                }
            }
        }
        $games = [];
        foreach ($tournament->games() as $game) {
            if (isset($groups[$game->group])) {
                $games[$game->id] = [
                    self::names($game->entrants),
                    $game->cancelReason,
                    array_map(
                        static fn (SingleResult $one) : array => [$one->entrant->id(), $one->score, $one->position],
                        $tournament->result($game)->results ?? [],
                    ),
                ];
            }
        }
        ksort($games);

        return $games;
    }

    private static function randomPlan(Randomizer $random, int &$next) : Plan {
        $entrants = static function (int $count) use (&$next) : array {
            return array_map(static function () use (&$next) : int { return $next++; }, range(1, $count));
        };
        $y = new Group('Y', $entrants($random->getInt(3, 5)), new RoundRobin());
        $o = new Group('O', $entrants($random->getInt(3, 4)), new RoundRobin());
        $w = new Group('W', [new Best(2, $y), new Best(1, $o)], new RoundRobin());
        $f = new Group('F', [Best::rank(1, $w), Best::rank(2, $w)], new RoundRobin());
        if (0 === $random->getInt(0, 1)) {
            return new Plan(new Round($y, $o), new Round($w), new Round($f));
        }
        $plan = new Plan(new Category('old', new Round($o)), new Category('young', new Round($y), new Round($w), new Round($f)));

        return 0 === $random->getInt(0, 1) ? $plan : $plan->withParallelCategories();
    }

    /**
     * The plan of the tournament with one thing changed that often only touches what hasn't started.
     */
    private static function randomPlanOf(Tournament $tournament, Randomizer $random, int &$next) : Plan {
        $plan = $tournament->plan;
        $rounds = [] === $plan->categories ? $plan->rounds : array_merge(...array_column($plan->categories, 'rounds'));
        $group = $rounds[$random->getInt(0, count($rounds) - 1)]->groups;
        $group = $group[$random->getInt(0, count($group) - 1)];
        $entries = $group->entrants;
        $source = $rounds[0]->groups[0];
        $other = match ($random->getInt(0, 9)) {
            0       => new Group($group->id, [...$entries, $next++], $group->pairing),
            1       => new Group($group->id, array_slice($entries, count($entries) > 2 ? 1 : 0), $group->pairing),
            2       => new Group($group->id, $entries, new RoundRobin($random->getInt(1, 2))),
            3       => new Group($group->id, $entries, new GamesPerEntrant(2)),
            // The rest can't give anybody a second place
            4       => new Group($group->id, [new Rest($source), $next++, $next++], $group->pairing),
            5       => new Group($group->id, [$next++, $next++, $next++], $group->pairing),
            default => null,
        };
        if (null !== $other) {
            return $plan->withGroup($other);
        }
        if (0 === $random->getInt(0, 5)) {
            return $plan->withGameOrder(0 === $random->getInt(0, 1) ? new GroupAfterGroup() : new TakingTurns());
        }
        if ([] !== $plan->categories && 0 === $random->getInt(0, 5)) {
            return $plan->parallelCategories
                ? new Plan(...$plan->categories)->withGameOrder($plan->gameOrder)->withRankingRules(...$plan->rankingRules)
                : $plan->withParallelCategories();
        }
        if ([] === $plan->categories) {
            return $plan->withRounds(...self::changedRounds($plan->rounds, $random, $next));
        }
        $categories = $plan->categories;
        $at = $random->getInt(0, count($categories) - 1);
        $categories[$at] = new Category($categories[$at]->id, ...self::changedRounds($categories[$at]->rounds, $random, $next));

        return $plan->withRounds(...$categories);
    }

    /**
     * Rounds and groups come and go at the end of the plan or of a category.
     *
     * @param list<Round> $rounds
     *
     * @return list<Round>
     */
    private static function changedRounds(array $rounds, Randomizer $random, int &$next) : array {
        $last = $rounds[count($rounds) - 1];
        if (0 === $random->getInt(0, 2) && count($rounds) > 1) {
            return array_slice($rounds, 0, -1);
        }
        // Alone in its round, a rule can't give anybody a second place in it
        if (0 === $random->getInt(0, 1)) {
            return [...$rounds, new Round(new Group('N' . $next++, [new Best(2, $last->groups[0])], new RoundRobin()))];
        }
        $pairing = 0 === $random->getInt(0, 1) ? new RoundRobin() : new GamesPerEntrant(2);
        $fixed = new Group('N' . $next++, [$next++, $next++, $next++], $pairing);

        return [...array_slice($rounds, 0, -1), new Round(...[...$last->groups, $fixed])];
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
        $rows = $tournament->table($group)->rows;
        $entrant = [] === $rows ? 'nobody' : $rows[$random->getInt(0, count($rows) - 1)]->entrant->id();
        $open = $tournament->playableGames($category);
        $game = [] === $open ? null : $open[$random->getInt(0, count($open) - 1)];
        $any = $tournament->openGames();

        $played = $tournament->playedGames();
        $changes = $tournament->changes();

        return match ($random->getInt(0, 14)) {
            0       => $tournament->withdraw($entrant, Withdrawal::cases()[$random->getInt(0, 2)]),
            1       => $tournament->replace($entrant, $next++, Replacement::cases()[$random->getInt(0, 1)]),
            2       => $tournament->addLateEntrant($group, $next++),
            3       => $tournament->adjustPoints($group, $entrant, $random->getInt(-3, 3), 'Referee.'),
            4       => [] === $any ? $tournament : $tournament->moveGame($any[$random->getInt(0, count($any) - 1)], $random->getInt(0, 1) ? null : $any[0]),
            5       => $tournament->reopenRound($category, dropChanges: true),
            6, 7    => $tournament->finishRound($category, 'Time.'),
            8       => $tournament->restoreEntrant($entrant),
            9       => $tournament->removeLateEntrant($group, $next - $random->getInt(1, 3)),
            10      => [] === $changes || !$changes[count($changes) - 1] instanceof PointsAdjustment
                ? $tournament
                : $tournament->removeAdjustment($changes[count($changes) - 1]),
            11      => self::corrected($tournament, $played[$random->getInt(0, max(0, count($played) - 1))] ?? null, $random),
            default => null === $game ? $tournament->finishRound($category) : self::recordRandom($tournament, $game, $random),
        };
    }

    private static function corrected(Tournament $tournament, ?Game $game, Randomizer $random) : Tournament {
        if (null === $game) {
            return $tournament;
        }
        $results = [];
        foreach ($tournament->result($game)->results ?? [] as $one) {
            $results[] = new SingleResult($one->entrant, score: $random->getInt(0, 3));
        }

        return $tournament->correct(
            $tournament->correction($game, new Result(...$results)),
            0 === $random->getInt(0, 2) ? LaterRounds::Keep : LaterRounds::MoveEntrants,
        );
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

    /**
     * Plays and finishes everything, ordering by hand whoever is level.
     */
    private static function playOut(Tournament $tournament) : Tournament {
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'end', binary: true)));
        for ($step = 0; !$tournament->isOver(); ++$step) {
            self::assertLessThan(80, $step, 'A round is blocked.');
            $categories = array_column($tournament->plan->categories, 'id') ?: [null];
            $category = array_find($categories, static fn (int|string|null $one) : bool => null !== $tournament->currentRound($one));
            foreach ($tournament->playableGames($category) as $game) {
                $tournament = self::recordRandom($tournament, $game, $random);
            }

            try {
                $tournament = $tournament->finishRound($category);
            } catch (CannotFinishRoundException $e) {
                self::assertNotNull($e->tie, $e->getMessage());
                $tournament = $tournament->orderByHand($e->tie->group, $e->tie->entrants, 'Drawn.');
            }
        }

        return $tournament;
    }

    private static function twoRounds() : Tournament {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());

        return Tournament::start(
            new Plan(
                new Round($a),
                new Round(new Group('B', ['gray', 'pink'], new RoundRobin())),
                new Round(new Group('C', ['x', 'y'], new RoundRobin())),
            ),
            1,
        );
    }

    /**
     * @param list<string>           $entrants
     * @param null|list<RankingRule> $rules
     */
    private static function group(array $entrants, ?RoundRobin $pairing = null, ?array $rules = null) : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', $entrants, $pairing ?? new RoundRobin(), rankingRules: $rules ?? [new PointsPerGame()]))), 1);
    }

    /**
     * Records every open game of the group: whoever comes first in the list wins.
     *
     * @param list<string> $strongest
     */
    private static function win(Tournament $tournament, string $group, array $strongest) : Tournament {
        foreach ($tournament->openGames($group) as $game) {
            $names = self::names($game->entrants);
            $scores = [];
            foreach ($names as $name) {
                $scores[$name] = count($strongest) - (int) array_search($name, $strongest, true);
            }
            $tournament = self::score($tournament, $game->id, $scores);
        }

        return $tournament;
    }

    /**
     * @param array<int> $scores
     */
    private static function outcome(array $scores) : Result {
        $singles = [];
        foreach ($scores as $id => $score) {
            $singles[] = new SingleResult((string) $id, score: $score);
        }

        return new Result(...$singles);
    }

    /**
     * @param array<int> $scores
     */
    private static function score(Tournament $tournament, string $game, array $scores) : Tournament {
        return $tournament->record($game, self::outcome($scores));
    }

    private static function between(Tournament $tournament, string $first, string $second) : string {
        $game = array_find(
            $tournament->games(),
            static fn (Game $game) : bool => in_array($first, self::names($game->entrants), true)
                && in_array($second, self::names($game->entrants), true),
        );
        self::assertNotNull($game);

        return $game->id;
    }

    private static function game(Tournament $tournament, string $id) : Game {
        $game = array_find($tournament->games(), static fn (Game $game) : bool => $game->id === $id);
        self::assertNotNull($game);

        return $game;
    }

    /**
     * @return array<string,string> the id of the game of every pair of entrants of the group
     */
    private static function pairs(Tournament $tournament, string $group) : array {
        $pairs = [];
        foreach ($tournament->games($group) as $game) {
            $names = self::names($game->entrants);
            sort($names);
            $pairs[implode(' ', $names)] = $game->id;
        }

        return $pairs;
    }

    /**
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_column($games, 'id');
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids) : array {
        natsort($ids);

        return array_values($ids);
    }

    /**
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return list<int|string>
     */
    private static function names(array $entrants) : array {
        return array_values(array_map(static fn (object $one) : int|string => $one instanceof Entrant ? $one->id() : 'open', $entrants));
    }

    /**
     * @return list<int|string> the groups with a game that can be played, once each
     */
    private static function playableGroups(Tournament $tournament) : array {
        return array_values(array_unique(array_column($tournament->playableGames(), 'group')));
    }

    /**
     * @return list<int|string> the entrants of the group in the order of their spots
     */
    private static function members(Tournament $tournament, string $group) : array {
        $bySpot = [];
        foreach ($tournament->games($group) as $game) {
            foreach ($game->spots as $seat => $spot) {
                $bySpot[$spot] = self::names([$game->entrants[$seat]])[0];
            }
        }
        ksort($bySpot);

        return array_values($bySpot);
    }

    /**
     * @return list<int|string>
     */
    private static function ranked(Tournament $tournament, string $group) : array {
        return array_map(static fn ($row) : int|string => $row->entrant->id(), $tournament->table($group)->rows);
    }

    private static function row(Tournament $tournament, string $group, string $id) : TableRow {
        $row = array_find($tournament->table($group)->rows, static fn ($row) : bool => $row->entrant->id() === $id);
        self::assertNotNull($row);

        return $row;
    }

    /**
     * @return list<mixed> everything the tournament says about its games and its table over all groups
     */
    private static function shown(Tournament $tournament) : array {
        return [
            array_map(
                static fn (Game $game) : array => [
                    $game->id,
                    $game->group,
                    self::names($game->entrants),
                    $game->spots,
                    $game->cancelReason,
                    $game->absence,
                    self::names($game->withdrawn),
                    array_map(
                        static fn (SingleResult $one) : array => [$one->entrant->id(), $one->score, $one->position],
                        $tournament->result($game)->results ?? [],
                    ),
                ],
                $tournament->games(),
            ),
            array_map(
                static fn ($row) : array => [$row->entrant->id(), $row->rank, $row->games, $row->points, $row->adjustment],
                $tournament->tableOver()->rows,
            ),
        ];
    }

    /**
     * @param array<Entrant> $entrants the application's objects
     */
    private static function reload(Tournament $tournament, array $entrants = []) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
            entrants: array_values($entrants),
        );
        self::assertSame($state, $loaded->toState());
        self::assertSame(self::shown($tournament), self::shown($loaded));

        return $loaded;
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
        self::fail("Nothing was refused, expected {$class}.");
    }
}
