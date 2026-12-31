<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * More points per game rank higher, so it's fair to those who have played less. Without a game it's 0 per game.
 */
final readonly class PointsPerGame implements RankingRule
{
    public static function type() : string {
        return 'points-per-game';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        // Averages are compared by cross multiplication, which is exact, unlike floats
        return static fn (TableRow $a, TableRow $b) : int => $b->points * max(1, $a->games) <=> $a->points * max(1, $b->games);
    }
}
