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
     * @param array<Table>                        $tables by the id of the group
     * @param Closure(TableRow...):list<TableRow> $across ranks rows of different groups
     * @param array<true>                         $taken  those the other rules take, by the object of the
     *                                                    entrant; only the rest is told
     */
    public function __construct(
        private array $tables,
        private Closure $across,
        private array $taken = [],
    ) {}

    public function of(Group $group) : Table {
        return $this->tables[$group->id] ?? throw new UnknownGroupException(
            sprintf('There is no table of group %s: a rule only gets those of its sources.', Id::shown($group->id)),
            $group->id,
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
        return ($this->across)(...$rows);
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
