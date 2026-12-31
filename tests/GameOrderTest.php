<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class GameOrderTest extends TestCase
{
    public function testTheGroupsOfARoundTakeTurnsAndOneThatHasRunOutIsSkipped() : void {
        $tournament = Tournament::start(new Plan(self::round(['A' => 4, 'B' => 3, 'C' => 2])));

        self::assertSame(
            ['A-1', 'B-1', 'C-1', 'A-2', 'B-2', 'A-3', 'B-3', 'A-4', 'A-5', 'A-6'],
            self::ids($tournament->games()),
        );
    }

    public function testEveryGameOfARoundComesBeforeThoseOfTheNext() : void {
        $tournament = Tournament::start(new Plan(
            self::round(['A' => 3, 'B' => 2]),
            self::round(['C' => 2, 'D' => 3]),
        ));

        self::assertSame(
            ['A-1', 'B-1', 'A-2', 'A-3', 'C-1', 'D-1', 'D-2', 'D-3'],
            self::ids($tournament->games()),
        );
    }

    public function testTheGroupsCanPlayOneAfterTheOther() : void {
        $plan = new Plan(self::round(['A' => 3, 'B' => 3]), self::round(['C' => 2, 'D' => 2]));

        $changed = $plan->withGameOrder(new GroupAfterGroup());

        self::assertSame(
            ['A-1', 'A-2', 'A-3', 'B-1', 'B-2', 'B-3', 'C-1', 'D-1'],
            self::ids(Tournament::start($changed)->games()),
        );
        // The plan it was made from stays as it is
        self::assertSame(
            ['A-1', 'B-1', 'A-2', 'B-2', 'A-3', 'B-3', 'C-1', 'D-1'],
            self::ids(Tournament::start($plan)->games()),
        );
    }

    public function testAnApplicationCanWriteItsOwnOrderAlsoInsideAGroup() : void {
        $plan = new Plan(self::round(['A' => 3, 'B' => 2]), self::round(['C' => 3]))
            ->withGameOrder(self::backwards())
        ;

        $tournament = Tournament::start($plan);

        // The rounds stay one after the other, the order only has the games of one at a time
        self::assertSame(['B-1', 'A-3', 'A-2', 'A-1', 'C-3', 'C-2', 'C-1'], self::ids($tournament->games()));
        self::assertSame(['A-3', 'A-2', 'A-1'], self::ids($tournament->games('A')));
    }

    /**
     * @param list<int|string> $given what the order gives back: the games it was given by their number, and a game of
     *                                its own for an id
     */
    #[TestWith([[0, 1, 3], "The order of games lost game 'A-3'."], 'a lost game')]
    #[TestWith([[0, 1, 2, 3, 1], "The order of games repeats game 'A-2'."], 'a repeated game')]
    #[TestWith([[0, 0, 2, 3], "The order of games repeats game 'A-1'."], 'a game in the place of another')]
    #[TestWith([[0, 1, 2, 3, 'A-9'], "The order of games added game 'A-9', which it wasn't given."], 'an invented game')]
    #[TestWith([['A-1', 1, 2, 3], "The order of games added game 'A-1', which it wasn't given."], 'another game under the id of a given one')]
    public function testRefusesAnOrderThatLosesRepeatsOrInventsAGame(array $given, string $message) : void {
        $order = self::changing(
            /** @param list<Game> $games */
            static fn (array $games) : array => array_map(
                static fn (int|string $which) : Game => is_int($which)
                    ? $games[$which]
                    : new Game($which, 'A', $games[0]->entrants, $games[0]->spots),
                $given,
            ),
        );
        $plan = new Plan(self::round(['A' => 3, 'B' => 2]))->withGameOrder($order);

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        Tournament::start($plan);
    }

    public function testGameIdsStayUniqueWhateverTheGroupsAreCalled() : void {
        // The first game of the group "A-1" is "A-1-1", not another "A-1"
        $groups = ['A' => 6, 'A-1' => 6, 'A-1-1' => 5, '' => 3, -1 => 3, 1 => 3];

        $tournament = Tournament::start(new Plan(self::round($groups)));

        $ids = self::ids($tournament->games());
        self::assertCount(15 + 15 + 10 + 3 + 3 + 3, array_unique($ids));
        self::assertCount(count($ids), array_unique($ids));
        self::assertContains('A-11', $ids);
        self::assertContains('A-1-1', $ids);
        self::assertSame('A-1', $tournament->games('A-1')[0]->group);
        self::assertSame('A-1-1', $tournament->games('A-1')[0]->id);
    }

    /**
     * @param array<int|string,int> $sizes how many entrants every group has, by its id
     */
    private static function round(array $sizes) : Round {
        $groups = [];
        foreach ($sizes as $id => $size) {
            // Nobody is in two groups of one round
            $entrants = array_map(static fn (int $seed) : string => "{$id}/{$seed}", range(1, $size));
            $groups[] = new Group($id, $entrants, new RoundRobin());
        }

        return new Round(...$groups);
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
     * An own order: the other way round than taking turns, also inside a group.
     */
    private static function backwards() : GameOrder {
        return self::changing(static fn (array $games) : array => array_reverse($games));
    }

    /**
     * An own order that gets the games of all groups one after the other and does with them what it's told.
     *
     * @param Closure(list<Game>):list<Game> $change
     */
    private static function changing(Closure $change) : GameOrder {
        return new readonly class ($change) implements GameOrder {
            /**
             * @param Closure(list<Game>):list<Game> $change
             */
            public function __construct(private Closure $change) {}

            public static function type() : string {
                return 'changing';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self(static fn (array $games) : array => $games);
            }

            public function order(array $groups) : array {
                return ($this->change)(array_merge(...$groups));
            }
        };
    }
}
