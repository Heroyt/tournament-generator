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
 * The entrants of a group by their rank: new Best(2, from: $a) takes the first two, Best::rank(2, from: $a) only the
 * second and Best::ranks(3, 4, from: $a) the third and the fourth.
 */
final readonly class Best implements ProgressionRule
{
    /**
     * @param int $count how many move
     * @param int $first the rank of the first of them
     */
    public function __construct(
        public int $count,
        public Group $from,
        public int $first = 1,
    ) {
        if ($count < 1) {
            throw new InvalidPlanException(
                sprintf('A rule of group %s has to move at least one entrant, not %d.', Id::shown($from->id), $count)
            );
        }
        if ($first < 1) {
            throw self::noRank($first, $from);
        }
        // Checked without adding the two, which could be too large for a number
        if ($count > Limits::RANK || $first > Limits::RANK - $count + 1) {
            throw self::tooHigh($from);
        }
    }

    public static function rank(int $rank, Group $from) : self {
        return new self(1, $from, $rank);
    }

    public static function ranks(int $first, int $last, Group $from) : self {
        // Checked first, so that the number of them can be worked out
        if ($first < 1) {
            throw self::noRank($first, $from);
        }
        if ($last > Limits::RANK) {
            throw self::tooHigh($from);
        }

        return new self($last - $first + 1, $from, $first);
    }

    private static function noRank(int $rank, Group $from) : InvalidPlanException {
        return new InvalidPlanException(
            sprintf('Group %s has no rank %d, ranks start at 1.', Id::shown($from->id), $rank)
        );
    }

    private static function tooHigh(Group $from) : InvalidPlanException {
        return new InvalidPlanException(
            sprintf('A rule of group %s: ranks go up to %d at most.', Id::shown($from->id), Limits::RANK)
        );
    }

    public static function type() : string {
        return 'best';
    }

    public function toState() : array {
        return ['count' => $this->count, 'from' => $this->from->id, 'first' => $this->first];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('count'), $state->group('from'), $state->int('first'));
    }

    public function sources() : array {
        return [$this->from];
    }

    public function count() : int {
        return $this->count;
    }

    public function openSpot(int $number) : OpenSpot {
        return new OpenSpot($this->from, $this->first + $number - 1);
    }

    public function select(Tables $tables) : array {
        return array_map(
            static fn (TableRow $row) => $row->entrant,
            array_slice($tables->of($this->from)->rows, $this->first - 1, $this->count),
        );
    }
}
