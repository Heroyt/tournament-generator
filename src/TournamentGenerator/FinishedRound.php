<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Progression\ProgressionRule;

/**
 * What was decided when a round was finished: who moved on, and which ties the seeding decided.
 *
 * @internal
 */
final readonly class FinishedRound
{
    /**
     * @param list<list<int|string>>                   $moved who moved on, for each of the plan's rules of the round
     * @param list<array{int|string,list<int|string>}> $ties  the group and its level entrants
     */
    public function __construct(
        public array $moved,
        public array $ties,
    ) {}

    /**
     * Lets the rules of a round select, its games must all be played.
     *
     * A tie decides something if the level entrants in another order would not all move into the same groups. If it
     * only changes their order, the tables have them in the order of their seeding, which then counts.
     *
     * @param Closure(Group):Table             $table   of a group
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     */
    public static function of(Plan $plan, int $round, Closure $table, array $lineups) : self {
        $rules = $plan->rulesAfter($round);
        $sources = $tables = [];
        foreach ($rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                $sources[$source->id] = $source;
                $tables[$source->id] ??= $table($source);
            }
        }

        // The application may change the ids of its objects, so the ids from the start are found by the object
        $idOf = [];
        foreach ($sources as $source) {
            foreach ($lineups[$source->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $idOf[spl_object_id($plan->entrant($id))] = $id;
                }
            }
        }

        $moved = [];
        foreach ($rules as [$group, , $rule]) {
            $moved[] = self::select($round, $group, $rule, $tables, $lineups, $idOf);
        }

        $ties = [];
        foreach ($sources as $id => $source) {
            $rows = $tables[$id]->rows;
            $reported = null;
            // Exchanging neighbours is enough: if that changes nothing, no order of the level entrants does
            for ($i = 1; $i < count($rows); ++$i) {
                $rank = $rows[$i]->rank;
                if ($rows[$i - 1]->rank !== $rank) {
                    continue;
                }
                $swapped = $rows;
                // What separated a row from the one above belongs to its place
                [$swapped[$i - 1], $swapped[$i]] = [
                    $rows[$i]->ranked($rank, $rows[$i - 1]->separatedBy),
                    $rows[$i - 1]->ranked($rank, $rows[$i]->separatedBy),
                ];
                $others = [$id => new Table(array_values($swapped))] + $tables;

                $before = $after = [];
                $reordered = false;
                foreach ($rules as $n => [$group, , $rule]) {
                    if (!in_array($source, $rule->sources(), true)) {
                        continue;
                    }
                    $selected = self::select($round, $group, $rule, $others, $lineups, $idOf);
                    foreach ($moved[$n] as $entrant) {
                        $before[$group->id][$entrant] = true;
                    }
                    foreach ($selected as $entrant) {
                        $after[$group->id][$entrant] = true;
                    }
                    $reordered = $reordered || $selected !== $moved[$n];
                }
                $level = array_values(array_filter($rows, static fn (TableRow $row) : bool => $row->rank === $rank));
                $ids = array_map(static fn (TableRow $row) : int|string => $idOf[spl_object_id($row->entrant)], $level);
                // Who is in which group, whatever the order
                if ($before != $after) {
                    throw self::refused(
                        $round,
                        sprintf(
                            '%s are level in group %s, and that decides who moves on or into which group.',
                            implode(' and ', array_map(static fn (int|string $id) : string => var_export($id, true), $ids)),
                            var_export($source->id, true),
                        ),
                    );
                }
                if ($reordered && $reported !== $rank) {
                    $reported = $rank;
                    $ties[] = [$source->id, $ids];
                }
            }
        }

        $finished = new self($moved, $ties);
        $twice = self::twice($plan, $round, $finished->fill($plan, $round, $lineups));

        return null === $twice ? $finished : throw self::refused($round, $twice);
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot before the round is finished
     *
     * @return array<list<int|OpenSpot|string>> who has each spot afterwards
     */
    public function fill(Plan $plan, int $round, array $lineups) : array {
        foreach ($plan->rulesAfter($round) as $n => [$group, $entry]) {
            array_splice($lineups[$group->id], $group->ruleSpots[$entry], count($this->moved[$n]), $this->moved[$n]);
        }

        return $lineups;
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot after the round is finished
     *
     * @return null|string what's wrong if an entrant would be in one of the later rounds twice
     */
    public static function twice(Plan $plan, int $round, array $lineups) : ?string {
        foreach (array_slice($plan->rounds, $round + 1, preserve_keys: true) as $number => $later) {
            $seats = [];
            foreach ($later->groups as $group) {
                foreach ($lineups[$group->id] as $id) {
                    if ($id instanceof OpenSpot) {
                        continue;
                    }
                    if (isset($seats[$id])) {
                        return sprintf(
                            'the entrant %s would be in round %d twice, in group %s and in group %s.',
                            var_export($id, true),
                            $number + 1,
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
        foreach ($plan->rulesAfter($round) as $n => [$group, $entry]) {
            $moved[] = ['group' => $group->id, 'rule' => $entry, 'entrants' => $this->moved[$n]];
        }

        return [
            'moved' => $moved,
            'ties'  => array_map(static fn (array $tie) : array => ['group' => $tie[0], 'entrants' => $tie[1]], $this->ties),
        ];
    }

    /**
     * A finished round as it was saved. It isn't decided again, but everything it names has to fit the plan.
     *
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot before the round is finished
     */
    public static function fromState(SavedState $state, Plan $plan, int $round, array $lineups) : self {
        $state->only('moved', 'ties');
        $rules = $plan->rulesAfter($round);
        $entries = $state->maps('moved');
        if (count($entries) !== count($rules)) {
            throw $state->invalid(
                sprintf('%d rules move entrants after round %d, not %d.', count($rules), $round + 1, count($entries)),
                'moved',
            );
        }

        $moved = $sources = [];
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
            }
            $ids = $entry->ids('entrants');
            if (count($ids) !== $rule->count()) {
                throw $entry->invalid(sprintf('the rule moves %d entrants, not %d.', $rule->count(), count($ids)), 'entrants');
            }
            self::checkIds($entry, $ids, $allowed, 'the source groups of the rule');
            $moved[] = $ids;
        }

        $ties = $tied = [];
        foreach ($state->maps('ties') as $tie) {
            $tie->only('group', 'entrants');
            $id = $tie->id('group');
            $source = $sources[$id] ?? null;
            if ($source?->id !== $id) {
                throw $tie->invalid(
                    sprintf('nobody moved on from a group %s after this round.', var_export($id, true)),
                    'group',
                );
            }
            $ids = $tie->ids('entrants');
            if (count($ids) < 2) {
                throw $tie->invalid('a tie is between two or more entrants.', 'entrants');
            }
            self::checkIds($tie, $ids, $lineups[$id], 'group ' . var_export($id, true));
            if ([] !== array_intersect($ids, $tied[$id] ?? [])) {
                throw $tie->invalid('an entrant is in one tie of a group only.', 'entrants');
            }
            $tied[$id] = array_merge($tied[$id] ?? [], $ids);
            $ties[] = [$id, $ids];
        }

        $finished = new self($moved, $ties);
        $twice = self::twice($plan, $round, $finished->fill($plan, $round, $lineups));
        if (null !== $twice) {
            throw $state->invalid($twice, 'moved');
        }

        return $finished;
    }

    /**
     * @param list<int|string>           $ids     saved ones
     * @param array<int|OpenSpot|string> $allowed who they can be
     */
    private static function checkIds(SavedState $state, array $ids, array $allowed, string $where) : void {
        foreach ($ids as $i => $id) {
            if (!in_array($id, $allowed, true) || array_search($id, $ids, true) !== $i) {
                throw $state->invalid(
                    sprintf('%s has to be a different entrant of %s.', var_export($id, true), $where),
                    "entrants.{$i}",
                );
            }
        }
    }

    /**
     * What the rule selects, checked: an own rule can give back anything.
     *
     * @param array<Table>                     $tables  of the source groups of all rules, by id
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     * @param array<int,int|string>            $idOf    by the object of the entrant
     *
     * @return list<int|string>
     */
    private static function select(int $round, Group $group, ProgressionRule $rule, array $tables, array $lineups, array $idOf) : array {
        $sources = $allowed = [];
        foreach ($rule->sources() as $source) {
            $sources[$source->id] = $tables[$source->id];
            foreach ($lineups[$source->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $allowed[$id] = $id;
                }
            }
        }

        $ids = [];
        $problem = null;
        foreach ($rule->select(new Tables($sources)) as $entrant) {
            // An own rule may give back another object with the id of an entrant
            $id = $idOf[spl_object_id($entrant)] ?? $entrant->id();
            $problem ??= match (true) {
                ($allowed[$id] ?? null) !== $id => sprintf('%s, who is in none of its source groups', var_export($id, true)),
                in_array($id, $ids, true)       => sprintf('%s twice', var_export($id, true)),
                default                         => null,
            };
            $ids[] = $id;
        }
        if (null === $problem && count($ids) !== $rule->count()) {
            $problem = sprintf('%d entrants instead of %d', count($ids), (int) $rule->count());
        }

        return null === $problem ? $ids : throw self::refused(
            $round,
            sprintf(
                'the rule %s of group %s moved %s.',
                var_export($rule::type(), true),
                var_export($group->id, true),
                $problem,
            ),
        );
    }

    private static function refused(int $round, string $problem) : CannotFinishRoundException {
        return new CannotFinishRoundException(sprintf("Round %d can't be finished: %s", $round + 1, $problem));
    }
}
