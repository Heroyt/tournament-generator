<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * The higher score ranks higher, or the lower one where the lowest score wins. Across groups it's the score per game,
 * see ScorePerGame, and so it is as soon as one of the level entrants has a game they didn't play because an opponent
 * or they themselves left: the total would be short of that game. In a table over groups of which only some say that the lowest score wins, it separates nobody.
 */
final readonly class TotalScore implements RankingRule
{
    public static function type() : string {
        return 'total-score';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        if ($level->acrossGroups || array_any($level->rows, static fn (TableRow $row) : bool => $row->withoutPlay > 0)) {
            return new ScorePerGame()->comparison($level);
        }
        $direction = $level->lowestScoreWins ? -1 : 1;

        return static fn (TableRow $a, TableRow $b) : int => $direction * ($b->score <=> $a->score);
    }
}
