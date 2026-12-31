<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use Closure;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;

/**
 * One way to order those who are level: the tables of the groups, and how rows of different groups are ranked.
 *
 * @internal
 */
final readonly class Ordering
{
    /**
     * @param array<Table>                                   $tables of the source groups, by id
     * @param Closure(TableRow...):list<TableRow>            $across ranks rows of different groups
     * @param array<int,Closure(TableRow...):list<TableRow>> $own    other rankings for some rules, by their index
     */
    public function __construct(
        public array $tables,
        public Closure $across,
        public array $own = [],
    ) {}

    /**
     * @return Closure(TableRow...):list<TableRow> how rows of different groups are ranked for the rule
     */
    public function acrossFor(int $rule) : Closure {
        return $this->own[$rule] ?? $this->across;
    }
}
