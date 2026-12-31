<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Round;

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
    }

    public function testAnEntrantCanPlayInSeveralGroups() : void {
        $a = new Group('A', [22, 'red'], new RoundRobin());
        $b = new Group('B', ['red', 22], new RoundRobin());

        $plan = new Plan(new Round($a), new Round($b));

        self::assertSame([[$a], [$b]], array_map(static fn (Round $round) : array => $round->groups, $plan->rounds));
    }
}
