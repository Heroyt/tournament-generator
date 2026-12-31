<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * The lot decides, so nobody stays level. It follows from the seed, the group and the entrant: the same tournament
 * always draws the same order, whatever the results. Across groups everyone keeps the lot drawn in the own group, in a
 * table over several groups the one of the first of them in the plan that they're in.
 */
final readonly class DrawingByLot implements RankingRule
{
    public static function type() : string {
        return 'drawing-by-lot';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        $lots = [];
        foreach ($level->lots() as $i => $lot) {
            $lots[spl_object_id($level->rows[$i]->entrant)] = $lot;
        }

        return static fn (TableRow $a, TableRow $b) : int => strcmp(
            $lots[spl_object_id($a->entrant)],
            $lots[spl_object_id($b->entrant)],
        );
    }
}
