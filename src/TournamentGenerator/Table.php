<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * The ranking of the entrants of a group, calculated from the results of its games.
 *
 * Entrants are ordered by the ranking rules of the group, or of the plan if the group has none. Without a choice these
 * are points and then score, both per game. So it makes no difference to those who have played equally often, and it's
 * fair to those who haven't. Those whom the rules leave level can be separated by deciding games, and after those by
 * an order by hand. Deciding games count for nothing else.
 */
final readonly class Table
{
    /**
     * @internal a tournament gives its tables
     *
     * @param list<TableRow> $rows best first, level entrants in the order of their seeding
     */
    public function __construct(public array $rows) {}

    /**
     * Who is level with whom: nothing has decided between the entrants of one tie, although one row comes first.
     *
     * @return list<list<Entrant>> the entrants of each tie, best tie first
     */
    public function ties() : array {
        $ranks = [];
        foreach ($this->rows as $row) {
            $ranks[$row->rank][] = $row->entrant;
        }

        return array_values(array_filter($ranks, static fn (array $entrants) : bool => count($entrants) > 1));
    }
}
