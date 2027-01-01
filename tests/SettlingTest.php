<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\DecidingGames;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\ScorePerGame;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class SettlingTest extends TestCase
{
    public function testARefusalGivesTheOpenGamesAndThenTheLevelEntrants() : void {
        $tournament = self::start();

        $open = self::refusal($tournament);

        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($open->openGames));
        self::assertNull($open->tie);

        $tied = self::refusal(self::tied($tournament));

        self::assertSame([], $tied->openGames);
        self::assertNotNull($tied->tie);
        self::assertSame('A', $tied->tie->group);
        self::assertSame(['red', 'blue'], self::names($tied->tie->entrants));
    }

    public function testAnOrderByHandSettlesATie() : void {
        $tied = self::reload(self::tied(self::start()));
        $tie = self::refusal($tied)->tie;
        self::assertNotNull($tie);

        $settled = self::reload($tied->orderByHand($tie->group, array_reverse($tie->entrants), 'Blue had the longer way.'));

        $table = $settled->table('A');
        self::assertSame([['blue', 1], ['red', 2], ['gold', 3]], self::standing($table));
        self::assertSame([], $table->ties());
        $by = $table->rows[1]->separatedBy;
        self::assertInstanceOf(OrderByHand::class, $by);
        self::assertSame(['A', ['blue', 'red'], 'Blue had the longer way.'], [$by->group, self::names($by->entrants), $by->reason]);
        self::assertSame([], $settled->ordersByHandNotCounting());
        // The tournament it was made from stays as it is
        self::assertSame([['red', 1], ['blue', 1], ['gold', 3]], self::standing($tied->table('A')));

        $finished = self::reload($settled->finishRound());

        self::assertSame(['blue', 'gray'], self::inGroup($finished, 'F'));
        self::assertSame([], $finished->tiesDecidedBySeeding());
        self::assertInstanceOf(OrderByHand::class, $finished->table('A')->rows[1]->separatedBy);
    }

    public function testATieThatOnlyChangesTheOrderCanBeSettledAndIsThenNotReported() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('F', [new Best(2, from: $a)], new RoundRobin())));
        $tied = self::tied(Tournament::start($plan));

        $finished = $tied->orderByHand('A', ['blue', 'red'], 'Fair play.')->finishRound();

        self::assertSame(['blue', 'red'], self::inGroup($finished, 'F'));
        self::assertSame([], $finished->tiesDecidedBySeeding());
    }

    public function testADecidingGameIsOneMoreGameOfTheGroupAndHasToBePlayed() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['pink', 'cyan', 'lime'], new RoundRobin());
        $plan = new Plan(
            new Round($a, $b),
            new Round(new Group('F', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin())),
        );
        $tied = self::play(Tournament::start($plan), ['red' => 2, 'blue' => 2, 'pink' => 1]);
        $before = self::counts($tied->table('A'));

        $added = self::reload($tied->addDecidingGame('A', ['blue', 'red']));

        self::assertSame(['A-1', 'B-1', 'A-2', 'B-2', 'A-3', 'B-3', 'A-4', 'F-1'], self::ids($added->games()));
        $game = $added->games('A')[3];
        self::assertTrue($game->deciding);
        self::assertSame([false, false, false], array_column(array_slice($added->games('A'), 0, 3), 'deciding'));
        self::assertSame(['A', ['blue', 'red']], [$game->group, self::names($game->entrants)]);
        self::assertSame(['A-4'], self::ids($added->playableGames()));
        self::assertSame([], $added->playingFewer('A'));
        $refusal = self::refusal($added);
        self::assertStringContainsString("these games are open: 'A-4'.", $refusal->getMessage());
        self::assertSame(['A-4'], self::ids($refusal->openGames));

        $played = self::reload(self::record($added, 'A-4', ['blue' => 1, 'red' => 0]));

        $table = $played->table('A');
        self::assertSame([['blue', 1], ['red', 2], ['gold', 3]], self::standing($table));
        self::assertInstanceOf(DecidingGames::class, $table->rows[1]->separatedBy);
        // Nothing but the order has changed
        self::assertEqualsCanonicalizing($before, self::counts($table));

        $finished = self::reload($played->finishRound());

        self::assertSame(['blue', 'pink'], self::inGroup($finished, 'F'));
        self::assertSame([], $finished->tiesDecidedBySeeding());
        self::assertSame(['blue', 'red', 'gold'], self::names(array_column($finished->table('A')->rows, 'entrant')));
    }

    public function testAfterADrawnDecidingGameTheyAreStillLevelAndAnotherOneCanBeAdded() : void {
        $drawn = self::record(self::tied(self::start())->addDecidingGame('A', ['red', 'blue']), 'A-4', ['red' => 1, 'blue' => 1]);

        self::assertSame([['red', 1], ['blue', 1], ['gold', 3]], self::standing($drawn->table('A')));
        $tie = self::refusal($drawn)->tie;
        self::assertNotNull($tie);
        self::assertSame(['red', 'blue'], self::names($tie->entrants));

        $again = self::reload($drawn->addDecidingGame('A', $tie->entrants));
        $finished = self::record($again, 'A-5', ['red' => 0, 'blue' => 3])->finishRound();

        self::assertSame(['blue', 'gray'], self::inGroup($finished, 'F'));
    }

    public function testThreeLevelEntrantsAreSeparatedByDecidingGamesLikeByTheDirectEncounter() : void {
        // Every game is drawn, so all three are level
        $tournament = self::play(self::start(), [])
            ->addDecidingGame('A', ['red', 'blue'])
            ->addDecidingGame('A', ['red', 'gold'])
            ->addDecidingGame('A', ['blue', 'gold'])
        ;
        $one = self::record($tournament, 'A-4', ['red' => 0, 'blue' => 1]);

        // Gold hasn't played yet, so nothing is decided between gold and the others
        self::assertSame([['red', 1], ['blue', 1], ['gold', 1]], self::standing($one->table('A')));

        $two = self::record($one, 'A-5', ['red' => 0, 'gold' => 1]);

        self::assertSame([['blue', 1], ['gold', 1], ['red', 3]], self::standing($two->table('A')));
        self::assertSame(['A-6'], self::ids(self::refusal($two)->openGames));

        $three = self::reload(self::record($two, 'A-6', ['blue' => 0, 'gold' => 2]));

        self::assertSame([['gold', 1], ['blue', 2], ['red', 3]], self::standing($three->table('A')));
        self::assertSame(['gold', 'gray'], self::inGroup($three->finishRound(), 'F'));
    }

    public function testDecidingGamesInACircleLeaveThemLevelForAnOrderByHand() : void {
        $circle = self::play(self::start(), [])
            ->addDecidingGame('A', ['red', 'blue'])
            ->addDecidingGame('A', ['blue', 'gold'])
            ->addDecidingGame('A', ['gold', 'red'])
        ;
        $circle = self::record($circle, 'A-4', ['red' => 1, 'blue' => 0]);
        $circle = self::record($circle, 'A-6', ['gold' => 1, 'red' => 0]);
        $circle = self::record($circle, 'A-5', ['blue' => 1, 'gold' => 0]);

        self::assertSame([['red', 1], ['blue', 1], ['gold', 1]], self::standing($circle->table('A')));

        $settled = self::reload($circle->orderByHand('A', ['gold', 'red', 'blue'], 'Youngest first.'));

        self::assertSame([['gold', 1], ['red', 2], ['blue', 3]], self::standing($settled->table('A')));
        self::assertSame(['gold', 'gray'], self::inGroup($settled->finishRound(), 'F'));
    }

    public function testAnOpenDecidingGameStaysRequiredWhileItsEntrantsAreLevelWithoutTheDecidingGames() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('F', [new Best(1, from: $a), 'z'], new RoundRobin())));
        // All three games are drawn, then a beats b and b beats c in deciding games, so the table says a, b, c already
        $tournament = self::play(Tournament::start($plan, 1), [])
            ->addDecidingGame('A', ['a', 'b'])
            ->addDecidingGame('A', ['b', 'c'])
            ->addDecidingGame('A', ['a', 'c'])
        ;
        $tournament = self::record($tournament, 'A-4', ['a' => 1, 'b' => 0]);
        $tournament = self::record($tournament, 'A-5', ['b' => 1, 'c' => 0]);
        self::assertSame([['a', 1], ['b', 2], ['c', 3]], self::standing($tournament->table('A')));
        self::assertSame([], $tournament->decidingGamesNotCounting());

        self::assertSame(['A-6'], self::ids(self::refusal($tournament)->openGames));
        self::assertSame(['a', 'z'], self::inGroup($tournament->removeDecidingGame('A-6')->finishRound(), 'F'));

        // Had c won it, all three would be level again
        $tie = self::refusal(self::record($tournament, 'A-6', ['c' => 1, 'a' => 0]))->tie;
        self::assertSame(['a', 'b', 'c'], self::names($tie->entrants ?? []));
    }

    /**
     * The condition takes the third of the table, as the other rule does, so no order can fill the second round.
     *
     * @param list<string> $order
     */
    #[TestWith([['a', 'b', 'c']])]
    #[TestWith([['b', 'a', 'c']])]
    public function testARankConditionThatNoOrderCanSatisfyIsRefusedWithTheEntrantWhoWouldMoveTwice(array $order) : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        $b = new Group('B', [Best::rank(3, $a), Matching::all($a, Column::Rank->atLeast(3))], new RoundRobin());
        $tied = self::play(Tournament::start(new Plan(new Round($a), new Round($b)), 1), []);

        $refusal = self::refusal($tied->orderByHand('A', $order, 'Coin.'));

        self::assertSame(
            "Round 1 can't be finished: the entrant 'c' would move into group 'B' twice. Change the rules of the rounds "
            . 'ahead with changePlan(), so that only one of them takes the entrant; a round that has started is first '
            . 'reopened with reopenRound().',
            $refusal->getMessage(),
        );
        self::assertNull($refusal->tie);
    }

    public function testATieThatTakesAnEntrantTwiceByARankConditionIsNamedAsAnOrderCanSettleIt() : void {
        $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
        // Level, all three have rank 1, so the second one of the table is taken twice
        $plan = new Plan(new Round($a), new Round(
            new Group('T', [Matching::all($a, Column::Rank->atMost(1)), 'y'], new RoundRobin()),
            new Group('U', [Best::rank(2, from: $a), 'z'], new RoundRobin()),
        ));
        $tied = self::play(Tournament::start($plan, 1), []);

        $tie = self::refusal($tied)->tie;

        self::assertSame(['a', 'b', 'c'], self::names($tie->entrants ?? []));
        $finished = $tied->orderByHand('A', ['c', 'a', 'b'], 'Coin.')->finishRound();
        self::assertSame(['c', 'y'], self::inGroup($finished, 'T'));
        self::assertSame(['a', 'z'], self::inGroup($finished, 'U'));
    }

    public function testOneDecidingGameOfAllWhoAreLevel() : void {
        $tournament = self::play(self::start(), [])->addDecidingGame('A', ['red', 'blue', 'gold']);
        $played = self::record($tournament, 'A-4', ['red' => 1, 'blue' => 3, 'gold' => 2]);

        self::assertSame([['blue', 1], ['gold', 2], ['red', 3]], self::standing($played->table('A')));
    }

    public function testAnOrderByHandComesAfterTheDecidingGames() : void {
        $tournament = self::play(self::start(), [])->addDecidingGame('A', ['red', 'blue', 'gold']);
        // Gold wins, the other two draw
        $played = self::record($tournament, 'A-4', ['red' => 1, 'blue' => 1, 'gold' => 2]);

        self::assertRefused(
            static fn () : Tournament => $played->orderByHand('A', ['red', 'blue', 'gold'], 'All of them.'),
            "Group 'A': 'red' and 'blue' and 'gold' aren't level.",
        );
        $table = $played->orderByHand('A', ['blue', 'red'], 'Blue was there first.')->table('A');

        self::assertSame([['gold', 1], ['blue', 2], ['red', 3]], self::standing($table));
        self::assertSame(
            [null, DecidingGames::class, OrderByHand::class],
            array_map(static fn (TableRow $row) : ?string => null === $row->separatedBy ? null : $row->separatedBy::class, $table->rows),
        );
    }

    public function testADecidingGameComesBeforeAnOrderByHandThatWasSetAlready() : void {
        $settled = self::tied(self::start())->orderByHand('A', ['blue', 'red'], 'For now.');

        $added = $settled->addDecidingGame('A', ['red', 'blue']);

        // It was added, so it has to be played or taken away again
        self::assertSame(['A-4'], self::ids(self::refusal($added)->openGames));
        self::assertSame(['blue', 'gray'], self::inGroup($added->removeDecidingGame('A-4')->finishRound(), 'F'));

        $played = self::record($added, 'A-4', ['red' => 1, 'blue' => 0]);

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($played->table('A')));
        self::assertCount(1, $played->ordersByHandNotCounting());
    }

    #[DataProvider('sizes')]
    public function testDecidingGamesChangeNothingButTheOrder(int $entrants) : void {
        $names = range(1, $entrants);
        $a = new Group('A', $names, new RoundRobin());
        // Every game is drawn, so everyone is level
        $tournament = self::play(Tournament::start(new Plan(new Round($a)), 2027), []);
        $before = self::counts($tournament->table($a));
        $fewer = $tournament->playingFewer($a);
        foreach ($names as $first) {
            foreach (range($first + 1, $entrants + 1) as $second) {
                if ($second <= $entrants) {
                    $tournament = $tournament->addDecidingGame($a, [$first, $second]);
                }
            }
        }
        // The higher id always wins
        foreach ($tournament->playableGames() as $game) {
            $tournament = self::record($tournament, $game->id, [
                (string) self::names($game->entrants)[0] => 0,
                (string) self::names($game->entrants)[1] => 1,
            ]);
        }

        $table = self::reload($tournament)->table($a);

        self::assertSame(array_reverse($names), self::names(array_column($table->rows, 'entrant')));
        self::assertSame(range(1, $entrants), array_column($table->rows, 'rank'));
        self::assertEqualsCanonicalizing($before, self::counts($table));
        self::assertEquals($fewer, $tournament->playingFewer($a));
        self::assertTrue($tournament->finishRound()->isOver());
    }

    /**
     * @return iterable<string,array{int}>
     */
    public static function sizes() : iterable {
        for ($entrants = 2; $entrants <= 9; ++$entrants) {
            yield "{$entrants} entrants" => [$entrants];
        }
    }

    public function testDrawingByLotAsTheLastRuleNeedsNothingElse() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('F', [new Best(1, from: $a), 'gray'], new RoundRobin())))
            ->withRankingRules(new PointsPerGame(), new ScorePerGame(), new DrawingByLot())
        ;
        $tournament = self::reload(self::tied(Tournament::start($plan, 2027)));

        self::assertSame([], $tournament->table('A')->ties());
        self::assertRefused(
            static fn () : Tournament => $tournament->addDecidingGame('A', ['red', 'blue']),
            "Group 'A': 'red' and 'blue' aren't level.",
        );
        $finished = $tournament->finishRound();

        self::assertContains(self::inGroup($finished, 'F')[0], ['red', 'blue']);
        self::assertSame([], $finished->tiesDecidedBySeeding());
    }

    /**
     * @param list<string> $entrants
     */
    #[TestWith([['red', 'gold'], 'Reason', "Group 'A': 'red' and 'gold' aren't level."])]
    #[TestWith([['red', 'blue'], '', "Group 'A': an order by hand needs a reason."])]
    #[TestWith([['red', 'blue'], " \n ", "Group 'A': an order by hand needs a reason."])]
    #[TestWith([['red'], 'Reason', "Group 'A': it takes two or more entrants, not 1."])]
    #[TestWith([['red', 'red'], 'Reason', "Group 'A': the entrant 'red' is named twice."])]
    #[TestWith([['red', 'gray'], 'Reason', "Group 'A' has no entrant 'gray'."])]
    public function testRefusesAnOrderByHand(array $entrants, string $reason, string $message) : void {
        $tournament = self::tied(self::start());

        self::assertRefused(static fn () : Tournament => $tournament->orderByHand('A', $entrants, $reason), $message);
    }

    /**
     * @param list<int|string> $entrants
     */
    #[TestWith([[5, 6], "Group 'A' has no entrant 5."])]
    #[TestWith([['5', '6'], "Group 'A' has no entrant '5'."])]
    public function testRefusalsShowIdsAsTheyWereGiven(array $entrants, string $message) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', [1, 2], new RoundRobin()))));

        self::assertRefused(static fn () : Tournament => $tournament->orderByHand('A', $entrants, 'x'), $message);
    }

    public function testAnOrderByHandNeedsAllWhoAreLevel() : void {
        $tournament = self::play(self::start(), []);

        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand('A', ['red', 'blue'], 'Reason'),
            "Group 'A': an order by hand needs all who are level, also 'gold', not only 'red' and 'blue'.",
        );
    }

    /**
     * @param list<string> $entrants
     */
    #[TestWith([['red', 'gold'], "Group 'A': 'red' and 'gold' aren't level."])]
    #[TestWith([['red'], "Group 'A': it takes two or more entrants, not 1."])]
    #[TestWith([['blue', 'blue'], "Group 'A': the entrant 'blue' is named twice."])]
    #[TestWith([['red', 'gray'], "Group 'A' has no entrant 'gray'."])]
    public function testRefusesADecidingGame(array $entrants, string $message) : void {
        $tournament = self::tied(self::start());

        self::assertRefused(static fn () : Tournament => $tournament->addDecidingGame('A', $entrants), $message);
    }

    public function testRefusesADecidingGameThatTheGroupHasNoPointsFor() : void {
        $tournament = self::play(Tournament::start(new Plan(new Round(new Group('A', range(1, 5), new RoundRobin())))), []);

        self::assertRefused(
            static fn () : Tournament => $tournament->addDecidingGame('A', range(1, 5)),
            "Group 'A': game 'A-11': There are no points for a game of 5 entrants",
        );
    }

    public function testACorrectionThatBreaksTheTieEndsTheOrderByHandUntilTheTieIsBack() : void {
        $tied = self::tied(self::start());
        $settled = $tied->orderByHand('A', ['blue', 'red'], 'Fair play.');

        // Red has beaten blue after all
        $corrected = self::reload(self::between($settled, ['red' => 3, 'blue' => 2]));

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($corrected->table('A')));
        self::assertInstanceOf(PointsPerGame::class, $corrected->table('A')->rows[1]->separatedBy);
        self::assertSame([['A', ['blue', 'red'], 'Fair play.']], self::orders($corrected->ordersByHandNotCounting()));
        self::assertSame(['red', 'gray'], self::inGroup($corrected->finishRound(), 'F'));

        $back = self::reload(self::between($corrected, ['red' => 2, 'blue' => 2]));

        self::assertSame([], $back->ordersByHandNotCounting());
        self::assertSame(['blue', 'gray'], self::inGroup($back->finishRound(), 'F'));
    }

    public function testAnOrderByHandDoesNotCountWhenSomebodyElseIsLevelToo() : void {
        $settled = self::tied(self::start())->orderByHand('A', ['blue', 'red'], 'Fair play.');

        $all = self::reload(self::play($settled, []));

        self::assertSame([['red', 1], ['blue', 1], ['gold', 1]], self::standing($all->table('A')));
        self::assertSame([['A', ['blue', 'red'], 'Fair play.']], self::orders($all->ordersByHandNotCounting()));
        $tie = self::refusal($all)->tie;
        self::assertNotNull($tie);
        self::assertSame(['red', 'blue', 'gold'], self::names($tie->entrants));

        $three = $all->orderByHand('A', ['gold', 'blue', 'red'], 'Youngest first.');

        self::assertSame(['gold', 'gray'], self::inGroup($three->finishRound(), 'F'));
        // Each counts for its own tie
        $back = self::tied($three);
        self::assertSame([['A', ['gold', 'blue', 'red'], 'Youngest first.']], self::orders($back->ordersByHandNotCounting()));
        self::assertSame(['blue', 'gray'], self::inGroup($back->finishRound(), 'F'));
    }

    public function testANewOrderOfTheSameEntrantsReplacesTheEarlierOne() : void {
        $settled = self::tied(self::start())
            ->orderByHand('A', ['blue', 'red'], 'Fair play.')
            ->orderByHand('A', ['red', 'blue'], 'A mistake, sorry.')
        ;

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($settled->table('A')));
        self::assertSame([], $settled->ordersByHandNotCounting());
        self::assertSame(
            [['type' => 'orderByHand', 'group' => 'A', 'entrants' => ['red', 'blue'], 'reason' => 'A mistake, sorry.']],
            $settled->toState()['changes'],
        );
    }

    public function testADecidingGameOfEntrantsWhoAreNoLongerLevelDoesNotHaveToBePlayed() : void {
        $added = self::tied(self::start())->addDecidingGame('A', ['red', 'blue']);

        $corrected = self::reload(self::between($added, ['red' => 3, 'blue' => 2]));

        self::assertSame(['A-4'], self::ids($corrected->decidingGamesNotCounting()));
        self::assertSame(['A-4'], self::ids($corrected->playableGames()));
        $finished = self::reload($corrected->finishRound());
        self::assertSame(['red', 'gray'], self::inGroup($finished, 'F'));
        // It can't be played anymore
        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($finished->games('A')));
        self::assertSame(['F-1'], self::ids($finished->openGames()));
        // And its id stays taken
        self::assertSame([['group' => 'A', 'last' => 4]], $finished->toState()['gameNumbers']);

        $back = self::between($corrected, ['red' => 2, 'blue' => 2]);

        self::assertSame([], $back->decidingGamesNotCounting());
        self::assertSame(['A-4'], self::ids(self::refusal($back)->openGames));
    }

    public function testTheResultOfADecidingGameDoesNotMatterOnceTheyAreNoLongerLevel() : void {
        $played = self::record(self::tied(self::start())->addDecidingGame('A', ['red', 'blue']), 'A-4', ['red' => 0, 'blue' => 1]);

        $corrected = self::reload(self::between($played, ['red' => 3, 'blue' => 2]));

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($corrected->table('A')));
        self::assertSame(['A-4'], self::ids($corrected->decidingGamesNotCounting()));
        $finished = self::reload($corrected->finishRound());
        self::assertSame(['red', 'gray'], self::inGroup($finished, 'F'));
        self::assertSame(['A-1', 'A-2', 'A-3', 'A-4'], self::ids($finished->playedGames('A')));

        $back = self::between($corrected, ['red' => 2, 'blue' => 2]);

        self::assertSame(['blue', 'gray'], self::inGroup($back->finishRound(), 'F'));
    }

    public function testAnOpenDecidingGameCanBeRemovedAndItsIdIsNeverUsedAgain() : void {
        $added = self::tied(self::start())->addDecidingGame('A', ['red', 'blue']);

        $removed = self::reload($added->removeDecidingGame($added->games('A')[3]));

        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($removed->games('A')));
        self::assertSame(['A-1', 'A-2', 'A-3', 'A-4', 'F-1'], self::ids($added->games()));
        self::assertSame(['A-1', 'A-2', 'A-3', 'A-5', 'F-1'], self::ids($removed->addDecidingGame('A', ['red', 'blue'])->games()));
    }

    public function testRefusesToRemoveAnythingButAnOpenDecidingGame() : void {
        $added = self::tied(self::start())->addDecidingGame('A', ['red', 'blue']);
        $played = self::record($added, 'A-4', ['red' => 1, 'blue' => 0]);

        self::assertRefused(
            static fn () : Tournament => $added->removeDecidingGame('A-1'),
            "Game 'A-1' isn't a deciding game, only those can be removed.",
        );
        self::assertRefused(
            static fn () : Tournament => $played->removeDecidingGame('A-4'),
            "Game 'A-4' has a result, which has to be removed first.",
        );
        self::assertRefused(
            static fn () : Tournament => $added->removeDecidingGame('A-9'),
            "The tournament has no game 'A-9'.",
            UnknownGameException::class,
        );
        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($played->removeResult('A-4')->removeDecidingGame('A-4')->games('A')));
    }

    public function testOnlyTiesOfTheCurrentRoundCanBeSettled() : void {
        $tournament = self::tied(self::start());
        $later = "Group 'F' is in round 2, which hasn't started: round 1 has to be finished first.";

        self::assertRefused(static fn () : Tournament => $tournament->orderByHand('F', ['red', 'gray'], 'Reason'), $later);
        self::assertRefused(static fn () : Tournament => $tournament->addDecidingGame('F', ['red', 'gray']), $later);

        $finished = $tournament->addDecidingGame('A', ['red', 'blue']);
        $finished = self::record($finished, 'A-4', ['red' => 1, 'blue' => 0])->finishRound();
        $done = "Group 'A' is in round 1, which is finished: its ties can't be settled anymore.";

        self::assertRefused(static fn () : Tournament => $finished->orderByHand('A', ['red', 'blue'], 'Reason'), $done);
        self::assertRefused(static fn () : Tournament => $finished->addDecidingGame('A', ['red', 'blue']), $done);
        self::assertRefused(static fn () : Tournament => $finished->removeDecidingGame('A-4'), $done);
        self::assertRefused(
            static fn () : Tournament => self::record($finished, 'A-4', ['red' => 0, 'blue' => 1]),
            "Game 'A-4' is in round 1, which is finished: its result can't be changed anymore.",
            InvalidResultException::class,
        );
    }

    private static function start() : Tournament {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('F', [new Best(1, from: $a), 'gray'], new RoundRobin())));

        return Tournament::start($plan, 2027);
    }

    /**
     * Red and blue draw and both beat gold.
     */
    private static function tied(Tournament $tournament) : Tournament {
        return self::play($tournament, ['red' => 2, 'blue' => 2, 'pink' => 1]);
    }

    /**
     * Records every game of the plan's pairings in the current round, again if it has a result: the higher score wins,
     * those who aren't named score nothing.
     *
     * @param array<int> $scores by entrant
     */
    private static function play(Tournament $tournament, array $scores) : Tournament {
        foreach ($tournament->games() as $game) {
            if (!$game->deciding && in_array($game->group, ['A', 'B'], true)) {
                self::assertTrue($game->allEntrantsKnown());
                $given = [];
                foreach ($game->entrants as $entrant) {
                    $given[$entrant->id()] = $scores[$entrant->id()] ?? 0;
                }
                $tournament = self::record($tournament, $game->id, $given);
            }
        }

        return $tournament;
    }

    /**
     * Records the game of the pairing between exactly these two again.
     *
     * @param array<string,int> $scores by entrant
     */
    private static function between(Tournament $tournament, array $scores) : Tournament {
        $game = array_find(
            $tournament->games('A'),
            static fn (Game $game) : bool => !$game->deciding && $game->allEntrantsKnown()
                && [] === array_diff(self::names($game->entrants), array_keys($scores)),
        );
        self::assertNotNull($game);

        return self::record($tournament, $game->id, $scores);
    }

    /**
     * @param array<int> $scores by entrant
     */
    private static function record(Tournament $tournament, string $game, array $scores) : Tournament {
        $singles = [];
        foreach ($scores as $entrant => $score) {
            $singles[] = new SingleResult($entrant, $score);
        }

        return $tournament->record($game, new Result(...$singles));
    }

    private static function refusal(Tournament $tournament) : CannotFinishRoundException {
        try {
            $finished = $tournament->finishRound();
        } catch (CannotFinishRoundException $e) {
            return $e;
        }
        self::fail(sprintf('The round was finished, %d games are open.', count($finished->openGames())));
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $decoded = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($state, $decoded);

        return Tournament::fromState($decoded);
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
     * @param array<mixed> $entrants
     *
     * @return list<int|string>
     */
    private static function names(array $entrants) : array {
        return array_values(
            array_map(
                static function (mixed $entrant) : int|string {
                    self::assertInstanceOf(Entrant::class, $entrant);

                    return $entrant->id();
                },
                $entrants,
            ),
        );
    }

    /**
     * @return list<int|string>
     */
    private static function inGroup(Tournament $tournament, string $group) : array {
        return self::names($tournament->games($group)[0]->entrants);
    }

    /**
     * @return list<array{int|string,int}>
     */
    private static function standing(Table $table) : array {
        return array_map(static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank], $table->rows);
    }

    /**
     * @return list<list<int|string>> everything that's counted from games, of every row
     */
    private static function counts(Table $table) : array {
        return array_map(
            static fn (TableRow $row) : array => [
                $row->entrant->id(),
                $row->games,
                $row->wins,
                $row->seconds,
                $row->thirds,
                $row->draws,
                $row->losses,
                $row->points,
                $row->score,
            ],
            $table->rows,
        );
    }

    /**
     * @param list<OrderByHand> $orders
     *
     * @return list<array{null|int|string,list<int|string>,string}>
     */
    private static function orders(array $orders) : array {
        return array_map(
            static fn (OrderByHand $order) : array => [$order->group, self::names($order->entrants), $order->reason],
            $orders,
        );
    }

    /**
     * @param Closure():mixed                   $action
     * @param class-string<TournamentException> $class
     */
    private static function assertRefused(Closure $action, string $message, string $class = InvalidSettlementException::class) : void {
        try {
            $action();
            self::fail('Nothing was refused.');
        } catch (TournamentException $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
