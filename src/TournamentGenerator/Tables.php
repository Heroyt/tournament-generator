<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use TournamentGenerator\Exception\UnknownGroupException;

/**
 * The tables a progression rule decides by: those of its source groups.
 */
final readonly class Tables
{
    /**
     * @internal a tournament makes them when a round is finished
     *
     * @param array<Table>                           $tables   by the id of the group
     * @param Closure(list<TableRow>):list<TableRow> $across   ranks rows of different groups
     * @param array<true>                            $taken    those the other rules take, by the object of the
     *                                                         entrant; only the rest is told
     * @param list<Entrant>                          $exchange two entrants to rank the other way round across groups,
     *                                                         if they're level there, to see whether that decides
     */
    public function __construct(
        private array $tables,
        private Closure $across,
        private array $taken = [],
        private array $exchange = [],
    ) {}

    public function of(Group $group) : Table {
        return $this->tables[$group->id] ?? throw new UnknownGroupException(
            sprintf('There is no table of group %s: a rule only gets those of its sources.', var_export($group->id, true))
        );
    }

    /**
     * @internal
     *
     * @param list<TableRow> $rows of different groups of these tables
     *
     * @return list<TableRow> the same, ranked among each other by the rules of the plan and by orders by hand
     */
    public function across(array $rows) : array {
        $rows = ($this->across)($rows);
        if ([] === $this->exchange) {
            return $rows;
        }
        $entrants = array_column($rows, 'entrant');
        $a = array_search($this->exchange[0], $entrants, true);
        $b = array_search($this->exchange[1], $entrants, true);

        return false !== $a && false !== $b && $rows[$a]->rank === $rows[$b]->rank
            ? new Table($rows)->exchanged($a, $b)
            : $rows;
    }

    /**
     * @internal
     *
     * @return list<TableRow> the rows of the group whose entrants no other rule takes
     */
    public function left(Group $group) : array {
        return array_values(
            array_filter($this->of($group)->rows, fn (TableRow $row) : bool => !isset($this->taken[spl_object_id($row->entrant)]))
        );
    }
}
