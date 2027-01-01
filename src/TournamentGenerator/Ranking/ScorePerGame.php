<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * The higher score per game ranks higher, or the lower one where the lowest score wins. Without a game it's 0 per
 * game. Games an entrant didn't play, because an opponent or they themselves left, aren't counted: nobody's average
 * gets worse, or better, by a game nobody scored in. In a table over groups of which only some say that the lowest score wins, it separates nobody.
 */
final readonly class ScorePerGame implements RankingRule
{
    public static function type() : string {
        return 'score-per-game';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function comparison(LevelEntrants $level) : Closure {
        if (null === $level->lowestScoreWins) {
            return static fn () : int => 0;
        }
        $direction = $level->lowestScoreWins ? -1 : 1;

        // Averages are compared by cross multiplication, which is exact, unlike floats
        return static fn (TableRow $a, TableRow $b) : int => $direction * (
            $b->score * max(1, $a->games - $a->withoutPlay) <=> $a->score * max(1, $b->games - $b->withoutPlay)
        );
    }
}
