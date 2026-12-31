<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use TournamentGenerator\Ranking\LevelEntrants;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;

/**
 * An own ranking rule: the score difference in the games among the level entrants, of which no game counts more than
 * the cap.
 */
final readonly class ScoreDifference implements RankingRule
{
    public function __construct(private int $cap) {}

    public static function type() : string {
        return 'score-difference';
    }

    public function toState() : array {
        return ['cap' => $this->cap];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('cap'));
    }

    public function comparison(LevelEntrants $level) : Closure {
        $difference = [];
        foreach ($level->rows as $row) {
            $difference[spl_object_id($row->entrant)] = 0;
        }
        // Scores of groups with other winners can't be compared
        if (null === $level->lowestScoreWins) {
            return static fn () : int => 0;
        }
        $direction = $level->lowestScoreWins ? -1 : 1;
        foreach ($level->games() as $game) {
            $result = $level->result($game);
            assert($game->allEntrantsKnown());
            foreach ($game->entrants as $entrant) {
                foreach ($game->entrants as $other) {
                    $margin = $direction * (($result->score($entrant) ?? 0) - ($result->score($other) ?? 0));
                    $difference[spl_object_id($entrant)] += max(-$this->cap, min($this->cap, $margin));
                }
            }
        }

        return static fn (TableRow $a, TableRow $b) : int => $difference[spl_object_id($b->entrant)] <=> $difference[spl_object_id($a->entrant)];
    }
}
