<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;

/**
 * Lets the entrants move as the corrected table of a finished round says, through every round that couldn't start
 * before it was finished.
 *
 * Those finished rounds are decided again one after the other, in the order they were finished: one whose games all
 * keep their results stays finished, any other is left as a reopened round is, and what waits for it hasn't started
 * anymore. A game keeps its result while the same entrants play it. Where entrants only changed places in a group, the
 * games go with them, so that nobody loses a result for it.
 *
 * @internal
 */
final readonly class MovingEntrants
{
    /** @var array<int,true> the rounds that couldn't start before the corrected one was finished */
    private array $dependents;

    /**
     * @param State $state with the corrected result, and later rounds as they were played
     * @param int   $round the index of the round of the corrected game
     */
    public function __construct(private State $state, private int $round) {
        $this->dependents = $state->plan->dependentRounds($round);
    }

    /**
     * @throws CannotFinishRoundException   if the round can't be finished with the corrected table, as for a tie that
     *                                      decides who moves on, or if the games of an open group don't fit
     * @throws InvalidLineupChangeException if a late entrant who has to go can't be removed
     * @throws InvalidPlanException         if the tournament would get too many games
     */
    public function moved() : State {
        $reselection = new Reselection($this->state);
        // A late entrant who moves in by the rules now would be in the round twice
        $selected = $reselection->byTable($this->round);
        $late = [];
        foreach ($this->state->plan->progressions->rulesAfter($this->round) as $n => [$target]) {
            foreach ($this->lateEntrants() as $change) {
                if (
                    $this->state->plan->roundOf($change->late->group) === $this->state->plan->roundOf($target->id)
                    && in_array($this->state->lineups->lateHolder($change->late), $selected[$n] ?? [], true)
                ) {
                    $late[] = $change;
                }
            }
        }
        if ([] !== $late) {
            return $this->without($late);
        }
        $finished = $this->finishedAgain($reselection->selection($this->round, $reselection->before($this->round))->finish());
        $moved = $this->built($finished);
        // Late entrants join rounds that are being played, so they go with a round that hasn't started anymore
        $late = array_values(
            array_filter(
                $this->lateEntrants(),
                fn (LateEntrantEntry $change) : bool => !$moved->hasStarted($this->state->plan->roundOf($change->late->group)),
            )
        );

        if ([] !== $late) {
            return $this->without($late);
        }
        $this->refuseTwice($moved);

        return $this->ordered($moved);
    }

    /**
     * A replacement made since the round was finished applies to it once it isn't anymore, and then who came in can
     * have two spots there.
     *
     * @throws CannotFinishRoundException
     */
    private function refuseTwice(State $moved) : void {
        $plan = $this->state->plan;
        $twice = Finishing::duplicate($moved->lineups->byGroup, $plan);
        if (null === $twice) {
            return;
        }
        [$round, $id, $first, $second] = $twice;

        throw new CannotFinishRoundException(
            sprintf(
                "The later rounds can't take the corrected result: %s A replacement made since would apply to them "
                . 'again, and who came in has a spot there already. Keep the later rounds as they are, with '
                . 'LaterRounds::Keep.',
                (string) Finishing::twice($plan, $moved->lineups->byGroup),
            ),
            FinishRefusal::EntrantTwice,
            groups: $first === $second ? [$first] : [$first, $second],
            entrants: [$id],
        );
    }

    /**
     * @return list<LateEntrantEntry> those of later rounds
     */
    private function lateEntrants() : array {
        return array_values(
            array_filter(
                $this->state->changes,
                fn (Entry $change) : bool => $change instanceof LateEntrantEntry
                    && isset($this->dependents[$this->state->plan->roundOf($change->late->group)]),
            )
        );
    }

    /**
     * @param non-empty-list<LateEntrantEntry> $late
     */
    private function without(array $late) : State {
        $dropped = $groups = $ids = [];
        foreach ($this->lateEntrants() as $change) {
            // Who joined after them has to go too, as only the last one of a group can be removed
            if (in_array($change, $late, true) || isset($groups[$change->late->group])) {
                $groups[$change->late->group] = true;
                $dropped[] = $change;
                $ids[] = $change->late->id();
            }
        }
        foreach ($this->state->changes as $place => $change) {
            if ($change instanceof OrderByHandEntry && [] !== array_filter(
                $ids,
                fn (int|string $id) : bool => $this->state->names($change->order, $place, $id),
            )) {
                $dropped[] = $change;
            }
        }
        // Their rounds aren't finished without them, as who moved on after those can be somebody who is gone now
        $finished = $this->state->finished;
        foreach (array_keys($groups) as $group) {
            $round = $this->state->plan->roundOf($group);
            $finished = array_diff_key($finished, [$round => true] + $this->state->plan->dependentRounds($round));
        }
        $reopened = $this->ordered($this->built($finished));

        return new self(new RoundReopener($reopened)->withoutEntrants($dropped), $this->round)->moved();
    }

    /**
     * @param Finishing $selected of the corrected round
     *
     * @return array<int,Finishing> the rounds that are still finished after the entrants have moved
     */
    private function finishedAgain(Finishing $selected) : array {
        $plan = $this->state->plan;
        $reselection = new Reselection($this->state);
        $corrected = $reselection->correctedRounds();
        $done = $this->state->finished[$this->round];
        $finished = $this->state->finished;
        $finished[$this->round] = $selected->withUndo($done->cancelled, $done->removed, $done->order);
        foreach (array_keys($this->state->finished) as $round) {
            if (!isset($this->dependents[$round], $finished[$round])) {
                continue;
            }
            $after = $plan->dependentRounds($round);
            $before = array_filter(
                $finished,
                static fn (int $other) : bool => $other !== $round && !isset($after[$other]),
                ARRAY_FILTER_USE_KEY,
            );
            if (!$plan->hasStarted($round, $before)) {
                $finished = $before;

                continue;
            }
            $lineups = new Lineups($plan, $finished, $this->changes($finished))->byGroup;
            if (array_all(
                $plan->rounds[$round]->groups,
                fn (Group $group) : bool => $lineups[$group->id] === $this->state->lineups->byGroup[$group->id],
            )) {
                continue;
            }
            $next = $this->built($finished);
            $again = null;
            if (!array_any(
                $next->games,
                static fn (Game $game) : bool => $plan->roundOf($game->group) === $round && $next->isOpen($game),
            )) {
                try {
                    $again = new Reselection($next)->selection($round, $before)->finish();
                } catch (CannotFinishRoundException) {
                    // The organiser finishes it again and is told why it can't be
                }
            }
            if (null === $again) {
                $finished = $before;

                continue;
            }
            $old = $this->state->finished[$round];
            // Where the round after this one was kept as played, and the table says the same as before, it stays kept
            if (isset($corrected[$round])) {
                $table = $reselection->byTable($round);
                if (
                    null !== $table && !self::same($table, $old->moved) && self::same($table, $again->moved)
                    // Who was kept can be gone from the sources of the rules by now
                    && $this->stillThere($round, $next)
                ) {
                    $again = new Finishing($old->moved, $old->ties);
                }
            }
            $finished[$round] = $again->withUndo($old->cancelled, $old->removed, $old->order);
        }

        return $finished;
    }

    /**
     * @return bool whether the groups that the rules after the round take from have the same entrants as before
     */
    private function stillThere(int $round, State $next) : bool {
        foreach ($this->state->plan->progressions->rulesAfter($round) as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                if (!Reselection::sameEntrants($next->lineups->byGroup[$source->id], $this->state->lineups->byGroup[$source->id])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<list<int|string>> $moved
     * @param list<list<int|string>> $other
     *
     * @return bool whether every rule moves the same entrants
     */
    private static function same(array $moved, array $other) : bool {
        return array_all($moved, static fn (array $ids, int $n) : bool => Reselection::sameEntrants($ids, $other[$n]));
    }

    /**
     * @param array<int,Finishing> $finished
     *
     * @return list<Entry> the changes as they are with only these rounds finished
     */
    private function changes(array $finished) : array {
        return State::withoutRounds($this->state->changes, ...array_keys(array_diff_key($this->state->finished, $finished)));
    }

    /**
     * The tournament with these rounds finished. Rounds that aren't finished anymore get their stopped games and
     * removed deciding games back, as when they're reopened. The order of games isn't changed yet.
     *
     * @param array<int,Finishing> $finished
     */
    private function built(array $finished) : State {
        $state = $this->state;
        $plan = $state->plan;
        $changes = $this->changes($finished);
        $lineups = new Lineups($plan, $finished, $changes);

        $unstarted = [];
        foreach (array_keys($this->dependents) as $round) {
            if ($state->hasStarted($round) && !$plan->hasStarted($round, $finished)) {
                $unstarted[$round] = true;
            }
        }
        [$gameNumbers, $taken] = new RoundReopener($state)->numbers($unstarted);

        $removed = $this->removedGames();
        $adjusted = [];
        $new = $lost = [];
        foreach ($plan->groups as $group) {
            $round = $plan->roundOf($group->id);
            if (!isset($this->dependents[$round])) {
                continue;
            }
            $started = $plan->hasStarted($round, $finished);
            $lineup = $lineups->byGroup[$group->id];
            if ($started === $state->hasStarted($round) && $lineup === $state->lineups->byGroup[$group->id]) {
                continue;
            }
            $games = [
                ...$state->games($group),
                ...array_values(array_filter($removed, static fn (Game $game) : bool => $game->group === $group->id)),
            ];
            if (!$started) {
                $open = $plan->progressions->isOpen($group->id);
                $highest = $gameNumbers[$group->id] ?? 0;
                $played = false;
                foreach ($games as $game) {
                    $highest = max($highest, $game->number());
                    if (isset($state->results[$game->id])) {
                        $played = true;
                        $lost[$game->id] = true;
                    }
                    $adjusted[$game->id] = $open || $game->deciding || $game->added
                        ? null
                        : $game->withCancelReason(null)->withEntrants($plan->entrantsAt($lineup, $game->spots));
                }
                // Ids of games that were played aren't used again
                if ($open && $played) {
                    $gameNumbers[$group->id] = $highest;
                    $taken[$group->id] = range(1, $highest);
                }

                continue;
            }

            [$to, $sameSize] = $this->places($games, $lineups, $group);
            $paired = [];
            foreach ($games as $game) {
                // A game added by hand, or a deciding one, is of its entrants and goes where they are now. A game of the
                // pairing is of its spots
                if ($game->deciding || $game->added) {
                    $spots = $this->followed($game, $lineups);
                    if (null === $spots) {
                        $adjusted[$game->id] = null;
                        $lost[$game->id] = true;

                        continue;
                    }
                } elseif ($sameSize) {
                    $spots = array_map(static fn (int $spot) : int => $to[$spot], $game->spots);
                } else {
                    $paired[] = $game;

                    continue;
                }
                $next = $game->atSpots($spots)->withEntrants($plan->entrantsAt($lineup, $spots));
                if ($this->players($state->lineups, $game) !== $this->players($lineups, $next, $game)) {
                    $next = $next->withCancelReason(null);
                    $lost[$game->id] = true;
                }
                $adjusted[$game->id] = $next;
            }
            if ($sameSize) {
                continue;
            }

            // An open group with another number of entrants is paired again; who meet again keep their game
            $free = [];
            foreach (new Schedule($state)->openGamesOf($group, $lineup, $this->round) as $game) {
                $free[self::key($game->spots)][] = $game;
            }
            usort(
                $paired,
                static fn (Game $a, Game $b) : int => isset($state->results[$b->id]) <=> isset($state->results[$a->id]),
            );
            $numbers = array_map(static fn (Game $game) : int => $game->number(), $games);
            foreach ($paired as $game) {
                $spots = array_all($game->spots, static fn (int $spot) : bool => isset($to[$spot]))
                    ? array_map(static fn (int $spot) : int => $to[$spot], $game->spots)
                    : null;
                if (null === $spots || !isset($free[$key = self::key($spots)]) || [] === $free[$key]) {
                    $adjusted[$game->id] = null;
                    $lost[$game->id] = true;

                    continue;
                }
                array_shift($free[$key]);
                $adjusted[$game->id] = $game->atSpots($spots)->withEntrants($plan->entrantsAt($lineup, $spots));
            }
            $number = $state->nextNumber($group);
            foreach (array_merge(...array_values($free)) as $game) {
                $numbers[] = $number;
                $new[] = Game::at($plan, $group, $lineup, "{$group->id}-" . $number++, $game->spots)
                    ?? throw new InvalidPlanException('A game needs two or more spots.');
            }
            if ([] !== $numbers) {
                $gameNumbers[$group->id] = max($gameNumbers[$group->id] ?? 1, ...$numbers);
            }
        }

        return $this->assembled($finished, $lineups, $changes, $adjusted, $new, $lost, $gameNumbers, $taken);
    }

    /**
     * Where the entrants of a group are now. Their places only count if a game that has a result, or is cancelled, would
     * otherwise be somebody else's; without one, the games stay at their spots, as if the group had been filled like
     * this from the start.
     *
     * @param list<Game> $games those of the group
     *
     * @return array{array<int>,bool} the new spot of every old one that has one, and whether the group has as many spots
     *                                as before
     */
    private function places(array $games, Lineups $lineups, Group $group) : array {
        $before = $this->state->lineups->byGroup[$group->id];
        $lineup = $lineups->byGroup[$group->id];
        $sameSize = count($before) === count($lineup);
        if ($sameSize && !array_any(
            $games,
            fn (Game $game) : bool => (isset($this->state->results[$game->id]) || null !== $game->cancelReason)
                && $this->stays($game, $lineup)
                && $this->players($this->state->lineups, $game) !== $this->players($lineups, $game),
        )) {
            return [array_keys($before), true];
        }
        $to = [];
        foreach ($before as $spot => $id) {
            if (!$id instanceof OpenSpot) {
                $now = array_search($id, $lineup, true);
                if (false !== $now) {
                    $to[$spot] = $now;
                }
            }
        }
        if ($sameSize) {
            // Whoever is new takes over the games of one who left, at their own old spot if it's free
            $free = array_diff_key($lineup, array_flip($to));
            foreach (array_keys($before) as $spot) {
                if (!isset($to[$spot])) {
                    $now = array_key_exists($spot, $free) ? $spot : (int) array_key_first($free);
                    $to[$spot] = $now;
                    unset($free[$now]);
                }
            }
        }

        return [$to, $sameSize];
    }

    /**
     * @param list<int|OpenSpot|string> $lineup who is in the group now
     *
     * @return bool whether everybody of the game is still in the group
     */
    private function stays(Game $game, array $lineup) : bool {
        $before = $this->state->lineups->byGroup[$game->group];

        return array_all(
            $game->spots,
            static fn (int $spot) : bool => $before[$spot] instanceof OpenSpot || in_array($before[$spot], $lineup, true),
        );
    }

    /**
     * @return null|list<int> the spots that the entrants of the game, or those who have come in for them, have now, null
     *                        if one of them isn't in the group anymore, also if one of them has come in for another one
     */
    private function followed(Game $game, Lineups $lineups) : ?array {
        $lineup = $lineups->byGroup[$game->group];
        $spots = [];
        foreach ($game->spots as $spot) {
            // Nobody adds a game with an open spot
            $id = $this->state->lineups->byGroup[$game->group][$spot];
            assert(!$id instanceof OpenSpot);
            $now = array_search($id, $lineup, true);
            if (false === $now) {
                $by = $lineups->departures->replacedBy($id);
                $now = null === $by ? false : array_search($by, $lineup, true);
            }
            if (false === $now) {
                return null;
            }
            $spots[] = $now;
        }

        // A spot is in a game once
        return count(array_unique($spots)) < count($spots) ? null : $spots;
    }

    /**
     * @param null|Game $recorded the game whose result counts, if the spots of the given one have changed
     *
     * @return list<null|int|string> who plays in the game, null for an empty spot
     */
    private function players(Lineups $lineups, Game $game, ?Game $recorded = null) : array {
        return array_map(
            static fn (int|OpenSpot|string $id) : int|string|null => $id instanceof OpenSpot ? null : $id,
            $lineups->players($game, isset($this->state->results[($recorded ?? $game)->id])),
        );
    }

    /**
     * @param list<int> $spots
     */
    private static function key(array $spots) : string {
        sort($spots);

        return implode(' ', $spots);
    }

    /**
     * @param array<int,Finishing> $finished
     * @param list<Entry>          $changes
     * @param array<string,?Game>  $adjusted
     * @param list<Game>           $new
     * @param array<string,true>   $lost        ids of games whose results are gone
     * @param array<int>           $gameNumbers
     * @param array<list<int>>     $taken
     */
    private function assembled(
        array $finished,
        Lineups $lineups,
        array $changes,
        array $adjusted,
        array $new,
        array $lost,
        array $gameNumbers,
        array $taken,
    ) : State {
        $state = $this->state;
        $plan = $state->plan;
        $games = [];
        foreach ($state->games as $game) {
            $next = array_key_exists($game->id, $adjusted) ? $adjusted[$game->id] : $game;
            if (null !== $next) {
                $games[$game->id] = $next;
            }
        }
        foreach ($new as $game) {
            $games[$game->id] = $game;
        }
        // What finishing did is undone for the rounds that aren't finished anymore, as by reopening them
        foreach ($state->finished as $round => $done) {
            if (isset($finished[$round])) {
                continue;
            }
            foreach ($done->cancelled as $id) {
                if (isset($games[$id])) {
                    $games[$id] = $games[$id]->withCancelReason(null);
                }
            }
            foreach ($done->removed as [$game]) {
                $next = array_key_exists($game->id, $adjusted) ? $adjusted[$game->id] : $game;
                if (null !== $next && $plan->hasStarted($round, $finished)) {
                    $games[$next->id] = $next;
                }
            }
        }

        // The records of the rounds that stay finished, with their removed games where they are now
        $there = $games;
        $records = [];
        $stale = false;
        foreach ($state->finished as $round => $done) {
            if (!isset($finished[$round])) {
                $stale = true;

                continue;
            }
            $removed = [];
            foreach ($finished[$round]->removed as [$game, $after]) {
                $next = array_key_exists($game->id, $adjusted) ? $adjusted[$game->id] : $game;
                if (null !== $next) {
                    $removed[] = [$next, $after];
                    $there[$next->id] = $next;
                }
            }
            $records[$round] = [$removed, $stale];
        }
        $done = [];
        foreach ($finished as $round => $record) {
            // The order from before finishing doesn't fit if a round that was finished earlier isn't anymore
            [$removed, $stale] = $records[$round];
            $done[$round] = $record->withUndo(
                // A stopped game can be one that isn't played anyway by now, so that it isn't cancelled anymore
                array_values(array_filter($record->cancelled, static fn (string $id) : bool => null !== ($there[$id] ?? null)?->cancelReason)),
                array_map(
                    static fn (array $one) : array => [$one[0], $stale || !isset($there[$one[1] ?? '']) ? null : $one[1]],
                    $removed,
                ),
                $stale || null === $record->order
                    ? null
                    : array_values(array_filter($record->order, static fn (string $id) : bool => isset($there[$id]))),
            );
        }

        $gone = [];
        foreach ([...$state->games, ...array_values($this->removedGames())] as $game) {
            if (!isset($there[$game->id])) {
                $gone[$game->id] = true;
            }
        }
        $results = array_diff_key($state->results, $lost);

        return $state->with(
            games: array_values($games),
            results: $results,
            changes: $this->keptChanges($changes, $finished, $lineups, $there, $gone, $lost),
            gameNumbers: $gameNumbers,
            absent: array_intersect_key($state->absent, $results),
            finished: $done,
            taken: $taken,
        );
    }

    /**
     * @return array<string,Game> the deciding games that finishing the rounds removed, by id
     */
    private function removedGames() : array {
        $removed = [];
        foreach ($this->state->finished as $done) {
            foreach ($done->removed as [$game]) {
                $removed[$game->id] = $game;
            }
        }

        return $removed;
    }

    /**
     * @param list<Entry>          $changes
     * @param array<int,Finishing> $finished
     * @param array<Game>          $games    those there are, by id, also the removed deciding games
     * @param array<string,true>   $gone     ids of games that are gone
     * @param array<string,true>   $lost     ids of games whose results are gone
     *
     * @return list<Entry> those that stay
     */
    private function keptChanges(
        array $changes,
        array $finished,
        Lineups $lineups,
        array $games,
        array $gone,
        array $lost,
    ) : array {
        $plan = $this->state->plan;
        // A game that's played again is no longer one that stayed with whoever was replaced
        $changes = array_map(
            static fn (Entry $change) : Entry => $change instanceof ReplacementEntry ? $change->withoutKept($lost) : $change,
            $changes,
        );

        return array_values(
            array_filter(
                $changes,
                function (Entry $change) use ($plan, $finished, $lineups, $games, $gone, $lost) : bool {
                    if ($change instanceof CancellationEntry) {
                        return isset($games[$change->game]) && null !== $games[$change->game]->cancelReason;
                    }
                    if ($change instanceof AddedGameEntry || $change instanceof AddedDecidingGameEntry) {
                        return isset($games[$change->game]);
                    }
                    if ($change instanceof MovedGameEntry || $change instanceof CorrectionEntry) {
                        return !isset($gone[$change->game]);
                    }
                    if ($change instanceof PointsAdjustmentEntry) {
                        $round = $plan->roundOf($change->adjustment->group);

                        // Points stay with somebody who is still in the group, as long as its round has started
                        return !isset($this->dependents[$round])
                            || ($plan->hasStarted($round, $finished)
                                && in_array($change->adjustment->id(), $lineups->held($change->adjustment->group), true));
                    }
                    if (!$change instanceof OrderByHandEntry) {
                        return true;
                    }
                    $round = $change->order->round ?? $plan->roundOf((string) $change->order->group);
                    if (!isset($this->dependents[$round])) {
                        return true;
                    }
                    if (!$plan->hasStarted($round, $finished)) {
                        return false;
                    }
                    // An order was given for a table: not for one of others, nor for one whose games are played again
                    $groups = null === $change->order->group ? array_column($plan->rounds[$round]->groups, 'id') : [$change->order->group];
                    $held = array_merge([], ...array_map($lineups->held(...), $groups));

                    return array_all($change->order->ids(), static fn (int|string $id) : bool => in_array($id, $held, true))
                        && !array_any(
                            $this->state->games,
                            static fn (Game $game) : bool => isset($lost[$game->id]) && in_array($game->group, $groups, true),
                        );
                },
            )
        );
    }

    /**
     * Orders the games anew where finishing a round would.
     */
    private function ordered(State $moved) : State {
        $state = $this->state;
        $plan = $state->plan;
        $ids = array_column($state->games, 'id');
        $new = array_column($moved->games, 'id');
        // While there are the same games, their order only changes where finishing a round would change it: with
        // categories in parallel, once others are in them
        if (
            [] === array_diff($ids, $new) && [] === array_diff($new, $ids)
            && (!$plan->parallelCategories || array_all(
                $plan->groups,
                static fn (Group $group) : bool => $moved->lineups->byGroup[$group->id] === $state->lineups->byGroup[$group->id],
            ))
        ) {
            return $moved;
        }

        return $moved->with(
            games: new Schedule($moved)->arrangedAnew($moved->finished, [], $moved->games, $moved->moves),
        );
    }
}
