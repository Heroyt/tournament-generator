<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Rest;

/**
 * What was decided when a round was finished: who moved on, and which ties the seeding decided.
 *
 * @internal
 */
final readonly class FinishedRound
{
    /**
     * @param list<list<int|string>>                        $moved who moved on, for each of the plan's rules of the round
     * @param list<array{null|int|string,list<int|string>}> $ties  the group of level entrants, null if they're of
     *                                                             different groups
     */
    public function __construct(
        public array $moved,
        public array $ties,
    ) {}

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot after the round is finished
     *
     * @return null|string what's wrong if an entrant would be in one round twice
     */
    public static function twice(Plan $plan, array $lineups) : ?string {
        foreach ($plan->rounds as $number => $round) {
            $seats = [];
            foreach ($round->groups as $group) {
                foreach ($lineups[$group->id] as $id) {
                    if ($id instanceof OpenSpot) {
                        continue;
                    }
                    if (isset($seats[$id])) {
                        return sprintf(
                            'the entrant %s would be in %s twice, in group %s and in group %s.',
                            var_export($id, true),
                            $plan->roundName($number),
                            var_export($seats[$id], true),
                            var_export($group->id, true),
                        );
                    }
                    $seats[$id] = $group->id;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    public function toState(Plan $plan, int $round) : array {
        $moved = [];
        foreach ($plan->progressions->rulesAfter($round) as $n => [$group, $entry]) {
            $moved[] = ['group' => $group->id, 'rule' => $entry, 'entrants' => $this->moved[$n]];
        }

        $category = $plan->categoryOfRound($round);

        return [
            ...(null === $category ? [] : ['category' => $category->id]),
            'moved' => $moved,
            'ties'  => array_map(static fn (array $tie) : array => ['group' => $tie[0], 'entrants' => $tie[1]], $this->ties),
        ];
    }

    /**
     * A finished round as it was saved. It isn't decided again, but everything it names has to fit the plan.
     *
     * @param int             $round    the index of the round
     * @param array<int,self> $previous the rounds finished before, by their index
     */
    public static function fromState(SavedState $state, Plan $plan, int $round, array $previous) : self {
        $state->only('moved', 'ties', ...([] === $plan->categories ? [] : ['category']));
        $lineups = $plan->progressions->lineups($previous);
        $rules = $plan->progressions->rulesAfter($round);
        $entries = $state->maps('moved');
        if (count($entries) !== count($rules)) {
            throw $state->invalid(
                sprintf('%d rules move entrants after %s, not %d.', count($rules), $plan->roundName($round), count($entries)),
                'moved',
            );
        }

        $moved = $sources = $compared = $taken = [];
        foreach ($entries as $n => $entry) {
            [$group, $place, $rule] = $rules[$n];
            $entry->only('group', 'rule', 'entrants');
            if ($entry->id('group') !== $group->id || $entry->int('rule') !== $place) {
                throw $entry->invalid(
                    sprintf('rule %d of group %s has to be here.', $place, var_export($group->id, true))
                );
            }
            $allowed = [];
            foreach ($rule->sources() as $source) {
                $sources[$source->id] = $source;
                $allowed = array_merge($allowed, $lineups[$source->id]);
                if ($rule instanceof BestAcross) {
                    $compared[$source->id] = $source;
                }
            }
            $ids = $entry->ids('entrants');
            $count = $plan->progressions->count($group, $place);
            if (null !== $count && count($ids) !== $count) {
                throw $entry->invalid(sprintf('the rule moves %d entrants, not %d.', $count, count($ids)), 'entrants');
            }
            $most = $rule->count();
            if (null === $count && null !== $most && count($ids) > $most) {
                throw $entry->invalid(sprintf('the rule moves at most %d entrants, not %d.', $most, count($ids)), 'entrants');
            }
            $entry->checkMembers($ids, $allowed, 'the source groups of the rule', 'entrants');
            $moved[] = $ids;
            if (!$rule instanceof Rest) {
                array_push($taken, ...$ids);
            }
        }
        foreach ($rules as $n => [, , $rule]) {
            if (!$rule instanceof Rest) {
                continue;
            }
            $left = [];
            foreach ($rule->from as $source) {
                foreach ($lineups[$source->id] as $id) {
                    if (!in_array($id, $taken, true)) {
                        $left[] = $id;
                    }
                }
            }
            if (count($left) !== count($moved[$n]) || !array_all($left, static fn (mixed $id) : bool => in_array($id, $moved[$n], true))) {
                throw $entries[$n]->invalid('the rest is everyone whom no other rule took.', 'entrants');
            }
        }

        $finished = new self($moved, self::tiesFromState($state, $sources, $compared, $lineups));
        $twice = self::twice($plan, $plan->progressions->lineups($previous + [$round => $finished]));
        if (null !== $twice) {
            throw $state->invalid($twice, 'moved');
        }

        return $finished;
    }

    /**
     * @param array<Group>                     $sources  of the rules of the round, by id
     * @param array<Group>                     $compared those a rule compares across, by id
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot, by the id of the group
     *
     * @return list<array{null|int|string,list<int|string>}>
     */
    private static function tiesFromState(SavedState $state, array $sources, array $compared, array $lineups) : array {
        // Who can be level across groups, and in which group
        $groupOf = [];
        foreach ($compared as $id => $source) {
            foreach ($lineups[$id] as $entrant) {
                if (!$entrant instanceof OpenSpot) {
                    $groupOf[$entrant] = $source->id;
                }
            }
        }

        $ties = $tied = [];
        foreach ($state->maps('ties') as $tie) {
            $tie->only('group', 'entrants');
            $id = $tie->isNull('group') ? null : $tie->id('group');
            if (null !== $id && ($sources[$id] ?? null)?->id !== $id) {
                throw $tie->invalid(
                    sprintf('nobody moved on from a group %s after this round.', var_export($id, true)),
                    'group',
                );
            }
            $ids = $tie->ids('entrants');
            if (count($ids) < 2) {
                throw $tie->invalid('a tie is between two or more entrants.', 'entrants');
            }
            if (null === $id) {
                // The type of an id counts, which array keys don't keep
                $allowed = array_merge([], ...array_map(static fn (int|string $group) : array => $lineups[$group], array_keys($compared)));
                $tie->checkMembers($ids, $allowed, 'the groups that are compared', 'entrants');
                if (count(array_unique(array_map(static fn (int|string $entrant) : int|string => $groupOf[$entrant], $ids))) !== count($ids)) {
                    throw $tie->invalid('a tie across groups is between entrants of different groups.', 'entrants');
                }
            } else {
                $tie->checkMembers($ids, $lineups[$id], 'group ' . var_export($id, true), 'entrants');
                if ([] !== array_intersect($ids, $tied[$id] ?? [])) {
                    throw $tie->invalid('an entrant is in one tie of a group only.', 'entrants');
                }
                $tied[$id] = array_merge($tied[$id] ?? [], $ids);
            }
            $ties[] = [$id, $ids];
        }

        return $ties;
    }
}
