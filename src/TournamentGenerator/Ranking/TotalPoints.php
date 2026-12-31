<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * More points rank higher. Across groups it's more points per game.
 */
final readonly class TotalPoints implements RankingRule
{
    public static function type() : string {
        return 'total-points';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        if ($level->acrossGroups) {
            return new PointsPerGame()->comparison($level);
        }

        return static fn (TableRow $a, TableRow $b) : int => $b->points <=> $a->points;
    }
}
