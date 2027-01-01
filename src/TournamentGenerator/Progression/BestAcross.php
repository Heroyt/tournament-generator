<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;

/**
 * The best of those with the same rank in several groups of one round: new BestAcross(4, rank: 3, from: [$a, $b, $c,
 * $d, $e, $f]) takes the four best of the six third-placed. A group without that rank has nobody to compare.
 *
 * They're compared by the ranking rules of the plan, whatever rules the groups have, and always per game, as groups of
 * other sizes play other numbers of games. So total points, total score and wins count per game here. Nobody has met
 * anybody of another group, so the direct encounter separates nobody. The lot of an entrant is the one drawn in their
 * group.
 *
 * Those who stay level keep the order of the groups. An organiser can set their order by hand, as of entrants who are
 * level in one group.
 */
final readonly class BestAcross implements ProgressionRule
{
    /** @var non-empty-list<Group> */
    public array $from;

    /**
     * @param int          $count how many move
     * @param int          $rank  which of each group are compared
     * @param array<Group> $from  in the order that stays among those who are level
     */
    public function __construct(
        public int $count,
        public int $rank,
        array $from,
    ) {
        $from = array_values($from);
        if ([] === $from) {
            throw new InvalidPlanException('The best across groups need groups to take entrants from.');
        }
        foreach ($from as $i => $group) {
            if (array_search($group, $from, true) !== $i) {
                throw new InvalidPlanException(
                    sprintf('The best across groups name group %s twice.', Id::shown($group->id))
                );
            }
            if ($group->lowestScoreWins !== $from[0]->lowestScoreWins) {
                throw new InvalidPlanException(
                    sprintf(
                        "Groups %s and %s can't be compared, the lowest score wins in only one of them.",
                        Id::shown($from[0]->id),
                        Id::shown($group->id),
                    )
                );
            }
        }
        if ($count < 1 || $count > count($from)) {
            throw new InvalidPlanException(
                sprintf('The best across %d groups are from 1 to %1$d entrants, one of each, not %d.', count($from), $count)
            );
        }
        if ($rank < 1) {
            throw new InvalidPlanException("No group has a rank {$rank}, ranks start at 1.");
        }
        if ($rank > Limits::RANK) {
            throw new InvalidPlanException(sprintf('Ranks go up to %d at most.', Limits::RANK));
        }
        $this->from = $from;
    }

    public static function type() : string {
        return 'best-across';
    }

    public function toState() : array {
        return [
            'count' => $this->count,
            'rank'  => $this->rank,
            'from'  => array_map(static fn (Group $group) : int|string => $group->id, $this->from),
        ];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('count'), $state->int('rank'), $state->groups('from'));
    }

    public function sources() : array {
        return $this->from;
    }

    public function count() : int {
        return $this->count;
    }

    public function openSpot(int $number) : OpenSpot {
        return new OpenSpot($this->from, $this->rank);
    }

    public function select(Tables $tables) : array {
        return array_map(
            static fn (TableRow $row) => $row->entrant,
            array_slice($this->compared($tables), 0, $this->count),
        );
    }

    /**
     * @internal
     *
     * @return list<TableRow> those of the rank in every group, ranked among each other
     */
    public function compared(Tables $tables) : array {
        $rows = [];
        foreach ($this->from as $group) {
            $row = $tables->of($group)->rows[$this->rank - 1] ?? null;
            if (null !== $row) {
                $rows[] = $row;
            }
        }

        return $tables->across($rows);
    }
}
