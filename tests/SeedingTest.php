<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Round;
use TournamentGenerator\Seeding;
use TournamentGenerator\Tournament;

/**
 * @internal
 */
#[CoversNothing]
final class SeedingTest extends TestCase
{
    public function testSplitsInSnakeOrder() : void {
        self::assertSame([[1, 6, 7], [2, 5, 8], [3, 4, 9]], Seeding::split(range(1, 9), 3));
        self::assertSame([[1, 6, 7], [2, 5], [3, 4]], Seeding::split(range(1, 7), 3));
        self::assertSame([[1], [2, 5], [3, 4]], Seeding::split(range(1, 5), 3));
    }

    public function testSplitsFairlyWhateverTheNumbers() : void {
        for ($count = 1; $count <= 40; ++$count) {
            for ($number = 1; $number <= $count; ++$number) {
                $case = "{$count} entrants into {$number} groups";
                $groups = Seeding::split(range(1, $count), $number);

                self::assertCount($number, $groups, $case);
                $smaller = intdiv($count, $number);
                foreach ($groups as $group) {
                    self::assertContains(count($group), [$smaller, $smaller + 1], $case);
                }

                $all = [];
                foreach ($groups as $group) {
                    $ordered = $group;
                    sort($ordered);
                    self::assertSame($ordered, $group, "{$case}: not in the order of the seeding.");
                    // One of the strongest, one of the next strongest and so on
                    foreach ($group as $level => $seed) {
                        self::assertSame($level, intdiv($seed - 1, $number), $case);
                    }
                    $all = [...$all, ...$group];
                }
                sort($all);
                self::assertSame(range(1, $count), $all, $case);
            }
        }
    }

    public function testSplitGivesBackTheEntrantsAsTheyWereGiven() : void {
        $team = new Team('gold', 'Gold');

        self::assertSame([[$team, 'red'], [22, '007']], Seeding::split([$team, 22, '007', 'red'], 2));
    }

    public function testTheSplitGroupsMakeARound() : void {
        [$a, $b] = Seeding::split(['red', 'blue', 'gold', 'gray'], 2);

        $tournament = Tournament::start(new Plan(new Round(
            new Group('A', $a, new RoundRobin()),
            new Group('B', $b, new RoundRobin()),
        )));

        self::assertSame(['red', 'gray', 'blue', 'gold'], self::meeting($tournament->games()));
    }

    #[TestWith([3, 4, 'Fewer entrants than groups (entrants: 3, groups: 4).'])]
    #[TestWith([0, 1, 'Fewer entrants than groups (entrants: 0, groups: 1).'])]
    #[TestWith([3, 0, 'Entrants are split into at least one group, not 0.'])]
    #[TestWith([3, -2, 'Entrants are split into at least one group, not -2.'])]
    public function testRefusesANumberOfGroupsThatCannotBeMade(int $entrants, int $groups, string $message) : void {
        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        Seeding::split(array_fill(0, $entrants, 'red'), $groups);
    }

    public function testTheSameSeedShufflesTheSameWay() : void {
        $entrants = range(1, 8);

        $shuffled = Seeding::shuffled($entrants, seed: 2027);

        // Written out, so that it also stays the same from one version of PHP to the next
        self::assertSame([3, 1, 2, 5, 6, 8, 7, 4], $shuffled);
        self::assertSame($shuffled, Seeding::shuffled($entrants, seed: 2027));
        self::assertNotSame($shuffled, Seeding::shuffled($entrants, seed: 2028));
        self::assertEqualsCanonicalizing($entrants, $shuffled);
    }

    public function testShuffleGivesBackTheEntrantsAsTheyWereGiven() : void {
        $team = new Team('gold', 'Gold');

        $shuffled = Seeding::shuffled(['a' => $team, 'b' => 22, 'c' => '007'], seed: 1);

        self::assertContains($team, $shuffled);
        self::assertContains(22, $shuffled);
        self::assertContains('007', $shuffled);
        self::assertCount(3, $shuffled);
    }

    public function testNothingShufflesUnlessItIsAskedTo() : void {
        $entrants = range(1, 8);
        $plan = new Plan(new Round(new Group('A', $entrants, new RoundRobin())));

        foreach (range(1, 5) as $seed) {
            $rows = Tournament::start($plan, seed: $seed)->table('A')->rows;

            self::assertSame($entrants, array_map(static fn ($row) : int|string => $row->entrant->id(), $rows));
        }
    }

    /**
     * @param list<Game> $games
     *
     * @return list<int|string> who plays, game by game
     */
    private static function meeting(array $games) : array {
        $ids = [];
        foreach ($games as $game) {
            self::assertTrue($game->allEntrantsKnown());
            foreach ($game->entrants as $entrant) {
                $ids[] = $entrant->id();
            }
        }

        return $ids;
    }
}
