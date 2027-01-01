<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * How many games a group can play in a given time, see Pairing\GamesPerEntrant::mostThatFit().
 */
final readonly class GamesThatFit
{
    /**
     * @internal GamesPerEntrant works it out
     *
     * @param int $gamesPerEntrant how many games everyone plays, or one fewer
     * @param int $games           how many games that makes
     * @param int $minutes         how long those take with the breaks between them
     * @param int $playingFewer    how many entrants play one game fewer
     */
    public function __construct(
        public int $gamesPerEntrant,
        public int $games,
        public int $minutes,
        public int $playingFewer,
    ) {}
}
