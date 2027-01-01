<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenGroup;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;
use TournamentGenerator\Tie;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class ProgressionRulesTest extends TestCase
{
    /**
     * @param array<string,int> $strength who is stronger wins, those who are equal draw
     * @param list<string>      $moved    who meets the condition of two wins
     * @param list<string>      $inGroupF the games of the group that receives them
     * @param list<string>      $inGroupG who is in the group after that one, which takes the best of F
     */
    #[TestWith([[], [], [], ['gray', 'pink']])]
    #[TestWith([['red' => 1], ['red'], [], ['gray', 'red', 'pink']])]
    #[TestWith([['red' => 4, 'blue' => 3, 'green' => 2, 'gold' => 1], ['red', 'blue'], ['F-1'], ['gray', 'red', 'pink']])]
    public function testAConditionBringsNobodyOneOrMany(array $strength, array $moved, array $inGroupF, array $inGroupG) : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $f = new Group('F', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
        $g = new Group('G', ['gray', new Best(1, from: $f), 'pink'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($f), new Round($g));

        self::assertEquals([new OpenGroup($f, [$a]), new OpenGroup($g, [$f])], $plan->openGroups());
        $tournament = self::reload(Tournament::start($plan, seed: 1));
        self::assertSame(['F', 'G'], self::open($tournament));
        self::assertSame([], $tournament->games('F'));
        self::assertSame([], $tournament->games('G'));
        self::assertSame([], $tournament->table('F')->rows);
        self::assertSame(['gray', 'pink'], self::standing($tournament->table('G')->rows));
        self::assertSame([], $tournament->playingFewer('F'));

        $tournament = self::reload(self::play($tournament, $strength)->finishRound());

        self::assertSame(['G'], self::open($tournament));
        self::assertSame($moved, self::standing($tournament->table('F')->rows));
        self::assertSame($inGroupF, self::ids($tournament->games('F')));

        // The same call also finishes a round without a game
        $tournament = self::reload(self::play($tournament, $strength)->finishRound());

        self::assertSame([], self::open($tournament));
        self::assertEqualsCanonicalizing($inGroupG, self::standing($tournament->table('G')->rows));
        $games = count($inGroupG) * (count($inGroupG) - 1) / 2;
        self::assertCount($games, $tournament->playableGames('G'));
        self::assertTrue(self::reload(self::play($tournament, $strength)->finishRound())->isOver());
    }

    /**
     * @param Closure(Group):Matching $rule
     * @param list<string>            $moved
     */
    #[DataProvider('conditions')]
    public function testConditionsAreCombined(Closure $rule, array $moved) : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('F', [$rule($a)], new RoundRobin())));
        // Red wins all, blue wins one and draws one, green and gold draw: 9, 4, 2 and 1 points
        $tournament = self::results(
            Tournament::start($plan),
            ['red' => 5, 'blue' => 0],
            ['red' => 5, 'green' => 0],
            ['red' => 5, 'gold' => 0],
            ['blue' => 1, 'green' => 1],
            ['blue' => 3, 'gold' => 0],
            ['green' => 1, 'gold' => 1],
        );

        $finished = self::reload($tournament->finishRound());

        self::assertSame($moved, self::standing($finished->table('F')->rows));
    }

    /**
     * @return iterable<string,array{Closure(Group):Matching,list<string>}>
     */
    public static function conditions() : iterable {
        yield 'points' => [static fn (Group $a) : Matching => Matching::all($a, Column::Points->atLeast(4)), ['red', 'blue']];

        yield 'an exact number' => [static fn (Group $a) : Matching => Matching::all($a, Column::Wins->is(1)), ['blue']];

        yield 'all of them' => [
            static fn (Group $a) : Matching => Matching::all($a, Column::Draws->atLeast(1), Column::Losses->atMost(1)),
            ['blue', 'green'],
        ];

        yield 'any of them' => [
            static fn (Group $a) : Matching => Matching::any($a, Column::Wins->atLeast(3), Column::Score->atMost(2)),
            ['red', 'green', 'gold'],
        ];

        yield 'a rank and the games' => [
            static fn (Group $a) : Matching => Matching::all($a, Column::Rank->atLeast(3), Column::Games->is(3)),
            ['green', 'gold'],
        ];

        yield 'seconds and thirds, which games of two have none of' => [
            static fn (Group $a) : Matching => Matching::any($a, Column::Seconds->atLeast(1), Column::Thirds->atLeast(1)),
            [],
        ];
    }

    public function testGamesOfOpenGroupsAreOrderedWithTheOthersOfTheirRound() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $x = new Group('X', ['gray', 'pink', 'cyan'], new RoundRobin());
        $y = new Group('Y', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($x, $y)), seed: 1);
        self::assertSame(['X-1', 'X-2', 'X-3'], array_slice(self::ids($tournament->games()), 6));
        self::assertSame(90, $tournament->totalMinutes(10));

        $finished = self::reload(self::play($tournament, ['red' => 3, 'blue' => 2, 'green' => 1])->finishRound());

        self::assertSame(['X-1', 'Y-1', 'X-2', 'Y-2', 'X-3', 'Y-3'], array_slice(self::ids($finished->games()), 6));
        self::assertSame(120, $finished->totalMinutes(10));
    }

    public function testAnOpenGroupDrawsWithTheChanceOfTheSeedAndItsId() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold', 'gray', 'pink'], new RoundRobin());
        $pairing = new GamesPerEntrant(3);
        $open = new Group('F', [Matching::all($a, Column::Games->is(5))], $pairing);
        $known = new Group('F', [new Best(6, from: $a)], $pairing);
        $strength = ['red' => 6, 'blue' => 5, 'green' => 4, 'gold' => 3, 'gray' => 2, 'pink' => 1];

        $spots = [];
        foreach ([$open, $known] as $group) {
            $tournament = Tournament::start(new Plan(new Round($a), new Round($group)), seed: 2027);
            $spots[] = array_column(self::play($tournament, $strength)->finishRound()->games('F'), 'spots');
        }

        self::assertCount(9, $spots[0]);
        self::assertSame($spots[1], $spots[0]);
    }

    public function testTheRestIsKnownFromTheStartIfTheOtherRulesAre() : void {
        $a = new Group('A', ['a1', 'a2', 'a3', 'a4', 'a5'], new RoundRobin());
        $b = new Group('B', ['b1', 'b2', 'b3', 'b4'], new RoundRobin());
        $top = new Group('top', [new Best(2, from: $a), new Best(2, from: $b)], new RoundRobin());
        $low = new Group('low', [new Rest($a, $b)], new RoundRobin());
        $plan = new Plan(new Round($a, $b), new Round($top, $low));

        self::assertSame([], $plan->openGroups());
        $tournament = Tournament::start($plan);
        self::assertCount(10, $tournament->games('low'));
        $spot = $tournament->games('low')[0]->entrants[0];
        self::assertInstanceOf(OpenSpot::class, $spot);
        self::assertSame([[$a, $b], null], [$spot->from, $spot->rank]);

        $strength = ['a1' => 9, 'a2' => 8, 'a3' => 7, 'a4' => 6, 'a5' => 5, 'b1' => 4, 'b2' => 3, 'b3' => 2, 'b4' => 1];
        $finished = self::reload(self::play($tournament, $strength)->finishRound());

        // By rank, and those of one rank in the order of the groups
        self::assertSame(['a3', 'b3', 'a4', 'b4', 'a5'], self::standing($finished->table('low')->rows));
    }

    public function testTheRestCountsARankOnceThatSeveralRoundsTake() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin()), new Group('rest', [new Rest($a)], new RoundRobin())),
            new Round(new Group('C', [new Best(1, from: $a), 'gray'], new RoundRobin())),
        );

        self::assertSame([], $plan->openGroups());
        $finished = self::play(Tournament::start($plan), ['red' => 3, 'blue' => 2, 'green' => 1])->finishRound();

        self::assertSame(['green', 'gold'], self::standing($finished->table('rest')->rows));
    }

    public function testARuleWhoseTakingNobodyKnowsOpensTheRest() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $last = self::last($a);
        $rest = new Group('rest', [new Rest($a), 'gray'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin()), $rest),
            // The last could be one of the best two, so it's not certain how many are left
            new Round(new Group('C', [$last, 'pink'], new RoundRobin())),
        );

        self::assertEquals([new OpenGroup($rest, [$a])], $plan->openGroups());
        $finished = self::play(Tournament::start($plan), ['red' => 3, 'blue' => 2, 'green' => 1])->finishRound();

        self::assertSame(['green', 'gray'], self::standing($finished->table('rest')->rows));
        $loaded = Tournament::fromState(self::throughJson($finished->toState()), rules: [$last::class]);
        self::assertSame($finished->toState(), $loaded->toState());
    }

    public function testTheOnlyOtherRuleNeedsNoRanksForTheRestToBeKnown() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('rest', [new Rest($a)], new RoundRobin())),
            new Round(new Group('C', [self::last($a), 'pink'], new RoundRobin())),
        );

        self::assertSame([], $plan->openGroups());
        self::assertCount(3, Tournament::start($plan)->games('rest'));
    }

    public function testSixGroupsOfFourSendTheBestTwoAndTheFourBestThirdsIntoARoundOfSixteen() : void {
        $groups = $entries = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $i => $id) {
            $groups[] = $group = new Group($id, range($i * 4 + 1, $i * 4 + 4), new RoundRobin());
            $entries[] = new Best(2, from: $group);
        }
        $last16 = new Group('last16', [...$entries, new BestAcross(4, rank: 3, from: $groups)], new GamesPerEntrant(1));
        $others = new Group('others', [new Rest(...$groups)], new RoundRobin());
        $plan = new Plan(new Round(...$groups), new Round($last16, $others));

        self::assertSame([], $plan->openGroups());
        $tournament = Tournament::start($plan, seed: 2027);
        self::assertCount(8, $tournament->games('last16'));
        self::assertCount(28, $tournament->games('others'));
        $thirds = array_filter(
            array_merge(...array_column($tournament->games('last16'), 'entrants')),
            static fn (Entrant|OpenSpot $spot) : bool => $spot instanceof OpenSpot && 3 === $spot->rank,
        );
        self::assertCount(4, $thirds);
        self::assertSame($groups, array_values($thirds)[0]->from);

        $strength = array_combine(range(1, 24), new Randomizer(new Mt19937(2027))->shuffleArray(range(1, 24)));
        $finished = self::playOut($plan, $strength, rounds: 1);

        $expected = $third = [];
        foreach ($groups as $group) {
            $ranked = $group->entrants;
            usort($ranked, static fn (mixed $a, mixed $b) : int => $strength[self::id($b)] <=> $strength[self::id($a)]);
            array_push($expected, self::id($ranked[0]), self::id($ranked[1]));
            $third[self::id($ranked[2])] = $strength[self::id($ranked[2])];
        }
        // Every third has one win, so the score per game decides, which here is the strength
        arsort($third);
        array_push($expected, ...array_slice(array_keys($third), 0, 4));
        self::assertEqualsCanonicalizing($expected, self::standing($finished->table('last16')->rows));
        self::assertCount(16, $finished->table('last16')->rows);
        self::assertEqualsCanonicalizing(
            array_values(array_diff(range(1, 24), $expected)),
            self::standing($finished->table('others')->rows),
        );
    }

    /**
     * @param list<RankingRule> $rules
     */
    #[DataProvider('totals')]
    public function testAcrossGroupsOfOtherSizesTotalsCountPerGame(array $rules) : void {
        $plan = self::unequalGroups($rules);
        // The second of A has more of everything in total, the second of B more per game
        $tournament = self::results(
            Tournament::start($plan),
            ['a1' => 5, 'a2' => 5],
            ['a1' => 3, 'a3' => 0],
            ['a1' => 3, 'a4' => 0],
            ['a2' => 1, 'a3' => 0],
            ['a2' => 5, 'a4' => 5],
            ['a3' => 0, 'a4' => 0],
            ['b1' => 9, 'b2' => 9],
            ['b1' => 3, 'b3' => 0],
            ['b2' => 1, 'b3' => 0],
        );

        $finished = self::reload($tournament->finishRound());

        self::assertSame(['b2', 'gold'], self::standing($finished->table('F')->rows));
    }

    /**
     * @return iterable<string,array{list<RankingRule>}>
     */
    public static function totals() : iterable {
        yield 'total points' => [[new TotalPoints()]];

        yield 'total score' => [[new TotalScore()]];

        yield 'wins' => [[new Wins()]];

        yield 'the default rules' => [[]];
    }

    public function testAcrossGroupsNobodyHasMetAndEverybodyKeepsTheLot() : void {
        $chosen = [];
        for ($seed = 1; $seed <= 20; ++$seed) {
            $plan = self::unequalGroups([new DirectEncounter(), new DrawingByLot()]);
            $picks = [];
            // Whoever wins how high, a2 and b2 are second
            foreach ([['a1' => 4, 'a2' => 3, 'a3' => 2, 'b1' => 4, 'b2' => 3], ['a1' => 9, 'a2' => 5, 'a4' => 2, 'b1' => 9, 'b2' => 1]] as $strength) {
                $finished = self::reload(self::play(Tournament::start($plan, $seed), $strength)->finishRound());
                $picks[] = array_values(array_diff(self::standing($finished->table('F')->rows), ['gold']))[0];
            }
            self::assertSame($picks[0], $picks[1]);
            $chosen[$picks[0]] = true;
        }

        self::assertEqualsCanonicalizing(['a2', 'b2'], array_keys($chosen));
    }

    public function testATieAcrossGroupsThatDecidesIsSettledByHand() : void {
        [$plan, $strength] = self::twins(new BestAcross(1, rank: 2, from: self::pairOfGroups()));
        $tournament = self::play(Tournament::start($plan), $strength);

        $refusal = self::refusal($tournament);

        self::assertSame(
            "Round 1 can't be finished: 'a2' and 'b2' are level across groups, and that decides who moves on or into "
            . 'which group. Set their order by hand, with null in place of the group: orderByHand(null, ...).',
            $refusal->getMessage(),
        );
        self::assertInstanceOf(Tie::class, $refusal->tie);
        self::assertSame([null, ['a2', 'b2']], [$refusal->tie->group, self::entrantIds($refusal->tie->entrants)]);
        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand(null, ['b2'], 'Coin.'),
            'Round 1: it takes two or more entrants, not 1.',
        );
        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand(null, ['b2', 'a1'], 'Coin.'),
            "Across groups: 'b2' and 'a1' aren't level.",
        );
        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand(null, ['b2', 'gold'], 'Coin.'),
            "Round 1 has no entrant 'gold'.",
        );
        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand(null, ['b2', 'a2'], ' '),
            'Across groups: an order by hand needs a reason.',
        );
        self::assertRefused(
            static fn () : Tournament => $tournament->orderByHand('A', ['b2', 'a2'], 'Coin.'),
            "Group 'A' has no entrant 'b2', who is in group 'B'. Entrants of different groups are only settled by an order "
            . 'by hand, with null in place of the group: orderByHand(null, ...).',
        );

        self::assertRefused(
            static fn () : Tournament => $tournament->addDecidingGame('B', ['b2', 'a2']),
            "Group 'B' has no entrant 'a2', who is in group 'A'. Entrants of different groups are only settled",
        );

        $ordered = self::reload($tournament->orderByHand($refusal->tie->group, ['b2', 'a2'], 'Coin.'));

        self::assertSame([], $ordered->ordersByHandNotCounting());
        $finished = self::reload($ordered->finishRound());
        self::assertSame(['b2', 'gold'], self::standing($finished->table('F')->rows));
        self::assertSame([], $finished->tiesDecidedBySeeding());
        self::assertSame([], $finished->ordersByHandNotCounting());
        self::assertRefused(
            static fn () : Tournament => self::play($finished)->finishRound()->orderByHand(null, ['b2', 'a2'], 'Late.'),
            "The tournament is over, its ties can't be settled anymore.",
        );
    }

    public function testAnOrderAcrossGroupsOnlyCountsWhileThoseAreLevel() : void {
        [$plan, $strength] = self::twins(new BestAcross(1, rank: 2, from: self::pairOfGroups()));
        $ordered = self::play(Tournament::start($plan), $strength)->orderByHand(null, ['b2', 'a2'], 'Coin.');

        $game = array_find($ordered->games('A'), static fn (Game $game) : bool => ['a2', 'a3'] === self::entrantIds($game->entrants));
        self::assertNotNull($game);
        $corrected = self::results($ordered->removeResult($game), ['a2' => 5, 'a3' => 0]);

        self::assertSame(['Coin.'], array_column(self::reload($corrected)->ordersByHandNotCounting(), 'reason'));
        self::assertSame(['a2', 'gold'], self::standing($corrected->finishRound()->table('F')->rows));
    }

    public function testATieAcrossGroupsThatOnlyOrdersIsReported() : void {
        [$plan, $strength] = self::twins(new BestAcross(2, rank: 2, from: self::pairOfGroups()));

        $finished = self::reload(self::play(Tournament::start($plan), $strength)->finishRound());

        self::assertSame(['a2', 'b2', 'gold'], self::standing($finished->table('F')->rows));
        self::assertSame(
            [[null, ['a2', 'b2']]],
            array_map(
                static fn (Tie $tie) : array => [$tie->group, self::entrantIds($tie->entrants)],
                $finished->tiesDecidedBySeeding(),
            ),
        );
    }

    public function testATieBetweenTheBestAcrossAndTheRestDecides() : void {
        $groups = self::pairOfGroups();
        [$plan, $strength] = self::twins(new BestAcross(1, rank: 2, from: $groups), new Rest(...$groups));

        $refusal = self::refusal(self::play(Tournament::start($plan), $strength));

        self::assertNotNull($refusal->tie);
        self::assertSame(['a2', 'b2'], self::entrantIds($refusal->tie->entrants));
    }

    public function testATieInAGroupDecidesIfItCanLeadToADecidingTieAcross() : void {
        $a = new Group('A', ['a1', 'x', 'y'], new RoundRobin(), rankingRules: [new Wins()]);
        $b = new Group('B', ['b1', 'b2', 'z'], new RoundRobin());
        $final = new Group('F', [Best::rank(2, from: $a), new BestAcross(1, rank: 3, from: [$a, $b])], new RoundRobin());
        $plan = new Plan(new Round($a, $b), new Round($final))->withRankingRules(new TotalPoints(), new TotalScore());
        // x and y are level in A, by wins. As third of A, y beats z, but x has the same as z.
        $tournament = self::results(
            Tournament::start($plan),
            ['a1' => 9, 'x' => 2],
            ['a1' => 9, 'y' => 5],
            ['x' => 1, 'y' => 1],
            ['b1' => 9, 'b2' => 5],
            ['b1' => 9, 'z' => 2],
            ['b2' => 1, 'z' => 1],
        );

        $refusal = self::refusal($tournament);

        self::assertNotNull($refusal->tie);
        self::assertSame(['A', ['x', 'y']], [$refusal->tie->group, self::entrantIds($refusal->tie->entrants)]);
        $xFirst = $tournament->orderByHand('A', ['x', 'y'], 'Coin.')->finishRound();
        self::assertSame(['x', 'y'], self::standing($xFirst->table('F')->rows));
        $yFirst = self::refusal($tournament->orderByHand('A', ['y', 'x'], 'Coin.'));
        self::assertNotNull($yFirst->tie);
        self::assertSame([null, ['x', 'z']], [$yFirst->tie->group, self::entrantIds($yFirst->tie->entrants)]);
    }

    /**
     * @param list<string> $moved
     */
    #[TestWith([null, ['pink'], "'pink', who is in none of its source groups"])]
    #[TestWith([null, ['red', 'red'], "'red' twice"])]
    #[TestWith([2, ['red'], '1 entrants instead of 2'])]
    public function testAnOwnRuleThatSelectsSomethingImpossibleStopsTheFinishing(?int $count, array $moved, string $problem) : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [self::own($a, $count, $moved), 'gray'], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan), ['red' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 1 can't be finished: the rule 'own' of group 'B' moved {$problem}.",
        );
    }

    /**
     * @param list<string> $moved what the rule selects of the open group, which has red only
     */
    #[TestWith([1, ['red', 'blue'], "'blue', who is in none of its source groups"])]
    #[TestWith([2, [], null])]
    #[TestWith([null, ['red'], null])]
    public function testAnOwnRuleOfAnOpenGroupTakesThoseWhoAreThere(?int $count, array $moved, ?string $problem) : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $open = new Group('O', [Matching::all($a, Column::Wins->is(1))], new RoundRobin());
        $b = new Group('B', [self::own($open, $count, $moved), 'gray', 'pink'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($open), new Round($b));
        self::assertEquals([new OpenGroup($open, [$a]), new OpenGroup($b, [$open])], $plan->openGroups());
        $tournament = self::play(Tournament::start($plan), ['red' => 1])->finishRound();

        if (null !== $problem) {
            self::assertRefused(static fn () : Tournament => $tournament->finishRound(), $problem);

            return;
        }
        self::assertSame([...$moved, 'gray', 'pink'], self::standing($tournament->finishRound()->table('B')->rows));
    }

    public function testAnOwnRuleCannotTakeMoreThanItSays() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $open = new Group('O', [Matching::all($a, Column::Games->is(1))], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round($open),
            new Round(new Group('B', [self::own($open, 1, ['red', 'blue']), 'gray'], new RoundRobin())),
        );
        $tournament = self::play(self::play(Tournament::start($plan), ['red' => 1])->finishRound(), ['red' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 2 can't be finished: the rule 'own' of group 'B' moved 2 entrants, more than its 1.",
        );
    }

    public function testARankOfAnOpenGroupTakesThoseWhoAreThere() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $open = new Group('O', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
        $b = new Group('B', [new Best(2, from: $open), 'gray'], new RoundRobin());
        $c = new Group('C', [new Rest($open), 'pink'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($open), new Round($b, $c));
        self::assertSame(['O', 'B', 'C'], self::open(Tournament::start($plan)));

        $finished = self::playOut($plan, ['red' => 3, 'blue' => 2, 'green' => 1]);

        self::assertSame(['red', 'gray'], self::standing($finished->table('B')->rows));
        self::assertSame(['pink'], self::standing($finished->table('C')->rows));
        self::assertSame([], $finished->games('C'));
    }

    public function testTheBestAcrossOpenGroupsAreThoseWhoAreThere() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $winners = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
        $nobody = new Group('N', [Matching::all($a, Column::Wins->atLeast(3))], new RoundRobin());
        $b = new Group('B', [new BestAcross(2, rank: 1, from: [$winners, $nobody]), 'gray'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($winners, $nobody), new Round($b));
        self::assertSame(['W', 'N', 'B'], self::open(Tournament::start($plan)));

        $finished = self::playOut($plan, ['red' => 3, 'blue' => 2, 'green' => 1]);

        self::assertSame(['red', 'gray'], self::standing($finished->table('B')->rows));
    }

    public function testAGroupWithFewerThanAGameNeedsHasNoneAndCanStillSettleATie() : void {
        $a = new Group('A', ['red', 'blue', 'green'], new RoundRobin());
        $three = new Group('O', [Matching::all($a, Column::Wins->atLeast(1))], new RoundRobin(entrantsPerGame: 3));
        $b = new Group('B', [new Best(1, from: $three), 'gray'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round($three), new Round($b));

        $tournament = self::reload(self::play(Tournament::start($plan), ['red' => 3, 'blue' => 2])->finishRound());

        self::assertSame([], $tournament->games('O'));
        self::assertSame(['red', 'blue'], self::standing($tournament->table('O')->rows));
        $refusal = self::refusal($tournament);
        self::assertNotNull($refusal->tie);

        $deciding = self::reload($tournament->addDecidingGame('O', $refusal->tie->entrants));
        self::assertSame(['O-1'], self::ids($deciding->playableGames()));
        $finished = self::reload(self::play($deciding, ['blue' => 1])->finishRound());

        self::assertSame(['blue', 'gray'], self::standing($finished->table('B')->rows));
    }

    public function testAPairingThatDoesNotFitTheNumberStopsTheFinishing() : void {
        $a = new Group('A', ['a', 'b', 'c', 'd', 'e', 'f'], new RoundRobin());
        $f = new Group('F', [Matching::all($a, Column::Wins->atLeast(2)), 'gold'], new GamesPerEntrant(3, strict: true));
        $plan = new Plan(new Round($a), new Round($f));
        $tournament = self::play(Tournament::start($plan), ['a' => 6, 'b' => 5, 'c' => 4, 'd' => 3, 'e' => 2, 'f' => 1]);
        $state = $tournament->toState();

        $refusal = self::refusal($tournament);

        self::assertStringStartsWith("Round 1 can't be finished, 5 entrants don't fit. Group 'F': ", $refusal->getMessage());
        self::assertStringContainsString('Correct the results of this round', $refusal->getMessage());
        self::assertSame($state, $tournament->toState());
        self::assertSame([], $tournament->games('F'));

        // With another result only three have two wins
        $game = array_find($tournament->games('A'), static fn (Game $game) : bool => ['d', 'f'] === self::entrantIds($game->entrants));
        self::assertNotNull($game);
        $corrected = self::results($tournament->removeResult($game), ['f' => 1, 'd' => 0]);
        self::assertCount(6, $corrected->finishRound()->games('F'));
    }

    public function testMissingPointsForTheNumberStopTheFinishing() : void {
        $a = new Group('A', range(1, 5), new RoundRobin());
        $f = new Group('F', [Matching::all($a, Column::Games->is(4))], new RoundRobin(entrantsPerGame: 5));
        $tournament = self::play(Tournament::start(new Plan(new Round($a), new Round($f))), [1 => 1]);

        self::assertRefused(static fn () : Tournament => $tournament->finishRound(), 'There are no points for a game of 5 entrants');
    }

    public function testAllRulesWorkTogetherInOneGroup() : void {
        $a = new Group('A', ['a1', 'a2', 'a3', 'a4'], new RoundRobin());
        $b = new Group('B', ['b1', 'b2', 'b3', 'b4'], new RoundRobin());
        $c = new Group('C', ['c1', 'c2', 'c3', 'c4'], new RoundRobin());
        $last = self::last($c);
        $all = new Group(
            'all',
            [
                'gold',
                new Best(1, from: $a),
                Matching::all($b, Column::Wins->atLeast(3)),
                new BestAcross(1, rank: 2, from: [$a, $b]),
                $last,
            ],
            new GamesPerEntrant(2),
        );
        $rest = new Group('rest', [new Rest($a, $b, $c)], new RoundRobin());
        $final = new Group('final', [new Best(2, from: $all), Best::rank(1, from: $rest)], new RoundRobin());
        $plan = new Plan(new Round($a, $b, $c), new Round($all, $rest), new Round($final));
        $strength = [
            'a1' => 40, 'a2' => 30, 'a3' => 20, 'a4' => 10,
            'b1' => 41, 'b2' => 31, 'b3' => 21, 'b4' => 11,
            'c1' => 42, 'c2' => 32, 'c3' => 22, 'c4' => 12,
            'gold' => 50,
        ];

        $second = self::playOut($plan, $strength, rounds: 1, rules: [$last::class]);

        self::assertSame(['gold', 'a1', 'b1', 'b2', 'c4'], self::inGroup($second, 'all'));
        // Those whom no rule has taken, by their rank and then by the order of the groups
        self::assertSame(['c1', 'a2', 'c2', 'a3', 'b3', 'c3', 'a4', 'b4'], self::inGroup($second, 'rest'));
        $over = self::playOut($plan, $strength, rules: [$last::class]);
        self::assertTrue($over->isOver());
        self::assertSame(['gold', 'c1', 'b1'], self::standing($over->table('final')->rows));
    }

    /**
     * @param Closure():(Plan|ProgressionRule) $plan
     */
    #[DataProvider('impossiblePlans')]
    public function testRefusesAnImpossiblePlan(Closure $plan, string $message) : void {
        self::assertRefused($plan, $message);
    }

    /**
     * @return iterable<string,array{Closure():(Plan|ProgressionRule),string}> the plan, or a rule that's refused at once
     */
    public static function impossiblePlans() : iterable {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $later = static fn (Group ...$groups) : Closure => static fn () : Plan => new Plan(new Round($a, $b), new Round(...$groups));
        $group = static fn (string $id, string|ProgressionRule ...$entries) : Group => new Group($id, $entries, new RoundRobin());

        $second = $group('second', new Best(2, from: $a));

        yield 'a rule with sources of two rounds' => [
            static fn () : Plan => new Plan(
                new Round($a, $b),
                new Round($second),
                new Round($group('F', new Rest($a, $second), 'x', 'y')),
            ),
            "Group 'F': a progression rule takes from groups 'A' and 'second' of different rounds. Use one rule per round.",
        ];

        yield 'two rests of one group' => [
            $later($group('F', new Rest($a), 'x'), $group('G', new Rest($b, $a), 'y')),
            "Group 'G' takes the rest of group 'A', which group 'F' already takes. A group has only one rest.",
        ];

        yield 'a rest that has nobody left' => [
            $later($group('F', new Best(3, from: $a)), $group('G', new Rest($a), 'x', 'y')),
            "Group 'G' takes the rest of group 'A', but the other rules take everybody.",
        ];

        yield 'a rest of one' => [
            $later($group('F', new Best(2, from: $a)), $group('G', new Rest($a))),
            "Group 'G' needs at least two entrants, it has 1.",
        ];

        yield 'a fixed entrant who is certainly in the rest' => [
            $later($group('F', 'red', new Rest($a))),
            "Round 2 would have the entrant 'red' twice: in group 'F' and in group 'F' from group 'A'.",
        ];

        yield 'a fixed entrant who certainly moves into one of two groups' => [
            $later(
                $group('F', 'blue', 'x'),
                $group('G', Matching::all($a, Column::Wins->is(1)), 'y'),
                $group('H', new Rest($a)),
            ),
            "Round 2 would have the entrant 'blue' twice: in group 'F' and in group 'H' or 'G' from group 'A'.",
        ];

        yield 'the same entrant across and by rank' => [
            $later(
                $group('F', new BestAcross(2, rank: 2, from: [$a, $b]), 'x'),
                $group('G', Best::rank(2, from: $b), 'y'),
            ),
            "Group 'G' takes rank 2 of group 'B', which group 'F' of the same round already takes.",
        ];

        yield 'more of one rank across than there are' => [
            $later(
                $group('F', new BestAcross(1, rank: 2, from: [$a, $b]), 'x'),
                $group('G', new BestAcross(1, rank: 2, from: [$a, $b]), 'y'),
                $group('H', Best::rank(2, from: $b), 'z'),
            ),
            "Group 'F': its round takes 3 entrants of rank 2 from groups 'A' and 'B', but only 2 have one.",
        ];

        yield 'more entrants of one round than there are' => [
            $later(
                $group('F', new Best(2, from: $a), 'x'),
                $group('G', self::own($a, 2, []), 'y'),
            ),
            "Group 'G': its round takes 4 entrants from group 'A', but there are only 3 spots.",
        ];

        yield 'a rank that no group has' => [
            $later($group('F', new BestAcross(1, rank: 4, from: [$a, $b]), 'x')),
            "Group 'F': its round takes 1 entrants of rank 4 from groups 'A' and 'B', but only 0 have one.",
        ];

        yield 'more best across than groups' => [
            static fn () : ProgressionRule => new BestAcross(3, rank: 1, from: [$a, $b]),
            'The best across 2 groups are from 1 to 2 entrants, one of each, not 3.',
        ];

        yield 'no rank across' => [
            static fn () : ProgressionRule => new BestAcross(1, rank: 0, from: [$a, $b]),
            'No group has a rank 0, ranks start at 1.',
        ];

        yield 'a group twice across' => [
            static fn () : ProgressionRule => new BestAcross(1, rank: 1, from: [$a, $a]),
            "The best across groups name group 'A' twice.",
        ];

        yield 'nothing across' => [
            static fn () : ProgressionRule => new BestAcross(1, rank: 1, from: []),
            'The best across groups need groups to take entrants from.',
        ];

        yield 'groups in which other scores are good' => [
            static fn () : ProgressionRule => new BestAcross(1, rank: 1, from: [$a, new Group('L', ['x', 'y'], new RoundRobin(), lowestScoreWins: true)]),
            "Groups 'A' and 'L' can't be compared, the lowest score wins in only one of them.",
        ];

        yield 'a rest of nothing' => [
            static fn () : ProgressionRule => new Rest(),
            'The rest needs a group to take entrants from.',
        ];

        yield 'a group twice in the rest' => [
            static fn () : ProgressionRule => new Rest($a, $a),
            "The rest names group 'A' twice.",
        ];

        yield 'no condition' => [
            static fn () : ProgressionRule => Matching::all($a),
            "A rule of group 'A' needs at least one condition.",
        ];
    }

    /**
     * @param list<RankingRule> $rules of the plan
     *
     * @return Plan a group of four and one of three, the better of their seconds and gold
     */
    private static function unequalGroups(array $rules) : Plan {
        $own = [new TotalPoints(), new TotalScore()];
        $a = new Group('A', ['a1', 'a2', 'a3', 'a4'], new RoundRobin(), rankingRules: $own);
        $b = new Group('B', ['b1', 'b2', 'b3'], new RoundRobin(), rankingRules: $own);
        $plan = new Plan(
            new Round($a, $b),
            new Round(new Group('F', [new BestAcross(1, rank: 2, from: [$a, $b]), 'gold'], new RoundRobin())),
        );

        return [] === $rules ? $plan : $plan->withRankingRules(...$rules);
    }

    /**
     * @return list<Group>
     */
    private static function pairOfGroups() : array {
        return [
            new Group('A', ['a1', 'a2', 'a3'], new RoundRobin()),
            new Group('B', ['b1', 'b2', 'b3'], new RoundRobin()),
        ];
    }

    /**
     * Two groups that end with the same numbers, the rules that take from them and a group for each.
     *
     * @return array{Plan,array<string,int>} and how strong everyone is
     */
    private static function twins(BestAcross $best, ?Rest $rest = null) : array {
        $groups = [new Group('F', [$best, 'gold'], new RoundRobin())];
        if (null !== $rest) {
            $groups[] = new Group('R', [$rest], new RoundRobin());
        }

        return [
            new Plan(new Round(...$best->from), new Round(...$groups)),
            ['a1' => 3, 'a2' => 2, 'a3' => 1, 'b1' => 3, 'b2' => 2, 'b3' => 1],
        ];
    }

    /**
     * An own progression rule: the last of a group.
     */
    private static function last(Group $from) : ProgressionRule {
        return new class ($from) implements ProgressionRule {
            public function __construct(private readonly Group $from) {}

            public static function type() : string {
                return 'last';
            }

            public function toState() : array {
                return ['from' => $this->from->id];
            }

            public static function fromState(SavedState $state) : static {
                return new self($state->group('from'));
            }

            public function sources() : array {
                return [$this->from];
            }

            public function count() : int {
                return 1;
            }

            public function openSpot(int $number) : OpenSpot {
                return new OpenSpot($this->from);
            }

            public function select(Tables $tables) : array {
                $rows = $tables->of($this->from)->rows;

                return [$rows[count($rows) - 1]->entrant];
            }
        };
    }

    /**
     * An own rule that selects whoever it was told to, from its group or not.
     *
     * @param list<string> $moved
     */
    private static function own(Group $from, ?int $count, array $moved) : ProgressionRule {
        return new class ($from, $count, $moved) implements ProgressionRule {
            /**
             * @param list<string> $moved
             */
            public function __construct(
                private readonly Group $from,
                private readonly ?int $count,
                private readonly array $moved,
            ) {}

            public static function type() : string {
                return 'own';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self($state->group('from'), null, []);
            }

            public function sources() : array {
                return [$this->from];
            }

            public function count() : ?int {
                return $this->count;
            }

            public function openSpot(int $number) : OpenSpot {
                return new OpenSpot($this->from);
            }

            public function select(Tables $tables) : array {
                return array_map(
                    function (string $id) use ($tables) : Entrant {
                        $known = array_column($tables->of($this->from)->rows, 'entrant');

                        return array_find($known, static fn (Entrant $entrant) : bool => $entrant->id() === $id)
                            ?? new Team($id, $id);
                    },
                    $this->moved,
                );
            }
        };
    }

    /**
     * Records every game that can be played: the stronger one wins, those who are equally strong draw.
     *
     * @param array<int> $strength by entrant, also their score
     */
    private static function play(Tournament $tournament, array $strength = []) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, self::resultOf($game, $strength));
        }

        return $tournament;
    }

    /**
     * @param array<int> $strength by entrant
     */
    private static function resultOf(Game $game, array $strength) : Result {
        self::assertTrue($game->allEntrantsKnown());

        return new Result(...array_map(
            static fn (Entrant $entrant) : SingleResult => new SingleResult($entrant, score: $strength[$entrant->id()] ?? 0),
            $game->entrants,
        ));
    }

    /**
     * Records each result in the open game of exactly these entrants.
     *
     * @param array<string,int> ...$results the scores by entrant
     */
    private static function results(Tournament $tournament, array ...$results) : Tournament {
        foreach ($results as $scores) {
            $game = array_find(
                $tournament->playableGames(),
                static fn (Game $game) : bool => [] === array_diff(self::entrantIds($game->entrants), array_keys($scores)),
            );
            self::assertNotNull($game, 'There is no open game of ' . implode(', ', array_keys($scores)));
            $tournament = $tournament->record($game, self::resultOf($game, $scores));
        }

        return $tournament;
    }

    /**
     * Plays a tournament twice, once in one go and once saved and loaded after every step, and compares the two.
     *
     * @param array<int>                          $strength by entrant
     * @param null|int                            $rounds   how many to finish, all of them by default
     * @param list<class-string<ProgressionRule>> $rules    the own rules of the plan
     */
    private static function playOut(Plan $plan, array $strength, ?int $rounds = null, array $rules = []) : Tournament {
        $reload = static fn (Tournament $tournament) : Tournament => Tournament::fromState(
            self::throughJson($tournament->toState()),
            rules: $rules,
        );
        $randomizer = new Randomizer(new Mt19937(2027));
        $straight = Tournament::start($plan, seed: 2027);
        $reloaded = $reload($straight);

        for ($round = 0; $round < ($rounds ?? count($plan->rounds)); ++$round) {
            foreach ($randomizer->shuffleArray($straight->playableGames()) as $game) {
                $result = self::resultOf($game, $strength);
                $straight = $straight->record($game, $result);
                $reloaded = $reload($reloaded->record($game->id, $result));
                self::assertSame(self::everything($straight), self::everything($reloaded));
            }
            $straight = $straight->finishRound();
            $reloaded = $reload($reloaded->finishRound());
            self::assertSame(self::everything($straight), self::everything($reloaded));
        }

        return $straight;
    }

    /**
     * @return array<mixed> all that a tournament tells
     */
    private static function everything(Tournament $tournament) : array {
        $tables = [];
        foreach ($tournament->plan->rounds as $round) {
            foreach ($round->groups as $group) {
                $tables[] = array_map(
                    static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank, $row->points, $row->score],
                    $tournament->table($group->id)->rows,
                );
            }
        }

        return [
            $tournament->toState(),
            $tables,
            self::ids($tournament->games()),
            self::ids($tournament->playableGames()),
            self::open($tournament),
        ];
    }

    /**
     * @return list<int|string> the group in the order of its spots, as the seeding has it
     */
    private static function inGroup(Tournament $tournament, string $group) : array {
        $spots = [];
        foreach ($tournament->games($group) as $game) {
            foreach ($game->spots as $i => $spot) {
                $entrant = $game->entrants[$i];
                self::assertInstanceOf(Entrant::class, $entrant);
                $spots[$spot] = $entrant->id();
            }
        }
        ksort($spots);

        return array_values($spots);
    }

    private static function refusal(Tournament $tournament) : CannotFinishRoundException {
        try {
            $finished = $tournament->finishRound();
        } catch (CannotFinishRoundException $e) {
            return $e;
        }
        self::fail(sprintf('Nothing was refused, %d games are open.', count($finished->openGames())));
    }

    /**
     * @return list<int|string>
     */
    private static function open(Tournament $tournament) : array {
        return array_map(static fn (OpenGroup $open) : int|string => $open->group->id, $tournament->openGroups());
    }

    private static function id(mixed $entrant) : int {
        self::assertInstanceOf(Entrant::class, $entrant);

        return (int) $entrant->id();
    }

    /**
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return list<int|string>
     */
    private static function entrantIds(array $entrants) : array {
        return array_values(
            array_map(
                static function (Entrant|OpenSpot $entrant) : int|string {
                    self::assertInstanceOf(Entrant::class, $entrant);

                    return $entrant->id();
                },
                $entrants,
            )
        );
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
     * @param list<TableRow> $rows
     *
     * @return list<int|string>
     */
    private static function standing(array $rows) : array {
        return array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $rows);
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
     * @param Closure():mixed $action
     */
    private static function assertRefused(Closure $action, string $message) : void {
        try {
            $action();
            self::fail('Nothing was refused.');
        } catch (TournamentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
