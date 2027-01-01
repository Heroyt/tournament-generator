<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\PlanChangeRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Progression\Selection;
use TournamentGenerator\Rules;
use TournamentGenerator\Table;

/**
 * Takes another plan for a running tournament: what has started stays as it is, and the rest is made anew where it
 * differs. Groups are recognised by their ids. Entrants the tournament has keep their objects, the new plan brings
 * those of the new ones.
 *
 * @internal
 */
final readonly class PlanChanges
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::changePlan().
     */
    public function change(Plan $given, bool $dropChanges) : State {
        $state = $this->state;
        $old = $state->plan;
        // The plan of a tournament counts its late entrants, a plan as it's made doesn't
        $new = $given->withRounds(...([] === $given->categories ? $given->rounds : $given->categories));
        $before = self::data($old);
        $after = self::data($new);
        $rankingRules = $before['rankingRules'] !== $after['rankingRules'];
        if ($rankingRules && [] !== $state->finished) {
            throw new InvalidPlanChangeException(
                sprintf(
                    "The ranking rules of the plan can't change anymore: %s is finished, and its tables and who moved "
                    . 'on came from them. Keep those of the plan, and give new groups rules of their own.',
                    $old->roundName((int) array_key_first($state->finished)),
                ),
                PlanChangeRefusal::RankingRules,
            );
        }
        $gameOrder = $before['gameOrder'] !== $after['gameOrder'];
        $parallel = $old->parallelCategories !== $new->parallelCategories;

        [$map, $finished] = $this->startedRounds($new);
        [$plan, $gone] = $this->withEntrantsOfTheTournament($new);
        // A correction of a reopened round can name somebody whom the tournament doesn't know anymore, and goes then
        $changes = array_values(
            array_filter(
                $this->renumbered($plan, $map),
                static fn (Entry $change) : bool => !$change instanceof CorrectionEntry || $change->isKnownTo($plan),
            )
        );
        $frozen = [];
        foreach ($map as $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                $frozen[$group->id] = true;
            }
        }
        // Before anybody is placed: what the new plan names anew is part of who has which spot
        if ($before !== $after) {
            $changes[] = $this->record(
                $plan,
                array_keys($finished),
                $rankingRules,
                $gameOrder,
                $parallel,
                $gone,
                $this->namedAgain($plan, $frozen),
            );
        }
        $done = $this->finishedRounds($plan, $map, $finished, $changes);

        $lineups = new Lineups($plan, $done, $changes)->byGroup;
        foreach ($map as $was => $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if (self::spots($lineups[$group->id]) !== self::spots($state->lineups->byGroup[$group->id])) {
                    throw $this->refusedAsStarted(
                        $old->roundName($was),
                        $was,
                        sprintf('other entrants would move into group %s', Id::shown($group->id)),
                        [$group->id],
                    );
                }
            }
        }
        $this->refuseDuplicates($plan, $done, $changes, $lineups);
        $this->refuseNewSpotsForLeft($plan, $frozen);

        return $this->paired($plan, $done, $changes, $lineups, $frozen, $dropChanges, $gameOrder || $parallel);
    }

    /**
     * Finds every started round again: at the same place of its category, with the same groups.
     *
     * @return array{array<int,int>,array<int,Finishing>} the index in the new plan of every started round by its
     *                                                    index in the old one, and the finished rounds by their new
     *                                                    index, still as they were
     */
    private function startedRounds(Plan $new) : array {
        $state = $this->state;
        $old = $state->plan;
        $map = [];
        foreach ([...array_keys($state->finished), ...$state->current] as $round) {
            $category = $old->categoryOfRound($round);
            $position = null === $category ? $round : (int) array_search($round, $old->roundsOf($category), true);
            $now = match (true) {
                null === $category => [] === $new->categories && isset($new->rounds[$position]) ? $position : null,
                $new->hasCategory($category->id) => $new->roundsOf($new->category($category->id))[$position] ?? null,
                default => null,
            };
            $groups = $old->rounds[$round]->groups;
            $others = null === $now ? [] : $new->rounds[$now]->groups;
            if (null === $now || self::dataOfGroups($groups) !== self::dataOfGroups($others)) {
                $ids = [];
                foreach ($groups as $i => $group) {
                    if (!isset($others[$i]) || self::dataOfGroups([$group]) !== self::dataOfGroups([$others[$i]])) {
                        $ids[] = $group->id;
                    }
                }
                foreach (array_slice($others, count($groups)) as $group) {
                    $ids[] = $group->id;
                }

                throw $this->refusedAsStarted(
                    $old->roundName($round),
                    $round,
                    null === $now
                        ? "the new plan doesn't have it"
                        : sprintf('the new plan differs in group %s', Id::listed($ids)),
                    $ids,
                );
            }
            $map[$round] = $now;
        }

        $finished = [];
        foreach ($state->finished as $round => $done) {
            $finished[$map[$round]] = $done;
        }
        if (!$new->parallelCategories) {
            ksort($finished);
            if (!array_is_list($finished)) {
                $round = (int) array_key_last($state->finished);

                throw $this->refusedAsStarted(
                    $old->roundName($round),
                    $round,
                    "one after the other, it couldn't have been finished before the rounds ahead of it",
                    array_column($old->rounds[$round]->groups, 'id'),
                );
            }
        }

        try {
            $new->refuseLaterSources();
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanChangeException($e->getMessage(), PlanChangeRefusal::Plan, previous: $e);
        }
        $current = $new->currentRounds($finished);
        foreach ($state->current as $round) {
            if (!in_array($map[$round], $current, true)) {
                throw $this->refusedAsStarted(
                    $old->roundName($round),
                    $round,
                    'it would have to wait for another round',
                    array_column($old->rounds[$round]->groups, 'id'),
                );
            }
        }

        return [$map, $finished];
    }

    /**
     * @param list<int|string> $groups
     */
    private function refusedAsStarted(string $name, int $round, string $problem, array $groups) : InvalidPlanChangeException {
        return new InvalidPlanChangeException(
            sprintf(
                "%s %s, so it has to stay as it is, but %s. Change only rounds that haven't started, and take the "
                . 'others over from $tournament->plan.',
                ucfirst($name),
                isset($this->state->finished[$round]) ? 'is finished' : 'is being played',
                $problem,
            ),
            PlanChangeRefusal::StartedRound,
            $groups,
        );
    }

    /**
     * The new plan doesn't know who joined late or came in for others, nor those who left and whom it leaves out.
     *
     * @return array{Plan,list<int|string>} the plan with all of them, with the objects the tournament has for its
     *                                      entrants, and the ids of those it only knows because they had left
     */
    private function withEntrantsOfTheTournament(Plan $plan) : array {
        $state = $this->state;
        $old = $state->plan;
        $departures = $state->lineups->departures;
        $gone = [];

        try {
            // In the order they joined, as each step was valid
            foreach ($state->changes as $change) {
                if ($change instanceof LateEntrantEntry) {
                    $plan = $plan->withLateEntrant(
                        $change->late->group,
                        new IdentifiedEntrant($change->late->id(), $old->entrant($change->late->id())),
                    );
                }
            }
            // Loading reads the changes in their order, and has to know by then whom each one takes a spot from
            $known = [];
            foreach ($plan->groups as $group) {
                foreach ($group->entries as $entry) {
                    if (!$entry instanceof ProgressionRule) {
                        $known[(string) $entry] = true;
                    }
                }
            }
            foreach ($state->changes as $change) {
                // A late entrant is only known from where they joined, also if they had a spot before
                if ($change instanceof LateEntrantEntry) {
                    $known[(string) $change->late->id()] = true;
                }
                if (!$change instanceof WithdrawalEntry && !$change instanceof ReplacementEntry) {
                    continue;
                }
                if (!isset($known[(string) $change->entrant])) {
                    $gone[] = $change->entrant;
                    $known[(string) $change->entrant] = true;
                }
                if ($change instanceof ReplacementEntry) {
                    $known[(string) $change->by] = true;
                }
            }
            foreach ($departures->replacements as $one) {
                $plan = $plan->withSubstitute(new IdentifiedEntrant($one->by, $old->entrant($one->by)));
            }
            foreach ($gone as $id) {
                $plan = $plan->withSubstitute(new IdentifiedEntrant($id, $old->entrant($id)));
            }
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanChangeException(
                "The new plan doesn't work for this tournament: {$e->getMessage()}",
                PlanChangeRefusal::Plan,
                previous: $e,
            );
        }

        return [$plan->withObjects($old->objects()), $gone];
    }

    /**
     * Who had been replaced, is back, and is named by a group that didn't name them before: there the name means them,
     * while a group that keeps naming them means their spot, which somebody else has by now.
     *
     * @param array<true> $frozen the ids of the groups of started rounds, which stay as they are
     *
     * @return list<array{int|string,int|string}> the ids of the group and the entrant
     */
    private function namedAgain(Plan $plan, array $frozen) : array {
        $replacements = $this->state->lineups->departures->replacements;
        $named = [];
        foreach ($plan->groups as $key => $group) {
            if (isset($frozen[$key]) || [] === $replacements) {
                continue;
            }
            $had = [];
            foreach ($this->state->plan->groups[$key]->entries ?? [] as $entry) {
                if (!$entry instanceof ProgressionRule) {
                    $had[(string) $entry] = true;
                }
            }
            foreach ($group->entries as $entry) {
                if (
                    !$entry instanceof ProgressionRule
                    && !isset($had[(string) $entry])
                    && array_any($replacements, static fn (ReplacementEntry $one) : bool => $one->entrant === $entry)
                ) {
                    $named[] = [$group->id, $entry];
                }
            }
        }

        return $named;
    }

    /**
     * @param array<int,int> $map the new index of every started round
     *
     * @return list<Entry> the changes, with the rounds as they're numbered in the new plan
     */
    private function renumbered(Plan $plan, array $map) : array {
        return array_map(
            static function (Entry $change) use ($plan, $map) : Entry {
                $before = $change->finishedBefore();
                if (null !== $before) {
                    return $change->withFinishedBefore(array_map(static fn (int $round) : int => $map[$round], $before));
                }

                return match (true) {
                    $change instanceof OrderByHandEntry => null === $change->order->round
                        ? $change->of($plan)
                        : new OrderByHandEntry($change->order->atRound($plan, $map[$change->order->round])),
                    $change instanceof PointsAdjustmentEntry => new PointsAdjustmentEntry($change->adjustment->of($plan)),
                    $change instanceof LateEntrantEntry      => new LateEntrantEntry(
                        new LateEntrant($change->late->group, $plan->entrant($change->late->id()), $change->late->id())
                    ),
                    default => $change,
                };
            },
            $this->state->changes,
        );
    }

    /**
     * Who moved on after the finished rounds, by the rules of the new plan. A rule that was there keeps whom it moved,
     * also if a correction kept them against the table. New rules, and the rest where others changed, are decided by
     * the tables of the finished round.
     *
     * @param array<int,int>       $map      the new index of every started round
     * @param array<int,Finishing> $finished by their new index
     * @param list<Entry>          $changes
     *
     * @return array<int,Finishing>
     */
    private function finishedRounds(Plan $plan, array $map, array $finished, array $changes) : array {
        $state = $this->state;
        $tables = new TableBuilder($state);
        $done = [];
        foreach ($state->finished as $was => $record) {
            $round = $map[$was];
            $rules = $plan->progressions->rulesAfter($round);
            $had = [];
            foreach ($state->plan->progressions->rulesAfter($was) as $n => [$group, , $rule]) {
                $had[self::key($group, $rule)][] = $record->moved[$n];
            }
            $kept = [];
            foreach ($rules as $n => [$group, , $rule]) {
                $key = self::key($group, $rule);
                if (isset($had[$key]) && [] !== $had[$key]) {
                    $kept[$n] = array_shift($had[$key]);
                }
            }
            if (count($kept) === count($rules) && [] === array_filter($had)) {
                ksort($kept);
                $done[$round] = new Finishing(
                    array_values($kept),
                    $record->ties,
                    $record->cancelled,
                    $record->removed,
                    $record->order,
                );

                continue;
            }

            $standing = new Lineups($plan, $done, $changes);
            // Who has left since the round was finished keeps the spots they moved into, but gets no new one
            $left = $this->leftSince($was, $rules, $standing);
            // Rules that were there move whom they moved, also where a correction kept them against the table
            $decided = array_filter(
                $kept,
                static fn (int $n) : bool => !$rules[$n][2] instanceof Rest,
                ARRAY_FILTER_USE_KEY,
            );

            try {
                $again = new Selection(
                    $plan,
                    $round,
                    $standing,
                    $changes,
                    static fn (array $groups, bool $byHand) : array => $tables->ofGroups($groups, $byHand),
                    static fn (array $rows, array $orders) : array => $tables->across($was, $rows, $orders),
                    new Ties($state)->ordersAcross($was),
                    $done,
                    $state->leftDuring($was),
                    $decided,
                )->keeping(self::objects($plan, $left), $kept)->finish();
            } catch (CannotFinishRoundException $e) {
                throw new InvalidPlanChangeException(
                    sprintf(
                        "The new rules can't take entrants from %s, which is finished. %s Reopen that round with "
                        . 'reopenRound(), change the plan, and settle this when finishing it again.',
                        $state->plan->roundName($was),
                        $e->getMessage(),
                    ),
                    PlanChangeRefusal::FinishedRound,
                    array_column($state->plan->rounds[$was]->groups, 'id'),
                    null === $e->tie ? [] : array_map(static fn (Entrant $one) : int|string => $one->id(), $e->tie->entrants),
                    previous: $e,
                );
            }
            $moved = $again->moved;
            $taken = [];
            foreach ($rules as $n => [, , $rule]) {
                if (!$rule instanceof Rest) {
                    array_push($taken, ...$moved[$n]);
                }
            }
            foreach ($rules as $n => [$group, $entry, $rule]) {
                if (!$rule instanceof Rest) {
                    continue;
                }
                // Who was in the rest already stays in it
                $gone = array_values(array_diff($left, $kept[$n] ?? []));
                $moved[$n] = $this->rest($rule, $was, $standing, $moved[$n], [...$taken, ...$gone]);
                // Only where the later rounds were kept against the table, the others can leave more or fewer than there
                // are places
                $count = $plan->progressions->count($group, $entry);
                if (
                    null !== $count && count($moved[$n]) !== $count
                    && (count($moved[$n]) > $count || ([] === $gone && !$this->isShort($rule, $was, $standing)))
                ) {
                    throw new InvalidPlanChangeException(
                        sprintf(
                            "The new rules can't take entrants from %s: a correction kept the later rounds against "
                            . "its table, and the rest of it doesn't fit group %s by the new rules. Reopen that round "
                            . 'with reopenRound() and change the plan then.',
                            $state->plan->roundName($was),
                            Id::shown($group->id),
                        ),
                        PlanChangeRefusal::FinishedRound,
                        [$group->id],
                    );
                }
            }
            $done[$round] = new Finishing(
                $moved,
                self::ties($record->ties, $again->ties, $rules),
                $record->cancelled,
                $record->removed,
                $record->order,
            );
        }
        if (!$plan->parallelCategories) {
            ksort($done);
        }

        return $done;
    }

    /**
     * @param list<array{Group,int,ProgressionRule}> $rules   those of the round in the new plan
     * @param Lineups                                $lineups who has each spot by the new plan
     *
     * @return list<int|string> those in the sources of the rules who have left since the round was finished, see
     *                          Departures::hasLeftSince()
     */
    private function leftSince(int $was, array $rules, Lineups $lineups) : array {
        $departures = $this->state->lineups->departures;
        $left = [];
        foreach ($rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                foreach ($lineups->known($source->id) as $id) {
                    if ($departures->hasLeftSince($id, $was)) {
                        $left[$id] = $id;
                    }
                }
            }
        }

        return array_values($left);
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int,true> by the object of the entrant
     */
    private static function objects(Plan $plan, array $ids) : array {
        $objects = [];
        foreach ($ids as $id) {
            $objects[spl_object_id($plan->entrant($id))] = true;
        }

        return $objects;
    }

    /**
     * The ties that the seeding decided: those of the rules that selected again, and of the others those decided before.
     *
     * @param list<array{null|int|string,list<int|string>}> $before
     * @param list<array{null|int|string,list<int|string>}> $again
     * @param list<array{Group,int,ProgressionRule}>        $rules  those of the round in the new plan
     *
     * @return list<array{null|int|string,list<int|string>}>
     */
    private static function ties(array $before, array $again, array $rules) : array {
        // By the group of the tie, '' for across groups: whether a rule still moves anybody from there
        $sources = [];
        foreach ($rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                $sources[serialize($source->id)] = true;
            }
            if ($rule instanceof BestAcross) {
                $sources[serialize(null)] = true;
            }
        }
        foreach ($before as [$group, $ids]) {
            if (
                isset($sources[serialize($group)])
                && !array_any($again, static fn (array $tie) : bool => $tie[0] === $group && [] !== array_intersect($tie[1], $ids))
            ) {
                $again[] = [$group, $ids];
            }
        }

        return $again;
    }

    /**
     * Whether a source of the rest has fewer to choose from than it has spots, so that places of it can stay empty.
     */
    private function isShort(Rest $rule, int $was, Lineups $lineups) : bool {
        return array_any(
            $rule->from,
            fn (Group $source) : bool => array_any(
                $lineups->byGroup[$source->id],
                fn (int|OpenSpot|string $id) : bool => $id instanceof OpenSpot
                    || $this->state->lineups->departures->hasWithdrawnDuring($id, $was),
            ),
        );
    }

    /**
     * Everyone of the sources whom no other rule moved: those kept from before can be others than the table's.
     *
     * @param int              $was      the index of the finished round in the old plan
     * @param list<int|string> $selected whom the rule takes by the table, which gives the order
     * @param list<int|string> $taken    whom the other rules move
     *
     * @return list<int|string>
     */
    private function rest(Rest $rule, int $was, Lineups $lineups, array $selected, array $taken) : array {
        $left = [];
        foreach ($rule->from as $source) {
            foreach ($lineups->known($source->id) as $id) {
                if (!in_array($id, $taken, true) && !$this->state->lineups->departures->hasWithdrawnDuring($id, $was)) {
                    $left[] = $id;
                }
            }
        }
        $first = array_values(array_filter($selected, static fn (int|string $id) : bool => in_array($id, $left, true)));

        return [...$first, ...array_values(array_filter($left, static fn (int|string $id) : bool => !in_array($id, $first, true)))];
    }

    /**
     * @return string the same for a rule of the same group that says the same
     */
    private static function key(Group $group, ProgressionRule $rule) : string {
        return serialize([$group->id, new Rules()->plain(['rule' => $rule])]);
    }

    /**
     * @param array<int,Finishing>             $done
     * @param list<Entry>                      $changes
     * @param array<list<int|OpenSpot|string>> $lineups
     */
    private function refuseDuplicates(Plan $plan, array $done, array $changes, array $lineups) : void {
        $twice = Finishing::duplicate($lineups, $plan);
        if (null !== $twice) {
            [$round, $id, $first, $second] = $twice;

            throw new InvalidPlanChangeException(
                sprintf(
                    'The entrant %s would be in %s twice, in group %s and in group %s.',
                    Id::shown($id),
                    $plan->roundName($round),
                    Id::shown($first),
                    Id::shown($second),
                ),
                PlanChangeRefusal::EntrantTwice,
                [$first, $second],
                [$id],
            );
        }
        // As when they join: a second place that a rule could give them would block finishing their group for good.
        // Only what the change brings is refused, not what could already happen with the plan as it is
        $next = new State($plan, $this->state->seed, [], finished: $done, changes: $changes);
        foreach ($changes as $change) {
            if (!$change instanceof LateEntrantEntry) {
                continue;
            }
            $late = $change->late;
            $place = self::secondPlace($next, $late);
            if (null === $place) {
                continue;
            }
            [$has, $into, $round] = $place;
            $had = self::secondPlace($this->state, $late);
            if (null !== $had && $had[0]->id === $has->id && $had[1]->id === $into->id) {
                continue;
            }
            // Who joined late can have been replaced since
            $id = $next->lineups->lateHolder($late);

            throw new InvalidPlanChangeException(
                sprintf(
                    'The late entrant %s of group %s would have a place in group %s in %s, and a rule of group %s '
                    . 'could give them a second one there. Make the plan so that only one of these groups can take them.',
                    Id::shown($id),
                    Id::shown($late->group),
                    Id::shown($has->id),
                    $plan->roundName($round),
                    Id::shown($into->id),
                ),
                PlanChangeRefusal::EntrantTwice,
                [$late->group, $has->id],
                [$id],
            );
        }
    }

    /**
     * A second place that a rule could give somebody who joined late, from where they play now: a rule that has already
     * given them their place has done so.
     *
     * @return null|array{Group,Group,int} see LineupChanges::placeLater()
     */
    private static function secondPlace(State $state, LateEntrant $late) : ?array {
        $id = $state->lineups->lateHolder($late);
        $playing = array_filter(
            $state->plan->groups,
            static fn (Group $group) : bool => !isset($state->finished[$state->plan->roundOf($group->id)])
                && in_array($id, $state->lineups->known($group->id), true),
        );

        return new LineupChanges($state)->placeLater(array_values($playing), $id);
    }

    /**
     * Who has left gets no new spot: a group that hasn't started names them only if it did before.
     *
     * @param array<true> $frozen the ids of the groups of started rounds
     */
    private function refuseNewSpotsForLeft(Plan $plan, array $frozen) : void {
        $departures = $this->state->lineups->departures;
        if ($departures->isEmpty()) {
            return;
        }
        foreach ($plan->groups as $key => $group) {
            if (isset($frozen[$key])) {
                continue;
            }
            $had = [];
            foreach ($this->state->plan->groups[$key]->entries ?? [] as $entry) {
                if (!$entry instanceof ProgressionRule) {
                    $had[] = (string) $entry;
                }
            }
            foreach ($group->entries as $entry) {
                if ($entry instanceof ProgressionRule) {
                    continue;
                }
                $id = $departures->find($entry);
                if (null === $id || in_array((string) $entry, $had, true)) {
                    continue;
                }
                $by = $departures->replacedBy($id);

                throw new InvalidPlanChangeException(
                    sprintf(
                        null === $by
                            ? 'Group %1$s can\'t take the entrant %2$s, who has withdrawn. Leave them out, or bring them '
                            . 'back with restoreEntrant() first.'
                            : 'Group %1$s can\'t take the entrant %2$s, who has been replaced by %3$s. Name %3$s instead.',
                        Id::shown($group->id),
                        Id::shown($id),
                        null === $by ? '' : Id::shown($by),
                    ),
                    PlanChangeRefusal::EntrantLeft,
                    [$group->id],
                    [$id],
                );
            }
        }
    }

    /**
     * The tournament with the games of the new plan. Groups of started rounds keep theirs. Of the others, a game stays
     * as long as its group's pairing has one between the same spots: a spot is the same one if it's for the same
     * entrant or the same rank of the same group, and otherwise if it's at the same place.
     *
     * @param array<int,Finishing>             $done
     * @param list<Entry>                      $changes
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot by the new plan
     * @param array<true>                      $frozen  the ids of the groups of started rounds
     * @param bool                             $reorder whether the order of all games changes
     */
    private function paired(
        Plan $plan,
        array $done,
        array $changes,
        array $lineups,
        array $frozen,
        bool $dropChanges,
        bool $reorder,
    ) : State {
        $state = $this->state;
        $old = $state->plan;
        $head = $ofGroup = [];
        foreach ($state->games as $game) {
            if (isset($frozen[$game->group])) {
                $head[] = $game->withEntrants($plan->entrantsAt($lineups[$game->group], $game->spots));
            } else {
                $ofGroup[$game->group][] = $game;
            }
        }
        $schedule = new Schedule(new State($plan, $state->seed, [], finished: $done, changes: $changes));
        $current = $plan->currentRounds($done);
        $gameNumbers = $state->gameNumbers;
        $taken = $state->taken;
        $removedGroups = $state->removedGroups;
        $ahead = [];
        $anyLost = $anyNew = false;
        $count = count($head);
        $places = array_sum(array_map(static fn (Game $game) : int => count($game->spots), $head));

        foreach ($plan->groups as $key => $group) {
            if (isset($frozen[$key])) {
                continue;
            }
            $was = $old->groups[$key] ?? null;
            $before = $ofGroup[$key] ?? [];
            $wasOpen = null !== $was && $old->progressions->isOpen($was->id);
            $open = $plan->progressions->isOpen($group->id);
            $lineup = $lineups[$key];
            $numbers = array_map(static fn (Game $game) : int => $game->number(), $before);
            $number = 1 + max(0, $gameNumbers[$key] ?? 0, ...$numbers);
            $kept = $own = [];
            // An open group gets its games when its round starts, and only with enough entrants
            $waits = $open && (
                !in_array($plan->roundOf($group->id), $current, true)
                || count($lineup) < max(2, $group->pairing->fewestEntrants())
            );
            if (!$waits) {
                $spots = self::spots($lineup);
                $had = null === $was ? [] : self::spots($state->lineups->byGroup[$was->id]);
                if (null !== $was && !$wasOpen && $spots === $had && self::dataOfGroups([$was]) === self::dataOfGroups([$group])) {
                    $kept = array_map(
                        static fn (Game $game) : Game => $game->withEntrants($plan->entrantsAt($lineup, $game->spots)),
                        $before,
                    );
                } else {
                    $to = self::mapped($had, $spots);
                    $mapped = [];
                    foreach ($before as $game) {
                        if (array_all($game->spots, static fn (int $spot) : bool => isset($to[$spot]))) {
                            $at = array_map(static fn (int $spot) : int => $to[$spot], $game->spots);
                            // Only games of the pairing are in rounds that haven't started
                            $mapped[] = new Game($game->id, $group->id, $plan->entrantsAt($lineup, $at), $at);
                        }
                    }

                    try {
                        [$unneeded, $own] = $schedule->pairedAgain($group, $lineup, $mapped, $number);
                    } catch (InvalidPlanException $e) {
                        throw new InvalidPlanChangeException(
                            sprintf(
                                "Group %s in %s can't be paired with %d entrants. %s",
                                Id::shown($group->id),
                                $plan->roundName($plan->roundOf($group->id)),
                                count($lineup),
                                $e->getMessage(),
                            ),
                            PlanChangeRefusal::Pairing,
                            [$group->id],
                            previous: $e,
                        );
                    }
                    $unneeded = array_flip(array_column($unneeded, 'id'));
                    $kept = array_values(array_filter($mapped, static fn (Game $game) : bool => !isset($unneeded[$game->id])));
                }
            }
            if ($number + count($own) - 1 > Limits::GAME_NUMBER) {
                throw new InvalidPlanChangeException(
                    sprintf(
                        'Group %s: the numbers of its games are used up, %d is the highest one.',
                        Id::shown($group->id),
                        Limits::GAME_NUMBER,
                    ),
                    PlanChangeRefusal::Pairing,
                    [$group->id],
                );
            }

            $lost = count($kept) < count($before);
            // Numbers of games that are gone are never used again
            if ($lost || isset($gameNumbers[$key])) {
                $gameNumbers[$key] = max(
                    1,
                    $gameNumbers[$key] ?? 1,
                    ...$numbers,
                    ...array_map(static fn (Game $game) : int => $game->number(), $own),
                );
            }
            if (!$open) {
                unset($taken[$key]);
            } elseif (isset($gameNumbers[$key]) && ($lost || [] !== $own || null === $was || !$wasOpen)) {
                // The pairing of an open group counts from 1, and skips these
                $last = [] === $own ? $gameNumbers[$key] : $number - 1;
                $taken[$key] = range(1, $last);
            }
            unset($removedGroups[$key]);
            // Refused at once, so that many groups of the largest size can't use up all memory
            foreach ([...$kept, ...$own] as $game) {
                ++$count;
                $places += count($game->spots);
            }

            try {
                Limits::refuseTotals($count, $places);
            } catch (InvalidPlanException $e) {
                throw self::tooLarge($e);
            }
            $anyLost = $anyLost || $lost;
            $anyNew = $anyNew || [] !== $own;
            $ahead[$key] = [...$kept, ...$own];
        }

        foreach ($old->groups as $key => $group) {
            if (isset($plan->groups[$key])) {
                continue;
            }
            $before = $ofGroup[$key] ?? [];
            $anyLost = $anyLost || [] !== $before;
            if ([] !== $before || isset($gameNumbers[$key])) {
                $gameNumbers[$key] = max(
                    1,
                    $gameNumbers[$key] ?? 1,
                    ...array_map(static fn (Game $game) : int => $game->number(), $before),
                );
                $removedGroups[$key] = $group->id;
                unset($taken[$key]);
            }
        }

        [$gameNumbers, $taken] = $this->numbersOfStarted($plan, $frozen, $head, $gameNumbers, $taken);

        $games = [...$head, ...array_merge([], ...array_values($ahead))];
        $changes = $this->withoutChangesOfRemoved($changes, $games, $done, $dropChanges);
        $next = $state->with(
            plan: $plan,
            games: $games,
            finished: $done,
            changes: $changes,
            gameNumbers: $gameNumbers,
            taken: $taken,
            removedGroups: $removedGroups,
        );

        try {
            if (!$reorder && !$anyLost && !$anyNew) {
                // The same games, so they keep their order
                $byId = array_column($next->games, null, 'id');

                return $next->with(games: array_map(static fn (Game $game) : Game => $byId[$game->id], $state->games));
            }
            if ($reorder) {
                // Those there were in their order, which the games that can't be moved keep
                $byId = array_column($next->games, null, 'id');
                $ordered = [];
                foreach ($state->games as $game) {
                    if (isset($byId[$game->id])) {
                        $ordered[] = $byId[$game->id];
                        unset($byId[$game->id]);
                    }
                }
                array_push($ordered, ...array_values($byId));
                Limits::refuseTooMany($ordered);

                return $next->with(games: new Schedule($next)->arrangedAnew($done, [], $ordered, $next->moves));
            }
            $started = $later = [];
            foreach ($next->games as $game) {
                if (isset($frozen[$game->group])) {
                    $started[] = $game;
                } else {
                    $later[$game->group][] = $game;
                }
            }

            return $next->with(games: new Schedule($next)->arrangedAhead($done, $started, $later, $next->moves));
        } catch (InvalidPlanException $e) {
            throw self::tooLarge($e);
        }
    }

    /**
     * A rule elsewhere can make it certain how many are in a started group, or uncertain: then its games are numbered
     * by another rule, which mustn't give out a number twice.
     *
     * @param array<true>      $frozen      the ids of the groups of started rounds
     * @param list<Game>       $games       theirs
     * @param array<int>       $gameNumbers see State
     * @param array<list<int>> $taken       see State
     *
     * @return array{array<int>,array<list<int>>}
     */
    private function numbersOfStarted(Plan $plan, array $frozen, array $games, array $gameNumbers, array $taken) : array {
        $old = $this->state->plan;
        foreach (array_intersect_key($gameNumbers, $frozen) as $key => $last) {
            $group = $plan->groups[$key];
            $open = $plan->progressions->isOpen($group->id);
            if ($open === $old->progressions->isOpen($group->id)) {
                continue;
            }
            $own = array_filter($games, static fn (Game $game) : bool => (string) $game->group === (string) $key);
            if (!$open) {
                unset($taken[$key]);
                $gameNumbers[$key] = max($last, ...array_map(static fn (Game $game) : int => $game->number(), array_values($own)));

                continue;
            }
            // All but those that the games of its pairing have now
            $paired = array_filter($own, static fn (Game $game) : bool => !$game->added && !$game->deciding);
            $free = array_values(
                array_diff(range(1, $last), array_map(static fn (Game $game) : int => $game->number(), $paired))
            );
            if ([] !== $free) {
                $taken[$key] = $free;
            }
        }

        return [$gameNumbers, $taken];
    }

    private static function tooLarge(InvalidPlanException $e) : InvalidPlanChangeException {
        return new InvalidPlanChangeException(
            "The tournament can't have the games of the new plan. {$e->getMessage()}",
            PlanChangeRefusal::Pairing,
            previous: $e,
        );
    }

    /**
     * @param list<int|OpenSpot|string> $lineup
     *
     * @return list<string> what each spot is for: its entrant, or the groups and the rank its entrant comes from
     */
    private static function spots(array $lineup) : array {
        $spots = $seen = [];
        foreach ($lineup as $id) {
            $for = $id instanceof OpenSpot
                ? serialize([array_map(static fn (Group $group) : string => (string) $group->id, $id->from), $id->rank])
                : "entrant {$id}";
            $seen[$for] = ($seen[$for] ?? 0) + 1;
            $spots[] = "{$seen[$for]} {$for}";
        }

        return $spots;
    }

    /**
     * @param list<string> $old what each spot was for, see spots()
     * @param list<string> $new
     *
     * @return array<int,int> the new spot of every old one that's still there
     */
    private static function mapped(array $old, array $new) : array {
        $to = [];
        foreach ($old as $spot => $for) {
            $now = array_search($for, $new, true);
            if (false !== $now) {
                $to[$spot] = $now;
            }
        }
        // Somebody else at the same place takes over the spot
        $used = array_flip($to);
        foreach (array_keys($old) as $spot) {
            if (!isset($to[$spot]) && isset($new[$spot]) && !isset($used[$spot])) {
                $to[$spot] = $spot;
            }
        }

        return $to;
    }

    /**
     * Only games of rounds that haven't started can be gone, and only moves are made by hand there. A round that was
     * reopened can also have kept the corrections of its results, which go with their games.
     *
     * @param list<Entry>          $changes
     * @param list<Game>           $games
     * @param array<int,Finishing> $done
     *
     * @return list<Entry>
     */
    private function withoutChangesOfRemoved(array $changes, array $games, array $done, bool $dropChanges) : array {
        $there = array_column($games, 'id', 'id');
        foreach ($done as $record) {
            foreach ($record->removed as [$game]) {
                $there[$game->id] = $game->id;
            }
        }
        $kept = $moved = [];
        foreach ($changes as $change) {
            if ($change instanceof MovedGameEntry && !isset($there[$change->game])) {
                $game = $this->state->anyGame($change->game);
                $moved[$game->id] = $this->state->shown($game);
            } elseif (!$change instanceof CorrectionEntry || isset($there[$change->game])) {
                $kept[] = $change;
            }
        }
        if (!$dropChanges && [] !== $moved) {
            throw new InvalidPlanChangeException(
                sprintf(
                    "The new plan doesn't have %s anymore, which %s moved by hand. Keep their groups as they were, or "
                    . 'drop the moves with changePlan($plan, dropChanges: true).',
                    Id::ofGames(array_values($moved)),
                    1 === count($moved) ? 'was' : 'were',
                ),
                PlanChangeRefusal::ChangedByHand,
                array_values(array_unique(array_column($moved, 'group'))),
                movedGames: array_values($moved),
            );
        }

        return $kept;
    }

    /**
     * @param list<int>                          $finished
     * @param list<int|string>                   $gone
     * @param list<array{int|string,int|string}> $namedAgain
     */
    private function record(
        Plan $plan,
        array $finished,
        bool $rankingRules,
        bool $gameOrder,
        bool $parallel,
        array $gone,
        array $namedAgain,
    ) : PlanChangeEntry {
        $old = $this->state->plan;
        $added = $changed = $removed = [];
        foreach ($plan->groups as $key => $group) {
            $was = $old->groups[$key] ?? null;
            if (null === $was) {
                $added[] = $group->id;
            } elseif (
                self::dataOfGroups([$was]) !== self::dataOfGroups([$group])
                || self::place($old, $was) !== self::place($plan, $group)
            ) {
                $changed[] = $group->id;
            }
        }
        foreach ($old->groups as $key => $group) {
            if (!isset($plan->groups[$key])) {
                $removed[] = $group->id;
            }
        }

        return new PlanChangeEntry(
            new PlanChange($added, $changed, $removed, $rankingRules, $gameOrder, $parallel),
            $finished,
            $gone,
            $namedAgain,
        );
    }

    /**
     * @return string the round of the group: its category and place there
     */
    private static function place(Plan $plan, Group $group) : string {
        $round = $plan->roundOf($group->id);
        $category = $plan->categoryOfRound($round);

        return null === $category
            ? (string) $round
            : serialize([(string) $category->id, array_search($round, $plan->roundsOf($category), true)]);
    }

    /**
     * @return array<string,mixed> what the plan says, as plain data
     */
    private static function data(Plan $plan) : array {
        return new Rules()->plain($plan->toState());
    }

    /**
     * @param list<Group> $groups
     *
     * @return array<string,mixed>
     */
    private static function dataOfGroups(array $groups) : array {
        return new Rules()->plain(['groups' => array_map(static fn (Group $group) : array => $group->toState(), $groups)]);
    }
}
