<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Round;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class PlanTest extends TestCase
{
    /**
     * @param Closure():mixed $build
     */
    #[DataProvider('invalidPlans')]
    public function testRefusesAnInvalidPlan(Closure $build, string $message) : void {
        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        $build();
    }

    /**
     * @return iterable<string,array{Closure():mixed,string}>
     */
    public static function invalidPlans() : iterable {
        $group = static fn (int|string $id, int|string ...$entrants) : Group => new Group($id, $entrants, new RoundRobin());

        yield 'group without entrants' => [
            static fn () : Group => $group('A'),
            "Group 'A' needs at least two entrants, it has 0.",
        ];

        yield 'group with one entrant' => [
            static fn () : Group => $group('A', 'red'),
            "Group 'A' needs at least two entrants, it has 1.",
        ];

        yield 'same entrant twice' => [
            static fn () : Group => $group('A', 'red', 'blue', 'red'),
            "Group 'A' has the entrant 'red' twice.",
        ];

        yield '22 and "22" in one group' => [
            static fn () : Group => $group('A', 22, '22'),
            "Group 'A' has the entrant '22', but the plan also has 22. They are too easy to mix up.",
        ];

        yield '22 and "22" in two groups' => [
            static fn () : Plan => new Plan(new Round($group('A', 22, 23), $group('B', '22', 24))),
            "Group 'B' has the entrant '22', but the plan also has 22. They are too easy to mix up.",
        ];

        yield '"22" and 22 in two rounds' => [
            static fn () : Plan => new Plan(new Round($group('A', '22', 23)), new Round($group('B', 22, 24))),
            "Group 'B' has the entrant 22, but the plan also has '22'. They are too easy to mix up.",
        ];

        yield 'two objects with the same id in one group' => [
            static fn () : Group => new Group('A', [new Team('red', 'one'), 'blue', new Team('red', 'two')], new RoundRobin()),
            "Group 'A' has the entrant 'red' twice.",
        ];

        yield 'an object and its id in one group' => [
            static fn () : Group => new Group('A', [new Team(22, 'Twenty-two'), 22], new RoundRobin()),
            "Group 'A' has the entrant 22 twice.",
        ];

        yield 'an object with the id 22 and "22" in another group' => [
            static fn () : Plan => new Plan(
                new Round(new Group('A', [new Team(22, 'Twenty-two'), 23], new RoundRobin()), $group('B', '22', 24)),
            ),
            "Group 'B' has the entrant '22', but the plan also has 22. They are too easy to mix up.",
        ];

        yield 'group id used twice in a round' => [
            static fn () : Plan => new Plan(new Round($group('A', 1, 2), $group('A', 3, 4))),
            "Group 'A': the plan already has a group with this id.",
        ];

        yield 'group id used in two rounds' => [
            static fn () : Plan => new Plan(new Round($group('A', 1, 2)), new Round($group('A', 3, 4))),
            "Group 'A': the plan already has a group with this id.",
        ];

        yield 'group ids 7 and "7"' => [
            static fn () : Plan => new Plan(new Round($group(7, 1, 2), $group('7', 3, 4))),
            "Group '7': the plan already has a group with this id.",
        ];

        yield 'an entrant in two groups of one round' => [
            static fn () : Plan => new Plan(new Round($group('A', 'red', 'blue'), $group('B', 'gray', 'red'))),
            "Group 'B' has the entrant 'red', who is already in group 'A' of the same round.",
        ];

        yield 'a numbered entrant in two groups of a later round' => [
            static fn () : Plan => new Plan(
                new Round($group(1, 22, 23)),
                new Round($group(2, 22, 23), $group(3, 24, 25), $group(4, 26, 22)),
            ),
            'Group 4 has the entrant 22, who is already in group 2 of the same round.',
        ];

        yield 'an object and its id in two groups of one round' => [
            static fn () : Plan => new Plan(new Round(
                new Group('A', [new Team(22, 'Twenty-two'), 23], new RoundRobin()),
                $group('B', 24, 22),
            )),
            "Group 'B' has the entrant 22, who is already in group 'A' of the same round.",
        ];

        yield 'an id and then its object in two groups of one round' => [
            static fn () : Plan => new Plan(new Round(
                $group('A', 'red', 'blue'),
                new Group('B', [new Team('red', 'Red'), 'gray'], new RoundRobin()),
            )),
            "Group 'B' has the entrant 'red', who is already in group 'A' of the same round.",
        ];

        yield 'two objects with one id in two groups of one round' => [
            static fn () : Plan => new Plan(new Round(
                new Group('A', [new Team('red', 'one'), 'blue'], new RoundRobin()),
                new Group('B', [new Team('red', 'two'), 'gray'], new RoundRobin()),
            )),
            "Group 'B' has the entrant 'red', who is already in group 'A' of the same round.",
        ];

        yield 'round without groups' => [
            static fn () : Round => new Round(),
            'A round needs at least one group.',
        ];

        yield 'plan without rounds' => [
            static fn () : Plan => new Plan(),
            'A plan needs at least one round.',
        ];

        yield 'nobody meets' => [
            static fn () : RoundRobin => new RoundRobin(0),
            'Everyone has to meet at least once, not 0 times.',
        ];

        yield 'games of one' => [
            static fn () : RoundRobin => new RoundRobin(entrantsPerGame: 1),
            'A game needs at least two entrants, not 1.',
        ];

        yield 'points of four positions as a larger game' => [
            static fn () : Points => new Points(largerGames: [[4, 3, 2, 1]]),
            'Points for larger games are for five entrants or more, not 4.',
        ];

        yield 'two lists of points for one size' => [
            static fn () : Points => new Points(largerGames: [[5, 4, 3, 2, 1], [6, 4, 3, 2, 1]]),
            'There are two lists of points for games of 5 entrants.',
        ];

        yield 'larger games without points' => [
            static fn () : Tournament => Tournament::start(new Plan(new Round(
                new Group('A', range(1, 7), new RoundRobin(entrantsPerGame: 5)),
            ))),
            "Group 'A': game 'A-1': There are no points for a game of 5 entrants",
        ];

        yield 'points for a game of another size' => [
            static fn () : Tournament => Tournament::start(new Plan(new Round(
                new Group(
                    'A',
                    range(1, 7),
                    new RoundRobin(entrantsPerGame: 6),
                    new Points(largerGames: [[5, 4, 3, 2, 0], [7, 5, 4, 3, 2, 1, 0]]),
                ),
            ))),
            "Group 'A': game 'A-1': There are no points for a game of 6 entrants",
        ];

        yield 'one larger game of an own pairing without points' => [
            static fn () : Tournament => Tournament::start(new Plan(new Round(
                new Group(
                    7,
                    range(1, 6),
                    new FixedPairing([[0, 1], [0, 1, 2, 3, 4], [0, 1, 2, 3, 4, 5]]),
                    new Points(largerGames: [[5, 4, 3, 2, 0]]),
                ),
            ))),
            "Group 7: game '7-3': There are no points for a game of 6 entrants",
        ];
    }

    #[TestWith([1.5, 'float'])]
    #[TestWith([null, 'null'])]
    #[TestWith([true, 'bool'])]
    #[TestWith([['red'], 'array'])]
    #[TestWith([new stdClass(), 'stdClass'])]
    public function testRefusesAnEntrantThatIsNeitherAnObjectNorAnId(mixed $entrant, string $type) : void {
        $this->expectException(InvalidPlanException::class);
        $this->expectExceptionMessage(
            "Group 'g': an entrant is an object that implements Entrant, a whole number or a text, not {$type}."
        );

        // As an application without static analysis could
        $unused = new ReflectionClass(Group::class)->newInstanceArgs(['g', [$entrant, 2], new RoundRobin()]);
    }

    #[DataProvider('tooSmallGroups')]
    public function testRefusesAGroupWithFewerEntrantsThanOneGameNeeds(int $entrants, int $perGame) : void {
        $plan = new Plan(new Round(
            new Group('A', range(1, $entrants), new RoundRobin(entrantsPerGame: $perGame)),
        ));

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("Group 'A': One game needs {$perGame} entrants, there are only {$entrants}.");
        Tournament::start($plan);
    }

    /**
     * @return iterable<string,array{int,int}>
     */
    public static function tooSmallGroups() : iterable {
        foreach (range(3, 8) as $perGame) {
            foreach (range(2, $perGame - 1) as $entrants) {
                yield "{$entrants} entrants, {$perGame} per game" => [$entrants, $perGame];
            }
        }
    }

    public function testAnEntrantCanPlayInSeveralGroups() : void {
        $a = new Group('A', [22, 'red'], new RoundRobin());
        $b = new Group('B', ['red', 22], new RoundRobin());

        $plan = new Plan(new Round($a), new Round($b));

        self::assertSame([[$a], [$b]], array_map(static fn (Round $round) : array => $round->groups, $plan->rounds));
    }
}
