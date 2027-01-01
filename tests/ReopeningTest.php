<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;

/**
 * Reopening a round that was finished too early.
 *
 * @internal
 */
#[CoversNothing]
final class ReopeningTest extends TestCase
{
    public function testDecidingGamesThatFinishingRemovedComeBack() : void {
        $tournament = self::level()->addDecidingGame('A', ['red', 'blue']);
        // With this one red and blue aren't level anymore, so the deciding game isn't needed
        $before = self::between($tournament, 'red', 'gold');
        $open = array_find($before->openGames('A'), static fn (Game $game) : bool => !$game->deciding);
        self::assertNotNull($open);
        $before = $before->cancelGame($open, 'Too late.');
        $finished = self::reload($before->finishRound());
        self::assertNotContains('A-7', self::ids($finished->games()));

        $reopened = self::reload($finished->reopenRound());

        self::assertSame($before->toState(), $reopened->toState());
        self::assertContains('A-7', self::ids($reopened->playableGames()));
        self::assertSame($finished->toState(), $reopened->finishRound()->toState());
    }

    public function testStoppingIsUndoneAndWhatWasCancelledBeforeStaysCancelled() : void {
        $before = self::two()
            ->cancelGame('A-2', 'Injury.')
            ->orderByHand('A', ['ann', 'bob', 'cid', 'dan'], 'Drawn before the day.')
        ;
        $stopped = self::reload($before->finishRound(cancelOpenGames: 'Time is up.'));
        self::assertCount(6, $stopped->cancelledGames('A'));

        $reopened = self::reload($stopped->reopenRound());

        self::assertSame($before->toState(), $reopened->toState());
        self::assertSame(['A-2'], self::ids($reopened->cancelledGames()));
        self::assertSame('Injury.', $reopened->cancelledGames()[0]->cancelReason);
        self::assertSame($reopened->plan->rounds[0], $reopened->currentRound());
        foreach ($reopened->games('F') as $game) {
            self::assertFalse($game->allEntrantsKnown());
        }
        self::assertSame($stopped->toState(), $reopened->finishRound(cancelOpenGames: 'Time is up.')->toState());
    }

    public function testOpenGroupsLoseTheirGamesAndGetTheSameOnesAgain() : void {
        $before = self::playAll(self::withOpenGroup());
        $finished = $before->finishRound();
        self::assertNotSame([], $finished->games('W'));

        $reopened = self::reload($finished->reopenRound());

        self::assertSame($before->toState(), $reopened->toState());
        self::assertSame([], $reopened->games('W'));
        self::assertSame(['W'], array_map(static fn ($open) => $open->group->id, $reopened->openGroups()));
        self::assertSame($finished->toState(), self::reload($reopened->finishRound())->toState());
    }

    public function testRefusesWhileAGameThatCameAfterHasAResult() : void {
        $finished = self::level()->addDecidingGame('A', ['red', 'blue']);
        $finished = self::between($finished, 'red', 'gold')->finishRound(cancelOpenGames: 'Time is up.');
        $final = $finished->playableGames()[0];
        $played = $finished->record($final, self::win($final, $final->entrants[0]->id()));

        try {
            $reopened = $played->reopenRound();
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertSame([$final->id], self::ids($e->playedGames));
            self::assertStringContainsString("'{$final->id}'", $e->getMessage());
            self::assertStringContainsString('removeResult()', $e->getMessage());
        }

        // Without the result it's fine
        self::assertSame(
            $finished->reopenRound()->toState(),
            $played->removeResult($final)->reopenRound()->toState(),
        );
    }

    public function testRefusesWhenNoRoundIsFinished() : void {
        $this->expectException(CannotReopenRoundException::class);
        $this->expectExceptionMessage('No round is finished yet');

        $reopened = self::two()->reopenRound();
    }

    public function testRoundsAreReopenedOneAfterAnotherBackToTheFirstAlsoWhenTheTournamentIsOver() : void {
        $a = new Group('A', ['ann', 'bob', 'cid', 'dan'], new RoundRobin());
        $b = new Group('B', [new Best(3, from: $a)], new RoundRobin());
        $c = new Group('C', [new Best(2, from: $b)], new RoundRobin());
        $before = $finished = [];
        $tournament = Tournament::start(new Plan(new Round($a), new Round($b), new Round($c)), seed: 3);
        while (!$tournament->isOver()) {
            $tournament = self::playAll($tournament);
            $before[] = $tournament;
            $tournament = $tournament->finishRound();
            $finished[] = $tournament;
        }

        for ($round = 2; $round >= 0; --$round) {
            $reopened = self::reload($tournament->reopenRound());
            self::assertSame($before[$round]->toState(), $reopened->toState());
            self::assertFalse($reopened->isOver());
            self::assertSame($finished[$round]->toState(), $reopened->finishRound()->toState());
            // To go further back, what was played in this round has to go
            $tournament = $reopened;
            foreach ($reopened->playedGames($reopened->currentRound()?->groups[0]) as $game) {
                $tournament = $tournament->removeResult($game);
            }
        }
        self::assertSame([], self::listed($tournament, 'finishedRounds'));
    }

    public function testOneCategoryAfterTheOtherTheLastRoundOfTheOneBeforeCanBeReopened() : void {
        $young = new Group('Y', ['ann', 'bob', 'cid'], new RoundRobin());
        $old = new Group('O', ['eve', 'fay', new Best(1, from: $young)], new RoundRobin());
        $before = self::playAll(
            Tournament::start(
                new Plan(new Category('young', new Round($young)), new Category('old', new Round($old))),
                seed: 6,
            )
        );
        $finished = $before->finishRound();

        // No result in the old category yet
        self::assertSame($before->toState(), self::reload($finished->reopenRound())->toState());
        self::assertSame($before->toState(), $finished->reopenRound('young')->toState());

        $this->expectException(CannotReopenRoundException::class);
        $this->expectExceptionMessage("Round 1 of category 'young' can't be reopened, games that came after it have results");

        $reopened = self::playAll($finished)->reopenRound('young');
    }

    public function testInParallelOnlyTheNamedRoundIsReopenedAndWhoTookFromItWaitsAgain() : void {
        $before = self::playAll(self::categories(), 'young');
        $before = self::playAll($before, 'old');
        $youngDone = $before->finishRound('young');
        $both = $youngDone->finishRound('old');
        self::assertNotNull($both->currentRound('old'));

        try {
            $reopened = $both->reopenRound();
            self::fail('A round was reopened.');
        } catch (AmbiguousRoundException $e) {
            self::assertStringContainsString("'young' or 'old'", $e->getMessage());
        }

        // The old category's first round stays finished, its second one waits again
        $reopened = self::reload($both->reopenRound('young'));

        self::assertNotNull($reopened->currentRound('young'));
        self::assertNull($reopened->currentRound('old'));
        self::assertCount(1, self::listed($reopened, 'finishedRounds'));
        self::assertSame(self::ids($both->playedGames('old')), self::ids($reopened->playedGames('old')));
        $again = self::reload($reopened->finishRound('young'));
        self::assertSame(self::sorted($both->games()), self::sorted($again->games()));
        self::assertSame(self::ids($both->playableGames('old')), self::ids($again->playableGames('old')));

        // Only one category has a finished round left, so it needn't be named
        self::assertNotNull($reopened->reopenRound()->currentRound('old'));
    }

    public function testInParallelTheRoundFinishedLastComesBackExactly() : void {
        $before = self::playAll(self::playAll(self::categories(), 'young'), 'old');
        $youngDone = $before->finishRound('young');
        $both = $youngDone->finishRound('old');

        self::assertSame($youngDone->toState(), self::reload($both->reopenRound('old'))->toState());
        self::assertSame($before->toState(), self::reload($both->reopenRound('old')->reopenRound('young'))->toState());
    }

    public function testInParallelAnotherRoundFinishedSinceCanStillBeReopened() : void {
        $young = new Group('Y', ['ann', 'bob', 'cid', 'dan', 'eli'], new RoundRobin());
        $old = new Group('O', ['fay', 'gus', 'hal'], new RoundRobin());
        $tournament = Tournament::start(
            new Plan(
                new Category(
                    'young',
                    new Round($young),
                    new Round(new Group('W', [Matching::all($young, Column::Wins->atLeast(2))], new RoundRobin())),
                ),
                new Category('old', new Round($old), new Round(new Group('O2', [new Best(2, from: $old)], new RoundRobin()))),
            )->withParallelCategories(),
            seed: 8,
        );
        $youngDone = self::playAll($tournament, 'young')->finishRound('young');
        // The three of the old group are level without a result, so there's a deciding game, which isn't needed later
        $added = $youngDone->addDecidingGame('O', ['fay', 'gus']);
        $played = $added;
        foreach ($added->playableGames('old') as $game) {
            if (!$game->deciding) {
                $played = $played->record($game, self::win($game, $game->entrants[(int) ($game->spots[0] > $game->spots[1])]->id()));
            }
        }
        $order = self::ids($played->games());
        self::assertStringStartsWith('W-', $order[array_search('O-4', $order, true) - 1]);
        $both = self::reload($played->finishRound('old'));
        self::assertNotContains('O-4', self::ids($both->games()));

        // The games of W are gone, also the one the deciding game came after
        $reopened = self::reload($both->reopenRound('young'));
        self::assertSame([], $reopened->games('W'));

        $again = self::reload($reopened->reopenRound('old'));
        self::assertContains('O-4', self::ids($again->games('O')));
        self::assertSame(self::sorted($both->games()), self::sorted($again->finishRound('old')->finishRound('young')->games()));
    }

    public function testRefusesWhileARoundThatCameAfterIsFinishedWithoutResults() : void {
        $tournament = self::playAll(self::playAll(self::categories(), 'young'), 'old');
        $tournament = $tournament->finishRound('young')->finishRound('old')
            ->finishRound('old', cancelOpenGames: 'Rain.')
        ;

        try {
            $reopened = $tournament->reopenRound('young');
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertSame('old', $e->reopenFirst?->id);
            self::assertStringContainsString("reopenRound('old')", $e->getMessage());
        }
    }

    public function testDoesNotLoseWhatWasDoneByHandAfterwardsUnlessToldTo() : void {
        $before = self::playAll(self::two());
        $finished = $before->finishRound();
        $changed = $finished
            ->cancelGame('F-1', 'No time.')
            ->orderByHand('F', ['ann', 'bob'], 'Coin.')
        ;

        try {
            $reopened = $changed->reopenRound();
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertSame(['F-1'], self::ids($e->cancelledGames));
            self::assertCount(1, $e->orders);
            self::assertStringContainsString("'F-1'", $e->getMessage());
            self::assertStringContainsString("'ann' and 'bob'", $e->getMessage());
            self::assertStringContainsString('dropChanges: true', $e->getMessage());
        }

        self::assertSame($before->toState(), self::reload($changed->reopenRound(dropChanges: true))->toState());
    }

    public function testNumbersOfDecidingGamesAreNeverUsedAgain() : void {
        $first = self::playAll(self::withOpenGroup());
        $finished = $first->finishRound();
        $count = count($finished->games('W'));
        $entrants = [];
        foreach ($finished->table('W')->rows as $row) {
            $entrants[] = $row->entrant->id();
        }
        $added = $finished->addDecidingGame('W', array_slice($entrants, 0, 2));
        $decider = 'W-' . ($count + 1);

        try {
            $reopened = $added->reopenRound();
            self::fail('The round was reopened.');
        } catch (CannotReopenRoundException $e) {
            self::assertSame([$decider], self::ids($e->decidingGames));
        }

        $reopened = self::reload($added->reopenRound(dropChanges: true));
        self::assertSame(
            [['group' => 'W', 'last' => $count + 1, 'taken' => [$count + 1]]],
            $reopened->toState()['gameNumbers'],
        );
        // The same results give the same games again
        self::assertSame(
            self::ids($finished->games('W')),
            self::ids(self::reload($reopened->finishRound())->games('W')),
        );

        // With others all five get into the group: no game of it gets the number of the deciding one
        $other = $reopened;
        foreach ($reopened->playedGames('A') as $game) {
            // Everyone beats the next two, so everyone has two wins
            [$first, $second] = $game->spots;
            $winner = $game->entrants[(int) (($second - $first + 5) % 5 > 2)];
            $other = $other->record($game, self::win($game, $winner->id()));
        }
        $bigger = self::reload($other->finishRound());
        $ids = self::ids($bigger->games('W'));
        self::assertGreaterThan($count + 1, count($ids));
        self::assertNotContains($decider, $ids);

        // And reopening and finishing once more changes nothing of it
        self::assertSame($other->toState(), self::reload($bigger->reopenRound())->toState());
        $highest = max([0, ...array_map(static fn (Game $game) : int => (int) substr($game->id, 2), $bigger->games('W'))]);
        $entrants = array_map(static fn ($row) => $row->entrant->id(), $bigger->table('W')->rows);
        $more = self::reload($bigger->addDecidingGame('W', array_slice($entrants, 0, 2)));
        self::assertContains('W-' . ($highest + 1), self::ids($more->games('W')));
        self::assertSame([$count + 1], self::listed($other, 'gameNumbers')[0]['taken']);
        $again = self::reload($more->reopenRound(dropChanges: true));
        self::assertSame([$count + 1, $highest + 1], self::listed($again, 'gameNumbers')[0]['taken']);
    }

    #[TestWith(['state-version-1-finished-round'])]
    #[TestWith(['state-version-1-open'])]
    #[TestWith(['state-version-1-categories'])]
    public function testRoundsOfAStateOfVersion1CanBeReopened(string $name) : void {
        $json = file_get_contents(__DIR__ . "/fixtures/{$name}.json");
        self::assertIsString($json);
        $tournament = Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        while ([] !== self::listed($tournament, 'finishedRounds')) {
            try {
                $reopened = $tournament->reopenRound();
            } catch (CannotReopenRoundException $e) {
                self::assertNotSame([], $e->playedGames);
                foreach ($e->playedGames as $game) {
                    $tournament = $tournament->removeResult($game);
                }

                continue;
            }
            $tournament = self::reload($reopened);
            foreach ($tournament->games() as $game) {
                // Nobody is in a spot that isn't filled anymore
                if (null !== $tournament->result($game)) {
                    self::assertTrue($game->allEntrantsKnown());
                }
            }
            // With the results that are there, the round is finished as it was
            $again = self::reload($tournament->finishRound());
            self::assertSame(self::sorted($again->games()), self::sorted($again->reopenRound()->finishRound()->games()));
        }
        self::assertFalse($tournament->isOver());
        self::assertSame([], array_filter($tournament->openGames(), static fn (Game $game) : bool => $game->deciding));
    }

    public function testRefusesAnUnknownCategory() : void {
        $this->expectException(UnknownCategoryException::class);

        $reopened = self::two()->reopenRound('young');
    }

    #[DataProvider('damagedRecords')]
    public function testEveryRefusedSavedRecordNamesTheWrongValue(string $key, mixed $value, string $message) : void {
        $tournament = self::level()->addDecidingGame('A', ['red', 'blue']);
        $tournament = self::between($tournament, 'red', 'gold')->finishRound(cancelOpenGames: 'Time is up.');
        $state = $tournament->toState();
        self::assertIsArray($state['finishedRounds']);
        $round = $state['finishedRounds'][0];
        self::assertIsArray($round);
        $round[$key] = $value;
        $state['finishedRounds'][0] = $round;

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage($message);

        Tournament::fromState($state);
    }

    /**
     * @return iterable<string,array{string,mixed,string}>
     */
    public static function damagedRecords() : iterable {
        $game = ['id' => 'A-7', 'group' => 'A', 'spots' => [0, 1], 'deciding' => true];

        yield 'a cancelled game that is not' => [
            'cancelled',
            ['A-1'],
            "finishedRounds.0.cancelled.0: 'A-1' has to be a different cancelled game of round 1.",
        ];

        yield 'a removed game that is there' => [
            'removed',
            [['game' => ['id' => 'A-1'] + $game, 'after' => null]],
            "finishedRounds.0.removed.0.game.id: the state already has a game 'A-1'.",
        ];

        yield 'a removed game that does not decide' => [
            'removed',
            [['game' => ['deciding' => false] + $game, 'after' => null]],
            'finishedRounds.0.removed.0.game: only a deciding game of round 1 can have been removed here.',
        ];

        yield 'a removed game after none' => [
            'removed',
            [['game' => $game, 'after' => 'A-9']],
            "finishedRounds.0.removed.0.after: the state has no game 'A-9'.",
        ];

        yield 'a removed game that no change added' => [
            'removed',
            [['game' => $game, 'after' => null], ['game' => ['id' => 'A-6'] + $game, 'after' => null]],
            "the state already has a game 'A-6'.",
        ];

        yield 'an order of a game there never was' => ['order', ['F-9'], "finishedRounds.0.order.0: the state has no game 'F-9'."];

        yield 'a game twice in the order' => ['order', ['A-1', 'A-1'], 'finishedRounds.0.order: a game is there twice.'];
    }

    public function testRefusesDamagedTakenNumbers() : void {
        $tournament = self::playAll(self::withOpenGroup())->finishRound();
        $entrants = array_map(static fn ($row) => $row->entrant->id(), $tournament->table('W')->rows);
        $state = $tournament->addDecidingGame('W', array_slice($entrants, 0, 2))->reopenRound(dropChanges: true)->toState();
        self::assertIsArray($state['gameNumbers']);
        $number = $state['gameNumbers'][0];
        self::assertIsArray($number);

        foreach ([
            [['taken' => []], 'gameNumbers.0.taken: the numbers have to end with the last one'],
            [['taken' => [2, 1]], 'gameNumbers.0.taken.1: numbers from 1 to'],
            [['taken' => [1]], 'gameNumbers.0.taken: the numbers have to end with the last one'],
        ] as [$change, $message]) {
            $damaged = $state;
            $damaged['gameNumbers'] = [$change + $number];

            try {
                Tournament::fromState($damaged);
                self::fail('The state was loaded.');
            } catch (InvalidStateException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * Whatever happened, finishing a round and reopening it leaves the tournament as it was, and finishing it again
     * gives the same as the first time. Saved and loaded in between.
     *
     * @param Closure():Tournament $start
     */
    #[DataProvider('randomDays')]
    public function testFinishingAndReopeningChangesNothing(int $seed, Closure $start) : void {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $tournament = $start();

        for ($step = 0; $step < 200 && !$tournament->isOver(); ++$step) {
            $chance = $random->getInt(1, 100);
            if ($chance <= 15) {
                $tournament = self::back($tournament, $random);

                continue;
            }
            if ($chance > 70) {
                $tournament = self::finishAndReopen($tournament, $random, $chance);

                continue;
            }
            $tournament = self::reload(self::change($tournament, $random));
        }
        self::assertSame(self::ids($tournament->games()), array_values(array_unique(self::ids($tournament->games()))));
    }

    /**
     * @return iterable<string,array{int,Closure():Tournament}>
     */
    public static function randomDays() : iterable {
        $plans = [
            'open groups'              => static function () : Plan {
                $a = new Group('A', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
                $b = new Group('B', ['f', 'g', 'h', 'i'], new RoundRobin());
                $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
                $l = new Group('L', [new Rest($a)], new RoundRobin());
                $c = new Group('C', [new Best(3, from: $b)], new RoundRobin());
                $x = new Group('X', [Matching::all($w, Column::Wins->atLeast(1))], new RoundRobin());
                $f = new Group('F', [new Best(2, from: $c), 'z'], new RoundRobin());

                return new Plan(new Round($a, $b), new Round($w, $l, $c), new Round($x, $f));
            },
            'categories'               => static fn () : Plan => self::randomCategories(),
            'categories in parallel'   => static fn () : Plan => self::randomCategories()->withParallelCategories(),
        ];
        foreach ($plans as $name => $plan) {
            for ($seed = 1; $seed <= 25; ++$seed) {
                yield "{$name}, seed {$seed}" => [$seed, static fn () : Tournament => Tournament::start($plan(), seed: $seed)];
            }
        }
    }

    private static function randomCategories() : Plan {
        $y = new Group('Y', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
        $yw = new Group('Yw', [Matching::all($y, Column::Wins->atLeast(2))], new RoundRobin());
        $yr = new Group('Yr', [new Rest($y)], new RoundRobin());
        $yf = new Group('Yf', [new Best(1, from: $yr), 'q'], new RoundRobin());
        $o = new Group('O', ['k', 'l', 'm', 'n'], new RoundRobin());
        $p = new Group('P', [new Best(2, from: $o), 'r'], new RoundRobin());
        $s = new Group('S', [Matching::all($yw, Column::Wins->atLeast(1)), 's'], new RoundRobin());

        return new Plan(
            new Category('young', new Round($y), new Round($yw, $yr), new Round($yf)),
            new Category('old', new Round($o), new Round($p), new Round($s)),
        );
    }

    /**
     * Something the organiser does within the current rounds: a result, a cancelled game or one brought back, a
     * deciding game added or removed, or an order by hand.
     */
    private static function change(Tournament $tournament, Randomizer $random) : Tournament {
        $playable = $tournament->playableGames();
        $chance = $random->getInt(1, 100);
        foreach ($tournament->plan->groups as $group) {
            $current = array_any($playable, static fn (Game $game) : bool => $game->group === $group->id);
            $tie = $current ? ($tournament->table($group)->ties()[0] ?? null) : null;
            if (null === $tie || $random->getInt(1, 10) > 3) {
                continue;
            }
            $level = array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $tie);

            return $chance <= 50
                ? $tournament->addDecidingGame($group, array_slice($level, 0, 2))
                : $tournament->orderByHand($group, $random->shuffleArray($level), 'Lot.');
        }
        if ([] === $playable) {
            return $tournament;
        }
        $game = $playable[$random->getInt(0, count($playable) - 1)];
        if ($game->deciding && $chance <= 15) {
            return $tournament->removeDecidingGame($game);
        }
        if ($chance <= 25) {
            return $tournament->cancelGame($game, "Step {$chance}.");
        }
        $cancelled = array_values(array_filter(
            $tournament->cancelledGames(),
            static fn (Game $other) : bool => self::isCurrent($tournament, $other),
        ));
        if ([] !== $cancelled && $chance <= 32) {
            return $tournament->restoreGame($cancelled[$random->getInt(0, count($cancelled) - 1)]);
        }

        return $tournament->record($game, self::win($game, $game->entrants[$random->getInt(0, count($game->entrants) - 1)]->id()));
    }

    private static function finishAndReopen(Tournament $tournament, Randomizer $random, int $chance) : Tournament {
        $current = array_values(array_filter(
            $tournament->plan->categories,
            static fn (Category $category) : bool => null !== $tournament->currentRound($category),
        ));
        $category = [] === $current ? null : $current[$random->getInt(0, count($current) - 1)]->id;
        $reason = $chance > 78 ? 'Time is up.' : null;
        $before = self::reload($tournament);

        try {
            $finished = self::reload($before->finishRound($category, cancelOpenGames: $reason));
        } catch (CannotFinishRoundException $e) {
            $needed = $e->openGames[0] ?? null;
            if (null !== $needed) {
                return $before->record($needed, self::win($needed, $needed->entrants[0]->id()));
            }
            if (null === $e->tie) {
                // The open group doesn't fit: nothing to do but to go on
                return self::change($before, $random);
            }
            $ids = array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $e->tie->entrants);

            return $before->orderByHand($e->tie->group ?? $category, $random->shuffleArray($ids), 'Lot.');
        }

        $reopened = self::reload($finished->reopenRound($category));

        self::assertSame($before->toState(), $reopened->toState());
        self::assertSame($finished->toState(), self::reload($reopened->finishRound($category, cancelOpenGames: $reason))->toState());

        return $finished;
    }

    /**
     * Goes back by some round, also one that other categories finished a round after.
     */
    private static function back(Tournament $tournament, Randomizer $random) : Tournament {
        $categories = $tournament->plan->categories;
        $category = [] === $categories ? null : $categories[$random->getInt(0, count($categories) - 1)]->id;

        try {
            $reopened = self::reload($tournament->reopenRound($category, dropChanges: true));
        } catch (CannotReopenRoundException $e) {
            // Without the results that are in the way, the next time works
            foreach ($e->playedGames as $game) {
                if (self::isCurrent($tournament, $game)) {
                    $tournament = $tournament->removeResult($game);
                }
            }

            return self::reload($tournament);
        }
        $before = self::ids($tournament->games());
        // Nothing with a result is gone or has somebody else in it
        foreach ($tournament->playedGames() as $game) {
            self::assertEquals($tournament->result($game), $reopened->result($game->id));
        }
        self::assertSame([], array_diff(self::ids($reopened->playedGames()), $before));

        return $reopened;
    }

    private static function isCurrent(Tournament $tournament, Game $game) : bool {
        $categories = [] === $tournament->plan->categories ? [null] : $tournament->plan->categories;

        return array_any(
            $categories,
            static fn (?Category $category) : bool => array_any(
                $tournament->currentRound($category)->groups ?? [],
                static fn (Group $group) : bool => $group->id === $game->group,
            ),
        );
    }

    /**
     * One group of four that plays everything, then the best of it against gray. Red and blue are level at the top,
     * two of the games are open.
     */
    private static function level() : Tournament {
        $a = new Group('A', ['red', 'blue', 'green', 'gold'], new RoundRobin());
        $f = new Group('F', [new Best(1, from: $a), 'gray'], new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($a), new Round($f)), seed: 5);
        $tournament = self::between($tournament, 'red', 'green');
        $tournament = self::between($tournament, 'blue', 'green');
        $tournament = self::between($tournament, 'green', 'gold');

        return self::between($tournament, 'red', 'blue', draw: true);
    }

    private static function two() : Tournament {
        $a = new Group('A', ['ann', 'bob', 'cid', 'dan'], new RoundRobin());
        $f = new Group('F', [new Best(2, from: $a)], new RoundRobin());

        return Tournament::start(new Plan(new Round($a), new Round($f)), seed: 1);
    }

    /**
     * Everyone with a win or more gets into W: with the better seed winning, those are three of five.
     */
    private static function withOpenGroup() : Tournament {
        $a = new Group('A', ['a', 'b', 'c', 'd', 'e'], new RoundRobin());
        $w = new Group('W', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());

        return Tournament::start(new Plan(new Round($a), new Round($w)), seed: 2);
    }

    /**
     * Two categories side by side, the second round of the old one takes the best of the young one.
     */
    private static function categories() : Tournament {
        $young = new Group('Y', ['ann', 'bob', 'cid'], new RoundRobin());
        $old = new Group('O', ['eve', 'fay', 'gus'], new RoundRobin());

        return Tournament::start(
            new Plan(
                new Category('young', new Round($young), new Round(new Group('Y2', [new Best(2, from: $young)], new RoundRobin()))),
                new Category(
                    'old',
                    new Round($old),
                    new Round(new Group('O2', [new Best(2, from: $old), new Best(1, from: $young)], new RoundRobin())),
                ),
            )->withParallelCategories(),
            seed: 4,
        );
    }

    /**
     * Records all open games of the current round, of the category if one is named: the better seed wins.
     */
    private static function playAll(Tournament $tournament, ?string $category = null) : Tournament {
        foreach ($tournament->playableGames($category) as $game) {
            $tournament = $tournament->record($game, self::win($game, $game->entrants[(int) ($game->spots[0] > $game->spots[1])]->id()));
        }

        return $tournament;
    }

    private static function between(Tournament $tournament, string $first, string $second, bool $draw = false) : Tournament {
        $game = array_find(
            $tournament->playableGames(),
            static fn (Game $game) : bool => !$game->deciding && [] === array_diff([$first, $second], array_map(
                static fn (Entrant $entrant) : int|string => $entrant->id(),
                $game->entrants,
            )),
        );
        self::assertNotNull($game);

        return $tournament->record(
            $game,
            new Result(new SingleResult($first, score: 1), new SingleResult($second, score: $draw ? 1 : 0)),
        );
    }

    private static function win(Game $game, int|string $winner) : Result {
        $results = [];
        foreach ($game->entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $results[] = new SingleResult($entrant, score: $entrant->id() === $winner ? 1 : 0);
        }

        return new Result(...$results);
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(
            json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @return list<array<mixed>> the list of the saved state at the key
     */
    private static function listed(Tournament $tournament, string $key) : array {
        $list = $tournament->toState()[$key];
        self::assertIsList($list);
        self::assertContainsOnlyArray($list);

        return $list;
    }

    /**
     * @param array<Game<Entrant|OpenSpot>> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_values(array_map(static fn (Game $game) : string => $game->id, $games));
    }

    /**
     * @param array<Game<Entrant|OpenSpot>> $games
     *
     * @return list<string>
     */
    private static function sorted(array $games) : array {
        $ids = self::ids($games);
        sort($ids);

        return $ids;
    }
}
