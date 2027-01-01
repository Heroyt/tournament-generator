<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SimpleEntrant;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class EntrantTest extends TestCase
{
    public function testGamesTablesAndTiesGiveBackTheApplicationsOwnObjects() : void {
        [$red, $blue, $gold] = self::teams('red', 'blue', 'gold');
        $group = new Group('A', [$red, $blue, $gold], new RoundRobin());

        $tournament = Tournament::start(new Plan(new Round($group)));

        self::assertSame([$red, $blue, $gold], $group->entrants);
        self::assertSame([[$red, $gold], [$blue, $gold], [$red, $blue]], self::meetings($tournament));
        $table = $tournament->table('A');
        self::assertSame([$red, $blue, $gold], array_column($table->rows, 'entrant'));
        self::assertSame([[$red, $blue, $gold]], $table->ties());
    }

    public function testAPlainIdBecomesASimpleEntrant() : void {
        $group = new Group('A', ['red', 22], new RoundRobin());

        self::assertEquals([new SimpleEntrant('red'), new SimpleEntrant(22)], $group->entrants);
        $game = Tournament::start(new Plan(new Round($group)))->games()[0];
        self::assertTrue($game->allEntrantsKnown());
        self::assertSame(['red', 22], self::ids($game->entrants));
    }

    public function testAResultHasEveryEntrantInTheOrderOfTheGameWithTheObjectsOfThePlan() : void {
        [$red, $blue] = self::teams('red', 'blue');
        $tournament = self::start($red, $blue)->record('A-1', new Result(
            new SingleResult(new Team('blue', 'as read in another request'), score: 3),
            new SingleResult('red', score: 5),
        ));

        $result = $tournament->result('A-1');

        self::assertNotNull($result);
        self::assertSame([$red, $blue], array_column($result->results, 'entrant'));
        self::assertSame([5, 3], array_column($result->results, 'score'));
        self::assertSame([1, 2], array_column($result->results, 'position'));
        self::assertSame([$red, $blue], array_column($tournament->table('A')->rows, 'entrant'));
    }

    public function testThePositionAndScoreOfAnEntrantAreFoundByObjectOrId() : void {
        [$red, $blue] = self::teams('red', 'blue');
        $result = self::start($red, $blue)
            ->record('A-1', new Result(new SingleResult($red, score: 1), new SingleResult($blue, score: 4)))
            ->result('A-1')
        ;

        self::assertNotNull($result);
        foreach ([$blue, 'blue', new Team('blue', 'other')] as $entrant) {
            self::assertSame(1, $result->position($entrant));
            self::assertSame(4, $result->score($entrant));
        }
        self::assertNull($result->score('gold'));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("no position for 'gold'");
        $result->position(new Team('gold', 'Gold'));
    }

    public function testANumberAndTheSameNumberAsTextAreOneEntrantInAResult() : void {
        $tournament = self::start(22, new Team('7', 'Sevens'))
            ->record('A-1', new Result(new SingleResult('22', score: 1), new SingleResult(7, score: 0)))
        ;

        $result = $tournament->result('A-1');

        self::assertNotNull($result);
        self::assertSame([22, '7'], self::ids(array_column($result->results, 'entrant')));
        self::assertSame(1, $result->score(22));
        self::assertSame(0, $result->score(7));
    }

    public function testEveryGroupGivesTheObjectEvenWhereThePlanHasOnlyTheId() : void {
        [$red, $blue] = self::teams('red', 'blue');
        $tournament = Tournament::start(new Plan(
            new Round(new Group('A', ['red', 'blue'], new RoundRobin())),
            new Round(new Group('B', [$red, 'blue'], new RoundRobin())),
            new Round(new Group('C', ['red', $blue], new RoundRobin())),
        ));

        foreach (['A', 'B', 'C'] as $group) {
            self::assertSame([$red, $blue], $tournament->games($group)[0]->entrants, $group);
            self::assertSame([$red, $blue], array_column($tournament->table($group)->rows, 'entrant'), $group);
        }
    }

    public function testOfTwoObjectsWithOneIdTheFirstOfThePlanIsGivenBack() : void {
        [$first, $later] = [new Team('red', 'first'), new Team('red', 'later')];
        $tournament = Tournament::start(new Plan(
            new Round(new Group('A', [$first, 'blue'], new RoundRobin())),
            new Round(new Group('B', [$later, 'blue'], new RoundRobin())),
        ));

        $tournament = $tournament
            ->record('A-1', new Result(new SingleResult($first, position: 1), new SingleResult('blue', position: 2)))
            ->finishRound()
            ->record('B-1', new Result(
                new SingleResult($later, position: 1),
                new SingleResult('blue', position: 2),
            ))
        ;

        self::assertSame($first, $tournament->games('B')[0]->entrants[0]);
        self::assertSame($first, $tournament->table('B')->rows[0]->entrant);
        $result = $tournament->result('B-1');
        self::assertNotNull($result);
        self::assertSame($first, $result->results[0]->entrant);
    }

    public function testTakesTheIdOfAnObjectOnceWhenTheGroupIsMade() : void {
        [$red, $blue, $gold] = self::teams('red', 'blue', 'gold');
        $tournament = self::start($red, $blue, $gold);
        $state = $tournament->toState();
        $tournament = $tournament->record('A-3', new Result(
            new SingleResult($red, score: 2),
            new SingleResult($blue, score: 1),
        ));

        // Now it claims to be somebody else who plays
        $red->id = 'blue';

        $tournament = $tournament->record('A-1', new Result(
            new SingleResult('red', score: 1),
            new SingleResult($gold, score: 0),
        ));
        self::assertSame($state['games'], $tournament->toState()['games']);
        self::assertSame($state['rounds'], $tournament->toState()['rounds']);
        self::assertSame([$red, $blue, $gold], array_column($tournament->table('A')->rows, 'entrant'));
        self::assertSame([6, 0, 0], array_column($tournament->table('A')->rows, 'points'));
        $result = $tournament->result('A-3');
        self::assertNotNull($result);
        self::assertSame(2, $result->score('red'));
        self::assertSame(1, $result->score('blue'));
    }

    public function testAnObjectWithAnotherIdThanWhenTheGroupWasMadeIsAStrangerInAResult() : void {
        [$red, $blue] = self::teams('red', 'blue');
        $tournament = self::start($red, $blue);
        $red->id = 'rose';

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("Game 'A-1': the result names 'rose', who does not play in it.");
        $unused = $tournament->record('A-1', new Result(
            new SingleResult($red, score: 1),
            new SingleResult($blue, score: 0),
        ));
    }

    public function testALoadedTournamentGivesBackThePassedObjects() : void {
        [$red, $blue, $gold] = self::teams('red', 'blue', 'gold');
        $state = self::start($red, $blue, $gold)
            ->record('A-3', new Result(new SingleResult($red, position: 1), new SingleResult($blue, position: 2)))
            ->record('A-1', new Result(new SingleResult($red, position: 1), new SingleResult($gold, position: 2)))
            ->toState()
        ;
        // Another request, so other objects
        [$red, $blue, $gold] = self::teams('red', 'blue', 'gold');

        // All teams of the application, also one that does not play
        $loaded = Tournament::fromState($state, entrants: [new Team('cyan', 'Cyan'), $gold, $red, $blue]);

        self::assertSame([$red, $blue, $gold], $loaded->plan->rounds[0]->groups[0]->entrants);
        self::assertSame([[$red, $gold], [$blue, $gold], [$red, $blue]], self::meetings($loaded));
        $table = $loaded->table('A');
        self::assertSame([$red, $blue, $gold], array_column($table->rows, 'entrant'));
        self::assertSame([[$blue, $gold]], $table->ties());
        $result = $loaded->result('A-3');
        self::assertNotNull($result);
        self::assertSame([$red, $blue], array_column($result->results, 'entrant'));
        self::assertSame(2, $result->position($blue));
        self::assertSame($state, $loaded->toState());
    }

    public function testWithoutAnyObjectsEveryoneComesBackAsASimpleEntrant() : void {
        [$red, $blue] = self::teams('red', 'blue');
        $state = self::start($red, $blue)->toState();

        $bare = Tournament::fromState($state);

        self::assertEquals([new SimpleEntrant('red'), new SimpleEntrant('blue')], $bare->games()[0]->entrants);
    }

    public function testRefusesObjectsThatMissEntrantsOfTheStateAndNamesThem() : void {
        $state = Tournament::start(new Plan(
            new Round(new Group('A', ['red', 5, '22'], new RoundRobin())),
            new Round(new Group('B', ['red', 'late'], new RoundRobin())),
        ))->toState();

        try {
            $unused = Tournament::fromState($state, entrants: self::teams('red', 'unknown'));
            self::fail('Nothing was refused.');
        } catch (InvalidStateException $e) {
            self::assertSame(
                "The passed entrants miss these ids of the state: 5, '22', 'late'. Pass an object for every entrant of "
                . 'the state, or none at all.',
                $e->getMessage(),
            );
            self::assertSame([5, '22', 'late'], $e->missingEntrants);
        }
    }

    public function testOnlyIdsAreSaved() : void {
        $state = self::start(new Team('red', 'Red Devils'), 'blue')->toState();

        self::assertSame(self::start('red', 'blue')->toState()['rounds'], $state['rounds']);
        self::assertStringNotContainsString('Devils', json_encode($state, JSON_THROW_ON_ERROR));
    }

    #[TestWith([7, '7'])]
    #[TestWith(['22', 22])]
    public function testAnObjectIsFoundByAnIdOfTheOtherTypeAndTheSavedTypeStays(int|string $saved, int|string $own) : void {
        $state = self::start($saved, 'other')->toState();
        $team = new Team($own, 'Team');

        $loaded = Tournament::fromState($state, entrants: [$team, new Team('other', 'Other')]);

        self::assertSame($team, $loaded->games()[0]->entrants[0]);
        self::assertSame($state, $loaded->toState());
        $loaded = $loaded->record('A-1', new Result(
            new SingleResult($team, score: 1),
            new SingleResult('other', score: 0),
        ));
        self::assertSame($team, $loaded->table('A')->rows[0]->entrant);
        self::assertSame(1, $loaded->result('A-1')?->score($saved));
        self::assertSame($state['rounds'], $loaded->toState()['rounds']);
    }

    public function testATextThatOnlyLooksLikeTheNumberIsAnotherId() : void {
        $state = self::start(7, 'other')->toState();

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage('The passed entrants miss these ids of the state: 7.');
        $unused = Tournament::fromState($state, entrants: [new Team('007', 'Agent'), new Team('other', 'Other')]);
    }

    #[TestWith(['red', 'red'])]
    #[TestWith([7, '7'])]
    #[TestWith(['cyan', 'cyan'])]
    public function testRefusesTwoPassedObjectsWithTheSameId(int|string $first, int|string $second) : void {
        $state = self::start('red', 7)->toState();

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage('Two of the passed entrants have the id ' . var_export($second, true));
        Tournament::fromState($state, entrants: [new Team($first, 'one'), new Team($second, 'two')]);
    }

    public function testRefusesTheSameObjectUnderTwoIds() : void {
        $team = new Team('a', 'One');
        $first = new Group('A', [$team, 'k'], new RoundRobin());
        $team->id = 'b';
        $second = new Group('B', [$team, 'l'], new RoundRobin());

        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage(
            "Group 'B' has the entrant 'b', whose object the plan already has as 'a'. One object can't stand for two entrants."
        );
        new Plan(new Round($first, $second));
    }

    private static function start(Entrant|int|string ...$entrants) : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', $entrants, new RoundRobin()))));
    }

    /**
     * @return list<Team>
     */
    private static function teams(string ...$ids) : array {
        return array_values(array_map(static fn (string $id) : Team => new Team($id, ucfirst($id)), $ids));
    }

    /**
     * @return list<list<Entrant>> who meets in each game
     */
    private static function meetings(Tournament $tournament) : array {
        return array_map(static function (Game $game) : array {
            self::assertTrue($game->allEntrantsKnown());

            return $game->entrants;
        }, $tournament->games());
    }

    /**
     * @param array<Entrant> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_values(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants));
    }
}
