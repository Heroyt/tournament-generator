<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use Closure;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;
use TournamentGenerator\Tie;

/**
 * Lets the rules of a round select, its games must all be played.
 *
 * Level entrants are in a table of a group, or among those a rule compares across groups. A tie decides something if
 * the level entrants in another order would not all move into the same groups. If it only changes their order, the
 * order of their seeding counts: in a group that of the group, across groups that of the groups in the rule.
 *
 * @internal
 */
final readonly class Selection
{
    /** @var list<array{Group,int,ProgressionRule}> */
    private array $rules;

    /** @var array<int,FinishedRound> */
    private array $previous;

    /** @var array<list<int|OpenSpot|string>> who has each spot, by the id of the group */
    private array $lineups;

    /** @var array<Group> the source groups of all rules, by id */
    private array $sources;

    /** @var array<Table> of the source groups, by id */
    private array $tables;

    /**
     * The application may change the ids of its objects, so the ids from the start are found by the object.
     *
     * @var array<int,int|string>
     */
    private array $idOf;

    /**
     * @param Closure(Group):Table                   $table    of a group
     * @param Closure(list<TableRow>):list<TableRow> $across   ranks rows of different groups of the round
     * @param array<int,FinishedRound>               $previous the rounds finished before, by their index
     */
    public function __construct(
        private Plan $plan,
        private int $round,
        Closure $table,
        private Closure $across,
        array $previous,
    ) {
        $this->previous = $previous;
        $this->lineups = $plan->progressions->lineups($previous);
        $this->rules = $plan->progressions->rulesAfter($round);
        $sources = $tables = $idOf = [];
        foreach ($this->rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                if (isset($sources[$source->id])) {
                    continue;
                }
                $sources[$source->id] = $source;
                $tables[$source->id] = $table($source);
                foreach ($this->lineups[$source->id] as $id) {
                    if (!$id instanceof OpenSpot) {
                        $idOf[spl_object_id($plan->entrant($id))] = $id;
                    }
                }
            }
        }
        $this->sources = $sources;
        $this->tables = $tables;
        $this->idOf = $idOf;
    }

    /**
     * @throws CannotFinishRoundException if a tie decides who moves on or into which group, if a rule selects
     *                                    something impossible or if an entrant would be in a later round twice
     */
    public function finish() : FinishedRound {
        $moved = $this->moved($this->tables);
        $members = $this->members($moved);
        $ties = [];

        // Exchanging neighbours is enough: if that changes nothing, no order of the level entrants does
        $exchanges = [];
        foreach ($this->tables as $id => $table) {
            foreach (self::levels($table->rows) as [$i, $level]) {
                $tie = new Tie($this->sources[$id]->id, $level);
                $tables = [$id => new Table($table->exchanged($i - 1, $i))] + $this->tables;
                $exchanges[] = [$tie, $tables];
                $after = $this->moved($tables, $moved, $tie->group);
                $this->refuseDeciding($tie, $after, $members);
                if ($after !== $moved) {
                    $ties[serialize([$tie->group, $this->ids($tie)])] = [$tie->group, $this->ids($tie)];
                }
            }
        }
        foreach ($this->compared($this->tables) as $rows) {
            foreach (self::levels($rows) as [$i, $level]) {
                $tie = new Tie(null, $level);
                $after = $this->moved($this->tables, $moved, exchange: [$rows[$i - 1]->entrant, $rows[$i]->entrant]);
                $this->refuseDeciding($tie, $after, $members);
                if ($after !== $moved) {
                    $ties[serialize([null, $this->ids($tie)])] = [null, $this->ids($tie)];
                }
            }
        }
        // With another order in a group, other entrants are compared across groups, and they can be level
        foreach ($exchanges as [$tie, $tables]) {
            foreach ($this->compared($tables, $tie->group) as $rows) {
                foreach (self::levels($rows) as [$i]) {
                    $exchange = [$rows[$i - 1]->entrant, $rows[$i]->entrant];
                    $this->refuseDeciding($tie, $this->moved($tables, $moved, $tie->group, $exchange), $members);
                }
            }
        }

        $finished = new FinishedRound($moved, array_values($ties));
        $twice = FinishedRound::twice(
            $this->plan,
            $this->plan->progressions->lineups($this->previous + [$this->round => $finished]),
        );

        return null === $twice ? $finished : throw $this->refused($twice);
    }

    /**
     * Who every rule moves. After a change only the rules that it can reach select again.
     *
     * @param array<Table>                $tables   of the source groups, by id
     * @param null|list<list<int|string>> $before   what was selected without the change
     * @param null|int|string             $changed  the group with another table
     * @param list<Entrant>               $exchange two level entrants of different groups to rank the other way round
     *
     * @return list<list<int|string>> for each rule
     */
    private function moved(array $tables, ?array $before = null, int|string|null $changed = null, array $exchange = []) : array {
        $moved = $rests = $taken = [];
        foreach ($this->rules as $n => [, , $rule]) {
            if ($rule instanceof Rest) {
                $rests[] = $n;
                $moved[] = [];

                continue;
            }
            $unchanged = null !== $before
                && (null === $changed || !array_any($rule->sources(), static fn (Group $source) : bool => $source->id === $changed))
                && !([] !== $exchange && $rule instanceof BestAcross);
            $moved[] = $unchanged ? $before[$n] : $this->select($n, $tables, $exchange);
        }
        if ([] === $rests) {
            return $moved;
        }
        foreach ($moved as $ids) {
            foreach ($ids as $id) {
                $taken[spl_object_id($this->plan->entrant($id))] = true;
            }
        }
        foreach ($rests as $n) {
            $moved[$n] = $this->select($n, $tables, $exchange, $taken);
        }

        return $moved;
    }

    /**
     * What one rule selects, checked: an own rule can give back anything.
     *
     * @param array<Table>  $tables
     * @param list<Entrant> $exchange
     * @param array<true>   $taken    those the other rules take, only for the rest
     *
     * @return list<int|string>
     */
    private function select(int $n, array $tables, array $exchange, array $taken = []) : array {
        [$group, $entry, $rule] = $this->rules[$n];
        $allowed = [];
        foreach ($rule->sources() as $source) {
            foreach ($this->lineups[$source->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $allowed[$id] = $id;
                }
            }
        }

        $ids = [];
        $problem = null;
        foreach ($rule->select($this->tablesOf($rule, $tables, $exchange, $taken)) as $entrant) {
            // An own rule may give back another object with the id of an entrant
            $id = $this->idOf[spl_object_id($entrant)] ?? $entrant->id();
            $problem ??= match (true) {
                ($allowed[$id] ?? null) !== $id => sprintf('%s, who is in none of its source groups', var_export($id, true)),
                in_array($id, $ids, true)       => sprintf('%s twice', var_export($id, true)),
                default                         => null,
            };
            $ids[] = $id;
        }
        $count = $this->plan->progressions->count($group, $entry);
        $most = $count ?? $rule->count();
        if (null === $problem && null !== $count && count($ids) !== $count) {
            $problem = sprintf('%d entrants instead of %d', count($ids), $count);
        } elseif (null === $problem && null !== $most && count($ids) > $most) {
            $problem = sprintf('%d entrants, more than its %d', count($ids), $most);
        }

        return null === $problem ? $ids : throw $this->refused(
            sprintf(
                'the rule %s of group %s moved %s.',
                var_export($rule::type(), true),
                var_export($group->id, true),
                $problem,
            )
        );
    }

    /**
     * @param array<Table>  $tables   of the sources of all rules
     * @param list<Entrant> $exchange
     * @param array<true>   $taken
     */
    private function tablesOf(ProgressionRule $rule, array $tables, array $exchange = [], array $taken = []) : Tables {
        $own = [];
        foreach ($rule->sources() as $source) {
            $own[$source->id] = $tables[$source->id];
        }

        return new Tables($own, $this->across, $taken, $exchange);
    }

    /**
     * @param array<Table>    $tables
     * @param null|int|string $changed only of the rules that take from this group
     *
     * @return list<list<TableRow>> what each rule that compares across groups has ranked
     */
    private function compared(array $tables, int|string|null $changed = null) : array {
        $compared = [];
        foreach ($this->rules as [, , $rule]) {
            if (
                $rule instanceof BestAcross
                && (null === $changed || array_any($rule->from, static fn (Group $source) : bool => $source->id === $changed))
            ) {
                $compared[] = $rule->compared($this->tablesOf($rule, $tables));
            }
        }

        return $compared;
    }

    /**
     * @param list<list<int|string>> $moved
     *
     * @return array<array<true>> who moves into each group, whatever the order
     */
    private function members(array $moved) : array {
        $members = [];
        foreach ($this->rules as $n => [$group]) {
            $members[$group->id] ??= [];
            foreach ($moved[$n] as $id) {
                $members[$group->id][$id] = true;
            }
        }

        return $members;
    }

    /**
     * @param list<list<int|string>> $after   what is selected with the level entrants in another order
     * @param array<array<true>>     $members who moves where otherwise
     */
    private function refuseDeciding(Tie $tie, array $after, array $members) : void {
        if ($this->members($after) == $members) {
            return;
        }
        $names = implode(' and ', array_map(static fn (int|string $id) : string => var_export($id, true), $this->ids($tie)));
        $where = null === $tie->group ? 'across groups' : 'in group ' . var_export($tie->group, true);

        throw $this->refused("{$names} are level {$where}, and that decides who moves on or into which group.", $tie);
    }

    /**
     * @return list<int|string> the ids of the level entrants
     */
    private function ids(Tie $tie) : array {
        return array_map(fn (Entrant $entrant) : int|string => $this->idOf[spl_object_id($entrant)], $tie->entrants);
    }

    private function refused(string $problem, ?Tie $tie = null) : CannotFinishRoundException {
        return new CannotFinishRoundException(
            sprintf("%s can't be finished: %s", ucfirst($this->plan->roundName($this->round)), $problem),
            tie: $tie,
        );
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return iterable<array{int,list<Entrant>}> every row that's level with the one above, and all entrants of its rank
     */
    private static function levels(array $rows) : iterable {
        for ($i = 1; $i < count($rows); ++$i) {
            $rank = $rows[$i]->rank;
            if ($rows[$i - 1]->rank === $rank) {
                $level = array_filter($rows, static fn (TableRow $row) : bool => $row->rank === $rank);

                yield [$i, array_column($level, 'entrant')];
            }
        }
    }
}
