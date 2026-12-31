<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * More wins rank higher. Across groups it's more wins per game.
 */
final readonly class Wins implements RankingRule
{
    public static function type() : string {
        return 'wins';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        if ($level->acrossGroups) {
            // Averages are compared by cross multiplication, which is exact, unlike floats
            return static fn (TableRow $a, TableRow $b) : int => $b->wins * max(1, $a->games) <=> $a->wins * max(1, $b->games);
        }

        return static fn (TableRow $a, TableRow $b) : int => $b->wins <=> $a->wins;
    }
}
