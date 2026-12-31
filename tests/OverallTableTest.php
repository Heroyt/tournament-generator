<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidTableException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\GotFurther;
use TournamentGenerator\Ranking\LevelEntrants;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\ScorePerGame;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Tables over several groups. Rows are compared as [entrant, rank, games, points, score, what separated it].
 *
 * @internal
 */
#[CoversNothing]
final class OverallTableTest extends TestCase
{
    private const array GROUP_GAMES = [
        ['lions' => 2, 'bears' => 0],
        ['lions' => 3, 'wolves' => 0],
        ['bears' => 1, 'wolves' => 0],
        ['hawks' => 4, 'owls' => 1],
        ['hawks' => 2, 'crows' => 0],
        ['owls' => 3, 'crows' => 2],
    ];

    private const array SEMI_FINALS = [['lions' => 1, 'owls' => 2], ['hawks' => 3, 'bears' => 1]];

    private const array FINAL = [['owls' => 2, 'hawks' => 1]];

    public function testTheFinalRankingOfGroupsSemiFinalsAndAFinal() : void {
        $tournament = Tournament::start(self::cup(), seed: 1);
        $tournament = self::results($tournament, self::GROUP_GAMES)->finishRound();
        $tournament = self::results($tournament, self::SEMI_FINALS)->finishRound();
        $tournament = self::results($tournament, self::FINAL);

        $expected = [
            // The winner of the final first, although the other finalist has scored more in as many games
            ['owls', 1, 4, 9, 8, null],
            ['hawks', 2, 4, 9, 10, GotFurther::class],
            // Out in different semi-finals: points per game
            ['lions', 3, 3, 6, 6, GotFurther::class],
            ['bears', 4, 3, 3, 2, PointsPerGame::class],
            // Out in different groups: level on points, so the score per game
            ['crows', 5, 2, 0, 2, GotFurther::class],
            ['wolves', 6, 2, 0, 0, ScorePerGame::class],
        ];
        self::assertSame($expected, self::rows($tournament->tableOver()));
        self::assertSame([], $tournament->tableOver()->ties());
        self::assertSame($expected, self::rows($tournament->finishRound()->tableOver()));
    }

    public function testTheTableOfTheWholeTournamentInTheMiddleOfIt() : void {
        $tournament = Tournament::start(self::cup(), seed: 1);

        $before = $tournament->tableOver();
        self::assertSame([['lions', 'bears', 'wolves', 'hawks', 'owls', 'crows']], self::ties($before));

        // All in the same round: of every group the best one left is compared, and the best of those comes next
        $tournament = self::results($tournament, self::GROUP_GAMES);
        self::assertSame(
            [
                ['hawks', 1, 2, 6, 6, null],
                ['lions', 2, 2, 6, 5, ScorePerGame::class],
                ['owls', 3, 2, 3, 4, PointsPerGame::class],
                ['bears', 4, 2, 3, 1, ScorePerGame::class],
                ['crows', 5, 2, 0, 2, PointsPerGame::class],
                ['wolves', 6, 2, 0, 0, ScorePerGame::class],
            ],
            self::rows($tournament->tableOver()),
        );

        // The semi-finals aren't played yet, but those who wait in them have got further
        $tournament = $tournament->finishRound();
        self::assertSame(
            [
                ['hawks', 1, 2, 6, 6, null],
                ['lions', 2, 2, 6, 5, ScorePerGame::class],
                ['owls', 3, 2, 3, 4, PointsPerGame::class],
                ['bears', 4, 2, 3, 1, ScorePerGame::class],
                ['crows', 5, 2, 0, 2, GotFurther::class],
                ['wolves', 6, 2, 0, 0, ScorePerGame::class],
            ],
            self::rows($tournament->tableOver()),
        );

        $tournament = self::results($tournament, self::SEMI_FINALS)->finishRound();
        self::assertSame(
            [
                ['hawks', 1, 3, 9, 9, null],
                ['owls', 2, 3, 6, 6, PointsPerGame::class],
                ['lions', 3, 3, 6, 6, GotFurther::class],
                ['bears', 4, 3, 3, 2, PointsPerGame::class],
                ['crows', 5, 2, 0, 2, GotFurther::class],
                ['wolves', 6, 2, 0, 0, ScorePerGame::class],
            ],
            self::rows($tournament->tableOver()),
        );
    }

    public function testATableOverAWholeRoundOrAnyGroupsAddsUpTheirGamesByThePlansRules() : void {
        $plan = self::cup();
        $tournament = self::results(Tournament::start($plan, seed: 1), self::GROUP_GAMES)->finishRound();
        $tournament = self::results($tournament, self::SEMI_FINALS)->finishRound();
        $tournament = self::results($tournament, self::FINAL);

        $semiFinals = $tournament->tableOver($plan->rounds[1]);
        self::assertSame(
            [
                ['hawks', 1, 1, 3, 3, null],
                ['owls', 2, 1, 3, 2, ScorePerGame::class],
                ['lions', 3, 1, 0, 1, PointsPerGame::class],
                ['bears', 3, 1, 0, 1, null],
            ],
            self::rows($semiFinals),
        );
        self::assertSame([['lions', 'bears']], self::ties($semiFinals));

        // Who got further doesn't count unless it's asked for, so the unbeaten of group A are above the cup winners
        $chosen = [
            ['lions', 1, 2, 6, 5, null],
            ['owls', 2, 1, 3, 2, ScorePerGame::class],
            ['bears', 3, 2, 3, 1, PointsPerGame::class],
            ['hawks', 4, 1, 0, 1, PointsPerGame::class],
            ['wolves', 5, 2, 0, 0, ScorePerGame::class],
        ];
        self::assertSame($chosen, self::rows($tournament->tableOver(['A', 'final'])));
        self::assertSame($chosen, self::rows($tournament->tableOver([$plan->rounds[2]->groups[0], $plan->rounds[0]->groups[0]])));

        // One row for those who have played in several of the chosen groups
        $lions = self::row($tournament->tableOver(['A', 'S1']), 'lions');
        self::assertSame([3, 2, 1, 6, 6], [$lions->games, $lions->wins, $lions->losses, $lions->points, $lions->score]);
    }

    public function testTheCallerCanGiveTheRankingRulesOfTheTable() : void {
        $plan = self::cup();
        $tournament = self::results(Tournament::start($plan, seed: 1), self::GROUP_GAMES)->finishRound();
        $tournament = self::results($tournament, self::SEMI_FINALS)->finishRound();
        $tournament = self::results($tournament, self::FINAL);

        // Only these rules, so who got further doesn't count
        $table = $tournament->tableOver(rankingRules: [new TotalScore()]);
        self::assertSame(['hawks', 'lions', 'owls', 'crows', 'bears', 'wolves'], self::order($table));
        self::assertSame([['lions', 'owls']], self::ties($table));
        // Nothing of it stays
        self::assertSame('owls', self::order($tournament->tableOver())[0]);

        // A plan that places the rule itself gets it where it wants it
        $placed = Tournament::start(self::cup()->withRankingRules(new ScorePerGame(), new GotFurther()), seed: 1);
        $placed = self::results($placed, self::GROUP_GAMES)->finishRound();
        $placed = self::results($placed, self::SEMI_FINALS)->finishRound();
        $placed = self::results($placed, self::FINAL);

        self::assertSame(['hawks', 'owls', 'lions', 'crows', 'bears', 'wolves'], self::order($placed->tableOver()));
    }

    public function testTheFinalIsFurtherThanTheGameForThirdPlace() : void {
        $tournament = self::results(Tournament::start(self::playOffs()), [['a' => 1, 'd' => 0], ['b' => 1, 'c' => 0]])
            ->finishRound()
        ;
        $tournament = self::results($tournament, [['a' => 1, 'b' => 0], ['d' => 9, 'c' => 8]]);

        // The winner of the game for third place has scored far more than the loser of the final
        self::assertSame(
            [
                ['a', 1, 2, 6, 2, null],
                ['b', 2, 2, 3, 1, GotFurther::class],
                ['d', 3, 2, 3, 9, GotFurther::class],
                ['c', 4, 2, 0, 8, GotFurther::class],
            ],
            self::rows($tournament->tableOver()),
        );
    }

    public function testATieSettledByHandCountsAsTheOrderInWhichTheyMovedOn() : void {
        $tournament = self::results(Tournament::start(self::playOffs()), [['a' => 1, 'd' => 1], ['b' => 1, 'c' => 0]])
            ->orderByHand('S1', ['d', 'a'], 'coin toss')
            ->finishRound()
        ;
        $tournament = self::results($tournament, [['d' => 1, 'b' => 0], ['a' => 9, 'c' => 0]]);

        // d and a share the first rank in their semi-final, but only d moved on into the final
        self::assertSame(['d', 'b', 'a', 'c'], self::order($tournament->tableOver()));
    }

    public function testGoldSilverAndBronzeStayInThatOrderOverFurtherRounds() : void {
        $a = new Group('A', ['a', 'c', 'e', 'g', 'i', 'k'], new RoundRobin());
        $b = new Group('B', ['b', 'd', 'f', 'h', 'j', 'l'], new RoundRobin());
        $gold = new Group('gold', [new Best(2, $a), new Best(2, $b)], new RoundRobin());
        $silver = new Group('silver', [Best::ranks(3, 4, $a), Best::ranks(3, 4, $b)], new RoundRobin());
        $bronze = new Group('bronze', [new Rest($a, $b)], new RoundRobin());
        $plan = new Plan(
            new Round($a, $b),
            new Round($bronze, $silver, $gold),
            new Round(
                new Group('silver 3', [Best::ranks(3, 4, $silver)], new RoundRobin()),
                new Group('silver 1', [new Best(2, $silver)], new RoundRobin()),
                new Group('gold 3', [Best::ranks(3, 4, $gold)], new RoundRobin()),
                new Group('gold 1', [new Best(2, $gold)], new RoundRobin()),
            ),
        );
        $margins = ['silver' => 9, 'bronze' => 9, 'silver 1' => 9, 'silver 3' => 9];
        $tournament = self::playRound(Tournament::start($plan), $margins)->finishRound();
        $tournament = self::playRound($tournament, $margins)->finishRound();

        self::assertSame(range('a', 'l'), self::order($tournament->tableOver()));
        $tournament = self::playRound($tournament, $margins);
        self::assertSame(range('a', 'l'), self::order($tournament->tableOver()));
        self::assertSame([], $tournament->tableOver()->ties());
        // The best of silver stays behind the last of gold, although it has won more of its games
        $plain = self::order($tournament->tableOver(rankingRules: [new PointsPerGame(), new ScorePerGame()]));
        self::assertLessThan(array_search('d', $plain, true), array_search('e', $plain, true));
    }

    public function testCrosswiseSemiFinalsAreEquallyFarAndAboveThePlacesFiveToEight() : void {
        $a = new Group('A', ['a', 'c', 'e', 'g'], new RoundRobin());
        $b = new Group('B', ['b', 'd', 'f', 'h'], new RoundRobin());
        $first = new Group('S1', [new Best(1, $a), Best::rank(2, $b)], new RoundRobin());
        $second = new Group('S2', [new Best(1, $b), Best::rank(2, $a)], new RoundRobin());
        $places = new Group('5-8', [Best::ranks(3, 4, $a), Best::ranks(3, 4, $b)], new RoundRobin());
        $plan = new Plan(
            new Round($a, $b),
            new Round($places, $first, $second),
            new Round(
                new Group('7', [Best::ranks(3, 4, $places)], new RoundRobin()),
                new Group('5', [new Best(2, $places)], new RoundRobin()),
                new Group('3', [Best::rank(2, $first), Best::rank(2, $second)], new RoundRobin()),
                new Group('final', [new Best(1, $first), new Best(1, $second)], new RoundRobin()),
            ),
        );
        $margins = ['5-8' => 9, '5' => 9, '7' => 9];
        $tournament = self::playRound(Tournament::start($plan), $margins)->finishRound();
        $tournament = self::playRound($tournament, $margins);

        // The semi-finals are level with each other: the winners, and then the losers
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], self::order($tournament->tableOver()));
        self::assertSame([['a', 'b'], ['c', 'd']], self::ties($tournament->tableOver()));

        $tournament = self::playRound($tournament->finishRound(), $margins);
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], self::order($tournament->tableOver()));
        self::assertSame([], $tournament->tableOver()->ties());
    }

    public function testADoubleChainKeepsTheGroupsOfTheWinnersAboveThoseOfTheLosers() : void {
        $margins = ['M1' => 9, 'M2' => 9, 'N1' => 9, 'N2' => 9];
        $tournament = self::playRound(Tournament::start(self::doubleChain()), $margins)->finishRound();
        $tournament = self::playRound($tournament, $margins)->finishRound();
        $tournament = self::playRound($tournament, $margins);

        // The loser of the winners' final b is above d and c, who have won as often and scored more
        self::assertSame(
            [['a', 1], ['b', 2], ['d', 3], ['c', 3], ['e', 5], ['f', 5], ['h', 7], ['g', 7]],
            self::ranks($tournament->tableOver()),
        );

        for ($round = 4; $round <= 6; ++$round) {
            $tournament = self::playRound($tournament->finishRound(), $margins);
        }
        self::assertSame(
            [['a', 1], ['b', 2], ['c', 3], ['d', 4], ['e', 5], ['f', 5], ['h', 7], ['g', 7]],
            self::ranks($tournament->tableOver()),
        );
    }

    public function testGroupsFedInACircleOfBetterPlacesAreEquallyFar() : void {
        $a = new Group('A', ['a', 'd'], new RoundRobin());
        $b = new Group('B', ['b', 'e'], new RoundRobin());
        $c = new Group('C', ['c', 'f'], new RoundRobin());
        // Each of these three has a better and a worse rank of the same group than the next one
        $plan = new Plan(
            new Round($a, $b, $c),
            new Round(
                new Group('G', [new Best(1, $a), Best::rank(2, $b)], new RoundRobin()),
                new Group('H', [new Best(1, $b), Best::rank(2, $c)], new RoundRobin()),
                new Group('K', [new Best(1, $c), Best::rank(2, $a)], new RoundRobin()),
            ),
        );
        $margins = ['H' => 5, 'K' => 3];
        $tournament = self::playRound(Tournament::start($plan), $margins)->finishRound();
        $tournament = self::playRound($tournament, $margins);

        self::assertSame(['b', 'c', 'a', 'd', 'e', 'f'], self::order($tournament->tableOver()));
        self::assertSame([['d', 'e', 'f']], self::ties($tournament->tableOver()));
    }

    public function testAnOwnRuleSeesHowFarEveryoneGot() : void {
        $tournament = self::results(Tournament::start(self::playOffs()), [['a' => 1, 'd' => 0], ['b' => 1, 'c' => 0]])
            ->finishRound()
        ;

        $table = $tournament->tableOver(rankingRules: [self::leastFar()]);

        self::assertSame(['d', 'c', 'a', 'b'], self::order($table));
        self::assertSame([['d', 'c'], ['a', 'b']], self::ties($table));
    }

    public function testEveryGroupsOwnPointsCountForItsGamesAndMovingOnEarnsNothing() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin(), new Points(win: 5, loss: 1));
        $b = new Group('B', ['gold', 'gray'], new RoundRobin());
        $final = new Group('F', [new Best(1, $a), new Best(1, $b)], new RoundRobin(), new Points(win: 100, loss: 10));
        $tournament = Tournament::start(new Plan(new Round($a, $b), new Round($final)));
        $tournament = self::results($tournament, [['red' => 1, 'blue' => 0], ['gold' => 1, 'gray' => 0]])->finishRound();

        self::assertSame([5, 3, 1, 0], array_column($tournament->tableOver()->rows, 'points'));

        $tournament = self::results($tournament, [['red' => 1, 'gold' => 0]]);

        $table = $tournament->tableOver();
        self::assertSame(['red', 'gold', 'blue', 'gray'], self::order($table));
        self::assertSame([105, 13, 1, 0], array_column($table->rows, 'points'));
    }

    public function testDecidingGamesDoNotCountButSettleTheOrderOfTheirGroup() : void {
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin()), new Group('B', ['gold', 'gray'], new RoundRobin())))
        );
        $tournament = self::results($tournament, [['red' => 1, 'blue' => 1], ['gold' => 1, 'gray' => 1]]);
        $tournament = $tournament->addDecidingGame('A', ['red', 'blue']);
        $tournament = self::results($tournament, [['red' => 0, 'blue' => 7]]);

        $table = $tournament->tableOver();
        self::assertSame(
            [
                ['blue', 1, 1, 1, 1, null],
                ['gold', 1, 1, 1, 1, null],
                ['gray', 1, 1, 1, 1, null],
                ['red', 4, 1, 1, 1, GotFurther::class],
            ],
            self::rows($table),
        );
        self::assertSame([['blue', 'gold', 'gray']], self::ties($table));
        // Without GotFurther nothing of the group tables is taken over
        self::assertSame([['red', 'blue', 'gold', 'gray']], self::ties($tournament->tableOver(['A', 'B'])));

        $tournament = $tournament->orderByHand('B', ['gray', 'gold'], 'coin toss');
        $table = $tournament->tableOver();
        self::assertSame(['blue', 'gray', 'red', 'gold'], self::order($table));
        self::assertSame([['blue', 'gray'], ['red', 'gold']], self::ties($table));
    }

    public function testComparesPerGameWhenTheNumbersOfGamesDiffer() : void {
        $tournament = Tournament::start(
            new Plan(
                new Round(
                    new Group('A', ['a1', 'a2', 'a3', 'a4'], new RoundRobin()),
                    new Group('B', ['b1', 'b2'], new RoundRobin()),
                )
            )
        );
        $tournament = self::results($tournament, [
            ['a1' => 9, 'a2' => 0],
            ['a1' => 9, 'a3' => 0],
            ['a1' => 0, 'a4' => 1],
            ['b1' => 2, 'b2' => 0],
        ]);

        // 3 points in one game are more than 6 in three, and 2 goals in one less than 18 in three
        foreach ([[new TotalPoints()], [new Wins()], [new PointsPerGame()]] as $rules) {
            self::assertSame(['a4', 'b1'], array_slice(self::order($tournament->tableOver(['A', 'B'], $rules)), 0, 2));
        }
        self::assertSame(
            ['a1', 'b1', 'a4', 'a2', 'a3', 'b2'],
            self::order($tournament->tableOver(['A', 'B'], [new TotalScore()])),
        );
    }

    public function testDirectEncounterLooksAtAllGamesAmongThemInTheChosenGroups() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['red', 'blue'], new RoundRobin(2));
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b)));
        $tournament = self::results($tournament, [['red' => 1, 'blue' => 0], ['red' => 1, 'gold' => 0], ['blue' => 1, 'gold' => 0]])
            ->finishRound()
        ;
        $tournament = self::results($tournament, [['red' => 0, 'blue' => 1], ['red' => 0, 'blue' => 1]]);

        self::assertSame(['red', 'blue', 'gold'], self::order($tournament->tableOver(['A'], [new DirectEncounter()])));
        self::assertSame(['blue', 'red', 'gold'], self::order($tournament->tableOver(['A', 'B'], [new DirectEncounter()])));
    }

    public function testEveryoneKeepsTheLotDrawnInTheFirstOfTheirGroups() : void {
        $start = Tournament::start(self::cup(), seed: 7);
        $lots = self::order($start->tableOver(rankingRules: [new DrawingByLot()]));
        // The same seed, so the same lots, in a tournament whose group tables are drawn too
        $groupA = self::order(Tournament::start(self::cup()->withRankingRules(new DrawingByLot()), seed: 7)->table('A'));

        $tournament = self::results($start, self::GROUP_GAMES)->finishRound();
        $tournament = self::results($tournament, self::SEMI_FINALS)->finishRound();
        $tournament = self::results($tournament, self::FINAL);

        self::assertSame($lots, self::order($tournament->tableOver(rankingRules: [new DrawingByLot()])));
        self::assertSame($groupA, array_values(array_intersect($lots, $groupA)));
    }

    public function testWhereTheLowestScoreWinsInSomeGroupsOnlyTheScoreSeparatesNobody() : void {
        $football = new Group('A', ['a1', 'a2'], new RoundRobin());
        $race = new Group('B', ['b1', 'b2'], new RoundRobin(), lowestScoreWins: true);
        $slower = new Group('C', ['c1', 'c2'], new RoundRobin(), lowestScoreWins: true);
        $tournament = Tournament::start(new Plan(new Round($football, $race, $slower)));
        $tournament = self::results($tournament, [['a1' => 10, 'a2' => 0], ['b1' => 1, 'b2' => 5], ['c1' => 3, 'c2' => 4]]);

        foreach ([[new ScorePerGame()], [new TotalScore()]] as $rules) {
            self::assertSame([['a1', 'a2', 'b1', 'b2']], self::ties($tournament->tableOver(['A', 'B'], $rules)));
        }
        $mixed = $tournament->tableOver(['A', 'B'], [new PointsPerGame(), new ScorePerGame(), new ScoreDifference(9)]);
        self::assertSame([['a1', 'b1'], ['a2', 'b2']], self::ties($mixed));
        // Where it wins in all of them, the lower score ranks higher
        self::assertSame(['b1', 'c1', 'c2', 'b2'], self::order($tournament->tableOver(['B', 'C'], [new ScorePerGame()])));
    }

    public function testGotFurtherKeepsEveryGroupsOrderWhereTheNextRulesWouldGoInACircle() : void {
        $a = new Group('A', ['high', 'many'], new RoundRobin(3), rankingRules: [new TotalScore()]);
        $b = new Group('B', ['other', 'last'], new RoundRobin(3));
        $tournament = Tournament::start(new Plan(new Round($a, $b)));
        $tournament = self::results($tournament, [
            ['high' => 9, 'many' => 0],
            ['high' => 0, 'many' => 1],
            ['high' => 0, 'many' => 1],
            ['other' => 1, 'last' => 0],
            ['other' => 0, 'last' => 0],
            ['other' => 0, 'last' => 0],
        ]);

        // Points per game alone: many (2) above other (1.67) above high (1), but high is above many in group A
        self::assertSame(['high', 'many'], self::order($tournament->table($a)));
        self::assertSame(
            [
                ['other', 1, 3, 5, 1, null],
                ['high', 2, 3, 3, 9, PointsPerGame::class],
                ['many', 3, 3, 6, 2, GotFurther::class],
                ['last', 4, 3, 2, 0, PointsPerGame::class],
            ],
            self::rows($tournament->tableOver()),
        );
    }

    public function testGotFurtherSeparatesNobodyWhereItIsDecidedWhoMovesOn() : void {
        $plan = static function (RankingRule ...$rules) : Plan {
            $a = new Group('A', ['a1', 'a2', 'a3'], new RoundRobin());
            $b = new Group('B', ['b1', 'b2', 'b3'], new RoundRobin());

            return new Plan(
                new Round($a, $b),
                new Round(new Group('F', [new Best(1, $a), new BestAcross(1, rank: 2, from: [$a, $b])], new RoundRobin())),
            )->withRankingRules(...$rules);
        };
        $games = [
            ['a1' => 1, 'a2' => 0],
            ['a1' => 1, 'a3' => 0],
            ['a2' => 1, 'a3' => 0],
            ['b1' => 3, 'b2' => 0],
            ['b1' => 3, 'b3' => 0],
            ['b2' => 2, 'b3' => 0],
        ];
        $with = self::results(Tournament::start($plan(new GotFurther(), new PointsPerGame(), new ScorePerGame())), $games);
        $without = self::results(Tournament::start($plan(new PointsPerGame(), new ScorePerGame())), $games);
        $with = $with->finishRound();
        $without = $without->finishRound();

        self::assertSame(self::rows($without->table('A')), self::rows($with->table('A')));
        self::assertSame(self::order($without->table('F')), self::order($with->table('F')));
        self::assertSame(self::rows($without->tableOver()), self::rows($with->tableOver()));
        // Nothing but the rule: in a group table all stay level
        $alone = Tournament::start(
            new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin(), rankingRules: [new GotFurther()])))
        );
        $alone = self::results($alone, [['red' => 0, 'blue' => 1]]);
        self::assertSame([['red', 'blue']], self::ties($alone->table('A')));
    }

    public function testThoseWhoWaitInALaterRoundAndOpenGroupsAreInTheTable() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $open = new Group('O', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $final = new Group('F', ['seeded', new Best(1, $a)], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($open, $final)));

        // Nobody is known in the open group, and whom the plan puts into a later round is there from the start
        self::assertSame([], $tournament->tableOver(['O'])->rows);
        self::assertSame([], $tournament->tableOver(['O'])->ties());
        self::assertSame(['seeded', 'red', 'blue'], self::order($tournament->tableOver()));
        self::assertSame(
            [['seeded', 1, 0, 0, 0, null], ['red', 2, 0, 0, 0, GotFurther::class], ['blue', 2, 0, 0, 0, null]],
            self::rows($tournament->tableOver()),
        );

        // A draw: nobody moves into the open group, which gets no game
        $tournament = self::results($tournament, [['red' => 0, 'blue' => 0]])
            ->orderByHand('A', ['blue', 'red'], 'coin toss')
            ->finishRound()
        ;

        self::assertSame([], $tournament->tableOver(['O'])->rows);
        // Both in the final now, so what they've played decides
        self::assertSame(['blue', 'seeded', 'red'], self::order($tournament->tableOver()));
    }

    public function testGivesTheObjectsOfTheApplication() : void {
        $teams = [new Team(22, 'Lions'), new Team('22a', 'Bears')];
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));

        $rows = $tournament->tableOver()->rows;

        self::assertSame($teams, [$rows[0]->entrant, $rows[1]->entrant]);
        self::assertSame([22, '22a'], self::order($tournament->tableOver()));
    }

    public function testTheRuleIsSavedByItsTypeName() : void {
        $plan = self::cup()->withRankingRules(new PointsPerGame(), new GotFurther(), new ScorePerGame());
        $tournament = self::results(Tournament::start($plan, seed: 1), self::GROUP_GAMES)->finishRound();
        $tournament = self::results($tournament, self::SEMI_FINALS);

        $state = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
        $data = json_decode($state, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $loaded = Tournament::fromState($data);

        self::assertStringContainsString('{"type":"got-further"}', $state);
        self::assertSame($state, json_encode($loaded->toState(), JSON_THROW_ON_ERROR));
        self::assertSame(self::rows($tournament->tableOver()), self::rows($loaded->tableOver()));
    }

    /**
     * @param Closure(Tournament):Table         $table
     * @param class-string<TournamentException> $class
     */
    #[DataProvider('impossibleTables')]
    public function testRefusesAnImpossibleTable(Closure $table, string $class, string $message) : void {
        $this->expectException($class);
        $this->expectExceptionMessage($message);

        $table(Tournament::start(self::cup()));
    }

    /**
     * @return iterable<string,array{Closure(Tournament):Table,class-string<TournamentException>,string}>
     */
    public static function impossibleTables() : iterable {
        yield 'an unknown group' => [
            static fn (Tournament $t) : Table => $t->tableOver(['A', 'Z']),
            UnknownGroupException::class,
            "The tournament has no group 'Z'.",
        ];

        yield 'a group twice' => [
            static fn (Tournament $t) : Table => $t->tableOver(['A', 'B', 'A']),
            InvalidTableException::class,
            "names group 'A' twice",
        ];

        yield 'no group' => [
            static fn (Tournament $t) : Table => $t->tableOver([]),
            InvalidTableException::class,
            'needs at least one group',
        ];

        yield 'no ranking rule' => [
            static fn (Tournament $t) : Table => $t->tableOver(rankingRules: []),
            InvalidTableException::class,
            'needs at least one ranking rule',
        ];
    }

    /**
     * Random tournaments of several shapes, stopped anywhere, checked against what the order promises: later rounds and
     * in them the groups that are further first, the order of every group kept, and of different groups that are equally
     * far the best one left comes next.
     */
    public function testTheTableOfTheWholeTournamentIsARealOrderInRandomTournaments() : void {
        $randomizer = new Randomizer(new Mt19937(2027));
        $forced = 0;
        for ($run = 0; $run < 240; ++$run) {
            [$plan, $far] = self::randomPlan($randomizer, $run % 6);
            $tournament = self::playSome(Tournament::start($plan, seed: $randomizer->getInt(0, 1_000_000)), $plan, $randomizer);
            $message = "Tournament {$run}";

            $table = $tournament->tableOver();
            $overall = [];
            foreach ($table->rows as $i => $row) {
                self::assertArrayNotHasKey($row->entrant->id(), $overall, $message);
                self::assertContains($row->rank, [$i + 1, $i > 0 ? $table->rows[$i - 1]->rank : 1], $message);
                $overall[$row->entrant->id()] = $row;
            }

            // Where everyone is, by the public tables of the groups
            $last = $points = $groups = [];
            foreach ($plan->rounds as $number => $round) {
                foreach ($round->groups as $group) {
                    $groups[] = $group->id;
                    foreach ($tournament->table($group)->rows as $row) {
                        $id = $row->entrant->id();
                        // The round first, then how far the group is within it
                        $last[$id] = [[$number, $far[$group->id] ?? 0], $group->id, $row->rank];
                        $points[$id] = ($points[$id] ?? 0) + $row->points;
                    }
                }
            }
            self::assertEqualsCanonicalizing(array_keys($last), array_keys($overall), $message);
            foreach ($points as $id => $sum) {
                self::assertSame($sum, $overall[$id]->points, $message);
            }

            foreach ($overall as $x => $above) {
                foreach ($overall as $y => $below) {
                    [$farX, $groupX, $inX] = $last[$x];
                    [$farY, $groupY, $inY] = $last[$y];
                    if ($farX > $farY || ($groupX === $groupY && $inX < $inY)) {
                        self::assertLessThan($below->rank, $above->rank, "{$message}: {$x} above {$y}");
                    } elseif ($farX === $farY && $above->rank === $below->rank) {
                        self::assertSame(0, self::perGame($above, $below), "{$message}: {$x} level with {$y}");
                    } elseif ($farX === $farY && $above->rank < $below->rank && self::perGame($above, $below) > 0) {
                        // Better by the next rules and yet below: only behind someone of the own group
                        ++$forced;
                        self::assertNotEmpty(
                            array_filter(
                                $overall,
                                static fn (TableRow $row) : bool => $last[$row->entrant->id()][1] === $groupY
                                    && $last[$row->entrant->id()][2] < $inY
                                    && $row->rank >= $above->rank
                                    && self::perGame($above, $row) <= 0,
                            ),
                            "{$message}: {$x} above {$y}",
                        );
                    }
                }
            }

            self::assertSame(
                self::rows($table),
                self::rows(
                    $tournament->tableOver($randomizer->shuffleArray($groups), [new GotFurther(), ...$plan->rankingRules])
                ),
                $message,
            );
        }
        // The cases that would make a circle of pairwise comparisons have come up
        self::assertGreaterThan(50, $forced);
    }

    /**
     * Two groups of three, their best two in two semi-finals and the winners of those in the final.
     */
    private static function cup() : Plan {
        $a = new Group('A', ['lions', 'bears', 'wolves'], new RoundRobin());
        $b = new Group('B', ['hawks', 'owls', 'crows'], new RoundRobin());
        $first = new Group('S1', [new Best(1, $a), Best::rank(2, $b)], new RoundRobin());
        $second = new Group('S2', [new Best(1, $b), Best::rank(2, $a)], new RoundRobin());
        $final = new Group('final', [new Best(1, $first), new Best(1, $second)], new RoundRobin());

        return new Plan(new Round($a, $b), new Round($first, $second), new Round($final));
    }

    /**
     * Semi-finals, then the final and the game for third place.
     */
    private static function playOffs() : Plan {
        $first = new Group('S1', ['a', 'd'], new RoundRobin());
        $second = new Group('S2', ['b', 'c'], new RoundRobin());

        return new Plan(
            new Round($first, $second),
            new Round(
                new Group('third', [Best::rank(2, $first), Best::rank(2, $second)], new RoundRobin()),
                new Group('final', [new Best(1, $first), new Best(1, $second)], new RoundRobin()),
            ),
        );
    }

    /**
     * Eight entrants who are out after their second lost game.
     *
     * @param null|Closure(string,(Best|int|Rest|string)...):Group $match
     */
    private static function doubleChain(?Closure $match = null) : Plan {
        $match ??= static fn (string $id, Best|string ...$entrants) : Group => new Group($id, $entrants, new RoundRobin());
        $q1 = $match('Q1', 'a', 'h');
        $q2 = $match('Q2', 'd', 'e');
        $q3 = $match('Q3', 'b', 'g');
        $q4 = $match('Q4', 'c', 'f');
        $s1 = $match('S1', new Best(1, $q1), new Best(1, $q2));
        $s2 = $match('S2', new Best(1, $q3), new Best(1, $q4));
        $m1 = $match('M1', Best::rank(2, $q1), Best::rank(2, $q2));
        $m2 = $match('M2', Best::rank(2, $q3), Best::rank(2, $q4));
        $winners = $match('F', new Best(1, $s1), new Best(1, $s2));
        $n1 = $match('N1', Best::rank(2, $s1), new Best(1, $m1));
        $n2 = $match('N2', Best::rank(2, $s2), new Best(1, $m2));
        $o = $match('O', new Best(1, $n1), new Best(1, $n2));
        $losers = $match('P', Best::rank(2, $winners), new Best(1, $o));

        return new Plan(
            new Round($q1, $q2, $q3, $q4),
            new Round($m1, $m2, $s1, $s2),
            new Round($n1, $n2, $winners),
            new Round($o),
            new Round($losers),
            new Round($match('GF', new Best(1, $winners), new Best(1, $losers))),
        );
    }

    /**
     * @return array{Plan,array<string,int>} and how far each group is within its round, 0 for those not named
     */
    private static function randomPlan(Randomizer $randomizer, int $shape) : array {
        $lot = new DrawingByLot();
        // The groups rank by their score or their wins first, so their tables differ from what points per game say
        $group = static fn (string $id, Best|Rest|int|string ...$entrants) : Group => new Group($id, $entrants, new RoundRobin(), rankingRules: [
            [new TotalScore(), $lot],
            [new Wins(), new DirectEncounter(), $lot],
            [new PointsPerGame(), $lot],
        ][$randomizer->getInt(0, 2)]);
        $drawn = 0;
        // Groups of entrants that no other group has
        $groups = static function (int $fewest, int $most, string ...$names) use ($group, $randomizer, &$drawn) : array {
            $made = [];
            foreach ($names as $name) {
                $made[] = $group($name, ...range($drawn + 1, $drawn += $randomizer->getInt($fewest, $most)));
            }

            return $made;
        };
        $winners = static fn (string $id, Group ...$from) : Group => $group($id, ...array_map(static fn (Group $g) : Best => new Best(1, $g), $from));
        $seconds = static fn (string $id, Group ...$from) : Group => $group($id, ...array_map(static fn (Group $g) : Best => Best::rank(2, $g), $from));

        switch ($shape) {
            case 0:
                $first = $groups(3, 5, ...array_slice(['A', 'B', 'C', 'D'], 0, $randomizer->getInt(2, 4)));
                $upper = $winners('U', ...$first);
                $lower = $seconds('L', ...$first);

                return [
                    new Plan(
                        new Round(...$first),
                        new Round($group('R', new Rest(...$first)), $upper, $lower),
                        new Round($winners('F', $upper, $lower)),
                    ),
                    ['U' => 2, 'L' => 1],
                ];

            case 1:
                [$a, $b] = $groups(2, 4, 'A', 'B');

                return [
                    new Plan(new Round($a, $b), new Round($seconds('third', $a, $b), $winners('final', $a, $b))),
                    ['final' => 1],
                ];

            case 2:
                [$a, $b] = $groups(6, 6, 'A', 'B');
                $gold = $group('gold', new Best(2, $a), new Best(2, $b));
                $silver = $group('silver', Best::ranks(3, 4, $a), Best::ranks(3, 4, $b));

                return [
                    new Plan(
                        new Round($a, $b),
                        new Round($group('bronze', new Rest($a, $b)), $silver, $gold),
                        new Round(
                            $group('S3', Best::ranks(3, 4, $silver)),
                            $group('S1', new Best(2, $silver)),
                            $group('G3', Best::ranks(3, 4, $gold)),
                            $group('G1', new Best(2, $gold)),
                        ),
                    ),
                    ['gold' => 2, 'silver' => 1, 'G1' => 3, 'G3' => 2, 'S1' => 1],
                ];

            case 3:
                [$a, $b] = $groups(4, 4, 'A', 'B');
                $s1 = $group('S1', new Best(1, $a), Best::rank(2, $b));
                $s2 = $group('S2', new Best(1, $b), Best::rank(2, $a));
                $rest = $group('P', Best::ranks(3, 4, $a), Best::ranks(3, 4, $b));

                return [
                    new Plan(
                        new Round($a, $b),
                        new Round($rest, $s1, $s2),
                        new Round(
                            $group('P7', Best::ranks(3, 4, $rest)),
                            $group('P5', new Best(2, $rest)),
                            $seconds('third', $s1, $s2),
                            $winners('final', $s1, $s2),
                        ),
                    ),
                    ['S1' => 1, 'S2' => 1, 'final' => 3, 'third' => 2, 'P5' => 1],
                ];

            case 4:
                return [self::doubleChain($group), ['S1' => 1, 'S2' => 1, 'F' => 1]];

            default:
                [$a, $b, $c] = $groups(3, 3, 'A', 'B', 'C');
                $g = $group('G', new Best(1, $a), Best::rank(2, $b));
                $h = $group('H', new Best(1, $b), Best::rank(2, $c));
                $k = $group('K', new Best(1, $c), Best::rank(2, $a));
                $z = $group('Z', new Rest($a, $b, $c));

                return [
                    new Plan(
                        new Round($a, $b, $c),
                        new Round($z, $g, $h, $k),
                        new Round($winners('Y', $k, $z), $winners('X', $g, $h)),
                    ),
                    ['G' => 1, 'H' => 1, 'K' => 1, 'X' => 1],
                ];
        }
    }

    /**
     * Plays a random number of rounds and leaves the last of them in the middle.
     */
    private static function playSome(Tournament $tournament, Plan $plan, Randomizer $randomizer) : Tournament {
        $rounds = $randomizer->getInt(0, count($plan->rounds) - 1);
        for ($round = 0; $round <= $rounds; ++$round) {
            foreach ($tournament->playableGames() as $game) {
                if ($round === $rounds && 0 === $randomizer->getInt(0, 3)) {
                    continue;
                }
                $tournament = $tournament->record($game, self::resultOf($game, $randomizer));
            }
            if ($round < $rounds) {
                $tournament = $tournament->finishRound();
            }
        }

        return $tournament;
    }

    /**
     * Whoever comes first in the alphabet wins, by 1 or by the margin of the group.
     *
     * @param array<int> $margins by group
     */
    private static function playRound(Tournament $tournament, array $margins = []) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            $ids = array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->entrants);
            self::assertNotEmpty($ids);
            $winner = min($ids);
            $tournament = $tournament->record($game, new Result(...array_map(
                static fn (int|string $id) : SingleResult => new SingleResult($id, score: $id === $winner ? $margins[$game->group] ?? 1 : 0),
                $ids,
            )));
        }

        return $tournament;
    }

    private static function leastFar() : RankingRule {
        return new class () implements RankingRule {
            public static function type() : string {
                return 'least-far';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }

            public function comparison(LevelEntrants $level) : Closure {
                $far = [];
                foreach ($level->progress() as $i => $progress) {
                    $far[$level->rows[$i]->entrant->id()] = $progress;
                }

                return static fn (TableRow $a, TableRow $b) : int => $far[$a->entrant->id()] <=> $far[$b->entrant->id()];
            }
        };
    }

    /**
     * @return list<array{int|string,int}>
     */
    private static function ranks(Table $table) : array {
        return array_map(static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank], $table->rows);
    }

    private static function resultOf(Game $game, Randomizer $randomizer) : Result {
        self::assertTrue($game->allEntrantsKnown());

        return new Result(...array_map(
            static fn (Entrant $entrant) : SingleResult => new SingleResult($entrant, score: $randomizer->getInt(0, 3)),
            $game->entrants,
        ));
    }

    /**
     * Records each result in the next open game of its entrants.
     *
     * @param list<array<string,int>> $results the scores by entrant
     */
    private static function results(Tournament $tournament, array $results) : Tournament {
        foreach ($results as $scores) {
            $game = array_find(
                $tournament->playableGames(),
                static fn (Game $game) : bool => $game->allEntrantsKnown() && [] === array_diff(
                    array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->entrants),
                    array_keys($scores),
                ),
            );
            self::assertNotNull($game, 'There is no open game of ' . implode(', ', array_keys($scores)));
            $single = [];
            foreach ($scores as $id => $score) {
                $single[] = new SingleResult($id, score: $score);
            }
            $tournament = $tournament->record($game, new Result(...$single));
        }

        return $tournament;
    }

    /**
     * @return int below zero if the first row is better by points per game and then score per game
     */
    private static function perGame(TableRow $a, TableRow $b) : int {
        $gamesA = max(1, $a->games);
        $gamesB = max(1, $b->games);

        return ($b->points * $gamesA <=> $a->points * $gamesB) ?: ($b->score * $gamesA <=> $a->score * $gamesB);
    }

    private static function row(Table $table, string $entrant) : TableRow {
        $row = array_find($table->rows, static fn (TableRow $row) : bool => $row->entrant->id() === $entrant);
        self::assertNotNull($row);

        return $row;
    }

    /**
     * @return list<int|string>
     */
    private static function order(Table $table) : array {
        return array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $table->rows);
    }

    /**
     * @return list<list<int|string>>
     */
    private static function ties(Table $table) : array {
        return array_map(
            static fn (array $tie) : array => array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $tie),
            $table->ties(),
        );
    }

    /**
     * @return list<list<mixed>>
     */
    private static function rows(Table $table) : array {
        return array_map(
            static fn (TableRow $row) : array => [
                $row->entrant->id(),
                $row->rank,
                $row->games,
                $row->points,
                $row->score,
                null === $row->separatedBy ? null : $row->separatedBy::class,
            ],
            $table->rows,
        );
    }
}
