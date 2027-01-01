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
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\JoinablePairing;
use TournamentGenerator\Pairing\Pairing;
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
 * An entrant who joins a group of a round that has already started, and removing them again.
 *
 * @internal
 */
#[CoversNothing]
final class LateEntrantTest extends TestCase
{
    /**
     * Everyone against everyone, from every size up to 12, after a random number of played games, one newcomer after
     * the other: the games there are stay, and the new ones are those of the larger group that have the newcomer.
     */
    #[TestWith([1, 2])]
    #[TestWith([2, 2])]
    #[TestWith([1, 3])]
    #[TestWith([2, 3])]
    public function testALateEntrantPlaysAgainstEverybodyAsOftenAsTheOthers(int $passes, int $perGame) : void {
        // Games of three grow fast, so fewer and smaller groups there
        for ($count = $perGame; $count <= (2 === $perGame ? 8 : 6); ++$count) {
            $random = new Randomizer(new Xoshiro256StarStar($count * 10 + $passes + $perGame));
            $tournament = self::group(new RoundRobin($passes, $perGame), $count, $count);
            $entrants = range(1, $count);

            foreach (2 === $perGame ? [101, 102, 103] : [101, 102] as $newcomer) {
                $tournament = self::playSome($tournament, $random);
                $joined = self::reload($tournament->addLateEntrant('A', $newcomer));
                self::assertNothingLost($tournament, $joined);

                $expected = [];
                foreach (self::choices($entrants, $perGame - 1) as $others) {
                    for ($pass = 0; $pass < $passes; ++$pass) {
                        $expected[] = self::set([...$others, $newcomer]);
                    }
                }
                $new = array_map(self::set(...), array_map(self::entrants(...), self::newGames($tournament, $joined)));
                sort($expected);
                sort($new);
                self::assertSame($expected, $new, "{$count} entrants and {$newcomer}");
                self::assertSame([], $joined->playingFewer('A'));
                self::assertSame([], $joined->playingMore('A'));

                $tournament = $joined;
                $entrants[] = $newcomer;
                // The weakest seed: without any difference in results, it's ranked after the others
                if (1 === $passes && [] === $tournament->playedGames()) {
                    self::assertSame($newcomer, $tournament->table('A')->rows[count($entrants) - 1]->entrant->id());
                }
            }

            $tournament = self::playAll($tournament);
            self::assertTrue($tournament->finishRound()->isOver());
        }
    }

    public function testTheNewcomerIsTheWeakestSeed() : void {
        $joined = self::group(new RoundRobin(), 4)->addLateEntrant('A', 'new');

        self::assertSame([1, 2, 3, 4, 'new'], self::names(array_map(static fn ($row) => $row->entrant, $joined->table('A')->rows)));
    }

    public function testNewGamesAreSpreadSoThatNobodyPlaysTwiceInARow() : void {
        for ($count = 7; $count <= 12; ++$count) {
            foreach ([0, 1, 2] as $part) {
                $tournament = self::group(new RoundRobin(), $count, $count);
                foreach (array_slice($tournament->games(), 0, $part * intdiv(count($tournament->games()), 4)) as $game) {
                    $tournament = self::record($tournament, $game->id);
                }
                $joined = self::reload($tournament->addLateEntrant('A', 'new'));

                self::assertSame(0, self::inARow($joined, 2), "{$count} entrants, after {$part} quarters");
                // The played games are still the first ones
                self::assertSame(
                    self::ids($tournament->playedGames()),
                    self::ids(array_slice($joined->games(), 0, count($tournament->playedGames()))),
                );
            }
        }
    }

    public function testNobodyPlaysThreeInARowWhereThatCanBeAvoided() : void {
        for ($count = 5; $count <= 12; ++$count) {
            $joined = self::group(new RoundRobin(), $count, $count)->addLateEntrant('A', 'new');
            self::assertSame(0, self::inARow($joined, 3), "{$count} entrants");
            self::assertSame(0, self::inARow($joined->addLateEntrant('A', 'newer'), 3), "{$count} entrants, the second one");
        }
    }

    public function testCancelledGamesKeepTheirPlaceAndMovedOnesTheirOrder() : void {
        $tournament = self::group(new RoundRobin(), 5);
        $tournament = self::record($tournament, $tournament->games()[0]->id);
        $cancelled = $tournament->games()[3]->id;
        $moved = $tournament->games()[9]->id;
        $tournament = $tournament
            ->cancelGame($cancelled, 'A broken net.')
            ->addGame('A', [1, 2])
            ->moveGame($moved, $tournament->games()[1]->id)
        ;
        $joined = self::reload($tournament->addLateEntrant('A', 'new'));

        self::assertNothingLost($tournament, $joined);
        self::assertSame(
            array_search($cancelled, self::ids($tournament->games()), true),
            array_search($cancelled, self::ids($joined->games()), true),
        );
        self::assertSame('A broken net.', $joined->cancelledGames()[0]->cancelReason);
        // The new games have numbers after the added one
        self::assertSame(['A-12', 'A-13', 'A-14', 'A-15', 'A-16'], self::sorted(self::ids(self::newGames($tournament, $joined))));
        // A game that was cancelled is made up for by nobody: the newcomer plays everybody once
        self::assertSame(
            self::names($tournament->playingFewer('A')),
            array_values(array_diff(self::names($joined->playingFewer('A')), ['new'])),
        );
    }

    public function testWithGamesPerEntrantTheNewcomerGetsThatManyAndSomeOthersOneMore() : void {
        $tournament = self::group(new GamesPerEntrant(3), 6);
        $joined = self::reload($tournament->addLateEntrant('A', 'x'));

        self::assertNothingLost($tournament, $joined);
        self::assertSame(3, self::gamesOf($joined, 'x'));
        self::assertCount(3, self::opponents($joined, 'x'));
        self::assertCount(3, array_unique(self::opponents($joined, 'x')));
        self::assertSame([], $joined->playingFewer('A'));
        self::assertSame(self::sorted(self::opponents($joined, 'x')), self::sorted(self::names($joined->playingMore('A'))));

        // The next one is played against those who have only three
        $again = self::reload($joined->addLateEntrant('A', 'y'));
        self::assertSame(3, self::gamesOf($again, 'y'));
        self::assertSame([], $again->playingFewer('A'));
        self::assertNotContains('x', self::opponents($again, 'y'), 'x has 3 games too, but so have enough others');
        self::assertSame(
            self::sorted([1, 2, 3, 4, 5, 6]),
            self::sorted([...self::opponents($joined, 'x'), ...self::opponents($again, 'y')]),
        );
        self::assertCount(6, $again->playingMore('A'));
    }

    public function testWhoPlaysOneFewerPlaysTheNewcomerFirst() : void {
        $tournament = self::group(new GamesPerEntrant(3), 5);
        $fewer = self::names($tournament->playingFewer('A'));
        self::assertCount(1, $fewer);
        $joined = self::reload($tournament->addLateEntrant('A', 'x'));

        self::assertContains($fewer[0], self::opponents($joined, 'x'));
        self::assertSame([], $joined->playingFewer('A'));
        self::assertCount(2, $joined->playingMore('A'));
        self::assertNotContains($fewer[0], self::names($joined->playingMore('A')));
    }

    public function testNoPairMeetsTwiceWhileThereAreOthers() : void {
        $tournament = self::group(new GamesPerEntrant(5), 6);
        $joined = $tournament->addLateEntrant('A', 'x');
        self::assertCount(5, array_unique(self::opponents($joined, 'x')));

        // Four others, five games: one of them is met twice, the others once
        $joined = self::group(new GamesPerEntrant(5), 4)->addLateEntrant('A', 'x');
        $met = array_count_values(self::opponents($joined, 'x'));
        sort($met);
        self::assertSame([1, 1, 1, 2], $met);
    }

    /**
     * From 2 to 12 entrants, games of 2 and 3: the newcomer gets its games, nobody loses one, and nobody has two more
     * than another.
     */
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function testGamesPerEntrantStaysFair(int $games) : void {
        foreach ([2, 3] as $perGame) {
            // Games of three grow fast, so fewer and smaller groups there
            for ($count = $perGame; $count <= (2 === $perGame ? 8 : 6); ++$count) {
                if (1 === $games && 0 !== $count % $perGame) {
                    continue;
                }
                $random = new Randomizer(new Xoshiro256StarStar($count + 100 * $games + $perGame));
                $tournament = self::group(new GamesPerEntrant($games, $perGame), $count, $count);
                $entrants = range(1, $count);
                foreach (['x', 'y', 'z'] as $newcomer) {
                    $tournament = self::playSome($tournament, $random);
                    $joined = self::reload($tournament->addLateEntrant('A', $newcomer));
                    self::assertNothingLost($tournament, $joined);
                    // Those with the fewest games are the opponents
                    $opponents = array_values(array_unique(self::opponents($joined, $newcomer)));
                    $had = static fn (int|string $entrant) : int => self::gamesOf($tournament, $entrant);
                    $others = array_diff($entrants, $opponents);
                    if ([] !== $others) {
                        self::assertLessThanOrEqual(min(array_map($had, $others)), max([0, ...array_map($had, $opponents)]));
                    }
                    $entrants[] = $newcomer;

                    self::assertCount($games, self::newGames($tournament, $joined));
                    self::assertSame($games, self::gamesOf($joined, $newcomer));
                    self::assertSame(
                        array_values(array_filter($entrants, static fn ($one) : bool => self::gamesOf($joined, $one) < $games)),
                        self::names($joined->playingFewer('A')),
                    );
                    self::assertSame(
                        array_values(array_filter($entrants, static fn ($one) : bool => self::gamesOf($joined, $one) > $games)),
                        self::names($joined->playingMore('A')),
                    );
                    $tournament = $joined;
                }
                self::assertTrue(self::playAll($tournament)->finishRound()->isOver());
            }
        }
    }

    public function testAStrictGroupTakesSomebodyOnlyIfItWorksOutExactly() : void {
        $tournament = self::group(new GamesPerEntrant(2, strict: true), 4);

        $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', 'x'));
        self::assertSame(LineupRefusal::Pairing, $refused->refusal);
        self::assertSame('A', $refused->group);
        self::assertSame(['x'], $refused->entrants);
        self::assertNull($refused->otherGroup);
        self::assertStringContainsString("Group 'A' can't be joined.", $refused->getMessage());
        self::assertStringContainsString('strict', $refused->getMessage());

        // With a game less for two of them, the newcomer takes their places
        $joined = self::reload($tournament->cancelGame($tournament->games()[0], 'No time.')->addLateEntrant('A', 'x'));
        self::assertSame(self::sorted(self::entrants($tournament->games()[0])), self::sorted(self::opponents($joined, 'x')));
        self::assertSame([], $joined->playingFewer('A'));
        self::assertSame([], $joined->playingMore('A'));
    }

    public function testAPairingOfTheApplicationHasToSayThatItCanBeJoined() : void {
        $tournament = self::start(new Plan(new Round(new Group('A', [1, 2, 3], new FixedPairing([[0, 1], [1, 2]])))));

        $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', 4));
        self::assertSame(LineupRefusal::NotJoinable, $refused->refusal);
        self::assertStringContainsString(JoinablePairing::class, $refused->getMessage());
        self::assertStringContainsString(FixedPairing::class, $refused->getMessage());
    }

    public function testAPairingOfTheApplicationSaysWhichGamesAreNew() : void {
        $tournament = self::start(new Plan(new Round(new Group('A', [1, 2, 3], new ChainPairing()))));
        $joined = $tournament->addLateEntrant('A', 4);

        self::assertNothingLost($tournament, $joined);
        self::assertSame([[3, 4]], array_map(self::entrants(...), self::newGames($tournament, $joined)));
        $loaded = Tournament::fromState(self::throughJson($joined->toState()), rules: [ChainPairing::class]);
        self::assertSame($joined->toState(), $loaded->toState());
    }

    public function testEveryNewGameOfAnOwnPairingHasTheNewcomer() : void {
        $tournament = self::start(new Plan(new Round(new Group('A', [1, 2, 3], new ChainPairing(forgetful: true)))));

        $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', 4));
        self::assertSame(LineupRefusal::Pairing, $refused->refusal);
        self::assertStringContainsString('that of the one who joins', $refused->getMessage());
    }

    public function testWhoPlaysInTheRoundAlreadyIsRefused() : void {
        $tournament = self::start(new Plan(new Round(
            new Group('A', [1, 2, 3], new RoundRobin()),
            new Group('B', [4, 5], new RoundRobin()),
        )));

        $same = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', 2));
        self::assertSame(LineupRefusal::AlreadyInRound, $same->refusal);
        self::assertSame('A', $same->otherGroup);
        self::assertStringContainsString("Group 'A' already has the entrant 2.", $same->getMessage());

        // 5 and "5" are the same entrant
        $other = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', '5'));
        self::assertSame(LineupRefusal::AlreadyInRound, $other->refusal);
        self::assertSame('B', $other->otherGroup);
        self::assertSame([5], $other->entrants);
        self::assertStringContainsString('group \'B\'', $other->getMessage());

        $joined = $tournament->addLateEntrant('B', 6);
        self::assertSame(LineupRefusal::AlreadyInRound, self::refused($joined, static fn (Tournament $t) => $t->addLateEntrant('A', 6))->refusal);
    }

    public function testOnlyGroupsOfCurrentRoundsCanBeJoined() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [new Best(2, $a)], new RoundRobin());
        $tournament = self::start(new Plan(new Category('all', new Round($a), new Round($final))));

        $later = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('F', 4));
        self::assertSame(LineupRefusal::RoundNotStarted, $later->refusal);
        self::assertStringContainsString('only join or leave groups of rounds that are being played', $later->getMessage());

        $finished = self::playAll($tournament)->finishRound();
        $over = self::refused($finished, static fn (Tournament $t) => $t->addLateEntrant('A', 4));
        self::assertSame(LineupRefusal::RoundFinished, $over->refusal);

        $this->expectException(UnknownGroupException::class);
        $tournament->addLateEntrant('all', 4)->toState();
    }

    public function testWhoDidNotMoveOnCanJoinALaterRoundAndIsCountedOnce() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $final = new Group('F', [new Best(2, $a)], new RoundRobin());
        $others = new Group('C', ['dan', 'eve'], new RoundRobin());
        $tournament = self::playAll(self::start(new Plan(new Round($a), new Round($final, $others))))->finishRound();
        $lucky = array_values(array_diff(['ann', 'bob', 'cid'], self::names(array_map(static fn ($row) => $row->entrant, $tournament->table('F')->rows))));

        $joined = self::reload($tournament->addLateEntrant('C', $lucky[0]));
        self::assertSame(
            [$lucky[0]],
            array_values(array_intersect(['ann', 'bob', 'cid'], self::names(array_map(static fn ($row) => $row->entrant, $joined->table('C')->rows)))),
        );
        $over = self::reload(self::playAll($joined)->finishRound());
        $rows = array_values(array_filter($over->tableOver()->rows, static fn ($row) : bool => $row->entrant->id() === $lucky[0]));
        self::assertCount(1, $rows);
        self::assertSame(2 + 2, $rows[0]->games);
        self::assertCount(5, $over->tableOver()->rows);

        // Reopening the round before drops the join, and it can be done again with other ids
        try {
            $joined->reopenRound()->toState();
            self::fail('Joining a later round is a change by hand.');
        } catch (CannotReopenRoundException $e) {
            self::assertCount(1, $e->lateEntrants);
            self::assertSame('C', $e->lateEntrants[0]->group);
            self::assertSame($lucky[0], $e->lateEntrants[0]->entrant->id());
            self::assertStringContainsString('removeLateEntrant()', $e->getMessage());
        }
        $reopened = self::reload($joined->reopenRound(dropChanges: true));
        self::assertSame(['C-1'], self::ids($reopened->games('C')));
        $again = $reopened->finishRound()->addLateEntrant('C', $lucky[0]);
        self::assertSame(['C-1', 'C-4', 'C-5'], self::sorted(self::ids($again->games('C'))));
    }

    public function testWhoHasAPlaceFurtherOnThatTheGroupLeadsToIsRefused() : void {
        $a = new Group('A', ['ann', 'bob', 'cid'], new RoundRobin());
        $b = new Group('B', ['dan', 'eve'], new RoundRobin());
        $final = new Group('F', ['cid', new Best(1, $b)], new RoundRobin());
        $tournament = self::playAll(self::start(new Plan(new Round($a), new Round($b), new Round($final))))->finishRound();

        $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('B', 'cid'));
        self::assertSame(LineupRefusal::InLaterRound, $refused->refusal);
        self::assertSame('F', $refused->otherGroup);
        self::assertSame('B', $refused->group);
        self::assertStringContainsString('in group \'F\' in round 3', $refused->getMessage());
    }

    public function testARestOfTheNextRoundTakesOneMore() : void {
        $tournament = self::start(self::restPlan(new RoundRobin()));
        $joined = self::reload($tournament->addLateEntrant('A', 'x'));

        self::assertSame(self::ids($tournament->games('W')), self::ids($joined->games('W')));
        // The five of the rest play each other once, the six games of four stay as they were
        self::assertCount(10, $joined->games('L'));
        self::assertSame(
            array_map(self::spots(...), $tournament->games('L')),
            array_map(
                self::spots(...),
                array_values(array_filter($joined->games('L'), static fn (Game $game) : bool => (int) substr($game->id, 2) <= 6)),
            ),
        );
        self::assertInstanceOf(OpenSpot::class, $joined->games('L')[0]->entrants[0]);
        self::assertSame(0, self::inARow($joined, 3));

        $second = $joined->addLateEntrant('B', 'y');
        self::assertCount(15, $second->games('L'));

        $next = self::reload(self::playAll($second)->finishRound());
        self::assertCount(15, $next->playableGames('L'));
        self::assertCount(6, $next->table('L')->rows);
        self::assertTrue(self::playAll($next)->finishRound()->isOver());
    }

    public function testRemovingTheNewcomerTakesThePlaceOfTheRestBack() : void {
        $tournament = self::start(self::restPlan(new RoundRobin()));
        $removed = self::reload($tournament->addLateEntrant('A', 'x')->removeLateEntrant('A', 'x'));

        self::assertEquals($tournament->games(), $removed->games());
        self::assertSame(LineupRefusal::NotLateEntrant, self::refused($removed, static fn (Tournament $t) => $t->removeLateEntrant('A', 'x'))->refusal);
    }

    public function testEveryGroupThatFollowsTakesOneMore() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $b = new Group('B', [new Rest($a)], new RoundRobin());
        $c = new Group('C', [new Rest($b), 'fixed'], new RoundRobin());
        $tournament = self::start(new Plan(new Round($a), new Round($b), new Round($c)));
        $joined = self::reload($tournament->addLateEntrant('A', 4));

        self::assertCount(6, $joined->games('B'));
        // The fixed entrant is behind the rest, its games are still between the same
        self::assertCount(10, $joined->games('C'));
        foreach ($tournament->games('C') as $game) {
            $now = array_find($joined->games('C'), static fn (Game $other) : bool => $other->id === $game->id);
            self::assertNotNull($now);
            self::assertSame(
                array_map(static fn (int $spot) : int => 3 === $spot ? 4 : $spot, $game->spots),
                $now->spots,
            );
        }
        $over = self::playAll(self::playAll(self::playAll($joined)->finishRound())->finishRound())->finishRound();
        self::assertTrue(self::reload($over)->isOver());
    }

    public function testALaterGroupWhosePairingDoesNotFitOneMoreRefusesTheJoin() : void {
        foreach ([new GamesPerEntrant(3, strict: true), new GamesPerEntrant(1)] as $pairing) {
            $tournament = self::start(self::restPlan($pairing));

            $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', 'x'));
            self::assertSame(LineupRefusal::Pairing, $refused->refusal);
            self::assertSame('L', $refused->otherGroup);
            self::assertSame('A', $refused->group);
            self::assertStringContainsString("group 'L' in round 2 would have one more entrant", $refused->getMessage());
        }
    }

    public function testRulesByRankMoveAsManyAsBefore() : void {
        $tournament = self::start(self::restPlan(new RoundRobin()))->addLateEntrant('A', 'x');
        $next = self::playAll($tournament)->finishRound();

        self::assertCount(4, $next->table('W')->rows);
        self::assertCount(5, $next->table('L')->rows);
    }

    public function testAnOpenGroupOfACurrentRoundIsJoinedLikeAnother() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $open = new Group('O', [Matching::all($a, Column::Wins->atLeast(2))], new RoundRobin());
        $tournament = self::playAll(self::start(new Plan(new Round($a), new Round($open))))->finishRound();
        // Only one met the condition, so there's no game
        self::assertSame([], $tournament->games('O'));

        $joined = self::reload($tournament->addLateEntrant('O', 'x'));
        self::assertSame(['O-1'], self::ids($joined->games('O')));
        self::assertSame(['O-1'], self::ids($joined->playableGames('O')));

        // Removing the newcomer takes the game, whose number isn't used again
        $removed = self::reload($joined->removeLateEntrant('O', 'x'));
        self::assertSame([], $removed->games('O'));
        self::assertSame(['O-2'], self::ids($removed->addLateEntrant('O', 'x')->games('O')));

        // Reopening drops the newcomer with the games of the group, and no game gets the number again
        $reopened = self::reload($joined->reopenRound(dropChanges: true));
        self::assertSame([], $reopened->games('O'));
        self::assertSame(['O-2'], self::ids($reopened->finishRound()->addLateEntrant('O', 'x')->games('O')));
    }

    public function testRemovingTheNewcomerPutsTheGamesBack() : void {
        $tournament = self::group(new RoundRobin(), 4);
        $tournament = self::record($tournament, $tournament->games()[0]->id);
        $joined = $tournament->addLateEntrant('A', 'x');
        $game = self::newGames($tournament, $joined)[0];
        $other = self::newGames($tournament, $joined)[1];
        $changed = $joined->cancelGame($game, 'Late.')->moveGame($other);
        $removed = self::reload($changed->removeLateEntrant('A', 'x'));

        self::assertEquals($tournament->games(), $removed->games());
        self::assertSame([], self::listed($removed, 'changes'));
        self::assertEquals($tournament->result($tournament->games()[0]), $removed->result($removed->games()[0]->id));
        // Ids of the newcomer's games are never used again
        self::assertSame(['A-11', 'A-12', 'A-13', 'A-14'], self::sorted(self::ids(self::newGames($tournament, $removed->addLateEntrant('A', 'x')))));
    }

    public function testOnlyTheLastOneWithoutResultsAndChangesCanBeRemoved() : void {
        $tournament = self::group(new RoundRobin(), 3)->addLateEntrant('A', 'x')->addLateEntrant('A', 'y');

        $first = self::refused($tournament, static fn (Tournament $t) => $t->removeLateEntrant('A', 'x'));
        self::assertSame(LineupRefusal::JoinedSince, $first->refusal);
        self::assertSame(['y'], $first->entrants);
        self::assertSame(LineupRefusal::NotLateEntrant, self::refused($tournament, static fn (Tournament $t) => $t->removeLateEntrant('A', 1))->refusal);

        $added = $tournament->addGame('A', ['y', 1]);
        $byHand = self::refused($added, static fn (Tournament $t) => $t->removeLateEntrant('A', 'y'));
        self::assertSame(LineupRefusal::ChangedByHand, $byHand->refusal);
        self::assertCount(1, $byHand->games);
        $withoutGame = $added->removeGame($byHand->games[0]);
        self::assertCount(6, $withoutGame->removeLateEntrant('A', 'y')->games());

        $game = array_find($tournament->games(), static fn (Game $game) : bool => in_array('y', self::entrants($game), true));
        self::assertNotNull($game);
        $played = self::refused(self::record($tournament, $game->id), static fn (Tournament $t) => $t->removeLateEntrant('A', 'y'));
        self::assertSame(LineupRefusal::HasResult, $played->refusal);
        self::assertSame([$game->id], self::ids($played->games));

        $finished = self::playAll($tournament)->finishRound();
        self::assertSame(LineupRefusal::RoundFinished, self::refused($finished, static fn (Tournament $t) => $t->removeLateEntrant('A', 'y'))->refusal);
    }

    public function testRemovingTheNewcomerDropsOrdersByHandOfIt() : void {
        $tournament = self::group(new RoundRobin(), 2)->addLateEntrant('A', 'x');
        $ordered = $tournament->orderByHand('A', ['x', 2, 1], 'A coin.');

        $removed = self::reload($ordered->removeLateEntrant('A', 'x'));
        self::assertSame([], self::listed($removed, 'changes'));
    }

    public function testJoiningBeforeAFinishedRoundIsReopenedStays() : void {
        $tournament = self::start(self::restPlan(new RoundRobin()))->addLateEntrant('A', 'x');
        $finished = self::playAll($tournament)->finishRound();
        $reopened = self::reload($finished->reopenRound());

        self::assertSame(self::playAll($tournament)->toState(), $reopened->toState());
        self::assertSame($finished->toState(), $reopened->finishRound()->toState());
    }

    public function testReopeningDropsWhoJoinedALaterRoundWithTheGamesOfTheRest() : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $b = new Group('B', [new Best(2, $a)], new RoundRobin());
        $c = new Group('C', [new Rest($b)], new RoundRobin());
        $d = new Group('D', [4, 5], new RoundRobin());
        $tournament = self::start(new Plan(new Round($a), new Round($b, $d), new Round($c)));
        $next = self::playAll($tournament)->finishRound();
        $joined = self::reload($next->addLateEntrant('B', 'x')->addLateEntrant('B', 'y'));
        // The rest of B grows with each of them: from 2 entrants to 4
        self::assertCount(1, $next->games('C'));
        self::assertCount(6, $joined->games('C'));

        $reopened = self::reload($joined->reopenRound(dropChanges: true));
        self::assertSame(self::ids($tournament->games('B')), self::ids($reopened->games('B')));
        self::assertEquals(
            array_map(self::spots(...), $tournament->games('C')),
            array_map(self::spots(...), $reopened->games('C')),
        );
        self::assertSame([], self::listed($reopened, 'changes'));
        // From the start again: one more in B gives C its second entrant and the first game
        self::assertCount(3, $reopened->finishRound()->addLateEntrant('B', 'x')->games('C'));
    }

    public function testALateEntrantOfOneCategoryLeavesTheOtherAlone() : void {
        $young = new Group('Y', [1, 2, 3], new RoundRobin());
        $old = new Group('O', [4, 5, 6], new RoundRobin());
        $youngFinal = new Group('YF', [new Best(2, $young)], new RoundRobin());
        $plan = new Plan(new Category('young', new Round($young), new Round($youngFinal)), new Category('old', new Round($old)));
        $tournament = self::start($plan->withParallelCategories());
        $joined = self::reload($tournament->addLateEntrant('O', 'x'));

        self::assertSame(self::ids($tournament->games('young')), self::ids($joined->games('young')));
        self::assertCount(6, $joined->games('O'));
        // Finishing the other category orders the games anew, the newcomer's stay spread
        $next = self::reload(self::playAll($joined, 'young')->finishRound('young'));
        self::assertSame(0, self::inARow($next, 3));
        $reopened = self::reload($next->reopenRound('young'));
        self::assertSame(self::ids($next->games('O')), self::ids($reopened->games('O')));
        $done = self::playAll(self::playAll($reopened)->finishRound('young'));
        self::assertTrue($done->finishRound('young')->finishRound('old')->isOver());

        // One after the other, the second category can't be joined before its turn
        $inTurn = self::start($plan);
        self::assertSame(
            LineupRefusal::RoundNotStarted,
            self::refused($inTurn, static fn (Tournament $t) => $t->addLateEntrant('O', 'x'))->refusal,
        );
        self::assertSame(
            LineupRefusal::RoundNotStarted,
            self::refused(self::playAll($inTurn)->finishRound(), static fn (Tournament $t) => $t->addLateEntrant('O', 'x'))->refusal,
        );
    }

    public function testTheApplicationsObjectsAreThereAfterLoading() : void {
        $teams = [new Team(1, 'Red'), new Team(2, 'Blue'), new Team(3, 'Green')];
        $late = new Team('w', 'White');
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))), 1)->addLateEntrant('A', $late);

        $game = self::newGames(Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))), 1), $tournament)[0];
        self::assertContains($late, $game->entrants);
        self::assertSame($late, $tournament->table('A')->rows[3]->entrant);

        $state = self::throughJson($tournament->toState());
        $red = [new Team(1, 'Red'), new Team(2, 'Blue'), new Team(3, 'Green')];
        $white = new Team('w', 'White');
        $loaded = Tournament::fromState($state, entrants: [...$red, $white]);
        self::assertSame($white, $loaded->table('A')->rows[3]->entrant);
        self::assertSame($state, $loaded->toState());

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage("The passed entrants miss these ids of the state: 'w'.");
        Tournament::fromState($state, entrants: $red);
    }

    public function testAnObjectThatStandsForSomebodyElseIsRefused() : void {
        $teams = [new Team(1, 'Red'), new Team(2, 'Blue')];
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))), 1);
        $teams[0]->id = 3;

        $refused = self::refused($tournament, static fn (Tournament $t) => $t->addLateEntrant('A', $teams[0]));
        self::assertSame(LineupRefusal::Plan, $refused->refusal);
    }

    public function testAnIdThatCannotBeSavedIsRefused() : void {
        $refused = self::refused(self::group(new RoundRobin(), 3), static fn (Tournament $t) => $t->addLateEntrant('A', "\xff"));

        self::assertSame(LineupRefusal::InvalidEntrant, $refused->refusal);
    }

    /**
     * @param array<string,mixed> $entry
     */
    #[DataProvider('forged')]
    public function testForgedLateEntrantsAreRefused(array $entry, string $message) : void {
        $a = new Group('A', [1, 2, 3], new RoundRobin());
        $final = new Group('F', [new Best(2, $a)], new RoundRobin());
        $state = self::start(new Plan(new Round($a), new Round($final)))->toState();
        $state['changes'] = [$entry];

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage($message);
        Tournament::fromState($state);
    }

    /**
     * @return iterable<string,array{array<string,mixed>,string}>
     */
    public static function forged() : iterable {
        $entry = static fn (mixed $group, mixed $entrant) : array => ['type' => 'lateEntrant', 'group' => $group, 'entrant' => $entrant];

        yield 'no group' => [$entry('Z', 4), "changes.0.group: the plan has no group 'Z'."];

        yield 'an entrant of the group' => [$entry('A', 2), "changes.0.entrant: Group 'A' has the entrant 2, who is already in group 'A' of the same round."];

        yield 'another type of an id' => [$entry('A', '2'), 'changes.0.entrant:'];

        yield 'a round that has not started' => [$entry('F', 4), "changes.0.group: group 'F' is in round 2, which hasn't started."];

        yield 'an unknown key' => [$entry('A', 4) + ['more' => 1], 'changes.0.more:'];

        yield 'no entrant' => [['type' => 'lateEntrant', 'group' => 'A'], 'changes.0.entrant: is missing.'];
    }

    /**
     * Whatever happens in whatever order, no game is lost, no id is used twice, and the saved tournament is the same.
     */
    #[DataProvider('events')]
    public function testAnEventWithLateEntrantsCanAlwaysBePlayedToTheEnd(int $seed) : void {
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $tournament = self::start(self::randomPlan($random, $seed % 3), $seed);
        $categories = array_column($tournament->plan->categories, 'id') ?: [null];
        $ids = array_flip(self::ids($tournament->games()));
        $late = $joins = 0;
        for ($step = 0; !$tournament->isOver() && $step < 200; ++$step) {
            $before = $tournament;
            $open = $tournament->playableGames();
            $group = null;
            // The groups of the current rounds, with their category, and the categories whose round can be finished
            $current = $done = [];
            foreach ($categories as $category) {
                $groups = $tournament->currentRound($category)->groups ?? [];
                array_push($current, ...array_map(static fn (Group $group) : int|string => $group->id, $groups));
                if ([] !== $groups && [] === $tournament->playableGames($category)) {
                    $done[] = $category;
                }
            }
            $choice = 0 === $step ? 4 : $random->getInt(0, 9);

            try {
                if ($choice < 4 && [] !== $open) {
                    $tournament = self::record($tournament, $open[$random->getInt(0, count($open) - 1)]->id);
                } elseif (4 === $choice && $late < 4) {
                    $group = $current[$random->getInt(0, count($current) - 1)];
                    $tournament = $tournament->addLateEntrant($group, 'late' . ++$late);
                    ++$joins;
                } elseif (5 === $choice && [] !== $open) {
                    $tournament = $tournament->cancelGame($open[$random->getInt(0, count($open) - 1)], 'Time.');
                } elseif (6 === $choice && [] !== $open) {
                    $game = $open[$random->getInt(0, count($open) - 1)];
                    $tournament = $random->getInt(0, 1)
                        ? $tournament->moveGame($game, $open[$random->getInt(0, count($open) - 1)])
                        : $tournament->addGame($game->group, self::names($game->entrants));
                } elseif (7 === $choice) {
                    $group = $current[$random->getInt(0, count($current) - 1)];
                    // The one who joined the group last, if anybody did
                    $joinedLast = max([0, ...array_map(
                        static fn ($row) : int => (int) substr((string) $row->entrant->id(), 4),
                        $tournament->table($group)->rows,
                    )]);
                    $tournament = $tournament->removeLateEntrant($group, 'late' . $joinedLast);
                } elseif (8 === $choice && [] !== $done) {
                    $tournament = $tournament->finishRound($done[0]);
                } elseif (9 === $choice && 0 === $random->getInt(0, 2)) {
                    $tournament = $tournament->reopenRound($categories[$random->getInt(0, count($categories) - 1)], dropChanges: true);
                } elseif ([] !== $open) {
                    $tournament = self::record($tournament, $open[0]->id);
                } else {
                    $tournament = $tournament->finishRound($done[0]);
                }
            } catch (InvalidLineupChangeException|CannotReopenRoundException) {
                continue;
            } catch (TournamentException $e) {
                // Other refusals are fine too, as long as nothing was lost
                self::assertSame($before->toState(), $tournament->toState(), $e->getMessage());

                continue;
            }
            $tournament = self::reload($tournament);
            $now = self::ids($tournament->games());
            self::assertSame($now, array_values(array_unique($now)));
            if (4 === $choice && null !== $group) {
                self::assertNothingLost($before, $tournament);
                foreach (self::newGames($before, $tournament) as $game) {
                    self::assertArrayNotHasKey($game->id, $ids, "Game {$game->id} had its id before, seed {$seed}.");
                }
            }
            $ids += array_flip($now);
        }
        while (!$tournament->isOver()) {
            $tournament = self::playAll($tournament);
            $category = array_find($categories, static fn (int|string|null $one) : bool => null !== $tournament->currentRound($one));
            $tournament = $tournament->finishRound($category);
        }
        self::assertTrue(self::reload($tournament)->isOver());
        self::assertGreaterThan(0, $joins);
    }

    /**
     * @return iterable<int,array{int}>
     */
    public static function events() : iterable {
        for ($seed = 1; $seed <= 18; ++$seed) {
            yield $seed => [$seed];
        }
    }

    /**
     * Two groups feed the winners and the rest. With categories, each group has its final in its own category.
     */
    private static function randomPlan(Randomizer $random, int $categories) : Plan {
        $pairing = static fn () => 0 === $random->getInt(0, 2)
            ? new GamesPerEntrant($random->getInt(2, 3), 2)
            : new RoundRobin($random->getInt(1, 2), 0 === $random->getInt(0, 3) ? 3 : 2);
        $y = new Group('Y', range(1, $random->getInt(4, 5)), $pairing());
        $o = new Group('O', range(11, 10 + $random->getInt(4, 5)), $pairing());
        if (0 === $categories) {
            $w = new Group('W', [new Best(2, $y), new Best(2, $o)], new RoundRobin());
            $l = new Group('L', [new Rest($y, $o)], $pairing());

            return new Plan(new Round($y, $o), new Round($w, $l));
        }
        $w = new Group('W', [new Best(2, $y)], new RoundRobin());
        $l = new Group('L', [new Rest($o)], $pairing());
        $plan = new Plan(
            new Category('young', new Round($y), new Round($w)),
            new Category('old', new Round($o), new Round($l)),
        );

        return 1 === $categories ? $plan : $plan->withParallelCategories();
    }

    private static function restPlan(Pairing $rest) : Plan {
        $a = new Group('A', [1, 2, 3, 4], new RoundRobin());
        $b = new Group('B', [5, 6, 7, 8], new RoundRobin());
        $winners = new Group('W', [new Best(2, $a), new Best(2, $b)], new RoundRobin());
        $losers = new Group('L', [new Rest($a, $b)], $rest);

        return new Plan(new Round($a, $b), new Round($winners, $losers));
    }

    private static function group(Pairing $pairing, int $count, int $seed = 1) : Tournament {
        return self::start(new Plan(new Round(new Group('A', range(1, $count), $pairing))), $seed);
    }

    private static function start(Plan $plan, int $seed = 1) : Tournament {
        return Tournament::start($plan, $seed);
    }

    private static function reload(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $loaded = Tournament::fromState(self::throughJson($state));
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @param array<string,mixed> $state
     */
    private static function throughJson(array $state) : mixed {
        return json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function listed(Tournament $tournament, string $key) : mixed {
        return $tournament->toState()[$key];
    }

    /**
     * @param Closure(Tournament):Tournament $change
     */
    private static function refused(Tournament $tournament, Closure $change) : InvalidLineupChangeException {
        $state = $tournament->toState();

        try {
            $change($tournament);
        } catch (InvalidLineupChangeException $e) {
            self::assertSame($state, $tournament->toState());

            return $e;
        }
        self::fail('The change has to be refused.');
    }

    /**
     * Every game there was is still there, between the same, with its result and its cancellation. Their order is the
     * same, that of cancelled ones apart: they keep their places.
     */
    private static function assertNothingLost(Tournament $before, Tournament $after) : void {
        $known = array_flip(self::ids($before->games()));
        $kept = array_values(array_filter($after->games(), static fn (Game $game) : bool => isset($known[$game->id])));
        $playedBefore = array_values(array_filter($before->games(), static fn (Game $game) : bool => 'W' !== $game->group && 'L' !== $game->group));
        $playedAfter = array_values(array_filter($kept, static fn (Game $game) : bool => 'W' !== $game->group && 'L' !== $game->group));
        self::assertSame(self::uncancelled($playedBefore), self::uncancelled($playedAfter));
        self::assertSame(self::sorted(self::ids($playedBefore)), self::sorted(self::ids($playedAfter)));
        $now = array_column($playedAfter, null, 'id');
        foreach ($before->games() as $place => $game) {
            if (null !== $game->cancelReason && isset($now[$game->id])) {
                self::assertSame($game->id, $after->games()[$place]->id, 'A cancelled game stays where it is.');
            }
            if (isset($now[$game->id])) {
                self::assertSame(self::names($game->entrants), self::names($now[$game->id]->entrants));
                self::assertSame($game->cancelReason, $now[$game->id]->cancelReason);
                self::assertEquals($before->result($game), $after->result($game->id));
            }
        }
    }

    /**
     * @param array<Game> $games
     *
     * @return list<string>
     */
    private static function uncancelled(array $games) : array {
        return self::ids(array_filter($games, static fn (Game $game) : bool => null === $game->cancelReason));
    }

    /**
     * @return list<Game>
     */
    private static function newGames(Tournament $before, Tournament $after) : array {
        $known = array_flip(self::ids($before->games()));

        return array_values(array_filter($after->games(), static fn (Game $game) : bool => !isset($known[$game->id])));
    }

    private static function gamesOf(Tournament $tournament, int|string $entrant) : int {
        return count(array_filter(
            $tournament->games(),
            static fn (Game $game) : bool => null === $game->cancelReason && in_array($entrant, self::entrants($game), true),
        ));
    }

    /**
     * @return list<int|string> the others of the games of the entrant, as often as they meet
     */
    private static function opponents(Tournament $tournament, int|string $entrant) : array {
        $others = [];
        foreach ($tournament->games() as $game) {
            if (in_array($entrant, self::entrants($game), true)) {
                array_push($others, ...array_values(array_diff(self::entrants($game), [$entrant])));
            }
        }

        return $others;
    }

    /**
     * @return int how often somebody plays so many games one after the other
     */
    private static function inARow(Tournament $tournament, int $length) : int {
        $games = array_values(array_filter($tournament->games(), static fn (Game $game) : bool => null === $game->cancelReason));
        $count = 0;
        for ($i = $length - 1; $i < count($games); ++$i) {
            $shared = null;
            for ($j = $i - $length + 1; $j <= $i; ++$j) {
                $players = array_map(spl_object_id(...), $games[$j]->entrants);
                $shared = null === $shared ? $players : array_intersect($shared, $players);
            }
            $count += count($shared ?? []);
        }

        return $count;
    }

    private static function playSome(Tournament $tournament, Randomizer $random) : Tournament {
        $open = $tournament->playableGames();
        foreach (array_slice($open, 0, $random->getInt(0, intdiv(count($open), 2))) as $game) {
            $tournament = self::record($tournament, $game->id);
        }

        return $tournament;
    }

    private static function playAll(Tournament $tournament, ?string $category = null) : Tournament {
        foreach ($tournament->playableGames($category) as $game) {
            $tournament = self::record($tournament, $game->id);
        }

        return $tournament;
    }

    /**
     * The stronger seed wins.
     */
    private static function record(Tournament $tournament, string $id) : Tournament {
        $game = array_find($tournament->playableGames(), static fn (Game $game) : bool => $game->id === $id);
        self::assertNotNull($game);
        $results = [];
        foreach ($game->entrants as $i => $entrant) {
            $results[] = new SingleResult($entrant, score: 100 - $game->spots[$i]);
        }

        return $tournament->record($game, new Result(...$results));
    }

    /**
     * @param list<int|string> $entrants
     *
     * @return list<list<int|string>>
     */
    private static function choices(array $entrants, int $size) : array {
        if (0 === $size) {
            return [[]];
        }
        $choices = [];
        foreach ($entrants as $i => $entrant) {
            foreach (self::choices(array_slice($entrants, $i + 1), $size - 1) as $rest) {
                $choices[] = [$entrant, ...$rest];
            }
        }

        return $choices;
    }

    /**
     * @param list<int|string> $entrants
     */
    private static function set(array $entrants) : string {
        $names = array_map(strval(...), $entrants);
        sort($names, SORT_STRING);

        return implode(' ', $names);
    }

    /**
     * @return list<int|string>
     */
    private static function entrants(Game $game) : array {
        return self::names($game->entrants);
    }

    /**
     * @return list<int>
     */
    private static function spots(Game $game) : array {
        return $game->spots;
    }

    /**
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return list<int|string>
     */
    private static function names(array $entrants) : array {
        return array_values(array_map(
            static fn (Entrant|OpenSpot $entrant) : int|string => $entrant instanceof Entrant ? $entrant->id() : '?',
            $entrants,
        ));
    }

    /**
     * @param array<Game> $games
     *
     * @return list<string>
     */
    private static function ids(array $games) : array {
        return array_values(array_map(static fn (Game $game) : string => $game->id, $games));
    }

    /**
     * @template T of int|string
     *
     * @param array<T> $values
     *
     * @return list<T>
     */
    private static function sorted(array $values) : array {
        sort($values, SORT_NATURAL);

        return $values;
    }
}
