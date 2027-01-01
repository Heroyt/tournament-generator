<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\Tournament;

/**
 * Entrants are whole numbers here, and whoever has the lower one wins unless a test says otherwise.
 *
 * @internal
 */
#[CoversNothing]
final class CategoryTest extends TestCase
{
    public function testCategoriesRunOneAfterTheOtherInTheOrderOfThePlan() : void {
        $plan = self::story();
        $tournament = Tournament::start($plan, seed: 1);

        self::assertFalse($plan->parallelCategories);
        self::assertSame(['beginners', 'advanced'], array_column($plan->categories, 'id'));
        self::assertSame(
            [
                'A-1', 'B-1', 'A-2', 'B-2', 'A-3', 'B-3', 'final-1',
                'elite-1', 'elite-2', 'elite-3', 'elite-4', 'elite-5', 'elite-6',
            ],
            self::ids($tournament->games()),
        );
        self::assertSame($plan->categories[0]->rounds[0], $tournament->currentRound());
        self::assertSame($plan->categories[0]->rounds[0], $tournament->currentRound('beginners'));
        self::assertNull($tournament->currentRound('advanced'));
        self::assertFalse($tournament->isOver('advanced'));
    }

    public function testAPlanWithoutCategoriesHasNone() : void {
        $plan = new Plan(new Round(new Group('A', [1, 2], new RoundRobin())));

        self::assertSame([], $plan->categories);
        self::assertFalse($plan->parallelCategories);
        self::assertSame($plan->rounds[0], Tournament::start($plan, seed: 1)->currentRound());
    }

    public function testTheWinnerOfTheBeginnersJoinsTheAdvancedAndEverythingIsPlayed() : void {
        foreach ([self::story(), self::story()->withParallelCategories()] as $plan) {
            $tournament = Tournament::start($plan, seed: 1);
            $tournament = self::playRound($tournament);
            $tournament = self::playRound($tournament);

            self::assertTrue($tournament->isOver('beginners'));
            self::assertSame([11, 1, 2, 3], self::entrantsIn($tournament, 'elite', [11, 1, 2, 3]));
            $tournament = self::playRound($tournament);

            self::assertTrue($tournament->isOver());
            self::assertTrue($tournament->isOver('advanced'));
            self::assertNull($tournament->currentRound());
            self::assertSame([], $tournament->playableGames());
            self::assertSame([1, 2, 3, 11], self::order($tournament->table('elite')));
            // Who got further comes first, the advanced are further than every beginner
            self::assertSame([1, 2, 3, 11, 14, 12, 15, 13, 16], self::order($tournament->tableOver()));
            self::assertSame([11, 14, 12, 15, 13, 16], self::order($tournament->tableOver($plan->category('beginners'))));
            self::assertSame([1, 2, 3, 11], self::order($tournament->tableOver($plan->category('advanced'))));
        }
    }

    public function testACategoryWaitsForTheRoundItTakesFromButNotBefore() : void {
        $plan = self::warmUp()->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 1);

        // Both categories play their first round at once, in one list, and the groups take turns
        self::assertSame(
            [
                'A-1', 'B-1', 'warmup-1', 'A-2', 'B-2', 'warmup-2', 'A-3', 'B-3', 'warmup-3',
                'final-1', 'elite-1', 'elite-2', 'elite-3',
            ],
            self::ids($tournament->games()),
        );
        self::assertSame(
            ['A-1', 'B-1', 'warmup-1', 'A-2', 'B-2', 'warmup-2', 'A-3', 'B-3', 'warmup-3'],
            self::ids($tournament->playableGames()),
        );
        self::assertSame(['warmup-1', 'warmup-2', 'warmup-3'], self::ids($tournament->playableGames($plan->category('advanced'))));

        // The advanced don't wait for the beginners before the round that needs one of them
        $tournament = self::playRound($tournament, 'advanced');

        self::assertNull($tournament->currentRound('advanced'));
        self::assertFalse($tournament->isOver('advanced'));
        self::assertSame($plan->categories[0]->rounds[0], $tournament->currentRound());
        self::assertRefused(
            "Category 'advanced' has no round to finish: round 2 of category 'advanced' hasn't started, round 1 of "
            . "category 'beginners' has to be finished first.",
            static fn () => $tournament->finishRound('advanced'),
        );
        self::assertRefused(
            "Game 'elite-1' is in round 2 of category 'advanced', which hasn't started: round 1 of category "
            . "'beginners' has to be finished first.",
            static fn () => $tournament->record('elite-1', self::won($tournament->games('elite')[0])),
        );

        // Only one round is left, so it needn't be named
        $tournament = self::playRound($tournament);

        self::assertNull($tournament->currentRound('advanced'));
        $tournament = self::playRound($tournament);

        self::assertSame($plan->categories[1]->rounds[1], $tournament->currentRound('advanced'));
        $tournament = self::playRound($tournament);

        self::assertTrue($tournament->isOver());
        self::assertSame([1, 2, 11], self::order($tournament->table('elite')));
    }

    public function testOneAfterTheOtherOnlyOneRoundIsBeingPlayed() : void {
        $tournament = Tournament::start(self::warmUp(), seed: 1);
        $tournament = self::playRound($tournament);

        self::assertRefused(
            "Category 'advanced' has no round to finish: round 1 of category 'advanced' hasn't started, round 2 of "
            . "category 'beginners' has to be finished first.",
            static fn () => $tournament->finishRound('advanced'),
        );
        $tournament = self::playRound($tournament, 'beginners');

        self::assertRefused(
            "Category 'beginners' is over, all its rounds are finished already.",
            static fn () => $tournament->finishRound('beginners'),
        );
        self::assertSame(['warmup-1', 'warmup-2', 'warmup-3'], self::ids($tournament->playableGames()));
    }

    public function testOneAfterTheOtherACategoryCantTakeFromALaterOne() : void {
        $plan = self::crosswise();

        self::assertRefused(
            "Group 'a2' takes entrants from group 'b1' of category 'B', which is played after category 'A'. Put that "
            . 'category first, or run the categories in parallel.',
            static fn () => Tournament::start($plan, seed: 1),
        );
    }

    public function testParallelCategoriesCanTakeFromEachOther() : void {
        $plan = self::crosswise()->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 1);
        $tournament = self::reloaded(self::playRound($tournament, 'B'));
        $tournament = self::reloaded(self::playRound($tournament, 'A'));

        self::assertSame([1, 3], self::entrantsIn($tournament, 'a2', [1, 3]));
        self::assertSame([2, 4], self::entrantsIn($tournament, 'b2', [2, 4]));
        $tournament = self::playRound(self::playRound($tournament, 'B'), 'A');

        self::assertTrue($tournament->isOver());
    }

    #[DataProvider('circles')]
    public function testRefusesCategoriesThatWaitForEachOtherInACircle(Closure $plan, string $groups) : void {
        self::assertRefused(
            "The rounds would wait for each other in a circle: {$groups}. A round starts only when the round before it "
            . 'and the rounds it takes entrants from are finished.',
            $plan,
        );
    }

    /**
     * @return iterable<string,array{Closure,string}>
     */
    public static function circles() : iterable {
        yield 'two first rounds' => [
            static function () : Plan {
                $a1 = new Group('a1', [1, 2], new RoundRobin());
                $b1 = new Group('b1', [3, new Best(1, from: $a1)], new RoundRobin());
                $a2 = new Group('a2', [4, new Best(1, from: $b1)], new RoundRobin());

                return new Plan(new Category('A', new Round($a1, $a2)), new Category('B', new Round($b1)));
            },
            "group 'a2' takes entrants from group 'b1', group 'b1' takes entrants from group 'a1'",
        ];

        yield 'through the order of the rounds' => [
            static function () : Plan {
                $a1 = new Group('a1', [1, 2], new RoundRobin());
                $b2 = new Group('b2', [3, 4], new RoundRobin());
                $a2 = new Group('a2', [5, new Best(1, from: $b2)], new RoundRobin());
                $b1 = new Group('b1', [6, new Best(1, from: $a2)], new RoundRobin());

                return new Plan(
                    new Category('A', new Round($a1), new Round($a2)),
                    new Category('B', new Round($b1), new Round($b2)),
                );
            },
            "group 'a2' takes entrants from group 'b2', group 'b1' takes entrants from group 'a2'",
        ];
    }

    #[DataProvider('impossiblePlans')]
    public function testRefusesAnImpossiblePlan(Closure $plan, string $message) : void {
        self::assertRefused($message, $plan);
    }

    /**
     * @return iterable<string,array{Closure,string}>
     */
    public static function impossiblePlans() : iterable {
        $round = static fn (string $group) : Round => new Round(new Group($group, [1, 2], new RoundRobin()));

        yield 'rounds and categories' => [
            static fn () : Plan => new Plan($round('a'), new Category('B', $round('b'))),
            'A plan consists of rounds or of categories, not of both.',
        ];

        yield 'two categories with one id' => [
            static fn () : Plan => new Plan(new Category(7, $round('a')), new Category('7', $round('b'))),
            "Category '7': the plan already has a category with this id.",
        ];

        yield 'two groups with one id' => [
            static fn () : Plan => new Plan(new Category('A', $round('a')), new Category('B', $round('a'))),
            "Group 'a': the plan already has a group with this id.",
        ];

        yield 'a category without rounds' => [
            static fn () : Category => new Category('A'),
            "Category 'A': a category needs at least one round.",
        ];

        yield 'nothing to run in parallel' => [
            static fn () : Plan => new Plan($round('a'))->withParallelCategories(),
            'A plan without categories has none to run in parallel.',
        ];

        yield 'two groups of one round' => [
            static fn () : Plan => new Plan(
                new Category(
                    'A',
                    new Round(new Group('a', [1, 2], new RoundRobin()), new Group('b', [1, 3], new RoundRobin()))
                )
            ),
            "Group 'b' has the entrant 1, who is already in group 'a' of the same round.",
        ];

        yield 'a source that comes later in the category' => [
            static function () : Plan {
                $first = new Group('a', [1, 2], new RoundRobin());
                $second = new Group('b', [3, new Best(1, from: $first)], new RoundRobin());

                return new Plan(new Category('A', new Round($second), new Round($first)));
            },
            "Group 'b' takes entrants from group 'a', which is not in an earlier round.",
        ];

        yield 'somebody certainly twice in a round' => [
            static function () : Plan {
                $source = new Group('a', [1, 2], new RoundRobin());
                $into = new Group('b', [new Best(2, from: $source)], new RoundRobin());
                $other = new Group('c', [new Best(2, from: $source)], new RoundRobin());

                return new Plan(new Category('A', new Round($source)), new Category('B', new Round($into, $other)));
            },
            "Group 'c' takes rank 1 of group 'a', which group 'b' of the same round already takes.",
        ];
    }

    public function testAnUnknownCategoryIsRefused() : void {
        $tournament = Tournament::start(self::story(), seed: 1);
        $other = new Category('experts', new Round(new Group('x', [1, 2], new RoundRobin())));

        foreach (
            [
                static fn () => $tournament->plan->category('experts'),
                static fn () => $tournament->currentRound('experts'),
                static fn () => $tournament->isOver('experts'),
                static fn () => $tournament->finishRound($other),
                static fn () => $tournament->tableOver($other),
                static fn () => $tournament->games($other),
            ] as $call
        ) {
            self::assertRefused("The plan has no category 'experts'.", $call);
        }
    }

    public function testWithSeveralRoundsOpenTheCategoryIsNamed() : void {
        $plan = self::ages();
        $tournament = Tournament::start($plan, seed: 1);
        $tournament = self::record($tournament, $tournament->playableGames());

        try {
            $tournament = $tournament->finishRound();
            self::fail('Which of the two rounds?');
        } catch (AmbiguousRoundException $e) {
            self::assertSame("Several rounds are being played, say which category's to finish: 'young' or 'old'.", $e->getMessage());
        }

        try {
            $tournament->currentRound();
            self::fail('Which of the two rounds?');
        } catch (AmbiguousRoundException $e) {
            self::assertSame("Several rounds are being played, name the category: 'young' or 'old'.", $e->getMessage());
        }
        self::assertSame($plan->categories[1]->rounds[0], $tournament->currentRound($plan->categories[1]));

        $tournament = $tournament->finishRound($plan->category('old'));
        // The other category's round is still open for results
        $tournament = self::record($tournament, $tournament->games('Y1'));

        self::assertSame($plan->categories[1]->rounds[1], $tournament->currentRound('old'));
        self::assertSame($plan->categories[0]->rounds[0], $tournament->currentRound('young'));
        self::assertRefused(
            "Game 'O-1' is in round 1 of category 'old', which is finished: its result can't be changed anymore. "
            . "If the game wasn't played after all, correction() with null and the reason shows what that would change, and "
            . 'correct() applies it.',
            static fn () => $tournament->removeResult('O-1'),
        );
    }

    public function testAnOpenGameOfOneCategoryDoesNotHoldUpTheOther() : void {
        $tournament = Tournament::start(self::ages(), seed: 1);
        $tournament = self::record($tournament, $tournament->games('O'))->finishRound('old');

        try {
            $tournament = $tournament->finishRound('young');
            self::fail('Its games are open.');
        } catch (CannotFinishRoundException $e) {
            self::assertStringStartsWith("Round 1 of category 'young' can't be finished, these games are open: ", $e->getMessage());
            self::assertCount(6, $e->openGames);
        }
    }

    public function testIndependentCategoriesEndTheSameWhicheverIsFinishedFirst() : void {
        $plan = self::ages();
        $ends = [];
        foreach ([['young', 'old'], ['old', 'young']] as $first) {
            $plain = self::playOut(Tournament::start($plan, seed: 1), $first, reload: false);
            $saved = self::playOut(Tournament::start($plan, seed: 1), $first, reload: true);

            self::assertSame($plain->toState(), $saved->toState());
            $ends[] = $saved;
        }
        [$youngFirst, $oldFirst] = $ends;

        // Only the order in which the rounds were finished differs
        self::assertNotSame($youngFirst->toState(), $oldFirst->toState());
        // The list is made anew when a round is finished, so its order can differ too
        self::assertEqualsCanonicalizing(self::ids($youngFirst->games()), self::ids($oldFirst->games()));
        // Round by round: both winners of a second round come before both losers of one
        self::assertSame([1, 7, 4, 8], array_slice(self::order($youngFirst->tableOver()), 0, 4));
        self::assertSame(self::order($youngFirst->tableOver()), self::order($oldFirst->tableOver()));
        self::assertSame([7, 8, 9], self::order($oldFirst->tableOver($plan->category('old'))));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheStoryEndsTheSameWhenItsSavedAndLoadedAfterEveryStep(bool $parallel) : void {
        foreach ([self::story(), self::warmUp()] as $plan) {
            $plan = $parallel ? $plan->withParallelCategories() : $plan;
            $plain = self::playOut(Tournament::start($plan, seed: 1), ['advanced', 'beginners'], reload: false);
            $saved = self::playOut(Tournament::start($plan, seed: 1), ['advanced', 'beginners'], reload: true);

            self::assertTrue($saved->isOver());
            self::assertSame($plain->toState(), $saved->toState());
            self::assertSame(self::order($plain->tableOver()), self::order($saved->tableOver()));
            self::assertSame($parallel, $saved->plan->parallelCategories);
        }
    }

    public function testAnyNumberOfBeginnersAndAdvancedIsPlayedToTheEnd() : void {
        foreach (range(4, 9) as $beginners) {
            foreach (range(1, 4) as $advanced) {
                $plan = self::story(range(11, 10 + $beginners), range(1, $advanced));
                foreach ([$plan, $plan->withParallelCategories()] as $run) {
                    $tournament = self::playOut(Tournament::start($run, seed: 1), ['beginners'], reload: false);
                    $names = "{$beginners} beginners, {$advanced} advanced";

                    self::assertTrue($tournament->isOver(), $names);
                    self::assertSame([], $tournament->openGames(), $names);
                    self::assertCount($beginners + $advanced, $tournament->tableOver()->rows, $names);
                    // The advanced first, the winner of the beginners among them
                    self::assertSame(
                        [...range(1, $advanced), 11],
                        array_slice(self::order($tournament->tableOver()), 0, $advanced + 1),
                        $names,
                    );
                }
            }
        }
    }

    public function testAnEntrantOfTwoParallelCategoriesNeverPlaysTwiceInARow() : void {
        $plan = self::signedUpTwice();

        self::assertTrue(self::inARow(Tournament::start($plan, seed: 1), 1) > 0, 'One after the other they do.');
        $tournament = Tournament::start($plan->withParallelCategories(), seed: 1);

        self::assertSame(0, self::inARow($tournament, 1));
        self::assertCount(12, $tournament->games());
    }

    public function testNobodyOfSeveralCategoriesPlaysTwiceInARowIfThatCanBeAvoided() : void {
        // Every size of three groups, with one or two entrants who are in more than one of them
        $plans = [];
        foreach (range(2, 4) as $x) {
            foreach (range(2, 4) as $y) {
                foreach ([0, 2, 3] as $z) {
                    foreach ([1, 2] as $shared) {
                        $groups = [range(1, $x), [...range(1, min($shared, $y)), ...array_slice(range(21, 24), 0, $y - min($shared, $y))]];
                        if ($z > 0) {
                            $groups[] = [$x, ...range(31, 29 + $z)];
                        }
                        $plans["{$x} {$y} {$z}, {$shared} shared"] = $groups;
                    }
                }
            }
        }
        $possible = 0;
        foreach ($plans as $sizes => $groups) {
            $categories = [];
            foreach ($groups as $i => $entrants) {
                $categories[] = new Category("c{$i}", new Round(new Group("g{$i}", $entrants, new RoundRobin())));
            }
            $games = Tournament::start(new Plan(...$categories)->withParallelCategories(), seed: 1)->games();
            if (count($games) > 13 || !self::canRest($games, $groups)) {
                continue;
            }
            ++$possible;
            foreach (self::inSeveral($groups) as $entrant) {
                self::assertSame(0, self::consecutive($games, $entrant), $sizes);
            }
        }

        self::assertGreaterThan(20, $possible);
    }

    /**
     * @param list<int> $first
     * @param list<int> $second
     */
    #[TestWith([[1, 2], [1, 3], 1])]
    #[TestWith([[1, 2, 3], [1, 4], 1])]
    public function testWhoCantRestInEveryGameRestsAsOftenAsPossible(array $first, array $second, int $inARow) : void {
        $plan = new Plan(
            new Category('a', new Round(new Group('aa', $first, new RoundRobin()))),
            new Category('b', new Round(new Group('ba', $second, new RoundRobin()))),
        )->withParallelCategories();

        self::assertSame($inARow, self::inARow(Tournament::start($plan, seed: 1), 1));
    }

    #[TestWith(['X', 'Y'])]
    #[TestWith(['Y', 'X'])]
    public function testWhoIsOnlyKnownLaterToBeInTwoCategoriesRestsToo(string $first, string $second) : void {
        $g1 = new Group('g1', [1, 2], new RoundRobin());
        $g2 = new Group('g2', [3, 4], new RoundRobin());
        $h = new Group('h', [5, 6], new RoundRobin());
        $xf = new Group('xf', [new Best(1, from: $g1), new Best(1, from: $g2)], new RoundRobin());
        $x3 = new Group('x3', [Best::rank(2, from: $g1), Best::rank(2, from: $g2)], new RoundRobin());
        $yf = new Group('yf', [new Best(1, from: $h), new Best(1, from: $g1)], new RoundRobin());
        $plan = new Plan(
            new Category('Y', new Round($h), new Round($yf)),
            new Category('X', new Round($g1, $g2), new Round($xf, $x3)),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 1);

        self::assertSame(['yf-1', 'xf-1', 'x3-1'], array_slice(self::ids($tournament->games()), 3));
        $tournament = self::playRound($tournament, $first);
        $tournament = self::playRound($tournament, $second);

        self::assertSame(['yf-1', 'x3-1', 'xf-1'], array_slice(self::ids($tournament->games()), 3));
    }

    public function testNewGamesComeAfterThePlayedOnesAndKeepThoseOfTwoCategoriesResting() : void {
        $g = new Group('g', [1, 2, 3, 4], new RoundRobin());
        $h = new Group('h', [5, 6], new RoundRobin());
        // Everybody meets the condition, but how many that are is open until the group is played
        $gold = new Group('gold', [Matching::all($g, Column::Wins->atLeast(0))], new RoundRobin());
        $yf = new Group('yf', [1, new Best(2, from: $h)], new RoundRobin());
        $plan = new Plan(
            new Category('X', new Round($g), new Round($gold)),
            new Category('Y', new Round($h), new Round($yf)),
        )->withParallelCategories();
        $tournament = self::playRound(Tournament::start($plan, seed: 1), 'Y');
        $tournament = self::record($tournament, [$tournament->games($yf)[0]]);
        $before = self::ids($tournament->games());
        $played = (int) array_search('yf-1', $before, true);

        $tournament = self::reloaded(self::playRound($tournament, 'X'));
        $after = self::ids($tournament->games());

        // Nothing up to the played game moved, what's new comes after it
        self::assertSame(array_slice($before, 0, $played + 1), array_slice($after, 0, $played + 1));
        self::assertCount(count($before) + 6, $after);
        self::assertSame(0, self::consecutive(array_slice($tournament->games(), $played), 1));
    }

    public function testNewGamesDoNotStartWithSomebodyWhoHasJustPlayed() : void {
        $g = new Group('g', [1, 2, 3, 4], new RoundRobin());
        $h = new Group('h', [5, 6], new RoundRobin());
        $gold = new Group('gold', [Matching::all($g, Column::Wins->atLeast(0))], new RoundRobin());
        $yf = new Group('yf', [1, new Best(1, from: $h)], new RoundRobin());
        $plan = new Plan(
            new Category('X', new Round($g), new Round($gold)),
            new Category('Y', new Round($h), new Round($yf)),
        )->withParallelCategories();
        $tournament = self::playRound(Tournament::start($plan, seed: 1), 'Y');
        $tournament = self::playRound(self::record($tournament, $tournament->games($yf)), 'X');
        $after = array_slice($tournament->games(), (int) array_search('yf-1', self::ids($tournament->games()), true));

        self::assertCount(6, preg_grep('/^gold-/', self::ids($after)) ?: []);
        self::assertSame(0, self::consecutive($after, 1));
    }

    public function testFinishingARoundKeepsTheDecidingGamesOfOtherCategories() : void {
        $plan = new Plan(
            new Category('x', new Round(new Group('xa', [1, 2], new RoundRobin()))),
            new Category('y', new Round(new Group('ya', [3, 4], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 1);
        $drawn = $tournament->record('ya-1', new Result(new SingleResult(3, score: 1), new SingleResult(4, score: 1)));
        $tournament = self::record($drawn->addDecidingGame('ya', [3, 4]), $drawn->games('xa'))->finishRound('x');

        self::assertSame(['ya-2'], self::ids($tournament->playableGames()));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnotherOrderOfGamesIsTakenAsItIs(bool $own) : void {
        $order = $own ? self::oneGroupAfterTheOther() : new GroupAfterGroup();
        $tournament = Tournament::start(self::signedUpTwice()->withParallelCategories()->withGameOrder($order), seed: 1);

        self::assertSame(
            ['xa-1', 'xa-2', 'xa-3', 'xa-4', 'xa-5', 'xa-6', 'ya-1', 'ya-2', 'ya-3', 'ya-4', 'ya-5', 'ya-6'],
            self::ids($tournament->games()),
        );
    }

    public function testTiesAreSettledInOneCategoryWhileTheOtherGoesOn() : void {
        $g = new Group('g', [1, 2, 3], new RoundRobin());
        $h = new Group('h', [4, 5, 6], new RoundRobin());
        $xf = new Group('xf', [new Best(1, from: $g), 10], new RoundRobin());
        $yf = new Group('yf', [new Best(2, from: $h)], new RoundRobin());
        $plan = new Plan(
            new Category('x', new Round($g), new Round($xf)),
            new Category('y', new Round($h), new Round($yf)),
        )->withParallelCategories();
        $tournament = Tournament::start($plan, seed: 1);
        // Everybody of g wins once
        foreach ($tournament->games($g) as $game) {
            // 1 beats 2, 2 beats 3 and 3 beats 1
            $winner = self::plays($game, 1) && self::plays($game, 3) ? 3 : null;
            $tournament = $tournament->record($game, self::won($game, $winner));
        }
        $tournament = self::playRound($tournament, 'y');
        $tournament = self::record($tournament, $tournament->games($yf));

        self::assertRefused(
            "Round 1 of category 'x' can't be finished: 1 and 2 and 3 are level in group 'g', and that decides who moves on "
            . 'or into which group. Set their order with orderByHand(), or add a deciding game with addDecidingGame().',
            static fn () => $tournament->finishRound('x'),
        );
        self::assertRefused(
            "Group 'h' is in round 1 of category 'y', which is finished: its ties can't be settled anymore.",
            static fn () => $tournament->addDecidingGame($h, [4, 5]),
        );
        self::assertRefused(
            "Group 'xf' is in round 2 of category 'x', which hasn't started: round 1 of category 'x' has to be finished "
            . 'first.',
            static fn () => $tournament->orderByHand($xf, [10, 1], 'No.'),
        );
        $before = self::ids($tournament->games());
        $deciding = $tournament->addDecidingGame($g, [1, 2, 3]);

        // Behind the played games of the other category, which don't move
        self::assertSame($before, array_slice(self::ids($deciding->games()), 0, count($before) - 1) + [count($before) - 1 => end($before)]);
        self::assertContains('g-4', self::ids($deciding->playableGames($plan->category('x'))));
        $last = $deciding->finishRound('y');

        self::assertTrue($last->isOver('y'));
        self::assertSame($plan->categories[0]->rounds[0], $last->currentRound());
        // The deciding game of x is still there, and has to be played or removed
        self::assertContains('g-4', self::ids($last->playableGames()));
        $settled = self::reloaded($last->removeDecidingGame('g-4')->orderByHand($g, [2, 1, 3], 'They agreed.'));

        self::assertSame([2, 10], self::entrantsIn($settled->finishRound(), 'xf', [2, 10]));
    }

    public function testAnOrderAcrossGroupsIsForTheRoundThatHasTheTie() : void {
        $plan = self::seconds([1, 2, 3, 4], [5, 6, 7, 8]);
        $tournament = self::playEverything(Tournament::start($plan, seed: 1));

        try {
            $tournament = $tournament->finishRound('b');
            self::fail('The two winners are level.');
        } catch (CannotFinishRoundException $e) {
            self::assertStringStartsWith("Round 1 of category 'b' can't be finished: 5 and 7 are level across groups", $e->getMessage());
            self::assertStringEndsWith("Set their order by hand, with their category in place of the group: orderByHand('b', ...).", $e->getMessage());
            self::assertRefused(
                "Group 'bP' has no entrant 7, who is in group 'bQ'. Entrants of different groups are only settled by "
                . "an order by hand, with their category in place of the group: orderByHand('b', ...).",
                static fn () => $tournament->orderByHand('bP', [5, 7], 'No.'),
            );
            self::assertNotNull($e->tie);
            // Only one round has these two
            $tournament = self::reloaded($tournament->orderByHand(null, $e->tie->entrants, 'They tossed a coin.'));
        }

        self::assertSame($tournament->plan->categories[0]->rounds[0], $tournament->currentRound('a'));
        self::assertSame([5, 100], self::entrantsIn($tournament->finishRound('b'), 'bf', [5, 100]));
        self::assertRefused(
            "Across groups: 1 and 5 aren't level in any round that's being played.",
            static fn () => $tournament->orderByHand(null, [1, 5], 'No.'),
        );
    }

    public function testEntrantsLevelInTwoCategoriesAreOrderedByNamingOne() : void {
        $plan = self::seconds([1, 2, 3, 4], [1, 2, 3, 4]);
        $tournament = self::playEverything(Tournament::start($plan, seed: 1));

        self::assertRefused(
            "Across groups: 3 and 1 are level in several categories, name one of them in place of the group: 'a' or 'b'.",
            static fn () => $tournament->orderByHand(null, [3, 1], 'A coin.'),
        );
        $tournament = self::reloaded($tournament->orderByHand($plan->category('b'), [3, 1], 'A coin.'));
        $tournament = $tournament->orderByHand($plan->category('a'), [1, 3], 'Another coin.');

        self::assertSame([], $tournament->ordersByHandNotCounting());
        $tournament = self::reloaded($tournament->finishRound('a')->finishRound('b'));

        self::assertSame([1, 100], self::entrantsIn($tournament, 'af', [1, 100]));
        self::assertSame([3, 100], self::entrantsIn($tournament, 'bf', [3, 100]));
    }

    public function testInATableTheOtherCategoryOfAnEntrantDoesNotCount() : void {
        $g = new Group('g', [5, 8, 9], new RoundRobin());
        $f = new Group('f', [new Best(2, from: $g)], new RoundRobin());
        $h = new Group('h', [4, 5, 6], new RoundRobin());
        $plan = new Plan(new Category('A', new Round($g), new Round($f)), new Category('B', new Round($h)));
        $tournament = self::playOut(Tournament::start($plan, seed: 1), [], reload: false);

        // 5 got far in A, which says nothing about B
        self::assertSame([4, 5, 6], self::order($tournament->tableOver($plan->category('B'))));
        self::assertSame([5, 8, 9], self::order($tournament->tableOver($plan->category('A'))));
        self::assertSame([5, 8, 4, 9, 6], self::order($tournament->tableOver()));
    }

    public function testTheOpenGamesOfAllCurrentRoundsTakeTurnsAlsoWhenOneCategoryIsAhead() : void {
        $x1 = new Group('X1', ['a', 'b', 'c'], new RoundRobin());
        $x2 = new Group('X2', [new Best(2, from: $x1), 'd'], new RoundRobin());
        $plan = new Plan(
            new Category('X', new Round($x1), new Round($x2)),
            new Category('Y', new Round(new Group('Y1', ['p', 'q', 'r', 's', 't', 'u'], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = self::winInOrderOfIds(Tournament::start($plan, seed: 1), 'X1');

        $tournament = $tournament->finishRound('X');

        $playable = self::ids($tournament->playableGames());
        self::assertSame($playable, array_slice(self::ids($tournament->openGames()), 0, count($playable)));
        // The first eight hold all three games of X: they take turns with those of Y
        self::assertCount(3, preg_grep('/^X2-/', array_slice($playable, 0, 8)) ?: []);
    }

    public function testNobodyPlaysTwiceInARowAcrossTheBorderBetweenRounds() : void {
        $x1 = new Group('X1', ['p', 'q'], new RoundRobin());
        $x2 = new Group('X2', [new Best(2, from: $x1), 'c'], new RoundRobin());
        $plan = new Plan(
            new Category('X', new Round($x1), new Round($x2)),
            new Category('Y', new Round(new Group('Y1', ['p', 'r', 's', 't', 'u'], new RoundRobin()))),
        )->withParallelCategories();
        $tournament = self::winInOrderOfIds(Tournament::start($plan, seed: 1), 'X1');

        $tournament = $tournament->finishRound('X');

        self::assertSame(0, self::consecutive($tournament->games(), 'p'));
    }

    public function testTheRoundAfterIsCountedInWhenTheCurrentOneIsOrdered() : void {
        // Somebody of the first round of one category is in the second round of the other one
        $plan = new Plan(
            new Category('X', new Round(new Group('X1', ['r', 's'], new RoundRobin())), new Round(new Group('X2', ['p', 't'], new RoundRobin()))),
            new Category('Y', new Round(new Group('Y1', ['p', 'q'], new RoundRobin()))),
        )->withParallelCategories();

        $games = Tournament::start($plan, seed: 1)->games();

        self::assertSame(['Y1-1', 'X1-1', 'X2-1'], self::ids($games));
    }

    public function testThePlayableGamesAreAlwaysTheFrontOfTheOpenOnes() : void {
        foreach (range(1, 40) as $seed) {
            $random = new Randomizer(new Mt19937($seed));
            $categories = [];
            foreach (range(1, $random->getInt(2, 3)) as $c) {
                $rounds = [];
                $group = new Group("g{$c}a", array_slice(range(1, 9), $random->getInt(0, 4), $random->getInt(3, 5)), new RoundRobin());
                $rounds[] = new Round($group);
                foreach (range(1, $random->getInt(0, 2)) as $r) {
                    $group = new Group("g{$c}{$r}", [new Best(2, from: $group), 100 * $c + $r], new RoundRobin());
                    $rounds[] = new Round($group);
                }
                $categories[] = new Category("c{$c}", ...$rounds);
            }
            $tournament = Tournament::start(new Plan(...$categories)->withParallelCategories(), seed: $seed);

            while (!$tournament->isOver()) {
                $playable = self::ids($tournament->playableGames());
                self::assertSame($playable, array_slice(self::ids($tournament->openGames()), 0, count($playable)), "seed {$seed}");
                $game = $tournament->playableGames()[$random->getInt(0, max(0, min(2, count($playable) - 1)))] ?? null;
                if (null !== $game) {
                    $tournament = self::record($tournament, [$game]);
                }
                foreach ($tournament->plan->categories as $category) {
                    if (null !== $tournament->currentRound($category) && [] === array_filter(
                        $tournament->playableGames($category),
                        static fn (Game $open) : bool => true,
                    )) {
                        try {
                            $before = self::ids($tournament->games());
                            $kept = array_search(self::ids($tournament->playedGames())[count($tournament->playedGames()) - 1], $before, true);
                            $tournament = $tournament->finishRound($category);
                            self::assertSame(array_slice($before, 0, $kept + 1), array_slice(self::ids($tournament->games()), 0, $kept + 1), "seed {$seed}");
                        } catch (CannotFinishRoundException $e) {
                            $tournament = $tournament->orderByHand($e->tie?->group, $e->tie->entrants ?? [], 'Coin.');
                        }
                    }
                }
            }
        }
    }

    public function testACategoryAndAGroupCantHaveTheSameId() : void {
        self::assertRefused(
            "Category '7': a group of the plan has this id, categories and groups need different ids.",
            static fn () => new Plan(
                new Category('7', new Round(new Group('a', [1, 2], new RoundRobin()))),
                new Category('b', new Round(new Group(7, [3, 4], new RoundRobin()))),
            ),
        );
    }

    public function testAnIdFindsACategoryOrAGroup() : void {
        $plan = self::ages();
        $tournament = Tournament::start($plan, seed: 1);
        $old = $plan->category('old');

        foreach (['games', 'openGames', 'playableGames', 'playedGames'] as $method) {
            self::assertEquals($tournament->{$method}($old), $tournament->{$method}('old'), $method);
        }
        self::assertNotSame([], $tournament->games('old'));
        self::assertEquals($tournament->tableOver($old), $tournament->tableOver('old'));
        self::assertEquals($tournament->tableOver(['Y1']), $tournament->tableOver('Y1'));
        self::assertRefused("'old' is a category, not a group.", static fn () => $tournament->table('old'));
        self::assertRefused("'old' is a category, not a group.", static fn () => $tournament->playingFewer('old'));
        self::assertRefused("'old' is a category, not a group.", static fn () => $tournament->addDecidingGame('old', [1, 2]));
        self::assertRefused("'old' is a category, not a group.", static fn () => $tournament->tableOver(['Y1', 'old']));
        self::assertRefused("'Y1' is a group, not a category.", static fn () => $tournament->currentRound('Y1'));
        self::assertRefused("'Y1' is a group, not a category.", static fn () => $tournament->isOver('Y1'));
        self::assertRefused("'Y1' is a group, not a category.", static fn () => $tournament->finishRound('Y1'));
    }

    public function testAnOrderAcrossGroupsCanNameItsCategoryById() : void {
        $plan = self::seconds([1, 2, 3, 4], [1, 2, 3, 4]);
        $tournament = self::playEverything(Tournament::start($plan, seed: 1));

        $tournament = $tournament->orderByHand('b', [3, 1], 'A coin.');

        self::assertEquals($tournament, $tournament->orderByHand($plan->category('b'), [3, 1], 'A coin.'));
    }

    public function testTotalMinutesCountsSideBySideRoundsAsOne() : void {
        // 13 games of 10 minutes; in parallel three stages: groups and warm-up, the final, the advanced
        self::assertSame(130 + 10 * 2 + 2 * 15, Tournament::start(self::warmUp()->withParallelCategories(), seed: 1)->totalMinutes(10, 2, 15));
        // One after the other four rounds
        self::assertSame(130 + 9 * 2 + 3 * 15, Tournament::start(self::warmUp(), seed: 1)->totalMinutes(10, 2, 15));
    }

    public function testTheSavedDayInTheMiddleLoadsAndGoesOn() : void {
        $state = self::example();
        $tournament = Tournament::fromState($state);

        self::assertSame(UpgradedState::of($state), $tournament->toState());
        self::assertTrue($tournament->isOver('beginners'));
        self::assertSame(['elite-2', 'elite-3', 'elite-4', 'elite-5', 'elite-6'], self::ids($tournament->playableGames()));
        self::assertSame(['Ada', 'Bo', 'Cy', 'Dan'], self::entrantsIn($tournament, 'elite', ['Ada', 'Bo', 'Cy', 'Dan']));
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, new Result(
                new SingleResult($game->entrants[0], score: 2),
                new SingleResult($game->entrants[1], score: 1),
            ));
        }

        self::assertTrue($tournament->finishRound()->isOver());
    }

    #[DataProvider('damagedStates')]
    public function testRefusesADamagedState(string $path, mixed $value, string $message) : void {
        $state = self::changed(self::example(), explode('.', $path), $value);

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage($message);
        Tournament::fromState($state);
    }

    /**
     * @return iterable<string,array{string,mixed,string}>
     */
    public static function damagedStates() : iterable {
        yield 'parallel or not is not said' => ['parallelCategories', 'no', 'parallelCategories: has to be true or false'];

        yield 'no category' => ['categories', [], 'categories: A plan needs at least one round.'];

        yield 'a category without rounds' => ['categories.1.rounds', [], "categories.1.rounds: Category 'advanced': a category needs"];

        yield 'two categories with one id' => ['categories.1.id', 'beginners', "Category 'beginners': the plan already has"];

        yield 'a rule with an unknown source' => [
            'categories.1.rounds.0.groups.0.entrants.3.from',
            'nothing',
            "categories.1.rounds.0.groups.0.entrants.3.from: there is no group 'nothing'",
        ];

        yield 'a rule that takes from its own group' => [
            'categories.1.rounds.0.groups.0.entrants.3.from',
            'elite',
            "there is no group 'elite'",
        ];

        yield 'an unknown category of a finished round' => [
            'finishedRounds.0.category',
            'experts',
            "finishedRounds.0.category: the plan has no category 'experts'.",
        ];

        yield 'a round that was finished too early' => [
            'finishedRounds.0.category',
            'advanced',
            "finishedRounds.0.category: round 1 of category 'advanced' can't be finished before round 1 of category 'beginners'.",
        ];

        yield 'one finished round too many' => [
            'finishedRounds.2',
            ['category' => 'beginners', 'moved' => [], 'ties' => []],
            "finishedRounds.2.category: category 'beginners' has only 2 rounds.",
        ];

        yield 'a result of a round that has not started' => [
            'finishedRounds',
            [],
            "which hasn't started.",
        ];
    }

    public function testRefusesASavedPlanThatWouldTakeFromALaterCategory() : void {
        $plan = self::crosswise()->withParallelCategories();
        $state = Tournament::start($plan, seed: 1)->toState();
        $state['parallelCategories'] = false;

        $this->expectException(TournamentException::class);
        $this->expectExceptionMessage("categories: Group 'a2' takes entrants from group 'b1' of category 'B'");
        Tournament::fromState($state);
    }

    /**
     * Two groups of beginners and a final, whose winner joins the advanced.
     *
     * @param list<int> $beginners
     * @param list<int> $advanced
     */
    private static function story(array $beginners = [11, 12, 13, 14, 15, 16], array $advanced = [1, 2, 3]) : Plan {
        $half = intdiv(count($beginners) + 1, 2);
        $a = new Group('A', array_slice($beginners, 0, $half), new RoundRobin());
        $b = new Group('B', array_slice($beginners, $half), new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
        $experts = new Group('elite', [...$advanced, new Best(1, from: $final)], new RoundRobin());

        return new Plan(
            new Category('beginners', new Round($a, $b), new Round($final)),
            new Category('advanced', new Round($experts)),
        );
    }

    /**
     * The same beginners, but the advanced play a round of their own before the winner of the beginners joins them.
     */
    private static function warmUp() : Plan {
        $a = new Group('A', [11, 12, 13], new RoundRobin());
        $b = new Group('B', [14, 15, 16], new RoundRobin());
        $final = new Group('final', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
        $warmUp = new Group('warmup', [1, 2, 3], new RoundRobin());
        $experts = new Group('elite', [new Best(2, from: $warmUp), new Best(1, from: $final)], new RoundRobin());

        return new Plan(
            new Category('beginners', new Round($a, $b), new Round($final)),
            new Category('advanced', new Round($warmUp), new Round($experts)),
        );
    }

    /**
     * Two age groups that have nothing to do with each other.
     */
    private static function ages() : Plan {
        $y1 = new Group('Y1', [1, 2, 3], new RoundRobin());
        $y2 = new Group('Y2', [4, 5, 6], new RoundRobin());
        $youngFinal = new Group('youngFinal', [new Best(1, from: $y1), new Best(1, from: $y2)], new RoundRobin());
        $old = new Group('O', [7, 8, 9], new RoundRobin());
        $oldFinal = new Group('oldFinal', [new Best(2, from: $old)], new RoundRobin());

        return new Plan(
            new Category('young', new Round($y1, $y2), new Round($youngFinal)),
            new Category('old', new Round($old), new Round($oldFinal)),
        )->withParallelCategories();
    }

    /**
     * Each of two categories takes from the first round of the other.
     */
    private static function crosswise() : Plan {
        $a1 = new Group('a1', [1, 2], new RoundRobin());
        $b1 = new Group('b1', [3, 4], new RoundRobin());
        $a2 = new Group('a2', [new Best(1, from: $a1), new Best(1, from: $b1)], new RoundRobin());
        $b2 = new Group('b2', [Best::rank(2, from: $a1), Best::rank(2, from: $b1)], new RoundRobin());

        return new Plan(
            new Category('A', new Round($a1), new Round($a2)),
            new Category('B', new Round($b1), new Round($b2)),
        );
    }

    private static function signedUpTwice() : Plan {
        return new Plan(
            new Category('x', new Round(new Group('xa', [1, 2, 3, 4], new RoundRobin()))),
            new Category('y', new Round(new Group('ya', [1, 5, 6, 7], new RoundRobin()))),
        );
    }

    /**
     * Two parallel categories in which the best of the two group winners moves on, who are level.
     *
     * @param array{int,int,int,int} $a
     * @param array{int,int,int,int} $b
     */
    private static function seconds(array $a, array $b) : Plan {
        $categories = [];
        foreach (['a' => $a, 'b' => $b] as $id => $entrants) {
            $p = new Group("{$id}P", [$entrants[0], $entrants[1]], new RoundRobin());
            $q = new Group("{$id}Q", [$entrants[2], $entrants[3]], new RoundRobin());
            $final = new Group("{$id}f", [new BestAcross(1, 1, [$p, $q]), 100], new RoundRobin());
            $categories[] = new Category($id, new Round($p, $q), new Round($final));
        }

        return new Plan(...$categories)->withParallelCategories();
    }

    private static function oneGroupAfterTheOther() : GameOrder {
        return new readonly class () implements GameOrder {
            public static function type() : string {
                return 'one-group-after-the-other';
            }

            public function toState() : array {
                return [];
            }

            public static function fromState(SavedState $state) : static {
                return new self();
            }

            public function order(array $groups) : array {
                return array_merge(...$groups);
            }
        };
    }

    /**
     * Every game is won 2 : 1, by the lower id unless a winner is given.
     */
    private static function won(Game $game, int|string|null $winner = null) : Result {
        $entrants = array_map(
            static fn (mixed $entrant) : Entrant => $entrant instanceof Entrant ? $entrant : new Team(0, 'open'),
            $game->entrants,
        );
        $winner ??= min([PHP_INT_MAX, ...array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $entrants)]);

        return new Result(...array_map(
            static fn (Entrant $entrant) : SingleResult => new SingleResult($entrant, score: $entrant->id() === $winner ? 2 : 1),
            $entrants,
        ));
    }

    /**
     * @param list<Game> $games
     */
    private static function record(Tournament $tournament, array $games) : Tournament {
        foreach ($games as $game) {
            $tournament = $tournament->record($game->id, self::won($game));
        }

        return $tournament;
    }

    private static function playEverything(Tournament $tournament) : Tournament {
        return self::record($tournament, $tournament->playableGames());
    }

    private static function playRound(Tournament $tournament, ?string $category = null) : Tournament {
        $of = null === $category ? null : $tournament->plan->category($category);

        return self::record($tournament, $tournament->playableGames($of))->finishRound($category);
    }

    /**
     * Plays to the end, one game or one finished round at a time.
     *
     * @param list<string> $first  whose turn it is as long as they have a round, in this order
     * @param bool         $reload whether it's saved and loaded after every step
     */
    private static function playOut(Tournament $tournament, array $first, bool $reload) : Tournament {
        $ids = array_column($tournament->plan->categories, 'id');
        while (!$tournament->isOver()) {
            $category = array_find(
                [...$first, ...$ids],
                static fn (int|string $id) : bool => null !== $tournament->currentRound($id),
            );
            self::assertNotNull($category);
            $games = $tournament->playableGames($tournament->plan->category($category));
            $tournament = [] === $games ? $tournament->finishRound($category) : self::record($tournament, [$games[0]]);
            if ($reload) {
                $tournament = self::reloaded($tournament);
            }
        }

        return $tournament;
    }

    private static function reloaded(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            (array) json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
            [self::oneGroupAfterTheOther()::class],
        );
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @param array<mixed> $state
     * @param list<string> $keys
     *
     * @return array<mixed> the state with the value at the keys
     */
    private static function changed(array $state, array $keys, mixed $value) : array {
        $key = array_shift($keys);
        assert(null !== $key);
        if ([] === $keys) {
            $state[$key] = $value;
        } else {
            self::assertIsArray($state[$key]);
            $state[$key] = self::changed($state[$key], $keys, $value);
        }

        return $state;
    }

    /**
     * @return array<mixed>
     */
    private static function example() : array {
        return (array) json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/state-version-1-categories.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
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
     * @return list<int|string>
     */
    private static function order(Table $table) : array {
        return array_map(static fn ($row) : int|string => $row->entrant->id(), $table->rows);
    }

    /**
     * @param list<int|string> $expected
     *
     * @return list<int|string> those of the expected ones who are in the group, in the order of the table, listed as
     *                          expected if they're the same
     */
    private static function entrantsIn(Tournament $tournament, string $group, array $expected) : array {
        $ids = self::order($tournament->table($group));

        return count($ids) === count($expected) && [] === array_diff($expected, $ids) ? $expected : $ids;
    }

    private static function winInOrderOfIds(Tournament $tournament, string $group) : Tournament {
        foreach ($tournament->playableGames($group) as $game) {
            [$first, $second] = $game->entrants;
            self::assertInstanceOf(Entrant::class, $first);
            self::assertInstanceOf(Entrant::class, $second);
            $wins = $first->id() < $second->id() ? 1 : 0;
            $tournament = $tournament->record($game, new Result(new SingleResult($first, $wins), new SingleResult($second, 1 - $wins)));
        }

        return $tournament;
    }

    private static function plays(Game $game, int|string $entrant) : bool {
        return array_any($game->entrants, static fn (mixed $one) : bool => $one instanceof Entrant && $one->id() === $entrant);
    }

    private static function inARow(Tournament $tournament, int $entrant) : int {
        return self::consecutive($tournament->games(), $entrant);
    }

    /**
     * @param array<Game> $games
     *
     * @return int how often the entrant plays two games in a row
     */
    private static function consecutive(array $games, int|string $entrant) : int {
        $games = array_values($games);
        $count = 0;
        for ($i = 1; $i < count($games); ++$i) {
            $count += self::plays($games[$i - 1], $entrant) && self::plays($games[$i], $entrant) ? 1 : 0;
        }

        return $count;
    }

    /**
     * @param list<list<int>> $groups
     *
     * @return list<int> who is in more than one of the groups
     */
    private static function inSeveral(array $groups) : array {
        return array_keys(array_filter(array_count_values(array_merge(...$groups)), static fn (int $count) : bool => $count > 1));
    }

    /**
     * Tries every order of the games.
     *
     * @param list<Game>      $games
     * @param list<list<int>> $groups
     */
    private static function canRest(array $games, array $groups) : bool {
        $shared = self::inSeveral($groups);
        $players = array_map(
            static fn (Game $game) : int => array_sum(array_map(
                static fn (int $key, int $entrant) : int => self::plays($game, $entrant) ? 1 << $key : 0,
                array_keys($shared),
                $shared,
            )),
            $games,
        );
        $dead = [];
        $search = static function (int $placed, int $last) use (&$search, &$dead, $players) : bool {
            if ($placed === (1 << count($players)) - 1) {
                return true;
            }
            if (isset($dead["{$placed} {$last}"])) {
                return false;
            }
            foreach ($players as $i => $next) {
                if (0 === ($placed & 1 << $i) && 0 === ($last & $next) && $search($placed | 1 << $i, $next)) {
                    return true;
                }
            }
            $dead["{$placed} {$last}"] = true;

            return false;
        };

        return $search(0, 0);
    }

    /**
     * @param Closure():mixed $call
     */
    private static function assertRefused(string $message, Closure $call) : void {
        try {
            $call();
            self::fail("Expected a refusal: {$message}");
        } catch (TournamentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }
}
