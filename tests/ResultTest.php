<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class ResultTest extends TestCase
{
    #[TestWith([false, 5, 3, 1, 2])]
    #[TestWith([false, 3, 5, 2, 1])]
    #[TestWith([false, -1, -4, 1, 2])]
    #[TestWith([false, 4, 4, 1, 1])]
    #[TestWith([true, 5, 3, 2, 1])]
    #[TestWith([true, -1, -4, 2, 1])]
    #[TestWith([true, 4, 4, 1, 1])]
    public function testScoresDecideThePositions(bool $lowestScoreWins, int $red, int $blue, int $first, int $second) : void {
        $result = self::duel($lowestScoreWins)
            ->record('A-1', Result::scores(['red' => $red, 'blue' => $blue]))
            ->result('A-1')
        ;

        self::assertNotNull($result);
        self::assertSame([$first, $second], [$result->position('red'), $result->position('blue')]);
        self::assertSame([$red, $blue], [$result->score('red'), $result->score('blue')]);
    }

    public function testPositionsCanBeGivenWithoutScores() : void {
        $result = self::duel()->record('A-1', Result::positions(['red' => 2, 'blue' => 1]))->result('A-1');

        self::assertNotNull($result);
        self::assertSame([2, 1], [$result->position('red'), $result->position('blue')]);
        self::assertNull($result->score('red'));
        self::assertNull($result->score('blue'));
    }

    public function testGivenPositionsCountEvenIfTheScoresSayOtherwise() : void {
        $tournament = self::duel()->record('A-1', Result::positions(['red' => 1, 'blue' => 2], ['red' => 0, 'blue' => 3]));

        [$first, $second] = $tournament->table('A')->rows;
        self::assertSame(['red', 1, 3, 0], [$first->entrant, $first->wins, $first->points, $first->score]);
        self::assertSame(['blue', 1, 0, 3], [$second->entrant, $second->losses, $second->points, $second->score]);
    }

    #[TestWith([2, 2])]
    #[TestWith([1, 3])]
    #[TestWith([2, 3])]
    #[TestWith([0, 1])]
    #[TestWith([-1, 1])]
    public function testRefusesPositionsThatTwoEntrantsCannotHave(int $red, int $blue) : void {
        $tournament = self::duel();

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage('Game A-1: the positions ');
        $unused = $tournament->record('A-1', Result::positions(['red' => $red, 'blue' => $blue]));
    }

    /**
     * @param list<int> $positions
     */
    #[TestWith([[1, 2, 3]])]
    #[TestWith([[3, 1, 2]])]
    #[TestWith([[1, 1, 3]])]
    #[TestWith([[1, 2, 2]])]
    #[TestWith([[1, 1, 1]])]
    public function testMoreEntrantsCanShareAPosition(array $positions) : void {
        $given = array_combine(['red', 'blue', 'gold'], $positions);

        $result = self::trio()->record('A-1', Result::positions($given))->result('A-1');

        self::assertNotNull($result);
        self::assertSame(
            $positions,
            [$result->position('red'), $result->position('blue'), $result->position('gold')],
        );
    }

    /**
     * @param list<int> $positions
     */
    #[TestWith([[1, 1, 2]])]
    #[TestWith([[1, 3, 3]])]
    #[TestWith([[1, 2, 4]])]
    #[TestWith([[2, 2, 2]])]
    public function testASharedPositionLeavesOutTheFollowingOnes(array $positions) : void {
        $tournament = self::trio();

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage('after a position shared by k entrants, k - 1 positions are left out');
        $unused = $tournament->record('A-1', Result::positions(array_combine(['red', 'blue', 'gold'], $positions)));
    }

    public function testEqualScoresOfSomeOfManyEntrantsShareAPosition() : void {
        $result = self::trio()
            ->record('A-1', Result::scores(['red' => 3, 'blue' => 5, 'gold' => 5]))
            ->result('A-1')
        ;

        self::assertNotNull($result);
        self::assertSame([3, 1, 1], [$result->position('red'), $result->position('blue'), $result->position('gold')]);
    }

    /**
     * @param Closure(Tournament):Tournament $record
     */
    #[DataProvider('refusedResults')]
    public function testRefusesAResultThatDoesNotFit(Closure $record, string $message) : void {
        $tournament = self::duel();

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        $record($tournament);
    }

    /**
     * @return iterable<string,array{Closure(Tournament):Tournament,string}>
     */
    public static function refusedResults() : iterable {
        $record = static fn (Result $result, string $game = 'A-1') : Closure => static fn (Tournament $tournament) : Tournament => $tournament->record($game, $result);

        yield 'entrant left out of the scores' => [
            $record(Result::scores(['red' => 1])),
            "Game A-1: the result has no score for 'blue'.",
        ];

        yield 'entrant left out of the positions' => [
            $record(Result::positions(['blue' => 1])),
            "Game A-1: the result has no position for 'red'.",
        ];

        yield 'entrant left out of the scores beside the positions' => [
            $record(Result::positions(['red' => 1, 'blue' => 2], ['red' => 4])),
            "Game A-1: the result has no score for 'blue'.",
        ];

        yield 'stranger in the scores' => [
            $record(Result::scores(['red' => 1, 'blue' => 2, 'gold' => 3])),
            "Game A-1: the result has a score for 'gold', who does not play in it.",
        ];

        yield 'stranger in the positions' => [
            $record(Result::positions(['red' => 1, 'blue' => 2, 'gold' => 3])),
            "Game A-1: the result has a position for 'gold', who does not play in it.",
        ];

        yield 'score with a fraction' => [
            $record(Result::scores(['red' => 1.5, 'blue' => 2])),
            "Game A-1: the score of 'red' has to be a whole number, not 1.5.",
        ];

        yield 'score as text' => [
            $record(Result::scores(['red' => 1, 'blue' => '2'])),
            "Game A-1: the score of 'blue' has to be a whole number, not '2'.",
        ];

        yield 'missing score as null' => [
            $record(Result::scores(['red' => null, 'blue' => 2])),
            "Game A-1: the score of 'red' has to be a whole number, not null.",
        ];

        yield 'position as float' => [
            $record(Result::positions(['red' => 1.0, 'blue' => 2])),
            "Game A-1: the position of 'red' has to be a whole number, not 1.0.",
        ];

        yield 'unknown game' => [
            $record(Result::scores(['red' => 1, 'blue' => 2]), 'A-2'),
            "The tournament has no game 'A-2'.",
        ];

        yield 'removal from an unknown game' => [
            static fn (Tournament $tournament) : Tournament => $tournament->removeResult('B-1'),
            "The tournament has no game 'B-1'.",
        ];

        yield 'question about an unknown game' => [
            static function (Tournament $tournament) : Tournament {
                $tournament->result('B-1');

                return $tournament;
            },
            "The tournament has no game 'B-1'.",
        ];
    }

    public function testASecondResultReplacesTheFirstCompletely() : void {
        $tournament = self::duel()
            ->record('A-1', Result::scores(['red' => 5, 'blue' => 3]))
            ->record('A-1', Result::positions(['red' => 2, 'blue' => 1]))
        ;

        $result = $tournament->result('A-1');
        self::assertNotNull($result);
        self::assertSame(2, $result->position('red'));
        self::assertNull($result->score('red'));
    }

    public function testARemovedResultLeavesTheGameOpenAgain() : void {
        $start = self::duel();
        $played = $start->record('A-1', Result::scores(['red' => 5, 'blue' => 3]));

        $removed = $played->removeResult('A-1');

        self::assertNull($removed->result('A-1'));
        self::assertSame(['A-1'], self::ids($removed->openGames()));
        self::assertSame([], $removed->playedGames());
        self::assertEquals($start->table('A'), $removed->table('A'));
        // The tournament it was removed from still has it
        self::assertNotNull($played->result('A-1'));
        // Removing what isn't there changes nothing
        self::assertEquals($start, $start->removeResult('A-1'));
    }

    public function testRecordingLeavesTheOldTournamentAsItWas() : void {
        $start = self::duel();
        $first = $start->record('A-1', Result::scores(['red' => 5, 'blue' => 3]));
        $table = $first->table('A');

        $second = $first->record('A-1', Result::scores(['red' => 0, 'blue' => 1]));

        self::assertSame(['A-1'], self::ids($start->openGames()));
        self::assertSame(0, $start->table('A')->rows[0]->games);
        self::assertEquals($table, $first->table('A'));
        self::assertSame('red', $first->table('A')->rows[0]->entrant);
        self::assertSame('blue', $second->table('A')->rows[0]->entrant);
    }

    public function testListsOpenAndPlayedGamesInTheOrderOfTheGames() : void {
        $a = new Group('A', ['red', 'blue', 'gold'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $start = Tournament::start(new Plan(new Round($a, $b)));
        $games = $start->games();

        // A game can be given as the object as well as by its id
        $tournament = $start
            ->record($games[4], Result::positions([$games[4]->entrants[0] => 1, $games[4]->entrants[1] => 2]))
            ->record('A-1', Result::positions([$games[0]->entrants[0] => 1, $games[0]->entrants[1] => 2]))
        ;

        self::assertSame(['A-1', 'B-2'], self::ids($tournament->playedGames()));
        self::assertSame(['A-2', 'A-3', 'B-1', 'B-3'], self::ids($tournament->openGames()));
        self::assertSame(['B-2'], self::ids($tournament->playedGames($b)));
        self::assertSame(['A-2', 'A-3'], self::ids($tournament->openGames('A')));
        self::assertNotNull($tournament->result($games[4]));
        self::assertNull($tournament->result($games[1]));
        self::assertSame(['B-1', 'B-2', 'B-3'], self::ids($tournament->removeResult($games[4])->openGames('B')));
    }

    public function testFindsEntrantsWhoseIdsPhpTurnsIntoOtherKeys() : void {
        $plan = new Plan(new Round(new Group('A', ['22', 7, '007'], new RoundRobin())));
        $tournament = Tournament::start($plan);
        // The stronger one wins: "22" beats 7 and "007", and 7 beats "007"
        $strength = ['22' => 3, 7 => 2, '007' => 1];
        foreach ($tournament->games() as $game) {
            [$first, $second] = $game->entrants;
            $tournament = $tournament->record(
                $game,
                Result::scores([$first => $strength[$first], $second => $strength[$second]]),
            );
        }

        $table = $tournament->table('A');
        self::assertSame(['22', 7, '007'], array_column($table->rows, 'entrant'));
        self::assertSame([6, 3, 0], array_column($table->rows, 'points'));
        foreach ($tournament->games() as $game) {
            $result = $tournament->result($game);
            self::assertNotNull($result);
            foreach ($game->entrants as $entrant) {
                self::assertSame($strength[$entrant], $result->score($entrant));
            }
        }
    }

    public function testRefusesAResultThatLeavesOutANumberedEntrantWithItsOwnType() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['22', 7], new RoundRobin()))));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("no score for '22'");
        $unused = $tournament->record('A-1', Result::scores([7 => 1]));
    }

    private static function duel(bool $lowestScoreWins = false) : Tournament {
        $group = new Group('A', ['red', 'blue'], new RoundRobin(), lowestScoreWins: $lowestScoreWins);

        return Tournament::start(new Plan(new Round($group)));
    }

    /**
     * A tournament with one game of three.
     */
    private static function trio() : Tournament {
        $pairing = new readonly class () implements Pairing {
            public function games(int $spots) : array {
                return [[0, 1, 2]];
            }

            public static function type() : string {
                return 'trio';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }
        };

        return Tournament::start(new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], $pairing))));
    }

    /**
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_map(static fn (Game $game) : string => $game->id, $games);
    }
}
