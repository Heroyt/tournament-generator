<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\AddedGame;
use TournamentGenerator\CancelledGame;
use TournamentGenerator\Category;
use TournamentGenerator\Change;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\MovedGame;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\ProgressionSpot;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SimpleEntrant;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;
use TournamentGenerator\WithdrawnEntrant;

/**
 * Reading back what was decided: the changes by hand, the finished rounds, the current rounds and the orders by hand.
 *
 * @internal
 */
#[CoversNothing]
final class ReadBackTest extends TestCase
{
    public function testEveryKindOfChangeIsListedInTheOrderOfTimeAndSurvivesSaving() : void {
        $tournament = self::dayWithEveryChange();

        $expected = [
            'deciding game A-7 of red, blue, removed as it was not needed',
            'added game A-8 of red, blue',
            'cancelled game A-6 (Pitch flooded.) by hand',
            'moved game A-2 before A-1',
            'points -1 to blue in A (Late arrival.)',
            'late entrant nova in B',
            'gold withdrew, games lost',
            'onyx replaced jade, takenOver',
            'plan changed, added G',
            'order kiwi, nova, lime in B (Drawn at the desk.), does not count',
            'cancelled game A-3 (Out of time.) by finishing',
            'corrected B-1: draw before, lime won after, later rounds move',
        ];
        self::assertSame($expected, self::log($tournament));
        self::assertSame($expected, self::log(self::reload($tournament)));
    }

    public function testAnUndoneChangeIsNotListed() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], new RoundRobin()))), 1)
            ->cancelGame('A-1', 'Rain.')
            ->adjustPoints('A', 'red', 1, 'Fair play.')
            ->withdraw('gold')
        ;

        $undone = $tournament->restoreGame('A-1')->restoreEntrant('gold');
        $undone = $undone->removeAdjustment($undone->changes()[0] instanceof PointsAdjustment ? $undone->changes()[0] : self::fail());

        self::assertSame([], $undone->changes());
    }

    public function testADecidingGameStaysListedAfterFinishingRemovedIt() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin()))), 1)
            ->addDecidingGame('A', ['red', 'blue'])
        ;
        $finished = self::reload(self::win($tournament, ['red', 'blue'], ['A-1'])->finishRound());

        $change = $finished->changes()[0];
        self::assertInstanceOf(AddedDecidingGame::class, $change);
        self::assertTrue($change->removed);
        self::assertSame('A-2', $change->game->id);
        self::assertNotContains('A-2', array_column($finished->games(), 'id'));

        $reopened = $finished->reopenRound()->changes()[0];
        self::assertInstanceOf(AddedDecidingGame::class, $reopened);
        self::assertFalse($reopened->removed);
    }

    public function testACorrectionSaysWhyAResultWasTakenBackAndWhatTheGameHad() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin()))), 1);
        $finished = $tournament->record('A-1', self::outcome(['red' => 2, 'blue' => 1]))->finishRound();

        $taken = self::reload($finished->correct($finished->correction('A-1', null, 'Nobody came.')));

        [$cancelled, $corrected] = $taken->changes();
        self::assertInstanceOf(CancelledGame::class, $cancelled);
        self::assertSame('Nobody came.', $cancelled->reason);
        self::assertFalse($cancelled->byFinishing);
        self::assertInstanceOf(CorrectedResult::class, $corrected);
        self::assertSame('Nobody came.', $corrected->reason);
        self::assertNull($corrected->after);
        self::assertNull($corrected->laterRounds);
        self::assertNotNull($corrected->before);
        self::assertSame([2, 1], [$corrected->before->score('red'), $corrected->before->score('blue')]);

        // Played after all: the cancellation is undone, both corrections stay
        $played = self::reload($taken->correct($taken->correction('A-1', self::outcome(['red' => 0, 'blue' => 4]))));

        $changes = $played->changes();
        self::assertCount(2, $changes);
        self::assertContainsOnlyInstancesOf(CorrectedResult::class, $changes);
        self::assertInstanceOf(CorrectedResult::class, $changes[1]);
        self::assertNull($changes[1]->before);
        self::assertSame(4, $changes[1]->after?->score('blue'));
    }

    public function testTheChosenLaterRoundsOfACorrectionAreListed() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $final = new Group('F', [Best::rank(1, $a), 'x'], new RoundRobin());
        $finished = Tournament::start(new Plan(new Round($a), new Round($final)), 1)
            ->record('A-1', self::outcome(['red' => 2, 'blue' => 1]))
            ->finishRound()
        ;
        $correction = $finished->correction('A-1', self::outcome(['red' => 1, 'blue' => 2]));

        $kept = self::reload($finished->correct($correction, LaterRounds::Keep))->changes()[0];

        self::assertInstanceOf(CorrectedResult::class, $kept);
        self::assertSame(LaterRounds::Keep, $kept->laterRounds);
    }

    public function testACorrectionOfAnUndoneRoundGoesWithTheEntrantItNames() : void {
        $tournament = Tournament::start(new Plan(
            new Round(new Group('A', ['red', 'blue'], new RoundRobin())),
            new Round(new Group('G', ['x', 'z'], new RoundRobin())),
        ), 1);
        $tournament = $tournament->record('A-1', self::outcome(['red' => 1, 'blue' => 0]))->finishRound();
        $tournament = $tournament->record('G-1', self::outcome(['x' => 1, 'z' => 0]))->finishRound();
        $tournament = $tournament->correct($tournament->correction('G-1', self::outcome(['x' => 0, 'z' => 1])));
        $tournament = $tournament->reopenRound()->removeResult('G-1')->reopenRound();
        self::assertCount(1, $tournament->changes());

        $changed = self::reload($tournament->changePlan($tournament->plan->withGroup(new Group('G', ['y', 'z'], new RoundRobin()))));

        self::assertContainsOnlyInstancesOf(PlanChange::class, $changed->changes());
    }

    public function testRefusesAForgedCorrection() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin()))), 1)
            ->record('A-1', self::outcome(['red' => 2, 'blue' => 1]))
            ->finishRound()
        ;
        $state = $tournament->correct($tournament->correction('A-1', self::outcome(['red' => 1, 'blue' => 2])))->toState();
        $forged = str_replace('"before":{"entrants":["red"', '"before":{"entrants":["nobody"', json_encode($state, JSON_THROW_ON_ERROR));

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage("changes.0.before.entrants.0: the tournament has no entrant 'nobody'.");
        Tournament::fromState(json_decode($forged, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrdersByHandSayWhetherTheyCount() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], new RoundRobin()))), 1)
            ->orderByHand('A', ['gold', 'red', 'blue'], 'Drawn at the desk.')
        ;

        [$order] = self::reload($tournament)->ordersByHand();
        self::assertSame('A', $order->group);
        self::assertSame(['A'], $order->groups);
        self::assertSame(['gold', 'red', 'blue'], self::ids($order->entrants));
        self::assertSame('Drawn at the desk.', $order->reason);
        self::assertTrue($order->counts);
        self::assertSame([], $tournament->ordersByHandNotCounting());

        $played = self::reload(self::win($tournament, ['red', 'blue', 'gold'], ['A-1', 'A-2', 'A-3']));

        self::assertFalse($played->ordersByHand()[0]->counts);
        self::assertSame(['Drawn at the desk.'], array_column($played->ordersByHandNotCounting(), 'reason'));
        $listed = $played->changes()[0];
        self::assertInstanceOf(OrderByHand::class, $listed);
        self::assertFalse($listed->counts);
    }

    public function testAnOrderOfWhichOneIsLeftStaysListedAndDoesNotCount() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], new RoundRobin()))), 1)
            ->orderByHand('A', ['gold', 'red', 'blue'], 'Drawn.')
        ;
        $two = $tournament->withdraw('red', Withdrawal::OpenGamesUnplayed);

        self::assertSame(['gold', 'blue'], self::ids($two->ordersByHand()[0]->entrants));
        self::assertTrue($two->ordersByHand()[0]->counts);

        $one = self::reload($two->withdraw('blue', Withdrawal::OpenGamesUnplayed));

        self::assertSame(['gold', 'red', 'blue'], self::ids($one->ordersByHand()[0]->entrants));
        self::assertFalse($one->ordersByHand()[0]->counts);
        self::assertCount(1, $one->ordersByHandNotCounting());
    }

    public function testAnOrderAcrossGroupsSaysWhichGroupsItsEntrantsAreOf() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['kiwi', 'lime'], new RoundRobin());
        $final = new Group('F', [new BestAcross(1, 1, [$a, $b]), 'x'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($final)), 1);
        $tournament = self::win($tournament, ['red', 'blue'], ['A-1']);
        $tournament = self::win($tournament, ['kiwi', 'lime'], ['B-1'])->orderByHand(null, ['kiwi', 'red'], 'Coin.');

        [$order] = self::reload($tournament)->ordersByHand();

        self::assertNull($order->group);
        self::assertSame(['B', 'A'], $order->groups);
        self::assertTrue($order->counts);
        $finished = self::reload($tournament->finishRound());
        self::assertSame(['B', 'A'], $finished->ordersByHand()[0]->groups);
        self::assertSame(['F', 0, 'kiwi', 'B', 1], self::spots($finished->finishedRounds()[0])[0]);
    }

    public function testAFinishedRoundSaysWhoMovedFromWhereToWhereAndWhichSpotsStayEmpty() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['kiwi', 'lime', 'mint'], new RoundRobin());
        $first = new Group('F', ['x', Best::ranks(1, 2, from: $a)], new RoundRobin());
        $others = new Group('G', [new Rest($b)], new RoundRobin());
        $second = new Group('H', [Best::rank(1, from: $b), 'y'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($first, $others, $second)), 1)
            ->withdraw('blue')
        ;
        $tournament = self::win($tournament, ['kiwi', 'lime', 'mint'], array_column($tournament->openGames('B'), 'id'));

        self::assertSame([], $tournament->finishedRounds());
        $finished = self::reload($tournament->finishRound());

        [$round] = $finished->finishedRounds();
        self::assertNull($round->category);
        self::assertSame(1, $round->number);
        self::assertSame($finished->plan->rounds[0], $round->round);
        self::assertSame(
            [
                ['F', 1, 'red', 'A', 1],
                // Nobody is left for the second rank of A
                ['F', 2, null, 'A', 2],
                ['G', 0, 'lime', 'B', 2],
                ['G', 1, 'mint', 'B', 3],
                ['H', 0, 'kiwi', 'B', 1],
            ],
            self::spots($round),
        );
        self::assertInstanceOf(Best::class, $round->spots[0]->rule);
        self::assertInstanceOf(Rest::class, $round->spots[2]->rule);
        self::assertSame([], $round->ties);
    }

    public function testAFinishedRoundSaysWhichTiesTheSeedingSettled() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $final = new Group('F', [Best::ranks(1, 2, from: $a)], new RoundRobin());
        $finished = self::reload(
            Tournament::start(new Plan(new Round($a), new Round($final)), 1)
                ->record('A-1', self::outcome(['red' => 1, 'blue' => 1]))
                ->finishRound()
        );

        [$round] = $finished->finishedRounds();

        self::assertCount(1, $round->ties);
        self::assertSame('A', $round->ties[0]->group);
        self::assertSame(['red', 'blue'], self::ids($round->ties[0]->entrants));
        self::assertSame([['F', 0, 'red', 'A', 1], ['F', 1, 'blue', 'A', 1]], self::spots($round));
    }

    public function testEveryCategoryHasItsCurrentRoundAndItsFinishedOnes() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['kiwi', 'lime'], new RoundRobin());
        $plan = new Plan(
            new Category('young', new Round($a), new Round(new Group('A2', [Best::rank(1, $a), 'x'], new RoundRobin()))),
            new Category('old', new Round($b), new Round(new Group('B2', [Best::rank(1, $b), 'y'], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, 1);

        self::assertSame(1, $tournament->currentRoundNumber('young'));
        self::assertSame(1, $tournament->currentRoundNumber('old'));

        $tournament = self::win($tournament, ['red', 'blue'], ['A-1'])->finishRound('young');
        $tournament = self::reload($tournament);

        self::assertSame(2, $tournament->currentRoundNumber('young'));
        self::assertSame(1, $tournament->currentRoundNumber('old'));
        self::assertSame([['young', 1]], array_map(static fn (FinishedRound $round) : array => [$round->category, $round->number], $tournament->finishedRounds()));
        self::assertSame([], $tournament->finishedRounds('old'));

        $tournament = self::win($tournament, ['kiwi', 'lime'], ['B-1'])->finishRound('old');
        $tournament = self::win($tournament, ['red', 'x'], ['A2-1'])->finishRound('young');

        self::assertNull($tournament->currentRoundNumber('young'));
        self::assertSame(2, $tournament->currentRoundNumber('old'));
        self::assertSame(2, $tournament->currentRoundNumber());
        self::assertSame([1, 2], array_column($tournament->finishedRounds('young'), 'number'));
        self::assertSame(['young', 'old', 'young'], array_column($tournament->finishedRounds(), 'category'));

        $this->expectException(UnknownCategoryException::class);
        $tournament->finishedRounds('middle');
    }

    /**
     * A day on which the organiser does one thing of every kind.
     *
     * @return Tournament<SimpleEntrant>
     */
    private static function dayWithEveryChange() : Tournament {
        $a = new Group('A', ['red', 'blue', 'gold', 'jade'], new RoundRobin());
        $b = new Group('B', ['kiwi', 'lime'], new RoundRobin());
        $final = new Group('F', [Best::rank(1, $a), Best::rank(1, $b)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($final)), 1)
            ->addDecidingGame('A', ['red', 'blue'])
            ->addGame('A', ['red', 'blue'])
            ->cancelGame('A-6', 'Pitch flooded.')
        ;
        $tournament = $tournament
            ->moveGame('A-2', 'A-1')
            ->adjustPoints('A', 'blue', -1, 'Late arrival.')
            ->addLateEntrant('B', 'nova')
            ->withdraw('gold')
            ->replace('jade', 'onyx', Replacement::TakesOverResults)
            ->changePlan(new Plan(
                new Round($a, $b),
                new Round($final),
                new Round(new Group('G', ['u', 'v'], new RoundRobin())),
            ))
        ;
        foreach ($tournament->openGames('B') as $game) {
            $tournament = $tournament->record($game->id, self::draw($game->entrants));
        }
        foreach (['A-1', 'A-8'] as $game) {
            $tournament = self::win($tournament, ['red', 'blue'], [$game]);
        }
        $tournament = $tournament
            ->orderByHand('B', ['kiwi', 'nova', 'lime'], 'Drawn at the desk.')
            ->finishRound(cancelOpenGames: 'Out of time.')
        ;

        $correction = $tournament->correction('B-1', self::outcome(['kiwi' => 0, 'lime' => 1]));

        return $tournament->correct($correction, LaterRounds::MoveEntrants);
    }

    /**
     * @template TEntrant of Entrant
     *
     * @param Tournament<TEntrant> $tournament
     *
     * @return list<string>
     */
    private static function log(Tournament $tournament) : array {
        return array_map(self::describe(...), $tournament->changes());
    }

    private static function describe(Change $change) : string {
        return match (true) {
            $change instanceof CancelledGame     => sprintf('cancelled game %s (%s) by %s', $change->game->id, $change->reason, $change->byFinishing ? 'finishing' : 'hand'),
            $change instanceof AddedGame         => sprintf('added game %s of %s', $change->game->id, self::listed($change->game->entrants)),
            $change instanceof MovedGame         => sprintf('moved game %s before %s', $change->game->id, $change->before ?? 'the end'),
            $change instanceof AddedDecidingGame => sprintf('deciding game %s of %s%s', $change->game->id, self::listed($change->game->entrants), $change->removed ? ', removed as it was not needed' : ''),
            $change instanceof OrderByHand       => sprintf('order %s in %s (%s), %s', self::listed($change->entrants), $change->group ?? 'all', $change->reason, $change->counts ? 'counts' : 'does not count'),
            $change instanceof PointsAdjustment  => sprintf('points %d to %s in %s (%s)', $change->points, $change->entrant->id(), $change->group, $change->reason),
            $change instanceof LateEntrant       => sprintf('late entrant %s in %s', $change->entrant->id(), $change->group),
            $change instanceof WithdrawnEntrant  => sprintf('%s withdrew, games %s', $change->entrant->id(), $change->games->value),
            $change instanceof ReplacedEntrant   => sprintf('%s replaced %s, %s', $change->by->id(), $change->entrant->id(), $change->results->value),
            $change instanceof CorrectedResult   => sprintf(
                'corrected %s: %s before, %s after, later rounds %s',
                $change->game->id,
                self::outcomeOf($change->before),
                self::outcomeOf($change->after),
                $change->laterRounds->value ?? 'unchanged',
            ),
            $change instanceof PlanChange        => sprintf('plan changed, added %s', implode(', ', $change->addedGroups)),
        };
    }

    private static function outcomeOf(?Result $result) : string {
        if (null === $result) {
            return 'nothing';
        }
        $winners = array_map(
            static fn (SingleResult $one) : int|string => $one->entrant->id(),
            array_filter($result->results, static fn (SingleResult $one) : bool => 1 === $one->position),
        );

        return count($winners) > 1 ? 'draw' : implode($winners) . ' won';
    }

    /**
     * @param array<object> $entrants
     */
    private static function listed(array $entrants) : string {
        return implode(', ', self::ids($entrants));
    }

    /**
     * @param array<object> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_values(array_map(static fn (object $one) : int|string => $one instanceof Entrant ? $one->id() : 'open', $entrants));
    }

    /**
     * @return list<array{int|string,int,null|int|string,null|int|string,null|int}>
     */
    private static function spots(FinishedRound $round) : array {
        return array_map(
            static fn (ProgressionSpot $spot) : array => [$spot->group, $spot->spot, $spot->entrant?->id(), $spot->from, $spot->rank],
            $round->spots,
        );
    }

    /**
     * @param array<object> $entrants
     */
    private static function draw(array $entrants) : Result {
        return new Result(...array_map(static fn (int|string $id) : SingleResult => new SingleResult($id, 1), self::ids($entrants)));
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
     * Records the games, won by whoever comes first in the list.
     *
     * @template TEntrant of Entrant
     *
     * @param Tournament<TEntrant> $tournament
     * @param list<string>         $strongest
     * @param array<string>        $games
     *
     * @return Tournament<TEntrant>
     */
    private static function win(Tournament $tournament, array $strongest, array $games) : Tournament {
        foreach ($games as $id) {
            $game = array_find($tournament->games(), static fn ($game) : bool => $game->id === $id);
            self::assertNotNull($game);
            $scores = [];
            foreach (self::ids($game->entrants) as $entrant) {
                $scores[$entrant] = count($strongest) - (int) array_search($entrant, $strongest, true);
            }
            $tournament = $tournament->record($id, self::outcome($scores));
        }

        return $tournament;
    }

    /**
     * @template TEntrant of Entrant
     *
     * @param Tournament<TEntrant> $tournament
     *
     * @return Tournament<SimpleEntrant>
     */
    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }
}
