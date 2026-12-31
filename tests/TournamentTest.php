<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class TournamentTest extends TestCase
{
    public function testEntrantIdsComeBackExactlyAsGiven() : void {
        // PHP turns "22" and 7 into the same kind of array key
        $entrants = ['22', 7, '007', 'red'];
        $plan = new Plan(new Round(new Group('A', $entrants, new RoundRobin())));

        $returned = [];
        foreach (Tournament::start($plan)->games() as $game) {
            foreach ($game->entrants as $entrant) {
                self::assertContains($entrant->id(), $entrants);
                $returned[] = $entrant->id();
            }
        }
        foreach ($entrants as $entrant) {
            self::assertContains($entrant, $returned);
        }
    }

    public function testGameIdsAreMadeFromTheGroupIdAndANumber() : void {
        $games = Tournament::start(self::plan('A'))->games();

        self::assertSame(['A-1', 'A-2', 'A-3'], self::ids($games));
        self::assertSame(['A', 'A', 'A'], array_map(static fn (Game $game) : int|string => $game->group, $games));
    }

    public function testTheSamePlanGivesTheSameGames() : void {
        self::assertEquals(
            Tournament::start(self::plan('A'))->games(),
            Tournament::start(self::plan('A'))->games(),
        );
    }

    public function testTellsTheSeedItWasStartedWith() : void {
        self::assertSame(2027, Tournament::start(self::plan('A'), seed: 2027)->seed);
    }

    public function testPicksASeedIfNoneIsGiven() : void {
        $plan = self::plan('A');

        self::assertNotSame(Tournament::start($plan)->seed, Tournament::start($plan)->seed);
    }

    public function testGivesTheGamesOfOneGroupByTheObjectOrTheId() : void {
        $a = new Group('A', ['red', 'blue'], new RoundRobin());
        $b = new Group('B', ['gray', 'pink', 'cyan'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a, $b)));
        self::assertSame(['B-1', 'B-2', 'B-3'], self::ids($tournament->games($b)));
        self::assertSame(['B-1', 'B-2', 'B-3'], self::ids($tournament->games('B')));
        self::assertSame(['A-1'], self::ids($tournament->games('A')));
        // A loaded tournament has other objects, so the id of the object counts
        self::assertSame(['A-1'], self::ids($tournament->games(new Group('A', ['red', 'blue'], new RoundRobin()))));
    }

    public function testFindsANumberedGroupAlsoByTheNumberAsText() : void {
        $tournament = Tournament::start(self::plan(7));

        $games = $tournament->games('7');

        self::assertCount(3, $games);
        self::assertSame(7, $games[0]->group);
        self::assertSame('7-1', $games[0]->id);
    }

    public function testRefusesAnUnknownGroupId() : void {
        $tournament = Tournament::start(self::plan('A'));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("no group 'B'");
        $tournament->games('B');
    }

    public function testRefusesAnUnknownGroupObject() : void {
        $tournament = Tournament::start(self::plan('A'));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("no group 'B'");
        $tournament->games(new Group('B', ['red', 'blue'], new RoundRobin()));
    }

    public function testAnApplicationCanWriteItsOwnPairing() : void {
        $pairing = self::pairing([[2, 0], [1, 2]]);
        $plan = new Plan(new Round(new Group('A', ['red', 'blue', 'gold'], $pairing)));

        self::assertSame(
            [['A-1', ['gold', 'red']], ['A-2', ['blue', 'gold']]],
            array_map(
                static fn (Game $game) : array => [
                    $game->id,
                    array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->entrants),
                ],
                Tournament::start($plan)->games(),
            ),
        );
    }

    /**
     * @param list<int> $spots
     */
    #[TestWith([[0]])]
    #[TestWith([[1, 1]])]
    #[TestWith([[0, 2]])]
    #[TestWith([[-1, 0]])]
    public function testRefusesAGameThatAPairingCannotMake(array $spots) : void {
        $plan = new Plan(new Round(new Group('A', ['red', 'blue'], self::pairing([$spots]))));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("Group 'A'");
        Tournament::start($plan);
    }

    /**
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_map(static fn (Game $game) : string => $game->id, $games);
    }

    private static function plan(int|string $group) : Plan {
        return new Plan(new Round(new Group($group, ['red', 'blue', 'gold'], new RoundRobin())));
    }

    /**
     * @param list<list<int>> $games
     */
    private static function pairing(array $games) : Pairing {
        return new readonly class ($games) implements Pairing {
            /**
             * @param list<list<int>> $games
             */
            public function __construct(private array $games) {}

            public function games(int $spots, Randomizer $randomizer) : array {
                return $this->games;
            }

            public static function type() : string {
                return 'given';
            }

            public function toState() : array {
                return ['games' => array_map(static fn (array $spots) : array => ['spots' => $spots], $this->games)];
            }

            public static function fromState(SavedState $state) : static {
                return new self(array_map(static fn (SavedState $game) : array => $game->ints('spots'), $state->maps('games')));
            }
        };
    }
}
