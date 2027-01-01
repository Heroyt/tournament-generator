<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidTableException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Ranking\GotFurther;
use TournamentGenerator\Ranking\HowFar;
use TournamentGenerator\Ranking\Ranker;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Round;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;

/**
 * The tables of a tournament, calculated from its results: of groups, over several groups and across the groups of a
 * round, and with them how far each group is.
 *
 * @internal
 */
final readonly class TableBuilder
{
    public function __construct(private State $state) {}

    public function of(Group $group) : Table {
        return $this->ofGroups([$group])[$group->id];
    }

    /**
     * The tables of several groups, going through the games only once.
     *
     * @param array<Group> $groups
     * @param bool         $byHand   whether the orders by hand apply; without them a table says who is level when it
     *                               comes to settling
     * @param bool         $deciding whether the deciding games separate anybody
     *
     * @return array<Table> by the id of the group, in the order of the given groups
     */
    public function ofGroups(array $groups, bool $byHand = true, bool $deciding = true) : array {
        // A rule of the plan can hold another object of a group, as of the plan before it was changed
        $groups = array_map(fn (Group $group) : Group => $this->state->plan->groups[$group->id], $groups);
        $played = [];
        foreach ($groups as $group) {
            $played[$group->id] = [];
        }
        foreach ($this->state->games as $game) {
            if (isset($played[$game->group], $this->state->counted[$game->id])) {
                $played[$game->group][] = $game;
            }
        }

        $tables = [];
        foreach ($groups as $group) {
            $games = $decidingGames = [];
            foreach ($played[$group->id] as $game) {
                if (!$game->deciding) {
                    $games[] = $game;
                } elseif ($deciding) {
                    $decidingGames[] = $game;
                }
            }
            $orders = $byHand
                ? array_values(array_filter($this->state->orders, static fn (OrderByHand $order) : bool => $order->group === $group->id))
                : [];
            $ids = $this->state->members($group->id);
            [$marks, $behind] = $this->leavers([$group], $ids);
            $ranker = new Ranker(
                [$group->id => $group],
                $this->state->seed,
                array_map($this->state->plan->entrant(...), $ids),
                $ids,
                $games,
                $this->state->counted,
                $decidingGames,
                marks: $marks,
                behind: $behind,
                adjusted: $this->adjusted([$group->id => $group]),
            );
            $tables[$group->id] = new Table($ranker->rows($group->rankingRules ?? $this->state->plan->rankingRules, $orders));
        }

        return $tables;
    }

    /**
     * The table over several groups, see Tournament::tableOver().
     *
     * @param null|array<Group|int|string>|Category|Round $over
     * @param null|array<RankingRule>                     $rankingRules
     */
    public function over(Round|Category|array|int|string|null $over, ?array $rankingRules) : Table {
        if ([] === $rankingRules) {
            throw new InvalidTableException('A table needs at least one ranking rule, or none to use those of the plan.');
        }
        $plan = $this->state->plan;
        // An id is that of a category or of a single group
        if (is_int($over) || is_string($over)) {
            $over = $plan->hasCategory($over) ? $plan->category($over) : [$over];
        }
        if (null === $rankingRules && (null === $over || $over instanceof Category)) {
            $rankingRules = $plan->rankingRules;
            if (!array_any($rankingRules, static fn (RankingRule $rule) : bool => $rule instanceof GotFurther)) {
                array_unshift($rankingRules, new GotFurther());
            }
        }
        if (null === $over) {
            $groups = $plan->groups;
        } else {
            if ($over instanceof Category) {
                $over = array_merge(
                    ...array_map(static fn (Round $round) : array => $round->groups, $plan->category($over)->rounds),
                );
            }
            $chosen = [];
            foreach ($over instanceof Round ? $over->groups : $over as $given) {
                $group = $this->state->group($given);
                if (isset($chosen[$group->id])) {
                    throw new InvalidTableException(
                        sprintf('A table over several groups names group %s twice.', Id::shown($group->id))
                    );
                }
                $chosen[$group->id] = $group;
            }
            if ([] === $chosen) {
                throw new InvalidTableException('A table over several groups needs at least one group.');
            }
            $groups = array_intersect_key($plan->groups, $chosen);
        }

        return $this->rankedOver($groups, array_values($rankingRules ?? $plan->rankingRules));
    }

    /**
     * Ranks rows that entrants of different groups of a round have in their tables, by the ranking rules of the plan
     * and then by orders by hand.
     *
     * @param list<TableRow>    $rows   those who stay level keep this order
     * @param list<OrderByHand> $orders those to apply
     *
     * @return list<TableRow>
     */
    public function across(int $round, array $rows, array $orders) : array {
        if ([] === $rows) {
            return [];
        }
        $plan = $this->state->plan;
        $places = [];
        foreach ($plan->rounds[$round]->groups as $group) {
            foreach ($this->state->members($group->id) as $id) {
                $places[spl_object_id($plan->entrant($id))] = [$group->id, $id];
            }
        }
        $entrants = $ids = $groupOf = $groups = $unranked = [];
        foreach ($rows as $row) {
            [$group, $ids[]] = $places[spl_object_id($row->entrant)];
            $groupOf[] = $group;
            $groups[$group] = $plan->groups[$group];
            $entrants[] = $row->entrant;
            $unranked[] = $row->ranked(1, null);
        }
        $ranker = new Ranker($groups, $this->state->seed, $entrants, $ids, groupOf: $groupOf);

        return $ranker->ranked($unranked, $plan->rankingRules, $orders);
    }

    /**
     * @param array<Group>      $groups       by id, in the order of the plan
     * @param list<RankingRule> $rankingRules
     */
    private function rankedOver(array $groups, array $rankingRules) : Table {
        $plan = $this->state->plan;
        $known = [];
        foreach ($groups as $group) {
            foreach ($this->state->members($group->id) as $id) {
                $known[$id] ??= [$id, $group->id];
            }
        }
        $ids = array_column($known, 0);
        $entrants = array_map($plan->entrant(...), $ids);
        // Who got how far is a matter of more than the groups the table is over. The furthest group comes last
        $last = [];
        foreach ($plan->groupsReachedFrom($groups) as $group) {
            foreach ($this->state->members($group->id) as $id) {
                $last[$id] = $group->id;
            }
        }
        $standings = $tables = [];
        if (array_any($rankingRules, static fn (RankingRule $rule) : bool => $rule instanceof GotFurther)) {
            $lastGroups = [];
            foreach ($ids as $id) {
                $lastGroups[$last[$id]] = $plan->groups[$last[$id]];
            }
            $tables = $this->ofGroups($lastGroups);
            $ranks = [];
            foreach ($tables as $group => $table) {
                foreach ($table->rows as $row) {
                    $ranks[$group][spl_object_id($row->entrant)] = $row->rank;
                }
            }
            foreach ($ids as $i => $id) {
                $standings[] = [$last[$id], $ranks[$last[$id]][spl_object_id($entrants[$i])]];
            }
        }
        // Only worked out if a rule asks for it, and only once
        $progress = null;
        $howFar = function () use (&$progress, $ids, $last, $tables) : array {
            if (null === $progress) {
                $far = $this->howFar($tables);
                $progress = array_map(static fn (int|string $id) : int => $far[$last[$id]], $ids);
            }

            return $progress;
        };
        $games = [];
        foreach ($this->state->games as $game) {
            if (!$game->deciding && isset($groups[$game->group], $this->state->counted[$game->id])) {
                $games[] = $game;
            }
        }
        [$marks, $behind] = $this->leavers($groups, $ids);
        $ranker = new Ranker(
            $groups,
            $this->state->seed,
            $entrants,
            $ids,
            $games,
            $this->state->counted,
            groupOf: array_column($known, 1),
            progress: $howFar,
            standings: $standings,
            marks: $marks,
            behind: $behind,
            adjusted: $this->adjusted($groups),
        );

        return new Table($ranker->rows($rankingRules));
    }

    /**
     * Who has left, as the tables of these groups show it. Somebody has left if they withdrew while the round of the
     * last of these groups that they're in wasn't finished, or gave their spot in it to another one, also if they've
     * come back for somebody else since.
     *
     * @param array<Group>     $groups in the order of the plan
     * @param list<int|string> $ids    of those in them
     *
     * @return array{array<int,array{bool,?Entrant,?Entrant}>,array<int,true>} what the rows say, see marks(), and who
     *                                                                         comes after those they're level with, both
     *                                                                         by the object of the entrant
     */
    private function leavers(array $groups, array $ids) : array {
        $marks = $this->marks($ids);
        $departures = $this->state->lineups->departures;
        if ($departures->isEmpty()) {
            return [$marks, []];
        }
        $behind = $holders = [];
        foreach ($groups as $group) {
            $round = $this->state->plan->roundOf($group->id);
            foreach ($this->state->lineups->known($group->id) as $id) {
                $object = spl_object_id($this->state->plan->entrant($id));
                unset($behind[$object], $holders[$object]);
                if ($departures->hasWithdrawnDuring($id, $round)) {
                    $behind[$object] = true;
                }
            }
            // Who played from a spot that's somebody else's now has left the group
            foreach ($this->state->formerMembers($group->id) as [$id, $holder]) {
                $object = spl_object_id($this->state->plan->entrant($id));
                $behind[$object] = true;
                $holders[$object] = $holder;
            }
        }
        foreach ($holders as $object => $holder) {
            [$withdrawn, $replaces, $replacedBy] = $marks[$object] ?? [false, null, null];
            $marks[$object] = [$withdrawn, $replaces, $replacedBy ?? $this->state->plan->entrant($holder)];
        }

        return [$marks, $behind];
    }

    /**
     * @param array<Group> $groups by id
     *
     * @return array<int,int> the points added or taken by hand in these groups, by the object of the entrant
     */
    private function adjusted(array $groups) : array {
        $points = [];
        foreach ($this->state->changes as $place => $entry) {
            if (!$entry instanceof PointsAdjustmentEntry || !isset($groups[$entry->adjustment->group])) {
                continue;
            }
            $change = $entry->adjustment;
            // They go with the results to whoever takes those over
            $id = $this->state->lineups->departures->takenOver(
                $change->id(),
                $this->state->plan->roundOf($change->group),
                $place,
            );
            $object = spl_object_id($this->state->plan->entrant($id));
            $points[$object] = ($points[$object] ?? 0) + $change->points;
        }

        return $points;
    }

    /**
     * What the rows of these say about withdrawals and replacements.
     *
     * @param list<int|string> $ids
     *
     * @return array<int,array{bool,?Entrant,?Entrant}> see Ranker
     */
    private function marks(array $ids) : array {
        $departures = $this->state->lineups->departures;
        if ($departures->isEmpty()) {
            return [];
        }
        $entrant = fn (int|string|null $id) : ?Entrant => null === $id ? null : $this->state->plan->entrant($id);
        $marks = [];
        foreach ($ids as $id) {
            $marks[spl_object_id($this->state->plan->entrant($id))] = [
                null !== $departures->withdrawalOf($id),
                $entrant($departures->replacing($id)),
                $entrant($departures->replacedBy($id)),
            ];
        }

        return $marks;
    }

    /**
     * @param array<Table> $tables those that are there already, by the id of the group
     *
     * @return array<int> how far each group is, by id, the higher the further, see HowFar
     */
    private function howFar(array $tables) : array {
        $plan = $this->state->plan;
        $missing = [];
        foreach ($this->state->finished as $round => $done) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if (!isset($tables[$group->id])) {
                    $missing[] = $group;
                }
            }
        }
        $tables += $this->ofGroups($missing);

        $places = [];
        $reselection = new Reselection($this->state);
        $corrected = $reselection->correctedRounds();
        foreach ($this->state->finished as $round => $done) {
            // The order of a table is the one in which its entrants moved on, however its ties were settled
            $placeOf = [];
            foreach ($plan->rounds[$round]->groups as $group) {
                foreach ($tables[$group->id]->rows as $position => $row) {
                    $placeOf[spl_object_id($row->entrant)] = [$group->id, $position];
                }
            }
            // After a correction that kept the later rounds, who moved on and the order of the table don't agree. Which
            // group is further follows from the table, who is in it from what was played
            $moved = (isset($corrected[$round]) ? $reselection->byTable($round) : null) ?? $done->moved;
            foreach ($plan->progressions->rulesAfter($round) as $n => [$group]) {
                foreach ($moved[$n] as $id) {
                    $places[$group->id][] = $placeOf[spl_object_id($plan->entrant($id))];
                }
            }
        }

        return HowFar::of($plan->steps(), $places);
    }
}
