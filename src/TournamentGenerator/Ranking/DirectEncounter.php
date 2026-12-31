<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * The points per game earned in the games among the level entrants rank them, and those who stay level are compared
 * again by the games among only them, until none of them can be separated. A game of three or more counts only if all
 * who play in it are level. Without a game among them it's 0 per game, so it separates nobody. In a table over several
 * groups, the games among them of all those groups count.
 */
final readonly class DirectEncounter implements RankingRule
{
    public static function type() : string {
        return 'direct-encounter';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        $among = [];
        foreach ($level->rowsAmong() as $row) {
            $among[spl_object_id($row->entrant)] = $row;
        }
        $compare = new PointsPerGame()->comparison($level);

        return static fn (TableRow $a, TableRow $b) : int => $compare(
            $among[spl_object_id($a->entrant)],
            $among[spl_object_id($b->entrant)],
        );
    }
}
