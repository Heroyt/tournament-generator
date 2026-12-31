<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\DecidingGames;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Group;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\ScorePerGame;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * Standings are compared as [entrant, rank]. Results are given as scores by entrant.
 *
 * @internal
 */
#[CoversNothing]
final class RankingTest extends TestCase
{
    /**
     * @param list<array{string,int}> $standing
     */
    #[DataProvider('builtInRules')]
    public function testEveryBuiltInRuleRanksItsOwnWay(RankingRule $rule, bool $lowestScoreWins, array $standing) : void {
        $group = new Group(
            'A',
            ['red', 'blue', 'gold', 'pink'],
            new RoundRobin(),
            new Points(win: 3, draw: 2),
            $lowestScoreWins,
            [$rule],
        );
        $tournament = self::play(
            Tournament::start(new Plan(new Round($group))),
            ['red' => 1, 'gold' => 0],
            ['blue' => 9, 'gold' => 9],
            ['blue' => 9, 'pink' => 9],
        );

        $table = $tournament->table($group);

        self::assertSame($standing, self::standing($table));
        // The one rule separated all who aren't level
        $rank = 1;
        foreach ($table->rows as $row) {
            self::assertSame($row->rank === $rank ? null : $rule, $row->separatedBy);
            $rank = $row->rank;
        }
    }

    /**
     * @return iterable<string,array{RankingRule,bool,list<array{string,int}>}>
     */
    public static function builtInRules() : iterable {
        yield 'points' => [new TotalPoints(), false, [['blue', 1], ['red', 2], ['gold', 3], ['pink', 3]]];

        yield 'points per game' => [new PointsPerGame(), false, [['red', 1], ['blue', 2], ['pink', 2], ['gold', 4]]];

        yield 'score' => [new TotalScore(), false, [['blue', 1], ['gold', 2], ['pink', 2], ['red', 4]]];

        yield 'score where the lowest wins' => [new TotalScore(), true, [['red', 1], ['gold', 2], ['pink', 2], ['blue', 4]]];

        yield 'score per game' => [new ScorePerGame(), false, [['blue', 1], ['pink', 1], ['gold', 3], ['red', 4]]];

        yield 'score per game where the lowest wins' => [new ScorePerGame(), true, [['red', 1], ['gold', 2], ['blue', 3], ['pink', 3]]];

        // Where the lowest score wins, gold has beaten red
        yield 'wins' => [new Wins(), true, [['gold', 1], ['red', 2], ['blue', 2], ['pink', 2]]];
    }

    public function testWithoutAChoiceItIsPointsAndThenScoreBothPerGame() : void {
        $tournament = self::play(
            Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'gold', 'pink'], new RoundRobin())))),
            ['blue' => 3, 'gold' => 2],
            ['red' => 5, 'pink' => 0],
        );

        $table = $tournament->table('A');

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3], ['pink', 4]], self::standing($table));
        self::assertSame([null, ScorePerGame::class, PointsPerGame::class, ScorePerGame::class], self::separators($table));
    }

    public function testTheRulesApplyOneAfterAnotherAndTheTableSaysWhichOneSeparatedTwoNeighbours() : void {
        $group = new Group('A', ['ann', 'bob', 'cat', 'dan'], new RoundRobin());
        $points = new TotalPoints();
        $direct = new DirectEncounter();
        $score = new ScorePerGame();
        $results = [['bob' => 1, 'ann' => 0], ['ann' => 9, 'cat' => 0], ['cat' => 2, 'dan' => 2]];
        $plan = new Plan(new Round($group));

        $table = self::play(Tournament::start($plan->withRankingRules($points, $direct, $score)), ...$results)->table($group);

        // Ann and bob have 3 points, cat and dan have 1 and drew
        self::assertSame([['bob', 1], ['ann', 2], ['dan', 3], ['cat', 4]], self::standing($table));
        self::assertSame([null, $direct, $points, $score], array_column($table->rows, 'separatedBy'));
        self::assertSame([], $table->ties());

        $other = self::play(Tournament::start($plan->withRankingRules($score, $points, $direct)), ...$results)->table($group);

        self::assertSame([['ann', 1], ['dan', 2], ['bob', 3], ['cat', 4]], self::standing($other));
        self::assertSame([null, $score, $score, $points], array_column($other->rows, 'separatedBy'));
    }

    public function testDirectEncounterLeavesThreeWhoBeatEachOtherInACircleLevel() : void {
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', ['red', 'blue', 'gold', 'pink'], new RoundRobin())))
                ->withRankingRules(new TotalPoints(), new DirectEncounter())
        );
        $tournament = self::play(
            $tournament,
            ['red' => 1, 'blue' => 0],
            ['blue' => 7, 'gold' => 0],
            ['gold' => 1, 'red' => 0],
            ['red' => 1, 'pink' => 0],
            ['blue' => 1, 'pink' => 0],
            ['gold' => 1, 'pink' => 0],
        );

        $table = $tournament->table('A');

        self::assertSame([['red', 1], ['blue', 1], ['gold', 1], ['pink', 4]], self::standing($table));
        self::assertSame([null, null, null, TotalPoints::class], self::separators($table));
        self::assertSame([['red', 'blue', 'gold']], array_map(self::ids(...), $table->ties()));
    }

    public function testDirectEncounterComparesThoseItLeavesLevelAgainByTheGamesAmongThem() : void {
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', ['dan', 'bob', 'cat', 'ann', 'eve', 'fay'], new RoundRobin())))
                ->withRankingRules(new TotalPoints(), new DirectEncounter())
        );
        // Ann, bob, cat and dan end with 7 points each
        $tournament = self::play(
            $tournament,
            ['ann' => 1, 'bob' => 1],
            ['ann' => 1, 'cat' => 0],
            ['ann' => 1, 'dan' => 0],
            ['cat' => 1, 'bob' => 0],
            ['bob' => 1, 'dan' => 0],
            ['cat' => 1, 'dan' => 1],
            ['eve' => 1, 'ann' => 0],
            ['fay' => 1, 'ann' => 0],
            ['bob' => 1, 'eve' => 0],
            ['fay' => 1, 'bob' => 0],
            ['eve' => 1, 'cat' => 0],
            ['cat' => 1, 'fay' => 0],
            ['dan' => 1, 'eve' => 0],
            ['dan' => 1, 'fay' => 0],
        );

        $table = $tournament->table('A');

        // Among the four, bob and cat are level, but cat has beaten bob. Eve and fay haven't met.
        self::assertSame(
            [['ann', 1], ['cat', 2], ['bob', 3], ['dan', 4], ['eve', 5], ['fay', 5]],
            self::standing($table),
        );
        self::assertSame(
            [null, DirectEncounter::class, DirectEncounter::class, DirectEncounter::class, TotalPoints::class, null],
            self::separators($table),
        );
    }

    public function testDirectEncounterCountsThePointsPerGameAmongThem() : void {
        $group = new Group('A', ['gold', 'blue', 'red'], new RoundRobin(2), rankingRules: [new DirectEncounter()]);
        $tournament = self::play(
            Tournament::start(new Plan(new Round($group))),
            ['red' => 1, 'gold' => 0],
            ['blue' => 1, 'gold' => 0],
            ['blue' => 1, 'gold' => 1],
        );

        // Blue has 4 points and red 3, but red has played once
        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($tournament->table($group)));
    }

    public function testAGameOfThreeCountsForDirectEncounterOnlyIfAllThreeAreLevel() : void {
        $points = new Points(win: 3, second: 2, loss: 1);
        $group = new Group('A', ['gold', 'blue', 'red', 'pink'], new RoundRobin(entrantsPerGame: 3), $points);
        $plan = new Plan(new Round($group));

        // Gold, blue and red end with 5 points each, and one game was theirs alone
        $table = self::play(
            Tournament::start($plan->withRankingRules(new TotalPoints(), new DirectEncounter())),
            ['red' => 3, 'blue' => 2, 'gold' => 1],
            ['pink' => 3, 'gold' => 2, 'blue' => 1],
            ['pink' => 3, 'gold' => 2, 'red' => 1],
            ['pink' => 3, 'blue' => 2, 'red' => 1],
        )->table($group);

        self::assertSame([['pink', 1], ['red', 2], ['blue', 3], ['gold', 4]], self::standing($table));

        // Gold, blue and red haven't won, gold was ahead of blue, but pink played in that game too
        $table = self::play(
            Tournament::start($plan->withRankingRules(new Wins(), new DirectEncounter())),
            ['pink' => 3, 'gold' => 2, 'blue' => 1],
        )->table($group);

        self::assertSame([['pink', 1], ['gold', 2], ['blue', 2], ['red', 2]], self::standing($table));
    }

    #[DataProvider('sizes')]
    public function testTheLotStaysWhateverTheResultsAndTheirOrder(int $entrants) : void {
        $random = new Randomizer(new Mt19937(2027 + $entrants));
        $plan = new Plan(new Round(new Group('A', range(1, $entrants), new RoundRobin())));
        // Before the first game everyone is level, so this is the order of the lot
        $drawn = self::ids(array_column(
            Tournament::start($plan->withRankingRules(new DrawingByLot()), 2027)->table('A')->rows,
            'entrant',
        ));
        $start = Tournament::start($plan->withRankingRules(new TotalPoints(), new DrawingByLot()), 2027);

        $results = [];
        $played = $start;
        foreach ($random->shuffleArray($start->games()) as $game) {
            self::assertTrue($game->allEntrantsKnown());
            [$first, $second] = $game->entrants;
            // A wrong result first, then the right one
            $played = $played->record($game, new Result(new SingleResult($first, 9), new SingleResult($second, 0)));
            $results[$game->id] = new Result(
                new SingleResult($first, $random->getInt(0, 1)),
                new SingleResult($second, $random->getInt(0, 1)),
            );
            $played = $played->record($game, $results[$game->id]);

            $table = $played->table('A');

            self::assertSame([], $table->ties());
            foreach (array_slice($table->rows, 1) as $i => $row) {
                $above = $table->rows[$i];
                if ($above->points === $row->points) {
                    self::assertSame(DrawingByLot::class, self::separator($row));
                    self::assertLessThan(
                        array_search($row->entrant->id(), $drawn, true),
                        array_search($above->entrant->id(), $drawn, true),
                    );
                }
            }
            self::assertSame(self::standing($table), self::standing($played->table('A')));
        }

        $straight = $start;
        foreach ($start->games() as $game) {
            $straight = $straight->record($game, $results[$game->id]);
        }

        self::assertSame(self::standing($played->table('A')), self::standing($straight->table('A')));
    }

    /**
     * @return iterable<int,array{int}>
     */
    public static function sizes() : iterable {
        for ($entrants = 2; $entrants <= 12; ++$entrants) {
            yield $entrants => [$entrants];
        }
    }

    public function testTheLotFollowsFromTheSeedTheGroupAndTheEntrant() : void {
        $entrants = range(1, 8);
        $plan = new Plan(
            new Round(new Group('A', $entrants, new RoundRobin())),
            new Round(new Group('B', $entrants, new RoundRobin())),
        )->withRankingRules(new DrawingByLot());
        $standing = static fn (int $seed, string $group) : array => self::standing(Tournament::start($plan, $seed)->table($group));

        // This order mustn't change from one version to the next, or the tables of saved tournaments would
        self::assertSame([8, 2, 5, 3, 4, 6, 1, 7], array_column($standing(2027, 'A'), 0));
        self::assertSame($standing(2027, 'A'), $standing(2027, 'A'));
        self::assertNotSame($standing(2027, 'A'), $standing(2028, 'A'));
        self::assertNotSame($standing(2027, 'A'), $standing(2027, 'B'));
    }

    public function testTheLotStaysWhenTheApplicationChangesTheIdsOfItsObjects() : void {
        $teams = array_map(static fn (int $id) : Team => new Team($id, "Team {$id}"), range(1, 8));
        $tournament = Tournament::start(
            new Plan(new Round(new Group('A', $teams, new RoundRobin())))->withRankingRules(new DrawingByLot()),
            2027,
        );
        $drawn = array_column($tournament->table('A')->rows, 'entrant');

        foreach ($teams as $team) {
            $team->id = "renumbered {$team->id}";
        }

        self::assertSame($drawn, array_column($tournament->table('A')->rows, 'entrant'));
    }

    public function testWithDrawingByLotAsTheLastRuleNoTieIsLeftWhenARoundIsFinished() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'gray'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin())))
            ->withRankingRules(new PointsPerGame(), new ScorePerGame(), new DrawingByLot())
        ;
        $tournament = Tournament::start($plan, 2027);
        // Every game is drawn
        foreach ($tournament->playableGames() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            [$first, $second] = $game->entrants;
            $tournament = $tournament->record($game, new Result(new SingleResult($first, 1), new SingleResult($second, 1)));
        }
        $table = $tournament->table($a);

        $finished = $tournament->finishRound();

        self::assertSame([], $table->ties());
        self::assertSame([], $finished->tiesDecidedBySeeding());
        self::assertSame(
            array_slice(self::ids(array_column($table->rows, 'entrant')), 0, 2),
            self::ids($finished->games('B')[0]->allEntrantsKnown() ? $finished->games('B')[0]->entrants : []),
        );
    }

    public function testTheOwnRulesOfAGroupReplaceThoseOfThePlan() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $wins = new Wins();
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin(), rankingRules: [$wins]);
        $default = new Plan(new Round($a, $b));
        $score = new TotalScore();
        $plan = $default->withRankingRules($score);
        $results = [['red' => 2, 'blue' => 2], ['red' => 1, 'gold' => 0], ['gray' => 2, 'pink' => 2], ['gray' => 1, 'cyan' => 0]];

        $tournament = self::play(Tournament::start($plan), ...$results);

        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($tournament->table($a)));
        self::assertSame([null, $score, $score], array_column($tournament->table($a)->rows, 'separatedBy'));
        // Pink has a higher score than cyan, which counts for nothing here
        self::assertSame([['gray', 1], ['pink', 2], ['cyan', 2]], self::standing($tournament->table($b)));
        self::assertSame([null, $wins, null], array_column($tournament->table($b)->rows, 'separatedBy'));
        // The plan it was made from keeps the default
        self::assertSame(
            [null, PointsPerGame::class, PointsPerGame::class],
            self::separators(self::play(Tournament::start($default), ...$results)->table($a)),
        );
    }

    public function testRefusesAnEmptyListOfRules() : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], new RoundRobin())));

        self::assertRefused(static fn () : Plan => $plan->withRankingRules(), 'A plan needs at least one ranking rule.');
        self::assertRefused(
            static fn () : Group => new Group('A', ['red', 'blue'], new RoundRobin(), rankingRules: []),
            "Group 'A' has an empty list of ranking rules.",
        );
    }

    public function testTheSameRuleTwiceChangesNothing() : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue', 'gold', 'pink'], new RoundRobin())));
        $results = [['blue' => 1, 'red' => 0], ['gold' => 2, 'pink' => 2]];
        $table = static fn (RankingRule ...$rules) : Table => self::play(
            Tournament::start($plan->withRankingRules(...$rules)),
            ...$results,
        )->table('A');
        $points = new TotalPoints();
        $direct = new DirectEncounter();

        self::assertEquals($table($points, $direct), $table($points, $points, $direct, $direct));
    }

    public function testAnOwnRuleDecidesTablesAndFinishingAndIsSavedAndLoaded() : void {
        $a = new Group('A', ['blue', 'red', 'gold'], new RoundRobin());
        $own = new ScoreDifference(cap: 3);
        $c = new Group('C', ['gray', 'pink', 'cyan'], new RoundRobin(), lowestScoreWins: true, rankingRules: [new TotalPoints(), $own]);
        $plan = new Plan(new Round($a, $c), new Round(new Group('final', [new Best(1, from: $a), new Best(1, from: $c)], new RoundRobin())))
            ->withRankingRules(new TotalPoints(), $own, new TotalScore())
        ;
        // Everyone wins once
        $tournament = self::play(
            Tournament::start($plan, 2027),
            ['red' => 5, 'blue' => 0],
            ['blue' => 9, 'gold' => 0],
            ['gold' => 2, 'red' => 0],
            ['gray' => 10, 'pink' => 12],
            ['pink' => 10, 'cyan' => 11],
            ['cyan' => 10, 'gray' => 19],
        );

        // Without the cap or by the score, blue would be first
        self::assertSame([['red', 1], ['blue', 2], ['gold', 3]], self::standing($tournament->table($a)));
        self::assertSame([null, $own, $own], array_column($tournament->table($a)->rows, 'separatedBy'));
        // Gray and pink are level over all three games, and the rule is asked again about theirs
        self::assertSame([['cyan', 1], ['gray', 2], ['pink', 3]], self::standing($tournament->table($c)));

        $loaded = self::reload($tournament);
        self::assertEquals($tournament->table($a), $loaded->table($a));
        self::assertEquals($tournament->table($c), $loaded->table($c));

        $finished = $loaded->finishRound();

        self::assertSame(['red', 'cyan'], self::ids(array_column($finished->table('final')->rows, 'entrant')));
        $over = self::play(self::reload($finished), ['cyan' => 1, 'red' => 0])->finishRound();
        self::assertTrue($over->isOver());
        self::assertSame([['cyan', 1], ['red', 2]], self::standing(self::reload($over)->table('final')));
        self::assertRefused(
            static fn () : Tournament => Tournament::fromState($over->toState()),
            "there is no rule of the type 'score-difference'. An own rule class has to be passed when loading.",
        );
    }

    public function testTheLotsOfDifferentEntrantsCantBeTheSame() : void {
        // Written one after the other, seed, group and entrant would read the same for these two
        $one = new Group('1', ['2 3', 'x'], new RoundRobin(), rankingRules: [new TotalPoints()]);
        $two = new Group('1 2', ['3', 'y'], new RoundRobin(), rankingRules: [new TotalPoints()]);
        $plan = new Plan(
            new Round($one, $two),
            new Round(new Group('F', [new BestAcross(1, 1, [$one, $two]), 'z'], new RoundRobin())),
        )->withRankingRules(new TotalPoints(), new DrawingByLot());
        $tournament = Tournament::start($plan, 7);
        foreach ($tournament->playableGames() as $game) {
            self::assertTrue($game->allEntrantsKnown());
            [$first, $second] = $game->entrants;
            $tournament = $tournament->record($game, new Result(new SingleResult($first, 1), new SingleResult($second, 0)));
        }

        self::assertCount(1, $tournament->finishRound()->games('F'));
    }

    /**
     * Records each result in the open game of exactly these entrants.
     *
     * @param array<string,int> ...$results scores by entrant
     */
    private static function play(Tournament $tournament, array ...$results) : Tournament {
        foreach ($results as $scores) {
            $names = array_keys($scores);
            sort($names);
            $game = array_find(
                $tournament->playableGames(),
                static function ($game) use ($names) : bool {
                    $ids = $game->allEntrantsKnown() ? self::ids($game->entrants) : [];
                    sort($ids);

                    return $ids === $names;
                },
            );
            self::assertNotNull($game, 'There is no open game of ' . implode(', ', $names));
            $singles = [];
            foreach ($scores as $entrant => $score) {
                $singles[] = new SingleResult($entrant, $score);
            }
            $tournament = $tournament->record($game, new Result(...$singles));
        }

        return $tournament;
    }

    private static function reload(Tournament $tournament) : Tournament {
        $json = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);

        return Tournament::fromState($state, [ScoreDifference::class]);
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_values(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants));
    }

    /**
     * @return list<array{int|string,int}>
     */
    private static function standing(Table $table) : array {
        return array_map(static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank], $table->rows);
    }

    /**
     * @return list<null|class-string<DecidingGames|OrderByHand|RankingRule>>
     */
    private static function separators(Table $table) : array {
        return array_map(self::separator(...), $table->rows);
    }

    /**
     * @return null|class-string<DecidingGames|OrderByHand|RankingRule>
     */
    private static function separator(TableRow $row) : ?string {
        return null === $row->separatedBy ? null : $row->separatedBy::class;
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
