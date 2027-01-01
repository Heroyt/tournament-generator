<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RangeException;
use stdClass;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\Rule;
use TournamentGenerator\SavedState;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class SavingTest extends TestCase
{
    /** Stands for "take the key out" in a changed state */
    private const string REMOVED = '(removed)';

    #[TestWith(['state-version-1'])]
    #[TestWith(['state-version-1-categories'])]
    #[TestWith(['state-version-1-finished-round'])]
    #[TestWith(['state-version-1-open'])]
    #[TestWith(['state-version-1-order'])]
    #[TestWith(['state-version-1-settled'])]
    public function testEveryStateOfVersion1IsSavedAsVersion2(string $name) : void {
        $state = self::example($name);
        $tournament = Tournament::fromState($state);

        self::assertSame(UpgradedState::of($state), $tournament->toState());
        self::assertSame($tournament->toState(), self::reload($tournament)->toState());
    }

    public function testTheSavedExampleOfVersion1Loads() : void {
        $tournament = Tournament::fromState(self::example());

        self::assertSame(2027, $tournament->seed);
        self::assertSame(['A-1', '7-1', 'T-1', 'A-2', 'A-3', 'A-4', 'A-5', 'A-6'], self::ids($tournament->games()));
        self::assertSame(['A-3', 'A-4', 'A-5', 'A-6'], self::ids($tournament->openGames()));
        self::assertSame(
            [[22, 1, 5, 3], ['23', 2, 2, 0], ['red', 2, 2, 0], ['blue', 4, 1, 1]],
            self::standing($tournament->table('A')),
        );
        self::assertSame([['green', 1, 3, 58], [5, 2, 0, 61]], self::standing($tournament->table(7)));
        // The two share the first position of a game of three: (5 + 3) / 2
        self::assertSame([['gold', 1, 4, 9], ['gray', 1, 4, 9], ['cyan', 3, 0, 4]], self::standing($tournament->table('T')));
    }

    /**
     * Saved with alpha 1, whose order made somebody play three games in a row in both groups. A new start orders the
     * games otherwise, the saved order stays, also after a round is finished.
     */
    public function testASavedOrderStaysAlsoIfANewStartWouldGiveAnother() : void {
        $state = self::example('state-version-1-order');
        $tournament = Tournament::fromState($state);
        $saved = self::ids($tournament->games());

        self::assertSame(UpgradedState::of($state), $tournament->toState());
        $new = Tournament::start($tournament->plan, seed: $tournament->seed);
        foreach (['twice', 'three'] as $group) {
            self::assertNotSame(
                array_column($new->games($group), 'spots'),
                array_column($tournament->games($group), 'spots'),
            );
        }
        foreach ($tournament->playableGames() as $game) {
            $positions = [];
            foreach ($game->entrants as $place => $entrant) {
                self::assertInstanceOf(Entrant::class, $entrant);
                $positions[] = new SingleResult($entrant, position: $place + 1);
            }
            $tournament = $tournament->record($game, new Result(...$positions));
        }
        $finished = self::reload($tournament->finishRound());

        self::assertSame($saved, self::ids($finished->games()));
    }

    public function testTheSavedExampleKeepsTheRankingRulesOfItsGroups() : void {
        $tournament = Tournament::fromState(self::example());

        // Group 7 has rules of its own, the winner leads by wins before the score is looked at
        self::assertInstanceOf(Wins::class, $tournament->table(7)->rows[1]->separatedBy);
        self::assertInstanceOf(PointsPerGame::class, $tournament->table('A')->rows[1]->separatedBy);
        self::assertInstanceOf(TotalPoints::class, $tournament->table('T')->rows[2]->separatedBy);
    }

    public function testASavedTournamentDrawsTheSameLot() : void {
        $table = Tournament::fromState(self::finishedExample())->table('low');

        // Neither has played, so only the lot is between them
        self::assertSame([['gold', 1, 0, 0], ['red', 2, 0, 0]], self::standing($table));
        self::assertInstanceOf(DrawingByLot::class, $table->rows[1]->separatedBy);
    }

    public function testTheSavedExampleIsSavedAgainAsVersion2() : void {
        self::assertSame(UpgradedState::of(self::example()), Tournament::fromState(self::example())->toState());
    }

    public function testALoadedTournamentGoesOn() : void {
        $tournament = Tournament::fromState(self::example());

        $tournament = $tournament
            ->record('A-3', new Result(new SingleResult('23', score: 4), new SingleResult('blue', score: 0)))
            ->removeResult('A-1')
        ;

        self::assertSame(['A-1', 'A-4', 'A-5', 'A-6'], self::ids($tournament->openGames('A')));
        self::assertSame(['23', 1, 7, 4], self::standing($tournament->table('A'))[0]);
    }

    public function testTheSavedExampleWithAFinishedRoundLoads() : void {
        $tournament = Tournament::fromState(self::finishedExample());

        self::assertFalse($tournament->isOver());
        self::assertSame(['low-1', 'final-2', 'final-3'], self::ids($tournament->playableGames()));
        // Blue has won the final's first game against 22
        self::assertSame([['blue', 1, 3, 60], [22, 2, 0, 5], ['23', 3, 0, 0]], self::standing($tournament->table('final')));
        $tie = $tournament->tiesDecidedBySeeding()[0];
        self::assertSame(
            ['A', [22, '23']],
            [$tie->group, [$tie->entrants[0]->id(), $tie->entrants[1]->id()]],
        );
    }

    public function testTheSavedExampleWithAFinishedRoundIsSavedAgainAsVersion2() : void {
        self::assertSame(UpgradedState::of(self::finishedExample()), Tournament::fromState(self::finishedExample())->toState());
    }

    public function testALoadedTournamentWithAFinishedRoundGoesOn() : void {
        $tournament = Tournament::fromState(self::finishedExample());
        foreach ($tournament->playableGames() as $game) {
            [$first, $second] = $game->entrants;
            $tournament = $tournament->record($game, new Result(new SingleResult($first, 1), new SingleResult($second, 0)));
        }

        self::assertTrue($tournament->finishRound()->isOver());
    }

    public function testTheSavedExampleWithSettledTiesLoads() : void {
        $tournament = Tournament::fromState(self::settledExample());

        $table = $tournament->table('A');
        self::assertSame([['blue', 1, 4, 7], ['red', 2, 4, 7], ['gold', 3, 0, 2]], self::standing($table));
        self::assertInstanceOf(OrderByHand::class, $table->rows[1]->separatedBy);
        self::assertSame('Blue had the longer way.', $table->rows[1]->separatedBy->reason);
        // The one of group 7 is kept although the two aren't level anymore
        self::assertSame([[22, 1, 3, 3], ['23', 2, 0, 1]], self::standing($tournament->table(7)));
        self::assertSame(
            ['Decided by a coin.'],
            array_column($tournament->ordersByHandNotCounting(), 'reason'),
        );
        self::assertSame(['7-3'], self::ids($tournament->decidingGamesNotCounting()));
        self::assertSame(['A-6', '7-3'], self::ids($tournament->playableGames()));
    }

    public function testTheSavedExampleWithSettledTiesIsSavedAgainAsVersion2() : void {
        self::assertSame(UpgradedState::of(self::settledExample()), Tournament::fromState(self::settledExample())->toState());
    }

    public function testALoadedTournamentWithSettledTiesGoesOn() : void {
        $tournament = Tournament::fromState(self::settledExample());

        // The removed number 5 stays free, and so does the last one
        self::assertSame(
            ['A-1', '7-1', 'A-2', 'A-3', 'A-4', 'A-6', '7-3', 'A-7'],
            self::ids($tournament->addDecidingGame('A', ['red', 'blue'])->games()),
        );
        $finished = $tournament->removeDecidingGame('A-6')->finishRound();
        self::assertTrue($finished->isOver());
        self::assertSame(['A-1', '7-1', 'A-2', 'A-3', 'A-4'], self::ids($finished->games()));
        self::assertSame([], $finished->tiesDecidedBySeeding());
    }

    #[DataProvider('damagedSettlements')]
    public function testRefusesADamagedSettlement(string $path, mixed $value, string $message) : void {
        self::assertRefused(self::change(self::settledExample(), $path, $value), $message);
    }

    /**
     * @return iterable<string,array{string,mixed,string}> what is changed in the saved example, and the refusal
     */
    public static function damagedSettlements() : iterable {
        yield 'no orders by hand' => ['ordersByHand', self::REMOVED, 'ordersByHand: is missing.'];

        yield 'no game numbers' => ['gameNumbers', self::REMOVED, 'gameNumbers: is missing.'];

        yield 'a game that does not say whether it decides' => ['games.0.deciding', self::REMOVED, 'games.0.deciding: is missing.'];

        yield 'a game id of another group' => ['games.4.id', '7-4', "games.4.id: a game of group 'A' has an id like 'A-1'."];

        yield 'a game id without a number' => ['games.4.id', 'A-x', "games.4.id: a game of group 'A' has an id like 'A-1'."];

        yield 'a deciding game of a group without a number' => [
            'gameNumbers.1',
            self::REMOVED,
            "gameNumbers: game '7-3' is a deciding one, but the number of its group is missing.",
        ];

        yield 'a number below that of a game' => [
            'gameNumbers.0.last',
            5,
            "gameNumbers.0.last: the last number of a game of group 'A' is from 6 to 999999999, not 5.",
        ];

        yield 'a number for no group' => ['gameNumbers.0.group', 'B', "gameNumbers.0.group: the plan has no group 'B'."];

        yield 'two numbers of one group' => [
            'gameNumbers.1.group',
            'A',
            "gameNumbers.1.group: the state already has a number of group 'A'.",
        ];

        yield 'an order for no group' => ['ordersByHand.1.group', '7', "ordersByHand.1.group: the plan has no group '7'."];

        yield 'an order of one' => [
            'ordersByHand.0.entrants',
            ['blue'],
            'ordersByHand.0.entrants: an order is of two or more entrants.',
        ];

        yield 'an order with somebody from another group' => [
            'ordersByHand.0.entrants.1',
            22,
            "ordersByHand.0.entrants.1: 22 has to be a different entrant of group 'A'.",
        ];

        yield 'an order with an entrant twice' => [
            'ordersByHand.0.entrants.1',
            'blue',
            "ordersByHand.0.entrants.1: 'blue' has to be a different entrant of group 'A'.",
        ];

        yield 'an order without a reason' => ['ordersByHand.0.reason', ' ', 'ordersByHand.0.reason: an order by hand needs a reason.'];

        yield 'two orders of the same entrants' => [
            'ordersByHand.1',
            ['group' => 'A', 'entrants' => ['red', 'blue'], 'reason' => 'Again.'],
            'ordersByHand.1.entrants: the state already has an order of these entrants.',
        ];
    }

    public function testRefusesASettlementOfARoundThatHasNotStarted() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['gold', 'gray'], new RoundRobin());
        $state = Tournament::start(new Plan(new Round($a), new Round($b)))->toState();

        $ordered = $state;
        $ordered['changes'] = [['change' => 'orderByHand', 'group' => 'B', 'entrants' => ['gold', 'gray'], 'reason' => 'Early.']];
        self::assertRefused($ordered, "changes.0.group: group 'B' is in round 2, which hasn't started.");

        $decided = self::change($state, 'games.1.deciding', true);
        self::assertRefused($decided, "games.1.group: group 'B' is in round 2, which hasn't started.");
    }

    #[DataProvider('damagedFinishedRounds')]
    public function testRefusesADamagedFinishedRound(string $path, mixed $value, string $message) : void {
        self::assertRefused(self::change(self::finishedExample(), $path, $value), $message);
    }

    /**
     * @return iterable<string,array{string,mixed,string}> what is changed in the saved example, and the refusal
     */
    public static function damagedFinishedRounds() : iterable {
        $nothing = ['moved' => [], 'ties' => []];

        yield 'no finished rounds' => ['finishedRounds', self::REMOVED, 'finishedRounds: is missing.'];

        yield 'a result of a round that has not started' => [
            'finishedRounds',
            [],
            "results.4.game: game 'final-1' is in round 2, which hasn't started.",
        ];

        yield 'a finished round with an open game' => [
            'results.0',
            self::REMOVED,
            "finishedRounds: round 1 is finished, but game 'A-1' has no result.",
        ];

        yield 'another finished round with open games' => [
            'finishedRounds.1',
            $nothing,
            "finishedRounds: round 2 is finished, but game 'low-1' has no result.",
        ];

        yield 'a rule that did not move anybody' => [
            'finishedRounds.0.moved.3',
            self::REMOVED,
            'finishedRounds.0.moved: 4 rules move entrants after round 1, not 3.',
        ];

        yield 'moved through another group' => [
            'finishedRounds.0.moved.0.group',
            'low',
            "finishedRounds.0.moved.0: rule 0 of group 'final' has to be here.",
        ];

        yield 'moved through another rule' => [
            'finishedRounds.0.moved.0.rule',
            1,
            "finishedRounds.0.moved.0: rule 0 of group 'final' has to be here.",
        ];

        yield 'fewer moved than the rule moves' => [
            'finishedRounds.0.moved.0.entrants',
            [22],
            'finishedRounds.0.moved.0.entrants: the rule moves 2 entrants, not 1.',
        ];

        yield 'moved who is in no source group' => [
            'finishedRounds.0.moved.0.entrants.1',
            'blue',
            "finishedRounds.0.moved.0.entrants.1: 'blue' has to be a different entrant of the source groups of the rule.",
        ];

        yield 'moved with an id of another type' => [
            'finishedRounds.0.moved.0.entrants.1',
            23,
            'finishedRounds.0.moved.0.entrants.1: 23 has to be a different entrant',
        ];

        yield 'moved twice by one rule' => [
            'finishedRounds.0.moved.0.entrants.1',
            22,
            'finishedRounds.0.moved.0.entrants.1: 22 has to be a different entrant',
        ];

        yield 'moved into two groups of one round' => [
            'finishedRounds.0.moved.2.entrants.0',
            22,
            "finishedRounds.0.moved: the entrant 22 would be in round 2 twice, in group 'final' and in group 'low'.",
        ];

        yield 'a tie of a group that nobody moved on from' => [
            'finishedRounds.0.ties.0.group',
            'final',
            "finishedRounds.0.ties.0.group: nobody moved on from a group 'final' after this round.",
        ];

        yield 'a tie of one' => [
            'finishedRounds.0.ties.0.entrants',
            [22],
            'finishedRounds.0.ties.0.entrants: a tie is between two or more entrants.',
        ];

        yield 'a tie with somebody from elsewhere' => [
            'finishedRounds.0.ties.0.entrants.1',
            'blue',
            "finishedRounds.0.ties.0.entrants.1: 'blue' has to be a different entrant of group 'A'.",
        ];

        yield 'an entrant in two ties' => [
            'finishedRounds.0.ties.1',
            ['group' => 'A', 'entrants' => ['23', 22]],
            'finishedRounds.0.ties.1.entrants: an entrant is in one tie of a group only.',
        ];

        yield 'a source that is in no earlier round' => [
            'rounds.1.groups.0.entrants.0.from',
            'low',
            "rounds.1.groups.0.entrants.0.from: there is no group 'low' in an earlier round.",
        ];

        yield 'a source with an id of another type' => [
            'rounds.1.groups.0.entrants.1.from',
            '7',
            "rounds.1.groups.0.entrants.1.from: there is no group '7' in an earlier round.",
        ];

        yield 'a rule that takes more than there are' => [
            'rounds.1.groups.0.entrants.0.count',
            4,
            "rounds: Group 'final' takes 4 entrants from group 'A', but there are only 3 spots.",
        ];

        yield 'a rule that takes nobody' => [
            'rounds.1.groups.0.entrants.0.count',
            0,
            "rounds.1.groups.0.entrants.0: A rule of group 'A' has to move at least one entrant, not 0.",
        ];

        yield 'a rank that the source does not have' => [
            'rounds.1.groups.0.entrants.0.first',
            3,
            "rounds: Group 'final' takes rank 4 of group 'A', which has only 3 spots.",
        ];

        yield 'a rank taken twice' => [
            'rounds.1.groups.1.entrants.0.first',
            1,
            "rounds: Group 'low' takes rank 1 of group 'A', which group 'final' of the same round already takes.",
        ];

        yield 'an unknown progression rule' => [
            'rounds.1.groups.0.entrants.0.type',
            'nobody',
            "rounds.1.groups.0.entrants.0.type: there is no rule of the type 'nobody'.",
        ];

        yield 'a pairing among the entrants' => [
            'rounds.1.groups.0.entrants.0',
            ['type' => 'round-robin', 'passes' => 1, 'entrantsPerGame' => 2],
            "rounds.1.groups.0.entrants.0.type: the rule 'round-robin' can't be used here.",
        ];

        yield 'a misspelled setting of a progression rule' => [
            'rounds.1.groups.0.entrants.0.frist',
            1,
            'rounds.1.groups.0.entrants.0.frist: unknown key.',
        ];
    }

    public function testTheSavedExampleWithOpenGroupsLoadsAndGoesOn() : void {
        $state = self::openExample();
        $tournament = Tournament::fromState($state);

        self::assertSame(UpgradedState::of($state), $tournament->toState());
        self::assertSame(['end'], array_column(array_column($tournament->openGroups(), 'group'), 'id'));
        self::assertSame([['a2', 1, 3, 3], ['silver', 2, 0, 1]], self::standing($tournament->table('late')));
        self::assertSame([], $tournament->ordersByHandNotCounting());
        self::assertNull($tournament->tiesDecidedBySeeding()[0]->group);

        $finished = $tournament->finishRound();

        self::assertSame([], $finished->openGroups());
        self::assertSame(['end-1', 'end-2', 'end-3'], self::ids($finished->playableGames()));
    }

    #[DataProvider('damagedOpenStates')]
    public function testRefusesADamagedStateWithOpenGroups(string $path, mixed $value, string $message) : void {
        self::assertRefused(self::change(self::openExample(), $path, $value), $message);
    }

    /**
     * @return iterable<string,array{string,mixed,string}> what is changed in the saved example, and the refusal
     */
    public static function damagedOpenStates() : iterable {
        yield 'a game of a group that is still open' => [
            'games.19',
            ['id' => 'end-1', 'group' => 'end', 'spots' => [0, 1], 'deciding' => false],
            "games.19.group: group 'end' is open, it has no games before round 3 is finished.",
        ];

        yield 'a spot that nobody of an open group has' => [
            'games.18.spots.1',
            2,
            'games.18.spots: a game needs two or more different spots from 0 to 1.',
        ];

        yield 'somebody missing in the rest' => [
            'finishedRounds.0.moved.4.entrants',
            ['a2', 'a4'],
            'finishedRounds.0.moved.4.entrants: the rule moves 3 entrants, not 2.',
        ];

        yield 'another rule has somebody of the rest' => [
            'finishedRounds.0.moved.4.entrants.0',
            'a1',
            'finishedRounds.0.moved.4.entrants: the rest is everyone whom no other rule took.',
        ];

        yield 'too few best across' => [
            'finishedRounds.0.moved.3.entrants',
            ['a3'],
            'finishedRounds.0.moved.3.entrants: the rule moves 2 entrants, not 1.',
        ];

        yield 'a tie across groups within one group' => [
            'finishedRounds.0.ties.0.entrants.1',
            'a4',
            'finishedRounds.0.ties.0.entrants: a tie across groups is between entrants of different groups.',
        ];

        yield 'a tie across groups with somebody unknown' => [
            'finishedRounds.0.ties.0.entrants.1',
            'gold',
            "finishedRounds.0.ties.0.entrants.1: 'gold' has to be a different entrant of the groups that are compared.",
        ];

        yield 'an order across groups without its round' => [
            'ordersByHand.0.round',
            self::REMOVED,
            'ordersByHand.0.round: is missing.',
        ];

        yield 'an order across groups of a round that has not started' => [
            'ordersByHand.0.round',
            3,
            'ordersByHand.0.round: there is no started round with the index 3.',
        ];

        yield 'an order across groups of a round that compares nothing' => [
            'ordersByHand.0.round',
            1,
            'ordersByHand.0.round: no rule compares across the groups of round 2.',
        ];

        yield 'an order across groups within one group' => [
            'ordersByHand.0.entrants.1',
            'b3',
            'ordersByHand.0.entrants: an order across groups is of entrants of different groups.',
        ];

        yield 'an order across groups with somebody of another round' => [
            'ordersByHand.0.entrants.1',
            'silver',
            "ordersByHand.0.entrants.1: 'silver' has to be a different entrant of the groups of round 1.",
        ];

        yield 'an order of a group that names a round' => [
            'ordersByHand.0.group',
            'A',
            'ordersByHand.0.round: unknown key.',
        ];

        yield 'a column that no table has' => [
            'rounds.2.groups.0.entrants.0.conditions.0.column',
            'win',
            "rounds.2.groups.0.entrants.0.conditions.0.column: a table has no column 'win'.",
        ];

        yield 'an unknown comparison' => [
            'rounds.2.groups.0.entrants.0.conditions.0.comparison',
            '>=',
            "rounds.2.groups.0.entrants.0.conditions.0.comparison: there is no comparison '>='.",
        ];

        yield 'a condition with a typo' => [
            'rounds.2.groups.0.entrants.0.conditions.0.vale',
            2,
            'rounds.2.groups.0.entrants.0.conditions.0.vale: unknown key.',
        ];

        yield 'no conditions' => [
            'rounds.2.groups.0.entrants.0.conditions',
            [],
            "rounds.2.groups.0.entrants.0: A rule of group 'rest' needs at least one condition.",
        ];

        yield 'a rest of an unknown group' => [
            'rounds.1.groups.3.entrants.0.from.1',
            'C',
            "rounds.1.groups.3.entrants.0.from.1: there is no group 'C' in an earlier round.",
        ];
    }

    public function testRefusesMoreFinishedRoundsThanThePlanHas() : void {
        $state = Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin()))))->toState();
        $round = ['moved' => [], 'ties' => [], 'cancelled' => [], 'removed' => [], 'order' => []];
        $state['finishedRounds'] = [$round, $round];

        self::assertRefused($state, 'finishedRounds.1: the plan has only 1 rounds.');
    }

    #[DataProvider('plans')]
    public function testSavedAndLoadedAfterEveryResultEndsLikePlayedInOneGo(Plan $plan) : void {
        $randomizer = new Randomizer(new Mt19937(2027));
        $straight = Tournament::start($plan, seed: 2027);
        $reloaded = self::reload($straight);

        while (!$straight->isOver()) {
            // Results don't have to come in the order of the games
            foreach ($randomizer->shuffleArray($straight->playableGames()) as $game) {
                $result = self::randomResult($game, $randomizer);
                $straight = $straight->record($game, $result);
                $reloaded = self::reload($reloaded->record($game, $result));

                self::assertSame(self::everything($straight, $plan), self::everything($reloaded, $plan));
            }
            $straight = $straight->finishRound();
            $reloaded = self::reload($reloaded->finishRound());

            self::assertSame(self::everything($straight, $plan), self::everything($reloaded, $plan));
        }
        self::assertSame([], $reloaded->openGames());
    }

    /**
     * @return iterable<string,array{Plan}>
     */
    public static function plans() : iterable {
        for ($count = 2; $count <= 9; ++$count) {
            $entrants = range(1, $count);

            yield "{$count} entrants" => [new Plan(new Round(new Group('A', $entrants, new RoundRobin())))];

            yield "{$count} entrants, twice, lowest score wins" => [
                new Plan(new Round(new Group('A', $entrants, new RoundRobin(2), lowestScoreWins: true))),
            ];
        }

        for ($perGame = 3; $perGame <= 5; ++$perGame) {
            for ($count = $perGame; $count <= 7; ++$count) {
                $pairing = new RoundRobin(entrantsPerGame: $perGame);
                $points = new Points(second: 5, third: 3, largerGames: [[9, 6, 4, 2, 0]]);

                yield "{$count} entrants, {$perGame} per game" => [
                    new Plan(new Round(new Group('A', range(1, $count), $pairing, $points))),
                ];
            }
        }

        foreach ([2, 3, 4] as $perGame) {
            foreach (range($perGame, 7) as $count) {
                yield "{$count} entrants, 3 games of {$perGame} each" => [
                    new Plan(new Round(new Group('A', range(1, $count), new GamesPerEntrant(3, $perGame)))),
                ];
            }
        }

        $a = new Group('A', range(1, 5), new RoundRobin(), rankingRules: [new Wins(), new DirectEncounter(), new DrawingByLot()]);

        yield 'ranking rules of the plan and of a group' => [
            new Plan(
                new Round($a, new Group('B', range(6, 9), new RoundRobin(), lowestScoreWins: true)),
                new Round(new Group('C', ['green', 'red'], new RoundRobin())),
            )->withRankingRules(new TotalPoints(), new TotalScore(), new DrawingByLot()),
        ];

        yield 'two rounds with several groups' => [
            new Plan(
                new Round(
                    new Group('A', [22, '23', 'red', 'blue'], new RoundRobin()),
                    new Group(7, ['green', 5, 'pink'], new RoundRobin(3), lowestScoreWins: true),
                ),
                new Round(
                    new Group('final', ['red', 22], new RoundRobin(3)),
                    new Group('', ['23', 5, 'gold', 'gray', 'cyan'], new RoundRobin()),
                ),
            ),
        ];

        yield 'one group after the other' => [
            new Plan(new Round(
                new Group('A', range(1, 4), new RoundRobin()),
                new Group('B', range(5, 7), new RoundRobin()),
            ))->withGameOrder(new GroupAfterGroup()),
        ];
    }

    #[TestWith([22, 'A'])]
    #[TestWith(['22', 'A'])]
    #[TestWith(['red', 7])]
    #[TestWith(['red', '7'])]
    public function testEveryIdKeepsItsType(int|string $entrant, int|string $group) : void {
        $plan = new Plan(new Round(new Group($group, [$entrant, 'other'], new RoundRobin())));

        $tournament = self::reload(Tournament::start($plan)->record(
            $group . '-1',
            new Result(new SingleResult($entrant, score: 2), new SingleResult('other', score: 1)),
        ));

        $game = $tournament->games($group)[0];
        self::assertSame($group, $game->group);
        self::assertTrue($game->allEntrantsKnown());
        self::assertSame([$entrant, 'other'], [$game->entrants[0]->id(), $game->entrants[1]->id()]);
        self::assertSame($entrant, $tournament->table($group)->rows[0]->entrant->id());
    }

    public function testKeepsEverythingAboutTheGroups() : void {
        $plan = new Plan(new Round(
            new Group('A', ['red', 'blue'], new RoundRobin(2), lowestScoreWins: true),
            new Group(
                'B',
                range(1, 6),
                new RoundRobin(entrantsPerGame: 5),
                new Points(win: 9, draw: 4, loss: -1, second: 6, third: 3, largerGames: [[8, 6, 4, 2, 0], [6, 5, 4, 3, 2, 1]]),
            ),
        ));

        $tournament = self::reload(Tournament::start($plan, seed: -5));

        self::assertEquals($plan, $tournament->plan);
        self::assertSame(-5, $tournament->seed);
    }

    public function testKeepsTheSettingsOfAPairingWithSoManyGamesEach() : void {
        $plan = new Plan(new Round(
            new Group('A', range(1, 6), new GamesPerEntrant(4)),
            new Group('B', range(11, 18), new GamesPerEntrant(3, 4, strict: true)),
        ));

        $state = self::throughJson(Tournament::start($plan, seed: 2027)->toState());

        self::assertEquals($plan, Tournament::fromState($state)->plan);
        self::assertStringContainsString(
            '"pairing":{"type":"games-per-entrant","games":3,"entrantsPerGame":4,"strict":true}',
            json_encode($state, JSON_THROW_ON_ERROR),
        );
    }

    public function testAnOwnPairingIsSavedByItsTypeNameAndLoadedIfItIsPassed() : void {
        $pairing = self::chain(1);
        $plan = new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], $pairing)));
        $tournament = Tournament::start($plan, seed: 1)
            ->record('A-1', new Result(new SingleResult('blue', score: 1), new SingleResult('gold', score: 0)))
        ;

        $state = self::throughJson($tournament->toState());
        $loaded = Tournament::fromState($state, rules: [$pairing::class]);

        self::assertEquals($tournament, $loaded);
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"pairing":{"type":"chain","first":1}', $json);
        self::assertStringNotContainsString('anonymous', $json);
        self::assertStringNotContainsString('\\', $json);
    }

    public function testKeepsTheOrderOfGames() : void {
        $plan = new Plan(new Round(
            new Group('A', ['red', 'blue', 'gold'], new RoundRobin()),
            new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin()),
        ));

        $state = self::throughJson(Tournament::start($plan->withGameOrder(new GroupAfterGroup()))->toState());
        $loaded = Tournament::fromState($state);

        self::assertEquals(new GroupAfterGroup(), $loaded->plan->gameOrder);
        self::assertSame(['A-1', 'A-2', 'A-3', 'B-1', 'B-2', 'B-3'], self::ids($loaded->games()));
        self::assertStringContainsString('"gameOrder":{"type":"group-after-group"}', json_encode($state, JSON_THROW_ON_ERROR));
        self::assertStringContainsString(
            '"gameOrder":{"type":"taking-turns"}',
            json_encode(Tournament::start($plan)->toState(), JSON_THROW_ON_ERROR),
        );
    }

    public function testAnOwnOrderIsSavedByItsTypeNameAndLoadedIfItIsPassed() : void {
        $order = self::rotated(1);
        $plan = new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], new RoundRobin())))->withGameOrder($order);
        $tournament = Tournament::start($plan, seed: 1);

        $state = self::throughJson($tournament->toState());
        $loaded = Tournament::fromState($state, rules: [$order::class]);

        self::assertEquals($tournament, $loaded);
        self::assertSame(['A-2', 'A-3', 'A-1'], self::ids($loaded->games()));
        self::assertStringContainsString('"gameOrder":{"type":"rotated","by":1}', json_encode($state, JSON_THROW_ON_ERROR));
        self::assertRefused($state, "gameOrder.type: there is no rule of the type 'rotated'.");
    }

    public function testRefusesAPairingThatIsNotPassed() : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], self::chain())));
        $state = Tournament::start($plan)->toState();

        self::assertRefused($state, "rounds.0.groups.0.pairing.type: there is no rule of the type 'chain'.");
    }

    public function testRefusesAGameThatTheGroupHasNoPointsFor() : void {
        $plan = new Plan(new Round(new Group(
            'A',
            range(1, 5),
            new RoundRobin(entrantsPerGame: 5),
            new Points(largerGames: [[5, 4, 3, 2, 0]]),
        )));
        $state = self::change(Tournament::start($plan)->toState(), 'rounds.0.groups.0.points.largerGames', []);

        self::assertRefused($state, "games.0.spots: Group 'A': game 'A-1': There are no points for a game of 5 entrants");
    }

    /**
     * fromState() takes whatever json_decode() gives, so what isn't an array is refused like any damaged state.
     */
    public function testRefusesAStateThatWasNotDecodedToAnArray() : void {
        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage('with associative: true, not stdClass.');
        Tournament::fromState(json_decode((string) json_encode(self::example())));
    }

    public function testNeverCreatesAClassThatTheFileNames() : void {
        $state = self::change(self::example(), 'rounds.0.groups.0.pairing.type', RoundRobin::class);

        self::assertRefused($state, "there is no rule of the type 'TournamentGenerator\\\\Pairing\\\\RoundRobin'.");
    }

    public function testRefusesAnOwnRuleWithTheTypeNameOfABuiltInOne() : void {
        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("have the same type name 'round-robin'");
        Tournament::fromState(self::example(), rules: [self::impostor()::class]);
    }

    public function testRefusesTwoOwnRulesWithTheSameTypeName() : void {
        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("have the same type name 'chain'");
        Tournament::fromState(self::example(), rules: [self::chain()::class, self::otherChain()::class]);
    }

    public function testTakesTheSameRuleClassMoreThanOnce() : void {
        $tournament = Tournament::fromState(self::example(), rules: [RoundRobin::class, RoundRobin::class]);

        self::assertSame(UpgradedState::of(self::example()), $tournament->toState());
    }

    public function testRefusesToSaveARuleThatWouldBeLoadedAsAnother() : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], self::impostor())));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("have the same type name 'round-robin'");
        Tournament::start($plan)->toState();
    }

    public function testRefusesToSaveTwoRulesWithTheSameTypeName() : void {
        $plan = new Plan(new Round(
            new Group('A', ['red', 'blue'], self::chain()),
            new Group('B', ['gold', 'gray'], self::otherChain()),
        ));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("have the same type name 'chain'");
        Tournament::start($plan)->toState();
    }

    /**
     * @param array<string,mixed> $data
     */
    #[TestWith([['weight' => 1.5], 'rounds.0.groups.0.pairing.weight: a saved state can\'t hold float.'])]
    #[TestWith([['by' => [new stdClass()]], 'rounds.0.groups.0.pairing.by.0: a saved state can\'t hold stdClass.'])]
    #[TestWith([['seats' => [1 => 'red']], 'rounds.0.groups.0.pairing.seats: a map can\'t have the number 1 as a key.'])]
    #[TestWith([['type' => 'other'], 'rounds.0.groups.0.pairing: the key \'type\' is taken by the type name of the rule.'])]
    public function testRefusesToSaveWhatWouldNotComeBack(array $data, string $message) : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], self::keeping($data))));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        Tournament::start($plan)->toState();
    }

    public function testSavesWhatAnOwnRuleKeeps() : void {
        $data = ['lists' => [[0, 1], []], 'map' => ['a' => null, 'b' => true, 'c' => 'text'], 'empty' => []];
        $pairing = self::keeping($data);
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], $pairing)));
        $state = self::throughJson(Tournament::start($plan)->toState());

        $loaded = Tournament::fromState($state, rules: [$pairing::class]);

        self::assertSame($state, $loaded->toState());
    }

    public function testRefusesAKeyThatAnOwnRuleDoesNotSave() : void {
        $pairing = self::chain();
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], $pairing)));
        $state = self::change(Tournament::start($plan)->toState(), 'rounds.0.groups.0.pairing.frist', 1);

        self::assertRefused($state, 'rounds.0.groups.0.pairing.frist: unknown key.', [$pairing::class]);
    }

    public function testRefusesAnUnknownKeyDeepInAnOwnRule() : void {
        $pairing = self::listed([[0, 1]]);
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], $pairing)));
        $state = self::change(Tournament::start($plan)->toState(), 'rounds.0.groups.0.pairing.games.0.spost', [1, 0]);

        self::assertRefused($state, 'rounds.0.groups.0.pairing.games.0.spost: unknown key.', [$pairing::class]);
    }

    #[TestWith([self::REMOVED, 'rounds.0.groups.0.pairing.first: is missing.'])]
    #[TestWith(['1', "rounds.0.groups.0.pairing.first: has to be a whole number, not '1'."])]
    #[TestWith([-1, 'rounds.0.groups.0.pairing: A chain cannot start before the first spot.'])]
    public function testNamesThePathWhenAnOwnRuleCannotBeRead(int|string $first, string $message) : void {
        $pairing = self::chain();
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], $pairing)));
        $state = self::change(Tournament::start($plan)->toState(), 'rounds.0.groups.0.pairing.first', $first);

        self::assertRefused($state, $message, [$pairing::class]);
    }

    public function testRefusesARuleOfAnotherKind() : void {
        $rule = self::notAPairing();
        $state = self::change(self::example(), 'rounds.0.groups.0.pairing', ['type' => 'not-a-pairing']);

        self::assertRefused($state, "rounds.0.groups.0.pairing.type: the rule 'not-a-pairing' can't be used here.", [$rule::class]);
    }

    #[DataProvider('damagedStates')]
    public function testRefusesADamagedState(string $path, mixed $value, string $message) : void {
        self::assertRefused(self::change(self::example(), $path, $value), $message);
    }

    /**
     * @return iterable<string,array{string,mixed,string}> what is changed in the saved example, and the refusal
     */
    public static function damagedStates() : iterable {
        yield 'no version' => ['version', self::REMOVED, 'version: is missing.'];

        yield 'a newer version' => [
            'version',
            3,
            'version: the state has version 3, which is newer than this library knows: it reads versions up to 2. Update the library to load it.',
        ];

        yield 'a version that never was' => ['version', 0, 'version: the state has version 0, but this library only reads versions 1 to 2.'];

        yield 'a version as text' => ['version', '1', "version: the state has version '1', but"];

        yield 'an unknown key' => ['sede', 1, 'sede: unknown key.'];

        yield 'a key of version 2 in a state of version 1' => [
            'rounds.0.groups.1.points.sharedPosition',
            'best',
            'rounds.0.groups.1.points.sharedPosition: unknown key.',
        ];

        yield 'points that are no map' => ['rounds.0.groups.0.points', [1, 2], 'rounds.0.groups.0.points: has to be a map, not array.'];

        yield 'no seed' => ['seed', self::REMOVED, 'seed: is missing.'];

        yield 'a seed with decimals' => ['seed', 1.5, 'seed: has to be a whole number, not 1.5.'];

        yield 'rounds are no list' => ['rounds', 'A', "rounds: has to be a list, not 'A'."];

        yield 'no rounds' => ['rounds', [], 'rounds: A plan needs at least one round.'];

        yield 'a round is no map' => ['rounds.0', [1, 2], 'rounds.0: has to be a map, not array.'];

        yield 'a round without groups' => ['rounds.0.groups', [], 'rounds.0.groups: A round needs at least one group.'];

        yield 'a misspelled setting' => ['rounds.0.groups.0.lowestScoreWin', true, 'rounds.0.groups.0.lowestScoreWin: unknown key.'];

        yield 'a group id that is no id' => ['rounds.0.groups.0.id', null, 'rounds.0.groups.0.id: has to be a whole number or a text, not null.'];

        yield 'two groups with one id' => ['rounds.0.groups.1.id', 'A', "rounds: Group 'A': the plan already has a group with this id."];

        yield 'no order of games' => ['gameOrder', self::REMOVED, 'gameOrder: is missing.'];

        yield 'an unknown order of games' => ['gameOrder.type', 'by-chance', "gameOrder.type: there is no rule of the type 'by-chance'."];

        yield 'a pairing as the order of games' => [
            'gameOrder',
            ['type' => 'round-robin', 'passes' => 1, 'entrantsPerGame' => 2],
            "gameOrder.type: the rule 'round-robin' can't be used here.",
        ];

        yield 'a setting that the order of games does not have' => ['gameOrder.first', 'A', 'gameOrder.first: unknown key.'];

        yield 'an entrant in two groups of one round' => [
            'rounds.0.groups.1.entrants.1',
            'red',
            "rounds: Group 7 has the entrant 'red', who is already in group 'A' of the same round.",
        ];

        yield 'entrants are no list' => ['rounds.0.groups.1.entrants', ['a' => 'red'], 'rounds.0.groups.1.entrants: has to be a list, not array.'];

        yield 'an entrant that is no id' => ['rounds.0.groups.1.entrants.1', 5.5, 'rounds.0.groups.1.entrants.1: has to be a whole number or a text, not 5.5.'];

        yield 'an entrant twice' => ['rounds.0.groups.1.entrants.1', 'green', "rounds.0.groups.1.entrants: Group 7 has the entrant 'green' twice."];

        yield 'too few entrants' => ['rounds.0.groups.1.entrants', ['green'], 'rounds.0.groups.1.entrants: Group 7 needs at least two entrants, it has 1.'];

        yield '22 and "22" in two groups' => ['rounds.0.groups.1.entrants.1', '22', "rounds: Group 7 has the entrant '22', but the plan also has 22."];

        yield 'no ranking rules' => ['rankingRules', self::REMOVED, 'rankingRules: is missing.'];

        yield 'an empty list of ranking rules' => ['rankingRules', [], 'rankingRules: A plan needs at least one ranking rule.'];

        yield 'an unknown ranking rule' => ['rankingRules.1.type', 'coin', "rankingRules.1.type: there is no rule of the type 'coin'."];

        yield 'a pairing as a ranking rule' => [
            'rankingRules.0',
            ['type' => 'round-robin', 'passes' => 1, 'entrantsPerGame' => 2],
            "rankingRules.0.type: the rule 'round-robin' can't be used here.",
        ];

        yield 'a setting that a ranking rule does not have' => ['rankingRules.0.cap', 3, 'rankingRules.0.cap: unknown key.'];

        yield 'a group without its ranking rules' => ['rounds.0.groups.0.rankingRules', self::REMOVED, 'rounds.0.groups.0.rankingRules: is missing.'];

        yield 'a group with an empty list of ranking rules' => [
            'rounds.0.groups.1.rankingRules',
            [],
            'rounds.0.groups.1.rankingRules: Group 7 has an empty list of ranking rules.',
        ];

        yield 'an unknown pairing' => ['rounds.0.groups.0.pairing.type', 'swiss', "rounds.0.groups.0.pairing.type: there is no rule of the type 'swiss'."];

        yield 'a pairing without a type' => ['rounds.0.groups.0.pairing.type', self::REMOVED, 'rounds.0.groups.0.pairing.type: is missing.'];

        yield 'an impossible pairing' => ['rounds.0.groups.0.pairing.passes', 0, 'rounds.0.groups.0.pairing: Everyone has to meet at least once, not 0 times.'];

        yield 'a misspelled pairing setting' => ['rounds.0.groups.0.pairing.pases', 2, 'rounds.0.groups.0.pairing.pases: unknown key.'];

        yield 'games of one' => ['rounds.0.groups.0.pairing.entrantsPerGame', 1, 'rounds.0.groups.0.pairing: A game needs at least two entrants, not 1.'];

        yield 'points without second' => ['rounds.0.groups.0.points.second', self::REMOVED, 'rounds.0.groups.0.points.second: is missing.'];

        yield 'points of a larger game are no list' => ['rounds.0.groups.2.points.largerGames.0', 5, 'rounds.0.groups.2.points.largerGames.0: has to be a list, not 5.'];

        yield 'points of a larger game that is not larger' => [
            'rounds.0.groups.2.points.largerGames.0',
            [3, 2, 0],
            'rounds.0.groups.2.points.largerGames: Points for larger games are for five entrants or more, not 3.',
        ];

        yield 'points without loss' => ['rounds.0.groups.0.points.loss', self::REMOVED, 'rounds.0.groups.0.points.loss: is missing.'];

        yield 'unknown points' => ['rounds.0.groups.0.points.bonus', 1, 'rounds.0.groups.0.points.bonus: unknown key.'];

        yield 'a number for yes or no' => ['rounds.0.groups.0.lowestScoreWins', 0, 'rounds.0.groups.0.lowestScoreWins: has to be true or false, not 0.'];

        yield 'a game is no map' => ['games.0', 'A-1', "games.0: has to be a map, not 'A-1'."];

        yield 'a game id that is no text' => ['games.0.id', 1, 'games.0.id: has to be a text, not 1.'];

        yield 'two games with one id' => ['games.3.id', 'A-1', "games.3.id: the state already has a game 'A-1'."];

        yield 'a game of an unknown group' => ['games.0.group', 'B', "games.0.group: the plan has no group 'B'."];

        yield 'a group id of another type' => ['games.1.group', '7', "games.1.group: the plan has no group '7'."];

        yield 'a spot out of range' => ['games.0.spots.1', 4, 'games.0.spots: a game needs two or more different spots from 0 to 3.'];

        yield 'a negative spot' => ['games.0.spots.0', -1, 'games.0.spots: a game needs two or more different spots from 0 to 3.'];

        yield 'a spot twice' => ['games.0.spots.1', 0, 'games.0.spots: a game needs two or more different spots from 0 to 3.'];

        yield 'a game of one' => ['games.0.spots', [0], 'games.0.spots: a game needs two or more different spots from 0 to 3.'];

        yield 'a spot as text' => ['games.0.spots.0', '0', "games.0.spots.0: has to be a whole number, not '0'."];

        yield 'an unknown key in a game' => ['games.0.entrants', [22, 'blue'], 'games.0.entrants: unknown key.'];

        yield 'a result of an unknown game' => ['results.0.game', 'A-9', "results.0.game: the state has no game 'A-9'."];

        yield 'two results of one game' => ['results.1.game', 'A-1', "results.1.game: the state already has a result of game 'A-1'."];

        yield 'positions for too many' => ['results.0.positions', [1, 2, 3], "results.0.positions: game 'A-1' is for 2 entrants, not 3."];

        yield 'scores for too few' => ['results.0.scores', [3], "results.0.scores: game 'A-1' is for 2 entrants, not 1."];

        yield 'no scores key' => ['results.1.scores', self::REMOVED, 'results.1.scores: is missing.'];

        yield 'impossible positions' => ['results.0.positions', [2, 2], "results.0: Game 'A-1': the positions 2, 2 are impossible."];

        yield 'a score with decimals' => ['results.0.scores.0', 1.5, 'results.0.scores.0: has to be a whole number, not 1.5.'];

        yield 'an unknown key in a result' => ['results.0.winner', 22, 'results.0.winner: unknown key.'];

        yield 'no results' => ['results', self::REMOVED, 'results: is missing.'];
    }

    /**
     * Whatever is changed, the library answers with its own exception, or nothing of the change is lost.
     */
    #[TestWith(['state-version-1'])]
    #[TestWith(['state-version-1-finished-round'])]
    #[TestWith(['state-version-1-settled'])]
    public function testEveryChangedStateIsRefusedOrKeptAsItIs(string $name) : void {
        $example = self::example($name);
        $values = [self::REMOVED, null, true, -1, 0, 1, 999, 1.5, '', 'x', '22', [], [0], [1, 1], ['x' => 1], new stdClass()];
        foreach (self::paths($example) as $path) {
            foreach ($values as $value) {
                $changed = self::change($example, $path, $value);

                try {
                    $saved = Tournament::fromState($changed)->toState();
                } catch (TournamentException) {
                    continue;
                }
                self::assertSame(UpgradedState::of($changed), $saved, $path);
            }
        }
    }

    /**
     * @param array<mixed>             $state
     * @param list<class-string<Rule>> $rules
     */
    private static function assertRefused(array $state, string $message, array $rules = []) : void {
        try {
            Tournament::fromState($state, $rules);
            self::fail('The state was loaded.');
        } catch (TournamentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * @return array<mixed>
     */
    private static function example(string $name = 'state-version-1') : array {
        $json = file_get_contents(__DIR__ . "/fixtures/{$name}.json");
        self::assertIsString($json);
        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);

        return $state;
    }

    /**
     * With deciding games and orders by hand, some of which count.
     *
     * @return array<mixed>
     */
    private static function settledExample() : array {
        return self::example('state-version-1-settled');
    }

    /**
     * In its third round, with a group that got its game from a condition and one that's still open.
     *
     * @return array<mixed>
     */
    private static function openExample() : array {
        return self::example('state-version-1-open');
    }

    /**
     * After its first round was finished.
     *
     * @return array<mixed>
     */
    private static function finishedExample() : array {
        return self::example('state-version-1-finished-round');
    }

    /**
     * @param array<mixed> $state
     *
     * @return array<mixed>
     */
    private static function throughJson(array $state) : array {
        $decoded = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($state, $decoded);

        return $state;
    }

    private static function reload(Tournament $tournament) : Tournament {
        return Tournament::fromState(self::throughJson($tournament->toState()));
    }

    /**
     * @return array<mixed> all that a tournament tells, the groups asked for with the objects of the first plan
     */
    private static function everything(Tournament $tournament, Plan $plan) : array {
        $tables = $results = [];
        foreach ($plan->rounds as $round) {
            foreach ($round->groups as $group) {
                $tables[] = self::standing($tournament->table($group));
                $results[] = [self::ids($tournament->openGames($group)), self::ids($tournament->playedGames($group))];
            }
        }
        foreach ($tournament->games() as $game) {
            $result = $tournament->result($game);
            self::assertTrue($game->allEntrantsKnown());
            foreach ($game->entrants as $entrant) {
                $results[] = [$game->id, $entrant->id(), $result?->position($entrant), $result?->score($entrant)];
            }
        }

        return [$tournament->toState(), $tables, $results];
    }

    /**
     * Scores, scores with positions of their own, or a complete tie without scores.
     */
    private static function randomResult(Game $game, Randomizer $randomizer) : Result {
        $kind = $randomizer->getInt(0, 2);
        $results = [];
        self::assertTrue($game->allEntrantsKnown());
        foreach ($game->entrants as $i => $entrant) {
            $results[] = match ($kind) {
                0       => new SingleResult($entrant, $randomizer->getInt(0, 3)),
                1       => new SingleResult($entrant, $randomizer->getInt(0, 3), $i + 1),
                default => new SingleResult($entrant, position: 1),
            };
        }

        return new Result(...$results);
    }

    /**
     * @return list<array{int|string,int,int,int}> entrant, rank, points and score of every row
     */
    private static function standing(Table $table) : array {
        $rows = [];
        foreach ($table->rows as $row) {
            $rows[] = [$row->entrant->id(), $row->rank, $row->points, $row->score];
        }

        return $rows;
    }

    /**
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_map(static fn (Game $game) : string => $game->id, $games);
    }

    /**
     * @param array<mixed> $data
     *
     * @return iterable<string> the path of every value in the data
     */
    private static function paths(array $data, string $prefix = '') : iterable {
        foreach ($data as $key => $value) {
            yield $prefix . $key;

            if (is_array($value)) {
                yield from self::paths($value, $prefix . $key . '.');
            }
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed> the data with the value at the path replaced, or taken out if it's REMOVED
     */
    private static function change(array $data, string $path, mixed $value) : array {
        [$key, $rest] = explode('.', $path, 2) + [1 => null];
        if (null !== $rest) {
            $inner = $data[$key];
            self::assertIsArray($inner);
            $data[$key] = self::change($inner, $rest, $value);
        } elseif (self::REMOVED !== $value) {
            $data[$key] = $value;
        } elseif (array_is_list($data)) {
            array_splice($data, (int) $key, 1);
        } else {
            unset($data[$key]);
        }

        return $data;
    }

    /**
     * An own pairing: everybody meets the one in the next spot.
     */
    private static function chain(int $first = 0) : Pairing {
        return new readonly class ($first) implements Pairing {
            public function __construct(private int $first = 0) {
                if ($first < 0) {
                    throw new RangeException('A chain cannot start before the first spot.');
                }
            }

            public static function type() : string {
                return 'chain';
            }

            public function toState() : array {
                return ['first' => $this->first];
            }

            public static function fromState(SavedState $state) : static {
                return new self($state->int('first'));
            }

            public function fewestEntrants() : int {
                return 2;
            }

            public function games(int $spots, Randomizer $randomizer) : array {
                $games = [];
                for ($spot = $this->first; $spot < $spots - 1; ++$spot) {
                    $games[] = [$spot, $spot + 1];
                }

                return $games;
            }
        };
    }

    /**
     * An own order of games: the first ones go to the end.
     */
    private static function rotated(int $by) : GameOrder {
        return new readonly class ($by) implements GameOrder {
            public function __construct(private int $by = 0) {}

            public static function type() : string {
                return 'rotated';
            }

            public function toState() : array {
                return ['by' => $this->by];
            }

            public static function fromState(SavedState $state) : static {
                return new self($state->int('by'));
            }

            public function order(array $groups) : array {
                $games = array_merge(...$groups);

                return [...array_slice($games, $this->by), ...array_slice($games, 0, $this->by)];
            }
        };
    }

    private static function otherChain() : Pairing {
        return new readonly class () implements Pairing {
            public static function type() : string {
                return 'chain';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }

            public function fewestEntrants() : int {
                return 2;
            }

            public function games(int $spots, Randomizer $randomizer) : array {
                return [[0, 1]];
            }
        };
    }

    /**
     * An own pairing that takes the name of a built-in one.
     */
    private static function impostor() : Pairing {
        return new readonly class () implements Pairing {
            public static function type() : string {
                return 'round-robin';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }

            public function fewestEntrants() : int {
                return 2;
            }

            public function games(int $spots, Randomizer $randomizer) : array {
                return [[0, 1]];
            }
        };
    }

    /**
     * An own pairing that saves whatever it's given.
     *
     * @param array<string,mixed> $data
     */
    private static function keeping(array $data) : Pairing {
        return new readonly class ($data) implements Pairing {
            /**
             * @param array<string,mixed> $data
             */
            public function __construct(private array $data = []) {}

            public static function type() : string {
                return 'keeping';
            }

            public function toState() : array {
                return $this->data;
            }

            public static function fromState(SavedState $state) : static {
                return new self([
                    'lists' => $state->value('lists'),
                    'map'   => $state->value('map'),
                    'empty' => $state->value('empty'),
                ]);
            }

            public function fewestEntrants() : int {
                return 2;
            }

            public function games(int $spots, Randomizer $randomizer) : array {
                return [[0, 1]];
            }
        };
    }

    /**
     * An own pairing with a fixed list of games.
     *
     * @param list<list<int>> $games
     */
    private static function listed(array $games) : Pairing {
        return new readonly class ($games) implements Pairing {
            /**
             * @param list<list<int>> $games
             */
            public function __construct(private array $games = []) {}

            public static function type() : string {
                return 'listed';
            }

            public function toState() : array {
                return ['games' => array_map(static fn (array $spots) : array => ['spots' => $spots], $this->games)];
            }

            public static function fromState(SavedState $state) : static {
                return new self(
                    array_map(static fn (SavedState $game) : array => $game->ints('spots'), $state->maps('games'))
                );
            }

            public function fewestEntrants() : int {
                return 2;
            }

            public function games(int $spots, Randomizer $randomizer) : array {
                return $this->games;
            }
        };
    }

    private static function notAPairing() : Rule {
        return new readonly class () implements Rule {
            public static function type() : string {
                return 'not-a-pairing';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }
        };
    }
}
