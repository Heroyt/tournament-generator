<?php

declare(strict_types=1);

namespace TournamentGenerator;

final readonly class TableRow
{
    /**
     * @param int $rank  level entrants share it, the ranks they fill after that are left out
     * @param int $games how many games the entrant has played
     * @param int $score sum of the scores, games without scores add nothing
     */
    public function __construct(
        public Entrant $entrant,
        public int $rank,
        public int $games,
        public int $wins,
        public int $draws,
        public int $losses,
        public int $points,
        public int $score,
    ) {}
}
