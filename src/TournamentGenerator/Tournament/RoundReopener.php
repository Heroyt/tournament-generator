<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\ReopenRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Progression\ProgressionRule;

/**
 * Reopening a finished round: whether it can be reopened, and what's undone.
 *
 * @internal
 */
final readonly class RoundReopener
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::reopenRound().
     */
    public function reopen(Category|int|string|null $category, bool $dropChanges) : State {
        $round = $this->roundToReopen($category);
        $plan = $this->state->plan;
        $dependents = $plan->dependentRounds($round);
        $this->refuseDependents($round, $dependents, $dropChanges);
        $byHand = $this->doneByHand($round, $dependents);
        if (!$dropChanges && [] !== $byHand) {
            throw $this->refusedToDrop($round, $byHand);
        }
        if (array_any($byHand, static fn (Entry $change) : bool => $change instanceof LateEntrantEntry)) {
            // Their games go first, then the round is reopened without them
            $dropped = array_values(
                array_filter(
                    $byHand,
                    static fn (Entry $change) : bool => $change instanceof LateEntrantEntry
                        || $change instanceof OrderByHandEntry
                        || $change instanceof PointsAdjustmentEntry,
                )
            );

            try {
                $without = $this->withoutEntrants($dropped);
            } catch (InvalidPlanException|InvalidLineupChangeException $e) {
                throw new CannotReopenRoundException(
                    sprintf("%s can't be reopened. %s", ucfirst($plan->roundName($round)), $e->getMessage()),
                    ReopenRefusal::LateEntrants,
                    previous: $e,
                );
            }

            return new self($without)->reopen($category, $dropChanges);
        }

        $done = $this->state->finished[$round];
        $isLast = array_key_last($this->state->finished) === $round;
        $finished = $this->withoutRound($round);
        $changes = State::withoutRounds($this->state->changes, $round);
        $standing = new Lineups($plan, $finished, $changes);
        $lineups = $standing->byGroup;
        $played = array_values(
            array_filter($this->state->games, static fn (Game $game) : bool => $plan->roundOf($game->group) === $round)
        );
        $both = $standing->playedTwice($played, $this->state->results);
        if (null !== $both) {
            [$game, $id] = $both;

            throw new CannotReopenRoundException(
                sprintf(
                    "%s can't be reopened: a replacement made since gives %s, who played game %s, the results of "
                    . 'another one who did. Take that replacement back with replace() first.',
                    ucfirst($plan->roundName($round)),
                    Id::shown($id),
                    Id::shown($game->id),
                ),
                ReopenRefusal::EntrantTwice,
                groups: [$game->group],
                entrants: [$id],
            );
        }
        // Who came in for others after playing in the round themselves would take their spots there too
        $twice = Finishing::duplicate($lineups, $plan);
        if (null !== $twice) {
            [, $id, $first, $second] = $twice;

            throw new CannotReopenRoundException(
                sprintf(
                    "%s can't be reopened: a replacement made since gives spots in it to somebody who has another one "
                    . 'there, %s',
                    ucfirst($plan->roundName($round)),
                    (string) Finishing::twice($plan, $lineups),
                ),
                ReopenRefusal::EntrantTwice,
                groups: [$first, $second],
                entrants: [$id],
            );
        }
        // Nothing of a round that hasn't started has a result: only deleted games can have had one
        $results = $this->state->results;
        $absent = $this->state->absent;
        foreach ($this->state->games as $game) {
            if (isset($dependents[$plan->roundOf($game->group)])) {
                unset($results[$game->id], $absent[$game->id]);
            }
        }

        $cancelled = array_flip($done->cancelled);
        $games = [];
        $dropped = false;
        foreach ($this->state->games as $game) {
            if (!isset($dependents[$plan->roundOf($game->group)])) {
                $games[] = isset($cancelled[$game->id]) ? $game->withCancelReason(null) : $game;
            } elseif (!$game->deciding && !$game->added && !$plan->progressions->isOpen($game->group)) {
                // Open again, with nobody in the spots that were filled
                $games[] = new Game($game->id, $game->group, $plan->entrantsAt($lineups[$game->group], $game->spots), $game->spots);
            } else {
                $dropped = $dropped || (!$game->deciding && !$game->added);
            }
        }
        $moves = array_values(
            array_filter($this->state->moves, static fn (MovedGameEntry $move) : bool => !in_array($move, $byHand, true))
        );
        // The order from before finishing would undo the moves made since, or mix them up: then the games are ordered
        // anew and the moves that are left repeated
        $movedSince = array_any(
            $this->state->moves,
            static fn (MovedGameEntry $move) : bool => in_array($round, $move->finished, true),
        );
        // A changed plan stays, and the order from before doesn't know its games
        $plannedSince = array_any(
            $this->state->changes,
            static fn (Entry $change) : bool => $change instanceof PlanChangeEntry && in_array($round, $change->finished, true),
        );

        try {
            $games = new Schedule($this->state)->afterReopening(
                // After another round was finished, the order from before this one doesn't fit anymore
                $isLast && !$movedSince && !$plannedSince ? $done->order : null,
                $done->removed,
                $finished,
                $games,
                $dropped || $movedSince || $plannedSince,
                $moves,
            );
        } catch (InvalidPlanException $e) {
            throw new CannotReopenRoundException(
                sprintf("%s can't be reopened. %s", ucfirst($plan->roundName($round)), $e->getMessage()),
                ReopenRefusal::TooManyGames,
                previous: $e,
            );
        }
        [$gameNumbers, $taken] = $this->numbers($dependents);

        $there = array_flip(array_column($games, 'id'));
        $kept = [];
        foreach ($this->state->changes as $place => $change) {
            if (
                in_array($change, $byHand, true)
                || ($change instanceof CancellationEntry && isset($cancelled[$change->game]))
                // The games of open groups are gone, and with them what's remembered about their corrections
                || ($change instanceof CorrectionEntry && !isset($there[$change->game]))
            ) {
                continue;
            }
            $kept[] = $changes[$place];
        }

        return $this->state->with(
            games: $games,
            results: $results,
            finished: $finished,
            changes: $kept,
            gameNumbers: $gameNumbers,
            taken: $taken,
            absent: $absent,
        );
    }

    /**
     * @param list<Entry> $dropped late entrants and the orders by hand that can name them
     *
     * @return State the tournament without these late entrants, without their games and without the orders
     *
     * @throws InvalidLineupChangeException|InvalidPlanException if the plan or a pairing doesn't work without them
     */
    public function withoutEntrants(array $dropped) : State {
        $plan = $this->state->plan;
        // The last one of a group first, as each has the last spot when it's removed
        foreach (array_reverse($dropped) as $change) {
            if ($change instanceof LateEntrantEntry) {
                $plan = $plan->withoutLateEntrant($change->late->group);
            }
        }
        // Who stays: whom the plan names, late entrants included, and whoever came in for one of them
        $staying = [];
        foreach ($this->state->plan->groups as $group) {
            foreach ($plan->lateEntrants($group->id) as $late) {
                $staying[] = $late->id();
            }
            foreach ($group->entries as $entry) {
                if (!$entry instanceof ProgressionRule) {
                    $staying[] = $entry;
                }
            }
        }
        foreach ($this->state->changes as $change) {
            if ($change instanceof ReplacementEntry && in_array($change->entrant, $staying, true)) {
                $staying[] = $change->by;
            }
        }
        // A late entrant who is gone can't have withdrawn or been replaced either. Who else isn't staying, as a changed
        // plan doesn't name them anymore, keeps what is recorded about them
        $gone = [];
        foreach ($dropped as $change) {
            if ($change instanceof LateEntrantEntry && !in_array($change->late->id(), $staying, true)) {
                $gone[] = $change->late->id();
            }
        }
        $kept = array_values(
            array_filter(
                $this->state->changes,
                static function (Entry $change) use ($dropped, $staying, &$gone) : bool {
                    if ($change instanceof ReplacementEntry && in_array($change->entrant, $gone, true)) {
                        if (!in_array($change->by, $staying, true)) {
                            $gone[] = $change->by;
                        }

                        return false;
                    }

                    return match (true) {
                        $change instanceof WithdrawalEntry => !in_array($change->entrant, $gone, true),
                        default                            => !in_array($change, $dropped, true),
                    };
                },
            )
        );
        // As with a changed plan, a correction that names somebody whom the tournament doesn't have anymore goes
        $kept = array_values(
            array_filter(
                $kept,
                static fn (Entry $change) : bool => !$change instanceof CorrectionEntry || !$change->names($gone),
            )
        );
        // Points and orders of late entrants go with them, also of those who came in for one of them
        $lineups = new Lineups($plan, $this->state->finished, $kept);
        $kept = array_values(
            array_filter(
                $kept,
                static function (Entry $change) use ($plan, $lineups) : bool {
                    if ($change instanceof PointsAdjustmentEntry) {
                        return in_array($change->adjustment->id(), $lineups->held($change->adjustment->group), true);
                    }
                    if (!$change instanceof OrderByHandEntry) {
                        return true;
                    }
                    $order = $change->order;
                    $groups = null === $order->group ? $plan->rounds[(int) $order->round]->groups : [$plan->groups[$order->group]];
                    $held = array_merge([], ...array_map(static fn (Group $group) : array => $lineups->held($group->id), $groups));

                    return array_all($order->ids(), static fn (int|string $id) : bool => in_array($id, $held, true));
                },
            )
        );

        return new LineupChanges($this->state->with(changes: $kept))->reshaped($plan);
    }

    /**
     * @return int the finished round that's meant
     */
    private function roundToReopen(Category|int|string|null $category) : int {
        $plan = $this->state->plan;
        $finished = array_keys($this->state->finished);
        if (null !== $category) {
            $category = $plan->category($category);
            $own = array_values(array_intersect($finished, $plan->roundsOf($category)));

            return $own[count($own) - 1] ?? throw new CannotReopenRoundException(
                sprintf("Category %s has no finished round, there's nothing to reopen.", Id::shown($category->id)),
                ReopenRefusal::NothingFinished,
                category: $category->id,
            );
        }
        if ([] === $finished) {
            throw new CannotReopenRoundException(
                "No round is finished yet, there's nothing to reopen.",
                ReopenRefusal::NothingFinished,
            );
        }
        if ($plan->parallelCategories) {
            // The last finished round of every category that has one
            $last = [];
            foreach ($plan->categories as $other) {
                $own = array_values(array_intersect($finished, $plan->roundsOf($other)));
                if ([] !== $own) {
                    $last[] = $own[count($own) - 1];
                }
            }
            if (count($last) > 1) {
                throw new AmbiguousRoundException(
                    sprintf(
                        'Several categories have finished rounds, say which category\'s to reopen: %s.',
                        $this->state->categoriesOf($last),
                    ),
                    $this->state->categoryIds($last),
                );
            }
        }

        // With one category in parallel, or one after the other, that's the one finished last
        return $finished[count($finished) - 1];
    }

    /**
     * @param array<int,true> $dependents the rounds that couldn't start before this one was finished
     */
    private function refuseDependents(int $round, array $dependents, bool $dropChanges) : void {
        $plan = $this->state->plan;
        $name = ucfirst($plan->roundName($round));
        $later = array_find(
            array_reverse(array_keys($this->state->finished)),
            static fn (int $other) : bool => isset($dependents[$other]),
        );
        $category = null === $later ? null : $plan->categoryOfRound($later);
        $played = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => isset($dependents[$plan->roundOf($game->group)])
                    && isset($this->state->results[$game->id])
                    && !$game->isDeleted(),
            )
        );
        if ([] !== $played) {
            throw new CannotReopenRoundException(
                sprintf(
                    "%s can't be reopened, games that came after it have results: %s. Remove these results with "
                    . 'removeResult() first%s. A wrong result of %s can also be corrected without reopening it, with '
                    . 'correction().',
                    $name,
                    Id::ofGames($played),
                    null === $later ? '' : ', those in a finished round after reopening that round',
                    $plan->roundName($round),
                ),
                ReopenRefusal::LaterResults,
                playedGames: $played,
                reopenFirst: $category,
            );
        }
        $deleted = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => isset($dependents[$plan->roundOf($game->group)])
                    && isset($this->state->results[$game->id])
                    && $game->isDeleted(),
            )
        );
        if (null === $later && !$dropChanges && [] !== $deleted) {
            throw new CannotReopenRoundException(
                sprintf(
                    "%s can't be reopened, games that came after it have results, although a withdrawal has deleted "
                    . 'them since: %s. reopenRound(dropChanges: true) drops these results for good.',
                    $name,
                    Id::ofGames($deleted),
                ),
                ReopenRefusal::DeletedResults,
                playedGames: $deleted,
            );
        }
        if (null === $later) {
            return;
        }
        // Without categories, the round that's meant is the one finished last, so nothing finished can depend on it
        assert(null !== $category);

        throw new CannotReopenRoundException(
            sprintf(
                "%s can't be reopened while %s is finished, which couldn't start before it. Reopen that one first, "
                . 'with reopenRound(%s).',
                $name,
                $plan->roundName($later),
                Id::shown($category->id),
            ),
            ReopenRefusal::LaterRoundFinished,
            reopenFirst: $category,
        );
    }

    /**
     * @param int             $round      the index of the round that's being reopened
     * @param array<int,true> $dependents rounds that haven't started once the round is reopened
     *
     * @return list<Entry> what was done by hand in them; of the moves, those made since the round was finished that
     *                     name a game of theirs, as earlier ones are part of the order to go back to
     */
    private function doneByHand(int $round, array $dependents) : array {
        $plan = $this->state->plan;
        $of = $there = [];
        foreach ($this->state->games as $game) {
            $there[$game->id] = true;
            if (isset($dependents[$plan->roundOf($game->group)])) {
                $of[$game->id] = true;
            }
        }

        return array_values(
            array_filter(
                $this->state->changes,
                static fn (Entry $change) : bool => match (true) {
                    $change instanceof OrderByHandEntry => isset(
                        $dependents[null === $change->order->group ? $change->order->round : $plan->roundOf($change->order->group)]
                    ),
                    $change instanceof LateEntrantEntry      => isset($dependents[$plan->roundOf($change->late->group)]),
                    $change instanceof PointsAdjustmentEntry => isset($dependents[$plan->roundOf($change->adjustment->group)]),
                    // The changed plan stays
                    $change instanceof PlanChangeEntry => false,
                    // One of a deciding game that finishing another round removed waits for that round's reopening
                    $change instanceof MovedGameEntry => in_array($round, $change->finished, true)
                        && isset($there[$change->game])
                        && (isset($of[$change->game]) || isset($of[$change->before ?? ''])),
                    // Not a change to drop: the corrected result is like any other one
                    $change instanceof CorrectionEntry => false,
                    default => array_any(array_keys($of), $change->isOfGame(...)),
                },
            )
        );
    }

    /**
     * @param non-empty-list<Entry> $byHand
     */
    private function refusedToDrop(int $round, array $byHand) : CannotReopenRoundException {
        $cancelled = $deciding = $added = $moved = $orders = $late = $adjustments = $named = [];
        foreach ($byHand as $change) {
            if ($change instanceof CancellationEntry) {
                $cancelled[] = $this->state->anyGame($change->game);
                $named[] = sprintf('the cancellation of game %s', Id::shown($change->game));
            } elseif ($change instanceof AddedDecidingGameEntry) {
                $deciding[] = $this->state->anyGame($change->game);
                $named[] = sprintf('deciding game %s', Id::shown($change->game));
            } elseif ($change instanceof AddedGameEntry) {
                $added[] = $this->state->anyGame($change->game);
                $named[] = sprintf('added game %s', Id::shown($change->game));
            } elseif ($change instanceof MovedGameEntry) {
                $game = $this->state->anyGame($change->game);
                $moved[$game->id] = $game;
                $named[] = sprintf('the move of game %s', Id::shown($game->id));
            } elseif ($change instanceof LateEntrantEntry) {
                $late[] = $change->late;
                $named[] = sprintf(
                    'late entrant %s of group %s',
                    Id::shown($change->late->entrant->id()),
                    Id::shown($change->late->group),
                );
            } elseif ($change instanceof PointsAdjustmentEntry) {
                $adjustments[] = $change->adjustment;
                $named[] = sprintf(
                    '%d points of %s in group %s',
                    $change->adjustment->points,
                    Id::shown($change->adjustment->id()),
                    Id::shown($change->adjustment->group),
                );
            } else {
                assert($change instanceof OrderByHandEntry);
                $order = $change->order;
                $orders[] = new Ties($this->state)->marked($order);
                $named[] = sprintf(
                    'the order by hand of %s %s',
                    Id::listed(array_map(static fn ($entrant) => $entrant->id(), $order->entrants)),
                    null === $order->group ? 'across groups' : 'in group ' . Id::shown($order->group),
                );
            }
        }

        return new CannotReopenRoundException(
            sprintf(
                "%s can't be reopened without losing what was done by hand after it: %s. Drop it with "
                . 'reopenRound(dropChanges: true). Before that, cancelled games can be brought back with restoreGame(), '
                . 'deciding games removed with removeDecidingGame(), added games with removeGame(), late entrants with '
                . 'removeLateEntrant() and added or taken points with removeAdjustment().',
                ucfirst($this->state->plan->roundName($round)),
                implode(', ', array_unique($named)),
            ),
            ReopenRefusal::ChangedByHand,
            cancelledGames: $cancelled,
            decidingGames: $deciding,
            orders: $orders,
            addedGames: $added,
            movedGames: array_values($moved),
            lateEntrants: $late,
            adjustments: $adjustments,
        );
    }

    /**
     * @return array<int,Finishing> the finished rounds without this one; those finished after it forget where the
     *                              games were before them, which was with this round finished
     */
    private function withoutRound(int $round) : array {
        $finished = [];
        $after = false;
        foreach ($this->state->finished as $other => $done) {
            if ($other === $round) {
                $after = true;

                continue;
            }
            // Without the order, where a removed game was isn't needed, and the game before it can be gone now
            $finished[$other] = $after
                ? $done->withUndo(
                    $done->cancelled,
                    array_map(static fn (array $removed) : array => [$removed[0], null], $done->removed),
                    null,
                )
                : $done;
        }

        return $finished;
    }

    /**
     * An open group loses its games. They were never played, so the numbers of those of its pairing are free for the
     * games it gets next; the numbers of its deciding and added games aren't.
     *
     * @param array<int,true> $dependents
     *
     * @return array{array<int>,array<list<int>>} State::$gameNumbers and State::$taken
     */
    public function numbers(array $dependents) : array {
        $plan = $this->state->plan;
        $gameNumbers = $this->state->gameNumbers;
        $taken = $this->state->taken;
        foreach ($gameNumbers as $group => $last) {
            if (
                !isset($plan->groups[$group])
                || !isset($dependents[$plan->roundOf($group)])
                || !$plan->progressions->isOpen($group)
            ) {
                continue;
            }
            $paired = [0];
            foreach ($this->state->games as $game) {
                if (!$game->deciding && !$game->added && (string) $game->group === (string) $group) {
                    $paired[] = $game->number();
                }
            }
            $numbers = $taken[$group] ?? [];
            // Games added by hand are numbered after all others, so those above are of the ones added since
            for ($number = max(max($paired), max([0, ...$numbers])) + 1; $number <= $last; ++$number) {
                $numbers[] = $number;
            }
            if ([] === $numbers) {
                unset($gameNumbers[$group]);
            } else {
                $taken[$group] = $numbers;
            }
        }

        return [$gameNumbers, $taken];
    }
}
