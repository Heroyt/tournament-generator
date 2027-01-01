<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Throwable;
use TournamentGenerator\Absence;
use TournamentGenerator\Category;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Correction;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\ProgressionSpot;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;
use TournamentGenerator\WithdrawnEntrant;

/**
 * Days on which anything happens in any order: every operation of a running tournament, over several groups and
 * categories in both modes. After each one the state is saved and loaded, and what holds for every tournament is
 * checked. At the end the event is played until it's over.
 *
 * The seeds are fixed. TOURNAMENT_SEEDS gives how many are tried, TOURNAMENT_FIRST_SEED where to start and
 * TOURNAMENT_STEPS how many operations each event gets, for a longer run or to repeat one that failed.
 *
 * @internal
 *
 * @coversNothing
 */
final class RandomEventTest extends TestCase
{
    private const int SEEDS = 120;

    private const int STEPS = 45;

    /** Some of them aren't in the tournament until they join, come in for another one or are named by a new plan */
    private const array NAMES = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'x1', 'x2', 'z', 'n1', 'n2', 'n3', 'n4'];

    private Randomizer $random;

    public function testAnyEventStaysCorrectAndCanBePlayedToTheEnd() : void {
        $first = (int) (getenv('TOURNAMENT_FIRST_SEED') ?: 1);
        $seeds = (int) (getenv('TOURNAMENT_SEEDS') ?: self::SEEDS);
        $length = (int) (getenv('TOURNAMENT_STEPS') ?: self::STEPS);
        $steps = 0;
        for ($seed = $first; $seed < $first + $seeds; ++$seed) {
            $this->random = new Randomizer(new Xoshiro256StarStar($seed));
            $log = [];

            try {
                $tournament = Tournament::start($this->plan(), $seed);
                for ($step = 0; $step < $length; ++$step) {
                    $tournament = $this->step($tournament, $log);
                }
                $steps += $length + $this->playToTheEnd($tournament, $log);
            } catch (Throwable $e) {
                self::fail(
                    sprintf(
                        "Seed %d: %s: %s\n%s:%d\n%s",
                        $seed,
                        $e::class,
                        $e->getMessage(),
                        $e->getFile(),
                        $e->getLine(),
                        implode("\n", $log),
                    )
                );
            }
        }

        self::assertGreaterThanOrEqual($seeds * $length, $steps);
    }

    /**
     * One operation, whatever it is. A refused one leaves the tournament as it was.
     *
     * @param list<string> $log
     */
    private function step(Tournament $tournament, array &$log) : Tournament {
        $operation = '';

        try {
            $next = $this->operation($tournament, $operation);
        } catch (InvalidStateException $e) {
            $log[] = $operation;

            throw $e;
        } catch (InvalidPlanException $e) {
            // Only a plan that's being made or given can be impossible
            if (!str_starts_with($operation, 'plan')) {
                $log[] = $operation;

                throw $e;
            }

            return $tournament;
        } catch (TournamentException) {
            return $tournament;
        } catch (Throwable $e) {
            $log[] = $operation;

            throw $e;
        }
        if ($next === $tournament) {
            return $tournament;
        }
        $log[] = $operation;

        return self::reloadedAndChecked($next);
    }

    private static function reloadedAndChecked(Tournament $tournament) : Tournament {
        $saved = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
        $loaded = Tournament::fromState(json_decode($saved, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($saved, json_encode($loaded->toState(), JSON_THROW_ON_ERROR), 'The loaded state is another.');
        self::assertSame(self::look($tournament), self::look($loaded), 'The loaded tournament looks different.');
        self::assertNobodyTwice($loaded);
        // Whatever has happened, the plan it has is one it can have
        self::assertSame(
            $saved,
            json_encode($loaded->changePlan($loaded->plan)->toState(), JSON_THROW_ON_ERROR),
            'The unchanged plan changes something.',
        );

        self::assertItsResultsSayNothingNew($loaded);

        return $loaded;
    }

    /**
     * Correcting a game of a finished round to the result it has changes nothing. Where the round kept the later rounds,
     * it offers to move the entrants after all, so those are left out.
     */
    private static function assertItsResultsSayNothingNew(Tournament $tournament) : void {
        $finished = [];
        foreach ($tournament->finishedRounds() as $round) {
            $finished += array_flip(array_column($round->round->groups, 'id'));
        }
        $kept = [];
        foreach ($tournament->changes() as $change) {
            if ($change instanceof CorrectedResult && LaterRounds::Keep === $change->laterRounds) {
                $kept[$tournament->plan->roundOf($change->game->group)] = true;
            }
        }
        $games = array_values(
            array_filter(
                $tournament->playedGames(),
                static fn (Game $game) : bool => isset($finished[$game->group])
                    && !isset($kept[$tournament->plan->roundOf($game->group)])
                    && Absence::DecidedWithoutPlay !== $game->absence,
            )
        );
        if ([] === $games) {
            return;
        }
        // Another one each time, without drawing from what makes the event
        $game = $games[count($tournament->changes()) % count($games)];
        $result = $tournament->result($game);
        assert(null !== $result);
        // The result places those too who have withdrawn and didn't play the game, who aren't recorded
        $played = array_filter(
            $result->results,
            static fn (SingleResult $one) : bool => !in_array($one->entrant, $game->withdrawn, true),
        );
        $same = $tournament->correction($game, new Result(...$played));
        self::assertEquals(
            [[], [], false],
            [$same->spotChanges, $same->lostResults, $same->needsChoice()],
            "The result that game {$game->id} has changes something.",
        );
    }

    /**
     * A correction never gives a spot to somebody who has left. Only who has moved into a group before may stay in it,
     * or take the place of who they came in for there once that round isn't finished anymore.
     */
    private static function assertNoSpotForWhoHasLeft(Tournament $tournament, Correction $correction) : void {
        $left = $cameFor = [];
        foreach ($tournament->changes() as $change) {
            if ($change instanceof WithdrawnEntrant) {
                $left[$change->entrant->id()] = true;
            } elseif ($change instanceof ReplacedEntrant) {
                $left[$change->entrant->id()] = true;
                unset($left[$change->by->id()]);
                $cameFor[$change->by->id()] = [$change->entrant->id(), ...$cameFor[$change->entrant->id()] ?? []];
            }
        }
        // Where the entrants can't move, nothing is given: the list only says what the tables would
        foreach (null === $correction->cannotMove ? $correction->spotChanges : [] as $change) {
            if (null === $change->in || !isset($left[$change->in->id()])) {
                continue;
            }
            self::assertNotSame(
                [],
                array_intersect(
                    [$change->in->id(), ...$cameFor[$change->in->id()] ?? []],
                    array_map(
                        static fn (TableRow $row) : int|string => $row->entrant->id(),
                        $tournament->table($change->group)->rows,
                    ),
                ),
                "A spot of group {$change->group} is given to somebody who has left.",
            );
        }
    }

    /**
     * Everything that can be asked, as plain data.
     */
    private static function look(Tournament $tournament) : string {
        $id = static fn (?Entrant $entrant) : int|string|null => $entrant?->id();
        $seen = [];
        foreach ($tournament->plan->groups as $group => $_) {
            $rows = [];
            foreach ($tournament->table($group)->rows as $row) {
                $rows[] = [$row->entrant->id(), $row->rank, $row->points, $row->adjustment, $row->games, $row->withdrawn, $id($row->replaces), $id($row->replacedBy)];
            }
            $seen[] = [$rows, array_map($id, [...$tournament->playingFewer($group), ...$tournament->playingMore($group)])];
        }
        $seen[] = array_map(static fn (TableRow $row) : array => [$row->entrant->id(), $row->rank], $tournament->tableOver()->rows);
        $seen[] = array_map(
            static fn (Game $game) : array => [
                $game->id,
                array_map(static fn (Entrant|OpenSpot $one) => $one instanceof Entrant ? $one->id() : null, $game->entrants),
                $game->cancelReason,
                $game->added,
                $game->deciding,
                $game->absence?->name,
            ],
            $tournament->games(),
        );
        foreach ($tournament->changes() as $change) {
            $properties = get_object_vars($change);
            $seen[] = [
                $change::class,
                ($properties['game'] ?? null) instanceof Game
                    ? [$properties['game']->id, $properties['game']->absence?->name, count($properties['game']->withdrawn)]
                    : null,
                ($properties['entrant'] ?? null) instanceof Entrant ? $properties['entrant']->id() : null,
            ];
        }
        foreach ($tournament->finishedRounds() as $finished) {
            $seen[] = array_map(static fn (ProgressionSpot $spot) : array => [$spot->group, $spot->spot, $id($spot->entrant), $spot->from, $spot->rank], $finished->spots);
        }
        foreach ($tournament->playedGames() as $game) {
            $tournament->result($game);
        }
        $tournament->playableGames();
        $tournament->movedGamesNotCounting();
        $tournament->ordersByHandNotCounting();
        $tournament->decidingGamesNotCounting();
        $tournament->openGroups();
        $tournament->tiesDecidedBySeeding();
        $tournament->differencesFromTables();
        $tournament->totalMinutes(5, 1, 2);
        $tournament->timeline(5, 1, 2);

        return json_encode($seen, JSON_THROW_ON_ERROR);
    }

    /**
     * Nobody meets themselves, and nobody has a place in two groups of one round. Who was replaced stays in the table of
     * the group, and can have come back since.
     */
    private static function assertNobodyTwice(Tournament $tournament) : void {
        foreach ($tournament->games() as $game) {
            $ids = [];
            foreach ($game->entrants as $entrant) {
                if ($entrant instanceof Entrant) {
                    $ids[] = $entrant->id();
                }
            }
            self::assertSame(array_unique($ids), $ids, "Somebody is twice in game {$game->id}.");
        }
        foreach ($tournament->plan->rounds as $number => $round) {
            $ids = [];
            foreach ($round->groups as $group) {
                foreach ($tournament->table($group)->rows as $row) {
                    if (null === $row->replacedBy) {
                        $ids[] = $row->entrant->id();
                    }
                }
            }
            self::assertSame(array_values(array_unique($ids)), $ids, sprintf('Somebody is twice in the round %d.', $number));
        }
    }

    /**
     * Plays whatever can be played and finishes whatever can be finished. A tie is ordered by hand, and what the plan
     * ahead can't take is left out of it.
     *
     * @param list<string> $log
     *
     * @return int how many steps it took
     */
    private function playToTheEnd(Tournament $tournament, array &$log) : int {
        for ($steps = 0; !$tournament->isOver(); ++$steps) {
            self::assertLessThan(400, $steps, 'The event never ends.');
            $games = $tournament->playableGames();
            if ([] !== $games) {
                $game = $games[0];
                $result = $this->randomResult($game);
                if (null !== $result) {
                    $log[] = "record {$game->id}";
                    $tournament = self::reloadedAndChecked($tournament->record($game, $result));

                    continue;
                }
                $log[] = "cancel {$game->id}";
                $tournament = self::reloadedAndChecked($tournament->cancelGame($game, 'Nobody can.'));

                continue;
            }
            $category = null;
            foreach ($tournament->plan->categories as $one) {
                if (null !== $tournament->currentRound($one->id)) {
                    $category = $one->id;

                    break;
                }
            }
            $log[] = "finish {$category}";

            try {
                $tournament = self::reloadedAndChecked($tournament->finishRound($category));
            } catch (CannotFinishRoundException $e) {
                if (null !== $e->tie) {
                    $log[] = 'order';
                    $tournament = self::reloadedAndChecked(
                        $tournament->orderByHand($e->tie->group ?? $category, $this->random->shuffleArray($e->tie->entrants), 'Lot.')
                    );

                    continue;
                }
                $log[] = 'cut the plan: ' . $e->getMessage();
                $tournament = self::reloadedAndChecked(self::withoutWhatIsAhead($tournament, $category));
            }
        }

        return $steps;
    }

    /**
     * The tournament with a plan that ends earlier: without what hasn't started of the category that can't be finished,
     * or, if the others can't do without it, of all of them.
     */
    private static function withoutWhatIsAhead(Tournament $tournament, int|string|null $category) : Tournament {
        if (null !== $category) {
            try {
                $own = self::startedOnly($tournament, $category);
                if (count($own->rounds) < count($tournament->plan->rounds)) {
                    return $tournament->changePlan($own, true);
                }
            } catch (InvalidPlanException|InvalidPlanChangeException) {
                // Another category takes from what's gone, or from what stays
            }
        }

        return $tournament->changePlan(self::startedOnly($tournament), true);
    }

    /**
     * @param null|int|string $of the only category to shorten, null for all
     *
     * @return Plan the plan without the rounds that haven't started
     */
    private static function startedOnly(Tournament $tournament, int|string|null $of = null) : Plan {
        $plan = $tournament->plan;
        if ([] === $plan->categories) {
            return $plan->withRounds(...array_slice($plan->rounds, 0, count($tournament->finishedRounds()) + 1));
        }
        $categories = [];
        foreach ($plan->categories as $category) {
            $started = count($tournament->finishedRounds($category->id)) + (null === $tournament->currentRound($category->id) ? 0 : 1);
            if (null !== $of && $of !== $category->id) {
                $categories[] = $category;
            } elseif ($started > 0) {
                $categories[] = new Category($category->id, ...array_slice($category->rounds, 0, $started));
            }
        }

        return $plan->withRounds(...$categories);
    }

    /**
     * @template T
     *
     * @param array<T> $from
     *
     * @return ($from is non-empty-array ? T : null)
     */
    private function pick(array $from) : mixed {
        return [] === $from ? null : array_values($from)[$this->random->getInt(0, count($from) - 1)];
    }

    private function chance(int $percent) : bool {
        return $this->random->getInt(1, 100) <= $percent;
    }

    private function pairing() : Pairing {
        return match ($this->random->getInt(0, 5)) {
            0       => new GamesPerEntrant(2),
            1       => new RoundRobin(2),
            2       => new RoundRobin(1, 3),
            default => new RoundRobin(),
        };
    }

    private function plan() : Plan {
        $a = new Group('A', ['a', 'b', 'c', 'd'], $this->pairing());
        $b = new Group('B', ['e', 'f', 'g'], $this->pairing());
        $f = new Group('F', [new Best(1, from: $a), new Best(1, from: $b)], new RoundRobin());
        $l = new Group('L', [new Rest($a, $b)], new RoundRobin());
        $p = new Group('P', [new Best(2, from: $a)], new RoundRobin());
        $q = new Group('Q', [new Best(2, from: $b), Best::rank(3, from: $a)], new RoundRobin());
        $plan = match ($this->random->getInt(0, 8)) {
            0 => new Plan(
                new Round($a, $b),
                new Round($f, $l),
                new Round(new Group('Z', [new Best(1, from: $f), new Best(1, from: $l)], new RoundRobin())),
            ),
            1 => new Plan(
                new Round($a),
                new Round(
                    new Group('W', [Matching::all($a, Column::Points->atLeast(3))], new RoundRobin()),
                    new Group('X', [new Rest($a), 'x1', 'x2'], new RoundRobin()),
                ),
            ),
            2 => new Plan(
                new Round($a, $b),
                new Round(new Group('M', [new Best(1, from: $a), new Best(1, from: $b), new BestAcross(1, rank: 2, from: [$a, $b])], new RoundRobin(1, 3))),
                new Round(new Group('N', ['a', 'z'], new RoundRobin())),
            ),
            3, 4 => new Plan(new Category('p', new Round($a), new Round($p)), new Category('q', new Round($b), new Round($q))),
            5, 6 => new Plan(
                new Category('p', new Round($a), new Round($p)),
                new Category('q', new Round($b)),
                new Category('r', new Round(new Group('R', [new Best(1, from: $a), new Best(1, from: $b), 'x1'], new RoundRobin()))),
            ),
            // The rest of a group that's played now, two rounds ahead of it
            7 => new Plan(
                new Round($a),
                new Round(new Group('X', ['x1', 'x2'], new RoundRobin())),
                new Round(
                    new Group('C', [new Rest($a)], $this->pairing()),
                    new Group('D', [Matching::all($a, Column::Points->atLeast(3)), 'x1'], new RoundRobin()),
                ),
            ),
            default => new Plan(
                new Category('p', new Round($a)),
                new Category('q', new Round($b)),
                new Category('r', new Round($f, new Group('L', [new Rest($a), new Rest($b)], new RoundRobin()))),
            ),
        };
        if ([] !== $plan->categories && $this->chance(60)) {
            $plan = $plan->withParallelCategories();
        }

        return $this->chance(50) ? $plan->withRankingRules(new TotalPoints(), new DrawingByLot()) : $plan;
    }

    /**
     * Scores from 0 to 2, so that ties are common. Null if not two can play.
     */
    private function randomResult(Game $game) : ?Result {
        $results = [];
        foreach ($game->entrants as $entrant) {
            if ($entrant instanceof Entrant && !in_array($entrant, $game->withdrawn, true)) {
                $results[] = new SingleResult($entrant, $this->random->getInt(0, 2));
            }
        }

        return count($results) > 1 ? new Result(...$results) : null;
    }

    private function operation(Tournament $tournament, string &$operation) : Tournament {
        $game = $this->pick($tournament->games());
        $open = $this->pick($tournament->playableGames());
        $group = (string) $this->pick(array_keys($tournament->plan->groups));
        $entrant = $this->pick(self::NAMES);
        $other = $this->pick(self::NAMES);
        // Mostly somebody of the group, as what's asked of others is refused
        $rows = $tournament->table($group)->rows;
        $member = [] !== $rows && $this->chance(85) ? $this->pick($rows)->entrant->id() : $entrant;
        $second = [] !== $rows && $this->chance(85) ? $this->pick($rows)->entrant->id() : $other;
        $category = $this->pick(array_column($tournament->plan->categories, 'id'));
        $what = $this->random->getInt(0, 99);

        if ($what < 36 && null !== $open) {
            $result = $this->randomResult($open);
            $operation = "record {$open->id} " . json_encode(array_map(static fn (SingleResult $one) : array => [$one->entrant->id(), $one->score], $result->results ?? []));

            return null === $result ? $tournament : $tournament->record($open, $result);
        }
        if ($what < 48) {
            $operation = "finish {$category}";

            try {
                return $tournament->finishRound($category);
            } catch (CannotFinishRoundException $e) {
                if (null === $e->tie) {
                    return $tournament;
                }
                $ids = array_map(static fn (Entrant $one) : int|string => $one->id(), $e->tie->entrants);
                // Any order of them, and sometimes not all who are level
                $ids = $this->random->shuffleArray($ids);
                $operation = sprintf('order %s %s', $e->tie->group ?? 'across', implode(',', $ids));

                return $tournament->orderByHand($e->tie->group ?? $category, $ids, 'Lot.');
            }
        }
        if ($what < 51) {
            $operation = "stop {$category}";

            return $tournament->finishRound($category, 'Time.');
        }
        if ($what < 56) {
            $drop = $this->chance(50);
            $operation = sprintf('reopen %s%s', $category, $drop ? ' dropping' : '');

            return $tournament->reopenRound($category, $drop);
        }
        if ($what < 59 && null !== $open) {
            $operation = "cancel {$open->id}";

            return $tournament->cancelGame($open, 'Late.');
        }
        if ($what < 60 && [] !== $tournament->cancelledGames()) {
            $cancelled = $this->pick($tournament->cancelledGames());
            $operation = "restore game {$cancelled->id}";

            return $tournament->restoreGame($cancelled);
        }
        if ($what < 62) {
            $operation = "add {$group} {$member} {$second}";

            return $tournament->addGame($group, [$member, $second]);
        }
        if ($what < 63 && null !== $game) {
            $operation = "remove game {$game->id}";

            return $game->deciding ? $tournament->removeDecidingGame($game) : $tournament->removeGame($game);
        }
        if ($what < 66 && null !== $game) {
            $before = $this->chance(30) ? null : $this->pick($tournament->games());
            $operation = sprintf('move %s before %s', $game->id, null === $before ? 'the end' : $before->id);

            return $tournament->moveGame($game, $before);
        }
        if ($what < 70) {
            $operation = "late {$group} {$entrant}";

            return $tournament->addLateEntrant($group, $entrant);
        }
        if ($what < 72) {
            foreach (array_reverse($tournament->changes()) as $change) {
                if ($change instanceof LateEntrant) {
                    $operation = "remove late {$change->group} {$change->entrant->id()}";

                    return $tournament->removeLateEntrant($change->group, $change->entrant);
                }
            }

            return $tournament;
        }
        if ($what < 75) {
            $games = $this->pick(Withdrawal::cases());
            $operation = "withdraw {$entrant} {$games->name}";

            return $tournament->withdraw($entrant, $games);
        }
        if ($what < 77) {
            $operation = "restore {$entrant}";

            return $tournament->restoreEntrant($entrant);
        }
        if ($what < 81) {
            $results = $this->pick(Replacement::cases());
            $operation = "replace {$member} {$other} {$results->name}";

            return $tournament->replace($member, $other, $results);
        }
        if ($what < 83) {
            $operation = "adjust {$group} {$member}";

            return $tournament->adjustPoints($group, $member, $this->pick([-2, -1, 1, 3]), 'Why.');
        }
        if ($what < 84) {
            foreach ($tournament->changes() as $change) {
                if ($change instanceof PointsAdjustment) {
                    $operation = 'remove adjustment';

                    return $tournament->removeAdjustment($change);
                }
            }

            return $tournament;
        }
        if ($what < 85 && null !== $game) {
            $operation = "remove result {$game->id}";

            return $tournament->removeResult($game);
        }
        if ($what < 87) {
            $ties = $tournament->table($group)->ties();
            if ([] === $ties) {
                return $tournament;
            }
            $tie = array_slice($ties[0], 0, 2);
            $operation = "deciding {$group}";

            return $this->chance(60) ? $tournament->addDecidingGame($group, $tie) : $tournament->orderByHand($group, $ties[0], 'Lot.');
        }
        if ($what < 93) {
            return $this->correct($tournament, $operation);
        }

        return $this->changePlan($tournament, $group, $entrant, $operation);
    }

    private function correct(Tournament $tournament, string &$operation) : Tournament {
        $game = $this->pick(array_filter($tournament->games(), static fn (Game $game) : bool => $game->allEntrantsKnown()));
        if (null === $game) {
            return $tournament;
        }
        $result = $this->chance(20) ? null : $this->randomResult($game);
        $later = $this->pick(LaterRounds::cases());
        $operation = sprintf(
            'correct %s %s %s',
            $game->id,
            json_encode(array_map(static fn (SingleResult $one) : array => [$one->entrant->id(), $one->score], $result->results ?? [])),
            $later->name,
        );
        $correction = $tournament->correction($game, $result, null === $result ? 'Not played.' : null);
        for ($i = 0; $i < 6 && null !== $correction->tie; ++$i) {
            $correction = $correction->settle($correction->tie->group, $correction->tie->entrants, 'Lot.');
        }

        self::assertNoSpotForWhoHasLeft($tournament, $correction);

        return $tournament->correct($correction, $later);
    }

    private function changePlan(Tournament $tournament, string $group, string $entrant, string &$operation) : Tournament {
        $plan = $tournament->plan;
        $drop = $this->chance(50);
        $old = $plan->groups[$group];
        $change = $this->random->getInt(0, 6);
        $operation = sprintf('plan %d %s %s%s', $change, $group, $entrant, $drop ? ' dropping' : '');

        return $tournament->changePlan(
            match (true) {
                0 === $change => $plan->withGroup(new Group($group, $old->entrants, $this->pairing(), $old->points, false, $old->rankingRules)),
                1 === $change => $plan->withGroup(new Group($group, [...$old->entrants, $entrant], $old->pairing)),
                // Also without its rule that compares across
                2 === $change => $plan->withGroup(new Group($group, array_slice($old->entrants, 0, -1), $old->pairing)),
                3 === $change && [] === $plan->categories => $plan->withRounds(
                    ...$plan->rounds,
                    ...[new Round(new Group($this->pick(['S', 'T', 'U']), [new Best(1, from: $this->lastGroup($plan->rounds)), $entrant], new RoundRobin()))],
                ),
                4 === $change && [] === $plan->categories => $plan->withRounds(...array_slice($plan->rounds, 0, max(1, count($plan->rounds) - 1))),
                5 === $change && [] !== $plan->categories => $plan->withParallelCategories(),
                3 === $change || 4 === $change => $plan->withRounds(...$this->categoriesWithOtherRounds($plan, 3 === $change, $entrant)),
                default => $plan->withGroup(new Group($group, [$entrant, ...array_slice($old->entrants, 1)], $old->pairing)),
            },
            $drop,
        );
    }

    /**
     * @param array<Round> $rounds
     *
     * @return Group one of the groups of the last round
     */
    private function lastGroup(array $rounds) : Group {
        $groups = array_values($rounds)[count($rounds) - 1]->groups;

        return $groups[$this->random->getInt(0, count($groups) - 1)];
    }

    /**
     * @return array<Category> those of the plan, one of them with a round more or less
     */
    private function categoriesWithOtherRounds(Plan $plan, bool $more, string $entrant) : array {
        $categories = $plan->categories;
        $at = $this->random->getInt(0, count($categories) - 1);
        $category = $categories[$at];
        $rounds = $category->rounds;
        if ($more) {
            $rounds[] = new Round(new Group($this->pick(['S', 'T', 'U']), [new Best(1, from: $this->lastGroup($rounds)), $entrant], new RoundRobin()));
        } elseif (count($rounds) > 1) {
            array_pop($rounds);
        }
        $categories[$at] = new Category($category->id, ...$rounds);

        return $categories;
    }
}
