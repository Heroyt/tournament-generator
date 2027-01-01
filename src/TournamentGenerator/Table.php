<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * The ranking of the entrants of a group, or over several groups, calculated from the results of their games.
 *
 * Entrants are ordered by the ranking rules of the group, or of the plan if the group has none. Without a choice these
 * are points and then score, both per game. So it makes no difference to those who have played equally often, and it's
 * fair to those who haven't. Those whom the rules leave level can be separated by deciding games, and after those by
 * an order by hand. Deciding games count for nothing else.
 *
 * A table over several groups, see Tournament::tableOver(), has ranking rules of its own and no deciding games or orders
 * by hand: those only count within their groups.
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of its entrants
 */
final readonly class Table
{
    /**
     * @internal a tournament gives its tables
     *
     * @param list<TableRow<TEntrant>> $rows best first, level entrants in the order of their seeding
     */
    public function __construct(public array $rows) {}

    /**
     * @internal to see whether a tie decides anything
     *
     * @return list<TableRow<TEntrant>> the rows with two level ones the other way round
     */
    public function exchanged(int $a, int $b) : array {
        $rows = $this->rows;
        // What separated a row from the one above belongs to its place
        [$rows[$a], $rows[$b]] = [
            $this->rows[$b]->ranked($this->rows[$b]->rank, $this->rows[$a]->separatedBy),
            $this->rows[$a]->ranked($this->rows[$a]->rank, $this->rows[$b]->separatedBy),
        ];

        return array_values($rows);
    }

    /**
     * @internal as an order by hand of every tie leaves the table, if it keeps the order of the rows
     *
     * @return self<TEntrant>
     */
    public function apart() : self {
        return new self(array_map(
            static fn (TableRow $row, int $place) : TableRow => $row->ranked($place + 1, $row->separatedBy),
            $this->rows,
            array_keys($this->rows),
        ));
    }

    /**
     * @internal what progression rules select from
     *
     * @param null|array<int,true> $gone those to leave out, by the object of the entrant; by default all who have left
     *
     * @return self<TEntrant> the table without them, the others ranked as if they had never been there
     */
    public function standing(?array $gone = null) : self {
        $left = static fn (TableRow $row) : bool => null === $gone
            ? $row->hasLeft()
            : isset($gone[spl_object_id($row->entrant)]);
        if (!array_any($this->rows, $left)) {
            return $this;
        }
        $rows = [];
        $rank = $previous = 0;
        foreach ($this->rows as $row) {
            if ($left($row)) {
                continue;
            }
            if ($row->rank !== $previous) {
                $previous = $row->rank;
                $rank = count($rows) + 1;
            }
            $rows[] = $row->ranked($rank, [] === $rows ? null : $row->separatedBy);
        }

        return new self($rows);
    }

    /**
     * Who is level with whom: nothing has decided between the entrants of one tie, although one row comes first.
     *
     * @return list<list<TEntrant>> the entrants of each tie, best tie first
     */
    public function ties() : array {
        $ranks = [];
        foreach ($this->rows as $row) {
            $ranks[$row->rank][] = $row->entrant;
        }

        return array_values(array_filter($ranks, static fn (array $entrants) : bool => count($entrants) > 1));
    }
}
