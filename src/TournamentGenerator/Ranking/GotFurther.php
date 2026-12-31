<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * Whoever got further ranks higher: entrants of later rounds first, by the last round each is in, also before they've
 * played a game there. A category that takes entrants from another one is further than it, categories that don't depend
 * on each other are compared round by round.
 *
 * Groups of one round aren't always equally far: the final is further than the game for third place, a gold group than a
 * silver one, a winners' group than a losers' group. That follows from who moved into them: from a better rank of the
 * same group, or from a group that was already further than the one the others came from. Where that speaks for both
 * groups or for neither, as for semi-finals fed crosswise or the groups of the first round, they're equally far.
 *
 * Those who are in the same group of their last round are ranked by that group's own table. Those of different groups
 * that are equally far stay level for the following rules: of every group the best one not yet ranked is compared by
 * them, and the best of those comes next. So every group's order is kept, and no circle can come up.
 *
 * It only works in a table over several groups. In the table of a single group, and where entrants of different groups
 * are compared to move on, it separates nobody, as those tables decide who gets further.
 */
final readonly class GotFurther implements RankingRule
{
    public static function type() : string {
        return 'got-further';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        $far = [];
        foreach ($level->progress() as $i => $progress) {
            $far[spl_object_id($level->rows[$i]->entrant)] = $progress;
        }

        // The ranking keeps the order of the groups, it takes the following rules too
        return static fn (TableRow $a, TableRow $b) : int => $far[spl_object_id($b->entrant)] <=> $far[spl_object_id($a->entrant)];
    }
}
