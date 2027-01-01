<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Pairing\JoinablePairing;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Rest;

/**
 * Changing who plays in a group of the current rounds: a late entrant joins it, or is removed from it again. The group
 * and what depends on its size in later rounds get or lose games; the games there are keep their ids.
 *
 * @internal
 */
final readonly class LineupChanges
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::addLateEntrant().
     */
    public function join(Group|int|string $group, Entrant|int|string $entrant) : State {
        $group = $this->state->group($group);
        $round = $this->state->plan->roundOf($group->id);
        $name = Id::shown($group->id);
        $given = IdentifiedEntrant::of($entrant);
        $id = $given->id();
        $this->refuseOtherThanCurrent($group, $id);
        if (is_string($id) && 1 !== preg_match('//u', $id)) {
            throw new InvalidLineupChangeException(
                sprintf('Group %s: the id of an entrant has to be valid UTF-8 text, not the bytes %s.', $name, bin2hex($id)),
                LineupRefusal::InvalidEntrant,
                $group->id,
                [$id],
            );
        }
        foreach ($this->state->plan->groups as $otherGroup) {
            // Also who played there and was replaced
            $known = Id::among($this->state->members($otherGroup->id), $id);
            if (null === $known) {
                continue;
            }
            $id = $known;
            if ($this->state->plan->roundOf($otherGroup->id) === $round) {
                throw new InvalidLineupChangeException(
                    sprintf(
                        $otherGroup === $group
                            ? 'Group %s already has the entrant %s.'
                            : 'Group %1$s can\'t take the entrant %2$s, who plays in group %3$s of the same round. An entrant '
                            . 'plays in one group of a round.',
                        $name,
                        Id::shown($id),
                        Id::shown($otherGroup->id),
                    ),
                    LineupRefusal::AlreadyInRound,
                    $group->id,
                    [$id],
                    $otherGroup->id,
                );
            }
        }
        $this->refuseLeft($group, $id);
        $this->refuseTwiceLater($group, $id);
        if (!$group->pairing instanceof JoinablePairing) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Nobody can join group %s: its pairing %s doesn\'t implement %s, which says which games a late '
                    . 'entrant gets. Let the pairing implement it, or start another group for the entrant by hand.',
                    $name,
                    $group->pairing::class,
                    JoinablePairing::class,
                ),
                LineupRefusal::NotJoinable,
                $group->id,
                [$id],
            );
        }

        try {
            $plan = $this->state->plan->withLateEntrant($group->id, new IdentifiedEntrant($id, $given->entrant));
        } catch (InvalidPlanException $e) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s can\'t be joined, the plan with one more doesn\'t work: %s Another group of the round '
                    . 'may still take the entrant.',
                    $name,
                    $e->getMessage(),
                ),
                LineupRefusal::Plan,
                $group->id,
                [$id],
                previous: $e,
            );
        }
        $twice = $this->certainTwice($plan, [$group], $id);
        if (null !== $twice) {
            [$has, , $later] = $twice;

            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s can\'t take the entrant %s, who plays in group %s: everybody of both groups moves into %s, '
                    . 'so they would be in it twice. Take another entrant, or change the rules of that round with '
                    . 'changePlan() first.',
                    $name,
                    Id::shown($id),
                    Id::shown($has->id),
                    $plan->roundName($later),
                ),
                LineupRefusal::InLaterRound,
                $group->id,
                [$id],
                $has->id,
            );
        }
        $joined = $this->reshaped($plan, $group, $id);

        return $joined->with(changes: [...$joined->changes, new LateEntrantEntry(new LateEntrant($group->id, $plan->entrant($id), $id))]);
    }

    /**
     * See Tournament::removeLateEntrant().
     */
    public function remove(Group|int|string $group, Entrant|int|string $entrant) : State {
        $group = $this->state->group($group);
        $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
        $this->refuseOtherThanCurrent($group, $given);
        $name = Id::shown($group->id);
        $late = array_map(
            static fn (IdentifiedEntrant $one) : int|string => $one->id(),
            $this->state->plan->lateEntrants($group->id),
        );
        $id = Id::among($late, $given);
        if (null === $id) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s has no late entrant %s. Only somebody who joined with addLateEntrant() can be removed.',
                    $name,
                    Id::shown($given),
                ),
                LineupRefusal::NotLateEntrant,
                $group->id,
                [$given],
            );
        }
        $last = $late[count($late) - 1];
        if ($last !== $id) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s: the entrant %s joined after %s and has to be removed first.',
                    $name,
                    Id::shown($last),
                    Id::shown($id),
                ),
                LineupRefusal::JoinedSince,
                $group->id,
                [$last],
            );
        }
        $this->refuseLeft($group, $id);
        // The one who joined last has the last spot
        $spot = count($this->state->lineups->byGroup[$group->id]) - 1;
        // Replaced and back for another one since, so the spot they joined with is somebody else's
        $holder = $this->state->lineups->byGroup[$group->id][$spot];
        if ($holder !== $id) {
            assert(!$holder instanceof OpenSpot);

            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s: the spot that the entrant %s joined with is %s\'s since a replacement, so it can\'t be '
                    . 'removed. Withdraw %3$s instead.',
                    $name,
                    Id::shown($id),
                    Id::shown($holder),
                ),
                LineupRefusal::Replaced,
                $group->id,
                [$holder],
            );
        }
        $own = array_values(
            array_filter($this->state->games($group), static fn (Game $game) : bool => in_array($spot, $game->spots, true))
        );
        $played = array_values(
            array_filter(
                $own,
                fn (Game $game) : bool => isset($this->state->results[$game->id]) && !$game->isDeleted(),
            )
        );
        if ([] !== $played) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s: the entrant %s has results in %s and can\'t be removed. Remove the results with '
                    . 'removeResult() first.',
                    $name,
                    Id::shown($id),
                    Id::ofGames($played),
                ),
                LineupRefusal::HasResult,
                $group->id,
                [$id],
                games: $played,
            );
        }
        $byHand = array_values(array_filter($own, static fn (Game $game) : bool => $game->added || $game->deciding));
        if ([] !== $byHand) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s: games were added by hand for the entrant %s: %s. Remove them with removeGame() or '
                    . 'removeDecidingGame() first.',
                    $name,
                    Id::shown($id),
                    Id::ofGames($byHand),
                ),
                LineupRefusal::ChangedByHand,
                $group->id,
                [$id],
                games: $byHand,
            );
        }

        $round = $this->state->plan->roundOf($group->id);
        $departures = $this->state->lineups->departures;
        $adjustments = array_filter(
            $this->state->changes,
            static fn (Entry $change, int $place) : bool => $change instanceof PointsAdjustmentEntry
                && $change->adjustment->group === $group->id
                && $departures->takenOver($change->adjustment->id(), $round, $place) === $id,
            ARRAY_FILTER_USE_BOTH,
        );
        if ([] !== $adjustments) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'Group %s: points were added or taken by hand for the entrant %s. Take them back with '
                    . 'removeAdjustment() first.',
                    $name,
                    Id::shown($id),
                ),
                LineupRefusal::ChangedByHand,
                $group->id,
                [$id],
            );
        }

        try {
            $plan = $this->state->plan->withoutLateEntrant($group->id);
        } catch (InvalidPlanException $e) {
            throw new InvalidLineupChangeException(
                sprintf(
                    'The entrant %s can\'t be removed from group %s, the plan without it doesn\'t work: %s',
                    Id::shown($id),
                    $name,
                    $e->getMessage(),
                ),
                LineupRefusal::Plan,
                $group->id,
                [$id],
                previous: $e,
            );
        }
        // Before the games change: an order that names them can't be kept, as nobody may be left with its ids
        $kept = array_values(
            array_filter(
                $this->state->changes,
                fn (Entry $change, int $place) : bool => match (true) {
                    $change instanceof LateEntrantEntry => !$change->late->isOf($group->id, $id),
                    $change instanceof OrderByHandEntry => ($change->order->round ?? $this->state->plan->roundOf((string) $change->order->group)) !== $round
                        || !$this->state->names($change->order, $place, $id),
                    default                             => true,
                },
                ARRAY_FILTER_USE_BOTH,
            )
        );

        return new self($this->state->with(changes: $kept))->reshaped($plan, $group, $id);
    }

    /**
     * The state with another plan of the same groups, one with other late entrants: groups whose number of spots is
     * another one get or lose games. A group of a current round is joined or left: its pairing says which games are new,
     * and those with spots that are gone are removed. A group of a later round is paired again, as its pairing would do
     * in a new tournament, and the games it had that are among them stay as they were.
     *
     * The changes keep all entries but those of removed games, the late entrants are added or removed by the caller.
     *
     * @param null|Group      $target  the group that's being joined or left, for messages
     * @param null|int|string $entrant its id
     *
     * @throws InvalidLineupChangeException if a pairing or the size of the tournament doesn't allow it
     */
    public function reshaped(Plan $plan, ?Group $target = null, int|string|null $entrant = null) : State {
        $state = $this->state;
        $lineups = new Lineups($plan, $state->finished, $state->changes)->byGroup;
        // Without games, which have their spots as they were numbered before
        $next = $state->with(plan: $plan, games: []);
        $schedule = new Schedule($next);
        $games = $state->games;
        $removed = $new = [];
        $gameNumbers = $state->gameNumbers;
        foreach ($plan->groups as $group) {
            $old = $state->lineups->byGroup[$group->id];
            $lineup = $lineups[$group->id];
            $gone = $state->plan->progressions->spotsNotIn($plan->progressions, $group, count($old));
            $added = $plan->progressions->spotsNotIn($state->plan->progressions, $group, count($lineup));
            $round = $plan->roundOf($group->id);
            $started = $state->hasStarted($round);
            // Open groups get their games when their round starts
            if (([] === $gone && [] === $added) || (!$started && $plan->progressions->isOpen($group->id))) {
                continue;
            }
            $kept = $lost = [];
            foreach ($state->games($group) as $game) {
                if ([] !== array_intersect($game->spots, $gone)) {
                    $lost[$game->id] = $game;

                    continue;
                }
                $kept[$game->id] = $game->atSpots(self::moved($game->spots, $gone, $added));
            }
            $number = $state->nextNumber($group);

            try {
                if ($started) {
                    $own = [] === $added ? [] : $schedule->joining($group, $lineup, $added, array_values($kept), $number);
                } else {
                    [$unpaired, $own] = $schedule->pairedAgain($group, $lineup, array_values($kept), $number);
                    foreach ($unpaired as $game) {
                        $lost[$game->id] = $game;
                        unset($kept[$game->id]);
                    }
                }
            } catch (InvalidPlanException $e) {
                throw $this->refusedByPairing($e, $plan, $group, $target, $entrant);
            }
            if ($number + count($own) - 1 > Limits::GAME_NUMBER) {
                throw new InvalidLineupChangeException(
                    sprintf(
                        'Group %s: the numbers of its games are used up, %d is the highest one.',
                        Id::shown($group->id),
                        Limits::GAME_NUMBER,
                    ),
                    LineupRefusal::TooManyGames,
                    $target->id ?? $group->id,
                    null === $entrant ? [] : [$entrant],
                );
            }
            // Numbers of games that are gone are never used again
            if ([] !== $lost || isset($gameNumbers[$group->id])) {
                $gameNumbers[$group->id] = max(
                    1,
                    $gameNumbers[$group->id] ?? 1,
                    ...array_map(static fn (Game $game) : int => $game->number(), array_values([...$lost, ...$kept, ...$own])),
                );
            }
            $games = array_values(
                array_map(
                    static fn (Game $game) : Game => $kept[$game->id] ?? $game,
                    array_filter($games, static fn (Game $game) : bool => !isset($lost[$game->id])),
                )
            );
            array_push($removed, ...array_values($lost));
            if ([] !== $own) {
                $new[] = [$own, $round];
            }
        }
        // The same games, now with whoever has their spots
        $games = array_map(
            static function (Game $game) use ($plan, $lineups) : Game {
                $entrants = $plan->entrantsAt($lineups[$game->group], $game->spots);

                return $entrants === $game->entrants ? $game : $game->withEntrants($entrants);
            },
            $games,
        );
        foreach ($new as [$own, $round]) {
            $games = $schedule->spreading($games, $own, $round);
        }

        try {
            Limits::refuseTooMany($games);
        } catch (InvalidPlanException $e) {
            throw new InvalidLineupChangeException(
                "The tournament would get too large. {$e->getMessage()}",
                LineupRefusal::TooManyGames,
                $target->id ?? '',
                null === $entrant ? [] : [$entrant],
                previous: $e,
            );
        }
        $changes = array_map(
            static fn (Entry $change) : Entry => $change instanceof OrderByHandEntry ? $change->of($plan) : $change,
            $next->changesWithout(...$removed),
        );

        return $next->with(games: $games, changes: $changes, gameNumbers: $gameNumbers);
    }

    /**
     * @param list<int> $spots of a game, none of them gone
     * @param list<int> $gone  spots of the old group that aren't there anymore
     * @param list<int> $added spots of the new group that weren't there, ascending
     *
     * @return list<int> where the same ones are now
     */
    private static function moved(array $spots, array $gone, array $added) : array {
        return array_map(
            static function (int $spot) use ($gone, $added) : int {
                $spot -= count(array_filter($gone, static fn (int $other) : bool => $other < $spot));
                foreach ($added as $other) {
                    if ($other <= $spot) {
                        ++$spot;
                    }
                }

                return $spot;
            },
            $spots,
        );
    }

    private function refusedByPairing(
        InvalidPlanException $e,
        Plan $plan,
        Group $group,
        ?Group $target,
        int|string|null $entrant,
    ) : InvalidLineupChangeException {
        $later = null !== $target && $target !== $group;
        $round = $plan->roundName($plan->roundOf($group->id));
        $problem = match (true) {
            null === $target => sprintf('Group %s in %s can\'t be paired again.', Id::shown($group->id), $round),
            $later           => sprintf(
                'Group %s can\'t be joined, group %s in %s would have one more entrant then.',
                Id::shown($target->id),
                Id::shown($group->id),
                $round,
            ),
            default          => sprintf('Group %s can\'t be joined.', Id::shown($group->id)),
        };

        return new InvalidLineupChangeException(
            "{$problem} {$e->getMessage()}",
            LineupRefusal::Pairing,
            $target->id ?? $group->id,
            null === $entrant ? [] : [$entrant],
            $later ? $group->id : null,
            previous: $e,
        );
    }

    private function refuseOtherThanCurrent(Group $group, int|string $entrant) : void {
        $closed = $this->state->notPlayed($group);
        if (null === $closed) {
            return;
        }
        [$finished, $where] = $closed;

        throw new InvalidLineupChangeException(
            $where . ($finished ? '.' : '') . ' Entrants can only join or leave groups of rounds that are being played.',
            $finished ? LineupRefusal::RoundFinished : LineupRefusal::RoundNotStarted,
            $group->id,
            [$entrant],
        );
    }

    /**
     * Whoever has left doesn't come back by joining a group, and neither is somebody removed who has.
     */
    private function refuseLeft(Group $group, int|string $entrant) : void {
        $departures = $this->state->lineups->departures;
        $id = $departures->find($entrant);
        if (null === $id) {
            return;
        }
        $by = $departures->replacedBy($id);

        throw new InvalidLineupChangeException(
            null === $by
                ? sprintf(
                    'Group %s: the entrant %s has withdrawn. Undo that with restoreEntrant() first.',
                    Id::shown($group->id),
                    Id::shown($id),
                )
                : sprintf(
                    'Group %s: the entrant %s has been replaced by %s, who has their spots. Withdraw or replace %s '
                    . 'instead.',
                    Id::shown($group->id),
                    Id::shown($id),
                    Id::shown($by),
                    Id::shown($by),
                ),
            null === $by ? LineupRefusal::Withdrawn : LineupRefusal::Replaced,
            $group->id,
            null === $by ? [$id] : [$by],
        );
    }

    /**
     * A place in a round that hasn't started, of somebody who is to get into one of the groups, which a rule could give
     * a second one there, as the groups lead to it.
     *
     * @param list<Group> $from those they're getting into
     *
     * @return null|array{Group,Group,int} the group with the place, the group of that round the others lead to, and the
     *                                     index of the round
     */
    public function placeLater(array $from, int|string $entrant) : ?array {
        $plan = $this->state->plan;
        // The groups that somebody from these ones can get to, and those among them that a rule takes somebody into
        $reached = $led = [];
        foreach ($from as $group) {
            $reached[$group->id] = true;
        }
        foreach ($plan->progressions->waiting->order as $round) {
            foreach ($plan->rounds[$round]->groups as $other) {
                foreach ($other->entries as $entry) {
                    if (
                        $entry instanceof ProgressionRule
                        && array_any($entry->sources(), static fn (Group $source) : bool => isset($reached[$source->id]))
                    ) {
                        $reached[$other->id] = $led[$other->id] = true;
                    }
                }
            }
        }
        foreach ($plan->rounds as $number => $round) {
            if ($this->state->hasStarted($number)) {
                continue;
            }
            $has = array_find(
                $round->groups,
                fn (Group $other) : bool => in_array($entrant, $this->state->lineups->known($other->id), true),
            );
            $into = array_find($round->groups, static fn (Group $other) : bool => isset($led[$other->id]));
            if (null !== $has && null !== $into) {
                return [$has, $into, $number];
            }
        }

        return null;
    }

    /**
     * A round that the entrant is certain to get into twice: everybody moves there from a group they play in, and from
     * one of those they're getting into. Only categories in parallel have somebody play in two groups.
     *
     * @param Plan        $plan with the entrant counted in the groups they're getting into
     * @param list<Group> $into those they're getting into
     *
     * @return null|array{Group,Group,int} the group they play in, the one they're getting into and the index of the round
     */
    public function certainTwice(Plan $plan, array $into, int|string $entrant) : ?array {
        if (!$plan->parallelCategories) {
            return null;
        }
        $lineups = new Lineups($plan, $this->state->finished, $this->state->changes)->byGroup;
        foreach ($this->state->current as $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if (!in_array($entrant, $this->state->lineups->known($group->id), true)) {
                    continue;
                }
                $reached = self::certainRounds($plan, $group, $lineups);
                foreach ($into as $other) {
                    if ($plan->roundOf($other->id) === $round) {
                        continue;
                    }
                    $both = array_key_first(array_intersect_key(self::certainRounds($plan, $other, $lineups), $reached));
                    if (null !== $both) {
                        return [$group, $other, $both];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     *
     * @return array<int,true> the later rounds that everybody of the group gets into, whatever the results are
     */
    private static function certainRounds(Plan $plan, Group $group, array $lineups) : array {
        if ($plan->progressions->isOpen($group->id)) {
            return [];
        }
        // By round: how many its rules take from the group, whether one takes the rest, and which groups take from it
        $taken = $rest = $takers = [];
        foreach ($plan->rounds as $number => $round) {
            foreach ($round->groups as $other) {
                foreach ($other->entries as $i => $rule) {
                    if (!$rule instanceof ProgressionRule || !array_any(
                        $rule->sources(),
                        static fn (Group $source) : bool => $source->id === $group->id,
                    )) {
                        continue;
                    }
                    $takers[$number][$other->id] = $other;
                    $taken[$number] ??= 0;
                    if ($rule instanceof Rest) {
                        $rest[$number] = true;
                    } elseif (1 === count($rule->sources())) {
                        $taken[$number] += $plan->progressions->count($other, $i) ?? 0;
                    }
                }
            }
        }
        $certain = [];
        foreach ($taken as $number => $count) {
            // The rest and the rules beside it take everybody, if no other round takes anybody
            if ($count < count($lineups[$group->id]) && !(isset($rest[$number]) && 1 === count($taken))) {
                continue;
            }
            $certain[$number] = true;
            // And from there on, what's certain from every group they can be in
            $further = null;
            foreach ($takers[$number] as $taker) {
                $own = self::certainRounds($plan, $taker, $lineups);
                $further = null === $further ? $own : array_intersect_key($further, $own);
            }
            $certain += $further;
        }

        return $certain;
    }

    /**
     * Refuses an entrant with a place in a later round that a rule could give a second one, as the round they're joining
     * leads there.
     */
    private function refuseTwiceLater(Group $group, int|string $entrant) : void {
        $place = $this->placeLater([$group], $entrant);
        if (null === $place) {
            return;
        }
        [$has, $into, $number] = $place;

        throw new InvalidLineupChangeException(
            sprintf(
                'Group %s can\'t take the entrant %s, who already has a place in group %s in %s: a rule of group %s '
                . 'could give them a second one there. Only a group that doesn\'t lead there can take them.',
                Id::shown($group->id),
                Id::shown($entrant),
                Id::shown($has->id),
                $this->state->plan->roundName($number),
                Id::shown($into->id),
            ),
            LineupRefusal::InLaterRound,
            $group->id,
            [$entrant],
            $has->id,
        );
    }
}
