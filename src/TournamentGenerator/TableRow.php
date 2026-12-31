<?php

declare(strict_types=1);

namespace TournamentGenerator;

final readonly class TableRow
{
    /**
     * Each game is counted once, so wins, seconds, thirds, draws and losses add up to games: a shared position is a
     * draw, a position held alone is a win if it's first, a loss if it's last or below third, and otherwise a second
     * or third.
     *
     * @param int $rank  level entrants share it, the ranks they fill after that are left out
     * @param int $games how many games the entrant has played
     * @param int $score sum of the scores, games without scores add nothing
     */
    public function __construct(
        public Entrant $entrant,
        public int $rank,
        public int $games,
        public int $wins,
        public int $seconds,
        public int $thirds,
        public int $draws,
        public int $losses,
        public int $points,
        public int $score,
    ) {}
}
