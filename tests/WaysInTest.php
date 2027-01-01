<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Category;
use TournamentGenerator\Exception\InvalidPlanChangeException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;

/**
 * Getting one game or group by its id, changing one setting of a group and running categories one after another again.
 *
 * @internal
 */
#[CoversNothing]
final class WaysInTest extends TestCase
{
    public function testAGroupOfThePlanIsFoundByItsIdAlsoAfterLoading() : void {
        $a = new Group(7, ['ann', 'bob'], new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), 'cid'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($final));
        $tournament = self::reload(Tournament::start($plan, seed: 1));

        self::assertSame($final, $plan->group('final'));
        self::assertSame($a, $plan->group($a));
        self::assertSame(7, $plan->group('7')->id);
        self::assertSame('final', $tournament->plan->group('final')->id);

        // A rule that takes from the group found in a loaded plan works like one that takes from the group itself
        $second = new Group('second', [new Best(2, from: $tournament->plan->group(7))], new RoundRobin());
        $changed = $tournament->changePlan($tournament->plan->withRounds(...[...$tournament->plan->rounds, new Round($second)]));
        self::assertCount(1, $changed->games('second'));
    }

    public function testThereIsNoGroupForAnUnknownIdOrACategory() : void {
        $plan = new Plan(new Category('juniors', new Round(new Group('J', ['ann', 'bob'], new RoundRobin()))));

        foreach (['K' => "The plan has no group 'K'.", 'juniors' => "'juniors' is a category, not a group."] as $id => $message) {
            try {
                $plan->group($id);
                self::fail("There is a group {$id}.");
            } catch (UnknownGroupException $e) {
                self::assertSame($message, $e->getMessage());
                self::assertSame($id, $e->id);
            }
        }
    }

    public function testAGameIsFoundByItsIdAsItIsNow() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $final = new Group('F', [new Best(1, from: $a), 'dan'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($final)), seed: 1);

        self::assertFalse($tournament->game('F-1')->allEntrantsKnown());
        self::assertEquals($tournament->games('A')[0], $tournament->game($tournament->games('A')[0]->id));

        $later = $tournament->cancelGame('A-1', 'Rain.');
        // The game of the tournament asked, not the one given
        self::assertSame('Rain.', $later->game($tournament->game('A-1'))->cancelReason);
        self::assertNull($tournament->game('A-1')->cancelReason);
    }

    public function testADeletedAndAnUnknownGameAreRefused() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['ann', 'bob', 'cid'], new RoundRobin()))), seed: 1);
        $gone = $tournament->playableGames()[0];
        $without = $tournament->withdraw($gone->entrants[0]->id(), Withdrawal::AllGamesDeleted);

        foreach (['A-9' => $tournament, $gone->id => $without] as $id => $asked) {
            try {
                $asked->game($id);
                self::fail("There is a game {$id}.");
            } catch (UnknownGameException $e) {
                self::assertSame($id, $e->id);
            }
        }
    }

    public function testWithChangesWhatIsNamedAndKeepsTheRest() : void {
        $points = new Points(win: 2, draw: 1);
        $group = new Group('A', ['ann', 'bob'], new RoundRobin(), $points, lowestScoreWins: true, rankingRules: [new TotalScore()]);

        $longer = $group->with(pairing: new RoundRobin(2));
        self::assertSame(['A', $points, true, $group->rankingRules], [$longer->id, $longer->points, $longer->lowestScoreWins, $longer->rankingRules]);
        self::assertCount(2, Tournament::start(new Plan(new Round($longer)), seed: 1)->games());

        $more = $group->with(entrants: ['ann', 'bob', 'cid'], lowestScoreWins: false);
        self::assertSame([false, $points, $group->pairing], [$more->lowestScoreWins, $more->points, $more->pairing]);
        self::assertCount(3, Tournament::start(new Plan(new Round($more)), seed: 1)->games());

        self::assertNull($group->with(rankingRules: [])->rankingRules);
        self::assertSame(3, $group->with(points: new Points())->points->win);
        // The group itself stays
        self::assertSame([true, 2], [$group->lowestScoreWins, $group->points->win]);
    }

    public function testCategoriesCanRunOneAfterAnotherAgainOnceOnlyOneOfThemIsLeft() : void {
        $first = new Category('first', new Round(new Group('A', ['ann', 'bob'], new RoundRobin())));
        $second = new Category('second', new Round(new Group('B', ['cid', 'dan'], new RoundRobin())));
        $tournament = Tournament::start(new Plan($first, $second)->withParallelCategories(), seed: 1);
        self::assertTrue($tournament->plan->parallelCategories);
        self::assertFalse($tournament->plan->withoutParallelCategories()->parallelCategories);

        // Both have started, and in turn only the first one would have
        try {
            $changed = $tournament->changePlan($tournament->plan->withoutParallelCategories());
            self::fail('A started round would not be started anymore.');
        } catch (InvalidPlanChangeException) {
        }

        $game = $tournament->playableGames($first->id)[0];
        [$home, $away] = $game->entrants;
        $tournament = $tournament->record($game, new Result(new SingleResult($home, score: 1), new SingleResult($away, score: 0)))
            ->finishRound('first')
        ;
        $inTurn = self::reload($tournament->changePlan($tournament->plan->withoutParallelCategories()));

        self::assertFalse($inTurn->plan->parallelCategories);
        // Only one category is being played, so it needs no name
        self::assertSame('B', $inTurn->currentRound()?->groups[0]->id);
    }

    private static function reload(Tournament $tournament) : Tournament {
        return Tournament::fromState(json_decode(json_encode($tournament->toState(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }
}
