<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\AddedGame;
use TournamentGenerator\CancelledGame;
use TournamentGenerator\Change;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\MovedGame;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\ProgressionSpot;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableDifference;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;
use TournamentGenerator\WithdrawnEntrant;

/**
 * States of version 2, as they were saved: every later 1.x version has to load them, read back the same and play on.
 * These files are never changed.
 *
 * - event: being played, with one change of every kind
 * - finished: over, with games deleted, a replacement that starts at zero, a deciding game that wasn't needed, a stopped
 *   round and a correction that kept the later round
 * - categories: two categories in parallel, an order by hand across groups and an open group
 *
 * @internal
 */
#[CoversNothing]
final class SavedVersion2Test extends TestCase
{
    #[TestWith(['event'])]
    #[TestWith(['finished'])]
    #[TestWith(['categories'])]
    public function testItIsSavedAgainAsItWas(string $name) : void {
        $state = self::example($name);

        self::assertSame(2, $state['version']);
        self::assertSame($state, Tournament::fromState($state)->toState());
    }

    public function testARunningEventReadsBack() : void {
        $tournament = Tournament::fromState(self::example('event'));

        self::assertSame(2027, $tournament->seed);
        self::assertSame(
            [
                'A-5 cancelled: The light went out.',
                'A-7 added',
                'B-6 moved before B-2',
                '-1 for 2 in B: Came late.',
                '5 late in B',
                'gray withdrew, lost',
                'substitute for 3, takenOver',
                'A-8 decides',
                'order A blue,red: Drawn at the desk. (counts)',
                'plan: +; ~rest; -',
                'B-1 corrected',
            ],
            array_map(self::line(...), $tournament->changes()),
        );
        self::assertSame(
            [
                ['blue', 1, 8], ['red', 2, 8], ['gold', 3, 0], ['gray', 4, 0],
            ],
            self::standing($tournament->table('A')),
        );
        // The point taken from 2, the spot of 3 that the substitute took over and the late one
        self::assertSame([[1, 1, 8], [2, 2, 5], ['substitute', 3, 4], [4, 4, 2], [5, 5, 0]], self::standing($tournament->table('B')));
        self::assertSame([['blue', 1, 3], [2, 2, 0], ['red', 3, 0], [1, 3, 0]], self::standing($tournament->table('final')));
        self::assertSame(-1, self::row($tournament->table('B'), 2)->adjustment);
        self::assertSame(3, self::row($tournament->table('B'), 'substitute')->replaces?->id());
        self::assertTrue(self::row($tournament->table('A'), 'gray')->withdrawn);
        self::assertSame(['gold'], self::ids($tournament->playingFewer('A')));
        self::assertSame(['red', 'blue'], self::ids($tournament->playingMore('A')));

        self::assertSame(
            ['rest-1', 'final-2', 'rest-2', 'final-3', 'rest-3', 'final-4', 'rest-4', 'final-5', 'rest-5', 'final-6', 'rest-6', 'rest-12', 'rest-14', 'rest-15', 'rest-17', 'rest-19', 'rest-20'],
            self::gameIds($tournament->playableGames()),
        );
        self::assertSame(
            [
                'final#0 blue from A.1', 'final#1 red from A.2', 'final#2 1 from B.1', 'final#3 2 from B.2',
                'rest#0 gold from A.3', 'rest#1 substitute from B.3', 'rest#2 4 from B.4', 'rest#3 5 from B.5', 'rest#4 empty from .',
            ],
            self::spots($tournament->finishedRounds()),
        );
        self::assertSame([], $tournament->differencesFromTables());
        self::assertSame([], $tournament->tiesDecidedBySeeding());
        self::assertSame(2, $tournament->currentRoundNumber());
        self::assertSame(409, $tournament->totalMinutes(10, 2, 5));
        self::assertSame(
            ['blue', 2, 1, 'red', 'substitute', 4, 'gold', 5, 'gray'],
            array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $tournament->tableOver()->rows),
        );
    }

    public function testARunningEventIsPlayedToTheEnd() : void {
        $tournament = self::reload(self::playOut(Tournament::fromState(self::example('event'))));

        self::assertTrue($tournament->isOver());
        self::assertSame([], $tournament->openGames());
        // Nothing of what was done before is lost on the way
        self::assertCount(11, $tournament->changes());
    }

    public function testAFinishedTournamentReadsBack() : void {
        $tournament = Tournament::fromState(self::example('finished'));

        self::assertTrue($tournament->isOver());
        self::assertSame(
            [
                'fay withdrew, deleted',
                'kim for hal, startsAtZero',
                'X-21 decides, not needed',
                'top-4 added',
                'top-4 cancelled: The hall closes.',
                'Y-3 corrected, keep',
            ],
            array_map(self::line(...), $tournament->changes()),
        );
        self::assertSame([['ann', 1, 17], ['bob', 2, 13], ['cid', 3, 11], ['eve', 4, 9], ['dan', 5, 6], ['fay', 6, 0]], self::standing($tournament->table('X')));
        self::assertSame([['gus', 1, 6], ['kim', 2, 3], ['ivy', 3, 0]], self::standing($tournament->table('Y')));
        self::assertSame([['ann', 1, 6], ['bob', 2, 3], ['kim', 3, 0]], self::standing($tournament->table('top')));
        // A draw, so the lot that was drawn with the seed is between them
        self::assertSame([['gus', 1, 1], ['ivy', 2, 1]], self::standing($tournament->table('low')));
        self::assertInstanceOf(DrawingByLot::class, self::row($tournament->table('low'), 'ivy')->separatedBy);

        $result = $tournament->result('X-5');
        self::assertSame([1, 9], [$result?->position('eve'), $result?->score('eve')]);
        self::assertSame(
            [['top', ['kim'], ['gus']], ['low', ['gus'], ['kim']]],
            array_map(
                static fn (TableDifference $difference) : array => [$difference->group, self::ids($difference->entrants), self::ids($difference->instead)],
                $tournament->differencesFromTables(),
            ),
        );
        self::assertSame(
            ['ann', 'bob', 'kim', 'gus', 'ivy', 'cid', 'eve', 'dan', 'fay'],
            array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $tournament->tableOver()->rows),
        );
        self::assertSame(205, $tournament->totalMinutes(10, 2, 5));
    }

    public function testAFinishedTournamentCanBeCorrectedAndReopened() : void {
        $tournament = Tournament::fromState(self::example('finished'));

        // Back to what was played, so the later round agrees with the table again
        $corrected = self::reload($tournament->correct($tournament->correction('Y-3', new Result(new SingleResult('gus', score: 3), new SingleResult('kim', score: 2)))));
        self::assertSame([], $corrected->differencesFromTables());

        $reopened = self::reload($corrected->reopenRound());
        self::assertFalse($reopened->isOver());
        // The stopped game is open again
        self::assertSame(['top-4'], self::gameIds($reopened->playableGames()));
        self::assertTrue(self::reload(self::playOut($reopened))->isOver());
    }

    public function testParallelCategoriesReadBack() : void {
        $tournament = Tournament::fromState(self::example('categories'));

        self::assertTrue($tournament->plan->parallelCategories);
        self::assertSame(
            ['order across e,b: Toss of a coin. (counts)', 'AA-2 cancelled: No time.'],
            array_map(self::line(...), $tournament->changes()),
        );
        self::assertSame([['a', 1, 6], ['b', 2, 3], ['c', 3, 0]], self::standing($tournament->table('YA')));
        self::assertSame([['e', 1, 3], ['a', 2, 0], ['d', 2, 0]], self::standing($tournament->table('YF')));
        self::assertSame(['YF#0 e from YB.2', 'YF#1 a from YA.1', 'YF#2 d from YB.1'], self::spots($tournament->finishedRounds('youth')));
        self::assertSame(['l', 'm'], self::ids($tournament->playingFewer('AA')));
        self::assertSame(['AF'], array_map(static fn ($open) : int|string => $open->group->id, $tournament->openGroups()));
        self::assertSame(['AA-3', 'AA-4', 'YF-2', 'YF-3', 'AA-5', 'AA-6'], self::gameIds($tournament->playableGames()));
        self::assertSame([2, 1], [$tournament->currentRoundNumber('youth'), $tournament->currentRoundNumber('adults')]);
        self::assertSame(169, $tournament->totalMinutes(10, 2, 5));
    }

    public function testParallelCategoriesArePlayedToTheEnd() : void {
        $tournament = self::reload(self::playOut(Tournament::fromState(self::example('categories'))));

        self::assertTrue($tournament->isOver());
        // Who moved into the open group from both categories plays there
        self::assertNotSame([], $tournament->playedGames('AF'));
        self::assertSame([], $tournament->openGames());
    }

    /**
     * Part of the promise: with the same seed, group and entrant the lot is the same in every 1.x version.
     *
     * @param list<int|string> $ann   the order of group 'A'
     * @param list<int>        $seven the order of group 7
     * @param list<int|string> $all   the order over both
     */
    #[TestWith([2027, ['bob', 'eve', 'ann', 'dan', 'cid'], [1, 4, 3, 2, 5], ['bob', 1, 4, 'eve', 'ann', 'dan', 3, 2, 5, 'cid']])]
    #[TestWith([0, ['bob', 'cid', 'eve', 'ann', 'dan'], [5, 3, 1, 4, 2], ['bob', 5, 3, 'cid', 'eve', 'ann', 1, 4, 2, 'dan']])]
    #[TestWith([2147483647, ['bob', 'eve', 'dan', 'ann', 'cid'], [2, 1, 3, 4, 5], [2, 1, 'bob', 'eve', 'dan', 3, 4, 5, 'ann', 'cid']])]
    public function testTheLotOfASeedNeverChanges(int $seed, array $ann, array $seven, array $all) : void {
        $tournament = Tournament::start(
            new Plan(
                new Round(
                    new Group('A', ['ann', 'bob', 'cid', 'dan', 'eve'], new RoundRobin()),
                    new Group(7, [1, 2, 3, 4, 5], new RoundRobin()),
                ),
            )->withRankingRules(new DrawingByLot()),
            $seed,
        );
        $order = static fn (Table $table) : array => array_map(static fn (TableRow $row) : int|string => $row->entrant->id(), $table->rows);

        self::assertSame($ann, $order($tournament->table('A')));
        self::assertSame($seven, $order($tournament->table(7)));
        self::assertSame($all, $order($tournament->tableOver()));
    }

    /**
     * @return array<mixed>
     */
    private static function example(string $name) : array {
        $state = json_decode((string) file_get_contents(__DIR__ . "/fixtures/state-version-2-{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);

        return $state;
    }

    private static function reload(Tournament $tournament) : Tournament {
        return Tournament::fromState(json_decode(json_encode($tournament->toState(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Plays every game and finishes every round, the first of a game's entrants wins.
     */
    private static function playOut(Tournament $tournament) : Tournament {
        while (!$tournament->isOver()) {
            $games = $tournament->playableGames();
            if ([] === $games) {
                foreach ($tournament->plan->categories ?: [null] as $category) {
                    if (!$tournament->isOver($category) && null !== $tournament->currentRound($category)) {
                        $tournament = self::reload($tournament->finishRound($category));

                        break;
                    }
                }

                continue;
            }
            $results = [];
            $score = count($games[0]->entrants);
            foreach ($games[0]->entrants as $entrant) {
                if (!in_array($entrant, $games[0]->withdrawn, true)) {
                    $results[] = new SingleResult($entrant, score: $score--);
                }
            }
            $tournament = self::reload($tournament->record($games[0], new Result(...$results)));
        }

        return $tournament;
    }

    private static function line(Change $change) : string {
        return match (true) {
            $change instanceof CancelledGame     => "{$change->game->id} cancelled: {$change->reason}",
            $change instanceof AddedGame         => "{$change->game->id} added",
            $change instanceof MovedGame         => "{$change->game->id} moved before {$change->before}",
            $change instanceof AddedDecidingGame => "{$change->game->id} decides" . ($change->removed ? ', not needed' : ''),
            $change instanceof PointsAdjustment  => "{$change->points} for {$change->entrant->id()} in {$change->group}: {$change->reason}",
            $change instanceof LateEntrant       => "{$change->entrant->id()} late in {$change->group}",
            $change instanceof WithdrawnEntrant  => "{$change->entrant->id()} withdrew, {$change->games->value}",
            $change instanceof ReplacedEntrant   => "{$change->by->id()} for {$change->entrant->id()}, {$change->results->value}",
            $change instanceof CorrectedResult   => "{$change->game->id} corrected" . (LaterRounds::Keep === $change->laterRounds ? ', keep' : ''),
            $change instanceof OrderByHand       => 'order ' . ($change->group ?? 'across') . ' ' . implode(',', self::ids($change->entrants))
                . ": {$change->reason}" . ($change->counts ? ' (counts)' : ''),
            $change instanceof PlanChange        => 'plan: +' . implode(',', $change->addedGroups) . '; ~' . implode(',', $change->changedGroups)
                . '; -' . implode(',', $change->removedGroups),
        };
    }

    /**
     * @param list<FinishedRound> $rounds
     *
     * @return list<string>
     */
    private static function spots(array $rounds) : array {
        return array_merge(
            ...array_map(
                static fn (FinishedRound $round) : array => array_map(
                    static fn (ProgressionSpot $spot) : string => "{$spot->group}#{$spot->spot} " . ($spot->entrant?->id() ?? 'empty')
                        . " from {$spot->from}.{$spot->rank}",
                    $round->spots,
                ),
                $rounds,
            ),
        );
    }

    /**
     * @return list<array{int|string,int,int}> each row: the entrant, the rank and the points
     */
    private static function standing(Table $table) : array {
        return array_map(static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank, $row->points], $table->rows);
    }

    private static function row(Table $table, int|string $entrant) : TableRow {
        foreach ($table->rows as $row) {
            if ($row->entrant->id() === $entrant) {
                return $row;
            }
        }
        self::fail("There is no row of {$entrant}.");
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
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function gameIds(array $games) : array {
        return array_column($games, 'id');
    }
}
