<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\ProgressionRule;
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
final class ProgressionTest extends TestCase
{
    public function testTheBestOfEachGroupMeetInTheFinal() : void {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan', 'lime'], new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
        $start = Tournament::start(new Plan(new Round($a, $b), new Round($final)), seed: 2027);

        $tournament = self::play($start, ['blue' => 9, 'green' => 5, 'cyan' => 8, 'gray' => 3])->finishRound();

        self::assertSame([['final-1', 'blue', 'cyan']], self::meetings($tournament->games('final')));
        self::assertSame([['final-1', 'A 1', 'B 1']], self::meetings($start->games('final')), 'The old one stays.');
    }

    public function testGamesOfLaterRoundsExistFromTheStartWithOpenSpots() : void {
        $plan = self::cup();
        $tournament = Tournament::start($plan, seed: 2027);

        self::assertSame(
            [
                ['final-1', 'A 1', 'B 1'],
                ['low-1', 'A 3', 'B 3'],
                ['final-2', 'gold', 'B 1'],
                ['low-2', 'A 4', 'B 3'],
                ['final-3', 'A 1', 'gold'],
                ['low-3', 'A 3', 'A 4'],
                ['grand-1', 'final 2', 'low 1'],
            ],
            array_slice(self::meetings($tournament->games()), 9),
        );
        foreach ($tournament->games('final') as $game) {
            self::assertFalse($game->allEntrantsKnown());
        }
        $spot = $tournament->games('final')[0]->entrants[0];
        self::assertInstanceOf(OpenSpot::class, $spot);
        self::assertSame([$plan->rounds[0]->groups[0]], $spot->from);
        self::assertSame(1, $spot->rank);
        self::assertSame(16 * 10 + 13 * 2 + 2 * 5, $tournament->totalMinutes(10, 2, 5));
    }

    public function testAfterFinishingTheSameGamesHaveThoseWhoMovedOn() : void {
        $start = Tournament::start(self::cup(), seed: 2027);
        $strength = ['red' => 9, 'blue' => 8, 'green' => 7, 'gray' => 6, 'pink' => 5, 'cyan' => 4, 'lime' => 1];

        $tournament = self::play($start, $strength)->finishRound();

        self::assertSame(self::ids($start->games()), self::ids($tournament->games()));
        // The place of a rule in the entrant list is the seeding of those it moves
        self::assertSame(
            [
                ['final-1', 'red', 'gray'],
                ['low-1', 'green', 'cyan'],
                ['final-2', 'gold', 'gray'],
                ['low-2', 'lime', 'cyan'],
                ['final-3', 'red', 'gold'],
                ['low-3', 'green', 'lime'],
                ['grand-1', 'final 2', 'low 1'],
            ],
            array_slice(self::meetings($tournament->games()), 9),
        );
        self::assertSame(['red', 'gold', 'gray'], self::standing($tournament->table('final')->rows), 'Seeded as in the entrant list');

        $tournament = self::play($tournament, $strength)->finishRound();

        self::assertSame([['grand-1', 'gray', 'green']], self::meetings($tournament->games('grand')));
    }

    public function testTakesASingleRankOrARange() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'gray', 'pink'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(
                new Group('X', [Best::ranks(3, 4, from: $a), 'cyan'], new RoundRobin()),
                new Group('Y', [Best::rank(2, from: $a), 'lime'], new RoundRobin()),
            ),
        );

        $tournament = self::play(Tournament::start($plan), ['red' => 9, 'blue' => 8, 'gold' => 7, 'gray' => 6])->finishRound();

        self::assertSame(['gold', 'gray', 'cyan'], self::standing($tournament->table('X')->rows));
        self::assertSame(['blue', 'lime'], self::standing($tournament->table('Y')->rows));
    }

    public function testTheTableOfAGroupWithOpenSpotsListsThoseWhoAreKnown() : void {
        $tournament = Tournament::start(self::cup());

        self::assertSame(['gold'], self::standing($tournament->table('final')->rows));
        self::assertSame([], $tournament->table('low')->rows);
        self::assertSame([], $tournament->playingFewer('final'));
    }

    public function testOnlyGamesOfTheCurrentRoundCanBePlayed() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [new Best(1, from: $a), 'gold'], new RoundRobin())),
            new Round(new Group('C', ['gray', 'pink'], new RoundRobin())),
        );
        $start = Tournament::start($plan);

        self::assertSame(['A-1', 'B-1', 'C-1'], self::ids($start->openGames()));
        self::assertSame(['A-1'], self::ids($start->playableGames()));
        self::assertSame([], $start->playableGames('B'));
        self::assertSame($plan->rounds[0], $start->currentRound());

        $tournament = self::play($start, ['red' => 1])->finishRound();

        self::assertSame(['B-1'], self::ids($tournament->playableGames()));
        self::assertSame($plan->rounds[1], $tournament->currentRound());
        self::assertFalse($tournament->isOver());

        $tournament = self::play($tournament)->finishRound();
        $tournament = self::play($tournament)->finishRound();

        self::assertTrue($tournament->isOver());
        self::assertNull($tournament->currentRound());
        self::assertSame([], $tournament->playableGames());
        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            'The tournament is over, every round is finished already.',
        );
    }

    #[TestWith([3, "Round 1 can't be finished, these games are open: 'A-2', 'A-3'."])]
    #[TestWith([4, "Round 1 can't be finished, these games are open: 'A-2', 'A-3', 'A-4', 'A-5', 'A-6'."])]
    #[TestWith([6, "Round 1 can't be finished, these games are open: 'A-2', 'A-3', 'A-4', 'A-5', 'A-6' and 9 more."])]
    public function testARoundWithOpenGamesCantBeFinished(int $entrants, string $message) : void {
        $a = new Group('A', range(1, $entrants), new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a)));
        $tournament = $tournament->record('A-1', self::draw($tournament->games()[0]));

        self::assertRefused(static fn () : Tournament => $tournament->finishRound(), $message);
    }

    public function testUntilTheRoundIsFinishedCorrectionsChangeNothingLater() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), 'gold'], new RoundRobin());
        $played = self::play(Tournament::start(new Plan(new Round($a), new Round($final))), ['red' => 2, 'blue' => 1]);

        self::assertSame([['final-1', 'A 1', 'gold']], self::meetings($played->games('final')));
        $corrected = $played->removeResult('A-1');
        $corrected = self::play($corrected, ['red' => 1, 'blue' => 2]);
        self::assertSame([['final-1', 'A 1', 'gold']], self::meetings($corrected->games('final')));

        self::assertSame([['final-1', 'blue', 'gold']], self::meetings($corrected->finishRound()->games('final')));
    }

    public function testALaterRoundTakesNoResultsYet() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', ['gold', 'gray'], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan));

        self::assertRefused(
            static fn () : Tournament => $tournament->record('B-1', self::draw($tournament->games()[1])),
            "Game 'B-1' is in round 2, which hasn't started: round 1 has to be finished first.",
        );
        // It's open already
        self::assertEquals($tournament, $tournament->removeResult('B-1'));
    }

    public function testAFinishedRoundKeepsItsResults() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', ['gold', 'gray'], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan))->finishRound();
        $message = "Game 'A-1' is in round 1, which is finished: its result can't be changed anymore.";

        self::assertRefused(
            static fn () : Tournament => $tournament->record('A-1', self::draw($tournament->games()[0])),
            $message,
        );
        self::assertRefused(static fn () : Tournament => $tournament->removeResult('A-1'), $message);
    }

    /**
     * @param Closure(Group,Group):list<Group> $second the groups of the second round
     */
    #[DataProvider('tiesThatDecide')]
    public function testATieThatDecidesWhoMovesOnOrWhereStopsTheFinishing(Closure $second) : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $c = new Group('C', ['gray', 'pink'], new RoundRobin());
        $plan = new Plan(new Round($a, $c), new Round(...$second($a, $c)));
        // Red and blue draw and both beat gold
        $tournament = self::play(Tournament::start($plan), ['red' => 2, 'blue' => 2, 'pink' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 1 can't be finished: 'red' and 'blue' are level in group 'A', and that decides who moves on or into which group.",
        );
    }

    /**
     * @return iterable<string,array{Closure(Group,Group):list<Group>}>
     */
    public static function tiesThatDecide() : iterable {
        yield 'only one of them moves on' => [
            static fn (Group $a, Group $c) : array => [new Group('F', [new Best(1, from: $a), new Best(1, from: $c)], new RoundRobin())],
        ];

        yield 'into different groups' => [
            static fn (Group $a, Group $c) : array => [
                new Group('F', [new Best(1, from: $a), new Best(1, from: $c)], new RoundRobin()),
                new Group('G', [Best::rank(2, from: $a), Best::rank(2, from: $c)], new RoundRobin()),
            ],
        ];
    }

    public function testATieThatDecidesAboutAGroupOfALaterRoundStopsTheFinishing() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [new Best(2, from: $a), 'gray'], new RoundRobin())),
            new Round(new Group('C', [new Best(1, from: $a), 'pink'], new RoundRobin())),
        );
        $tournament = self::play(Tournament::start($plan), ['red' => 2, 'blue' => 2]);

        self::assertRefused(static fn () : Tournament => $tournament->finishRound(), "'red' and 'blue' are level in group 'A'");
    }

    public function testThreeLevelEntrantsOfWhomTwoMoveOnAreAllNamed() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan));

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "'red' and 'blue' and 'gold' are level in group 'A'",
        );
    }

    /**
     * @param Closure(Group):list<Group> $second the groups of the second round
     */
    #[DataProvider('tiesOfOrderOnly')]
    public function testATieThatOnlyChangesTheOrderIsDecidedByTheSeeding(Closure $second) : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(...$second($a)));
        // Blue and red are level, red is seeded higher
        $tournament = self::play(Tournament::start($plan), ['red' => 2, 'blue' => 2]);
        self::assertSame([], $tournament->tiesDecidedBySeeding());

        $finished = $tournament->finishRound();

        self::assertSame(['gray', 'red', 'blue'], self::standing($finished->table('F')->rows));
        self::assertSame([['A', ['red', 'blue']]], self::ties($finished->tiesDecidedBySeeding()));
        $loaded = self::reload($finished);
        self::assertSame([['A', ['red', 'blue']]], self::ties($loaded->tiesDecidedBySeeding()));
        self::assertSame($finished->toState(), $loaded->toState());
    }

    /**
     * @return iterable<string,array{Closure(Group):list<Group>}>
     */
    public static function tiesOfOrderOnly() : iterable {
        yield 'through one rule' => [
            static fn (Group $a) : array => [new Group('F', ['gray', new Best(2, from: $a)], new RoundRobin())],
        ];

        yield 'through two rules into one group' => [
            static fn (Group $a) : array => [
                new Group('F', ['gray', new Best(1, from: $a), Best::rank(2, from: $a)], new RoundRobin()),
            ],
        ];
    }

    public function testATieAmongThoseWhoStayIsNotReported() : void {
        $a = new Group('A', ['red', 'blue', 'gold', 'gray'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin())));

        $tournament = self::play(Tournament::start($plan), ['red' => 9, 'blue' => 8])->finishRound();

        self::assertSame([], $tournament->tiesDecidedBySeeding());
        self::assertSame(['red', 'blue'], self::standing($tournament->table('B')->rows));
    }

    public function testAnEntrantMovesIntoGroupsOfDifferentRounds() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [new Best(1, from: $a), 'gold'], new RoundRobin())),
            new Round(new Group('C', [new Best(1, from: $a), 'gray'], new RoundRobin())),
        );

        $tournament = self::play(Tournament::start($plan), ['red' => 1])->finishRound();

        self::assertSame(
            [['B-1', 'red', 'gold'], ['C-1', 'red', 'gray']],
            array_slice(self::meetings($tournament->games()), 1),
        );
    }

    public function testAnEntrantWhoWouldBeInARoundTwiceStopsTheFinishing() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round(
                new Group('B', [new Best(1, from: $a), 'gold'], new RoundRobin()),
                new Group('C', ['red', 'gray'], new RoundRobin()),
            ),
        );
        // It's only certain once red has won
        $tournament = self::play(Tournament::start($plan), ['red' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 1 can't be finished: the entrant 'red' would be in round 2 twice, in group 'B' and in group 'C'.",
        );
        $corrected = self::play($tournament->removeResult('A-1'), ['blue' => 1])->finishRound();
        self::assertSame(['blue', 'gold'], self::standing($corrected->table('B')->rows));
    }

    public function testAnEntrantWhoWouldMoveFromTwoRoundsIntoOneStopsTheFinishing() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['red', 'gold'], new RoundRobin());
        $plan = new Plan(
            new Round($a),
            new Round($b),
            new Round(new Group('C', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin())),
        );
        $tournament = self::play(Tournament::start($plan), ['red' => 1])->finishRound();
        $tournament = self::play($tournament, ['red' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 2 can't be finished: the entrant 'red' would be in round 3 twice, in group 'C' and in group 'C'.",
        );
    }

    /**
     * @param Closure():Plan $plan
     */
    #[DataProvider('impossiblePlans')]
    public function testRefusesAnImpossiblePlan(Closure $plan, string $message) : void {
        self::assertRefused($plan, $message);
    }

    /**
     * @return iterable<string,array{Closure():Plan,string}>
     */
    public static function impossiblePlans() : iterable {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink'], new RoundRobin());

        yield 'a source that the plan does not have' => [
            static fn () : Plan => new Plan(new Round($b), new Round(self::group('F', new Best(2, from: $a)))),
            "Group 'F' takes entrants from group 'A', which the plan doesn't have.",
        ];

        yield 'another group with the id of one in the plan' => [
            static fn () : Plan => new Plan(
                new Round(self::group('A', 'red', 'blue')),
                new Round(self::group('F', new Best(2, from: $a))),
            ),
            "Group 'F' takes entrants from group 'A', but the plan has another group with this id.",
        ];

        yield 'a source in the same round' => [
            static fn () : Plan => new Plan(new Round($a, self::group('F', new Best(2, from: $a), 'gray'))),
            "Group 'F' takes entrants from group 'A', which is not in an earlier round.",
        ];

        yield 'a source in a later round' => [
            static fn () : Plan => new Plan(new Round(self::group('F', new Best(2, from: $a))), new Round($a)),
            "Group 'F' takes entrants from group 'A', which is not in an earlier round.",
        ];

        yield 'more entrants than the source has' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', new Best(4, from: $a)))),
            "Group 'F' takes 4 entrants from group 'A', but there are only 3 spots.",
        ];

        yield 'a rank that the source does not have' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', Best::rank(4, from: $a), 'gray'))),
            "Group 'F' takes rank 4 of group 'A', which has only 3 spots.",
        ];

        yield 'a rank twice in one group' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', new Best(1, from: $a), new Best(1, from: $a)))),
            "Group 'F' takes rank 1 of group 'A', which group 'F' of the same round already takes.",
        ];

        yield 'a rank in two groups of one round' => [
            static fn () : Plan => new Plan(
                new Round($a),
                new Round(self::group('F', new Best(2, from: $a)), self::group('G', Best::rank(2, from: $a), 'gray')),
            ),
            "Group 'G' takes rank 2 of group 'A', which group 'F' of the same round already takes.",
        ];

        yield 'a fixed entrant who certainly moves into the same group' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', 'red', new Best(3, from: $a)))),
            "Round 2 would have the entrant 'red' twice: in group 'F' and in group 'F' from group 'A'.",
        ];

        yield 'a fixed entrant who certainly moves into another group of the round' => [
            static fn () : Plan => new Plan(
                new Round($a),
                new Round(self::group('F', 'blue', 'pink'), self::group('G', new Best(2, from: $a)), self::group('H', Best::rank(3, from: $a), 'gray')),
            ),
            "Round 2 would have the entrant 'blue' twice: in group 'F' and in group 'G' or 'H' from group 'A'.",
        ];

        yield 'no rank at all' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', new Best(0, from: $a), 'gray', 'pink'))),
            "A rule of group 'A' has to move at least one entrant, not 0.",
        ];

        yield 'a rank below one' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', Best::rank(0, from: $a), 'gray'))),
            "Group 'A' has no rank 0, ranks start at 1.",
        ];

        yield 'a rule that moves nobody' => [
            static fn () : Plan => new Plan(new Round($a), new Round(self::group('F', self::odd($a, count: 0), 'gray'))),
            "Group 'F': a progression rule moves at least one entrant, or says null if that depends on the results, not 0.",
        ];
    }

    public function testRefusesAnEntrantWhoCertainlyMovesIntoARoundFromTwoGroups() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $x = new Group('X', ['red', 'gray'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());
        $g = new Group('G', [new Best(2, from: $x)], new RoundRobin());

        self::assertRefused(
            static fn () : Plan => new Plan(new Round($a), new Round($x), new Round($f, $g)),
            "Round 3 would have the entrant 'red' twice: in group 'F' from group 'A' and in group 'G' from group 'X'.",
        );
    }

    public function testRefusesWhatIsCertainThroughSeveralRounds() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', [new Best(2, from: $a)], new RoundRobin());
        $c = new Group('C', [new Best(2, from: $b), 'red'], new RoundRobin());

        self::assertRefused(
            static fn () : Plan => new Plan(new Round($a), new Round($b), new Round($c)),
            "Round 3 would have the entrant 'red' twice",
        );
    }

    #[DataProvider('sizes')]
    public function testAWholeTournamentEndsTheSameWhenSavedAndLoadedAfterEveryStep(int $size, int $perGame) : void {
        $plan = self::championship($size, $perGame);
        $randomizer = new Randomizer(new Mt19937(2027));
        // Who is stronger always wins, so there are no ties
        $strength = array_combine(range(1, 4 * $size), $randomizer->shuffleArray(range(1, 4 * $size)));
        $straight = Tournament::start($plan, seed: 2027);
        $reloaded = self::reload($straight);
        $ids = self::ids($straight->games());

        while (!$straight->isOver()) {
            foreach ($randomizer->shuffleArray($straight->playableGames()) as $game) {
                $result = self::resultOf($game, $strength);
                $straight = $straight->record($game, $result);
                $reloaded = self::reload($reloaded->record($game, $result));

                self::assertSame(self::everything($straight), self::everything($reloaded));
            }
            $straight = $straight->finishRound();
            $reloaded = self::reload($reloaded->finishRound());

            self::assertSame(self::everything($straight), self::everything($reloaded));
        }

        self::assertSame($ids, self::ids($straight->games()));
        self::assertSame([], $straight->openGames());
        self::assertCount(count($ids), array_filter($straight->games(), static fn (Game $game) : bool => $game->allEntrantsKnown()));
        // The strongest of all has won everything
        self::assertSame(array_search(4 * $size, $strength, true), $straight->table('final')->rows[0]->entrant->id());
    }

    /**
     * @return iterable<string,array{int,int}> entrants in each of the four groups, and in each game of them
     */
    public static function sizes() : iterable {
        for ($size = 2; $size <= 6; ++$size) {
            yield "groups of {$size}" => [$size, 2];
        }

        yield 'groups of 5 with games of 3' => [5, 3];
    }

    public function testTheApplicationGetsItsOwnObjectsFromAFinishedRound() : void {
        [$red, $blue, $gold] = [new Team('red', 'Red'), new Team('blue', 'Blue'), new Team('gold', 'Gold')];
        $a = new Group('A', [$red, $blue], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [new Best(2, from: $a), $gold], new RoundRobin())));
        $start = Tournament::start($plan);
        $tournament = self::play($start)->removeResult('A-1');
        $tournament = self::play($tournament)->finishRound();

        $loaded = Tournament::fromState($tournament->toState(), entrants: [$red, $blue, $gold]);

        foreach ([$tournament, $loaded] as $finished) {
            self::assertSame([$red, $gold], $finished->games('B')[0]->entrants);
            self::assertSame([$red, $blue, $gold], array_column($finished->table('B')->rows, 'entrant'));
            self::assertSame([$red, $blue], $finished->tiesDecidedBySeeding()[0]->entrants);
        }
    }

    public function testFinishingTakesTheIdsTheObjectsHadWhenThePlanWasMade() : void {
        [$red, $blue] = [new Team('red', 'Red'), new Team('blue', 'Blue')];
        $a = new Group('A', [$red, $blue], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [new Best(2, from: $a)], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan));

        $red->id = 'changed';
        $finished = $tournament->finishRound();

        self::assertSame([$red, $blue], $finished->games('B')[0]->entrants);
        self::assertSame([$red, $blue], $finished->tiesDecidedBySeeding()[0]->entrants);
        self::assertSame([['A', ['red', 'blue']]], self::ties(Tournament::fromState($finished->toState())->tiesDecidedBySeeding()));
    }

    public function testAnApplicationCanWriteItsOwnRule() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $rule = self::last($a);
        $plan = new Plan(new Round($a), new Round(new Group('B', [$rule, 'gray'], new RoundRobin())));
        $start = Tournament::start($plan);

        $state = self::throughJson($start->toState());
        $tournament = self::play(Tournament::fromState($state, rules: [$rule::class]), ['red' => 2, 'blue' => 1])->finishRound();

        self::assertSame([['B-1', 'gold', 'gray']], self::meetings($tournament->games('B')));
        self::assertStringContainsString('"entrants":[{"type":"last","from":"A"},"gray"]', json_encode($state, JSON_THROW_ON_ERROR));
        self::assertEquals($tournament, Tournament::fromState($tournament->toState(), rules: [$rule::class]));
        self::assertRefused(
            static fn () : Tournament => Tournament::fromState($state),
            "rounds.1.groups.0.entrants.0.type: there is no rule of the type 'last'.",
        );
    }

    /**
     * @param list<string> $moved what the rule selects, of the rows of A and of a stranger
     */
    #[TestWith([['red'], '1 entrants instead of 2'])]
    #[TestWith([['red', 'red'], "'red' twice"])]
    #[TestWith([['red', 'pink'], "'pink', who is in none of its source groups"])]
    public function testAnOwnRuleThatSelectsSomethingImpossibleStopsTheFinishing(array $moved, string $problem) : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $plan = new Plan(new Round($a), new Round(new Group('B', [self::odd($a, $moved), 'gray'], new RoundRobin())));
        $tournament = self::play(Tournament::start($plan), ['red' => 1]);

        self::assertRefused(
            static fn () : Tournament => $tournament->finishRound(),
            "Round 1 can't be finished: the rule 'odd' of group 'B' moved {$problem}.",
        );
    }

    private static function group(string $id, string|ProgressionRule ...$entrants) : Group {
        return new Group($id, $entrants, new RoundRobin());
    }

    /**
     * Two groups of four with a fixed entrant in the final of the best and a game of the rest, and one group after that.
     */
    private static function cup() : Plan {
        $a = new Group('A', ['red', 'blue', 'green', 'lime'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), 'gold', new Best(1, from: $b)], new RoundRobin());
        $low = new Group('low', [Best::ranks(3, 4, from: $a), Best::rank(3, from: $b)], new RoundRobin());

        return new Plan(
            new Round($a, $b),
            new Round($final, $low),
            new Round(new Group('grand', [Best::rank(2, from: $final), new Best(1, from: $low)], new RoundRobin())),
        );
    }

    /**
     * Four groups, semifinals of their best two, and a final and a game for third place.
     */
    private static function championship(int $size, int $perGame) : Plan {
        $groups = [];
        foreach (['A', 'B', 'C', 'D'] as $i => $id) {
            $groups[] = new Group($id, range($i * $size + 1, ($i + 1) * $size), new RoundRobin(entrantsPerGame: min($size, $perGame)));
        }
        [$a, $b, $c, $d] = $groups;
        $x = new Group('X', [new Best(1, from: $a), Best::rank(2, from: $b), new Best(1, from: $c), Best::rank(2, from: $d)], new RoundRobin());
        $y = new Group('Y', [new Best(1, from: $b), Best::rank(2, from: $a), new Best(1, from: $d), Best::rank(2, from: $c)], new RoundRobin());

        return new Plan(
            new Round(...$groups),
            new Round($x, $y),
            new Round(
                new Group('final', [new Best(1, from: $x), new Best(1, from: $y)], new RoundRobin()),
                new Group('third', [Best::rank(2, from: $x), Best::rank(2, from: $y)], new RoundRobin()),
            ),
        );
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
     * An own rule that's wrong: it says two move, and selects whoever it was told to.
     *
     * @param list<string> $moved
     */
    private static function odd(Group $from, array $moved = [], ?int $count = 2) : ProgressionRule {
        return new class ($from, $moved, $count) implements ProgressionRule {
            /**
             * @param list<string> $moved
             */
            public function __construct(
                private readonly Group $from,
                private readonly array $moved,
                private readonly ?int $count,
            ) {}

            public static function type() : string {
                return 'odd';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                throw new LogicException('Never loaded.');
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
     * Records every game that can be played: the higher score wins, those who aren't named score nothing.
     *
     * @param array<int> $scores by entrant
     */
    private static function play(Tournament $tournament, array $scores = []) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, self::resultOf($game, $scores));
        }

        return $tournament;
    }

    /**
     * @param array<int> $scores by entrant
     */
    private static function resultOf(Game $game, array $scores) : Result {
        self::assertTrue($game->allEntrantsKnown());

        return new Result(...array_map(
            static fn (Entrant $entrant) : SingleResult => new SingleResult($entrant, score: $scores[$entrant->id()] ?? 0),
            $game->entrants,
        ));
    }

    private static function draw(Game $game) : Result {
        return self::resultOf($game, []);
    }

    /**
     * @param list<Game> $games
     *
     * @return list<list<int|string>> the id of every game and who is in it, an open spot as group and rank
     */
    private static function meetings(array $games) : array {
        return array_map(
            static fn (Game $game) : array => [
                $game->id,
                ...array_map(
                    static fn (Entrant|OpenSpot $entrant) : int|string => $entrant instanceof Entrant
                        ? $entrant->id()
                        : implode('', array_column($entrant->from, 'id')) . " {$entrant->rank}",
                    $game->entrants,
                ),
            ],
            $games,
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
     * @param list<Tie> $ties
     *
     * @return list<array{null|int|string,list<int|string>}>
     */
    private static function ties(array $ties) : array {
        return array_map(
            static fn (Tie $tie) : array => [
                $tie->group,
                array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $tie->entrants),
            ],
            $ties,
        );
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
            self::meetings($tournament->games()),
            self::ids($tournament->playableGames()),
            self::ties($tournament->tiesDecidedBySeeding()),
            $tournament->isOver(),
        ];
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
