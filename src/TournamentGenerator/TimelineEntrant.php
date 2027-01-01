<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What a Timeline means for one entrant. All of it is about the games of the timeline that name them.
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of the entrant
 */
final readonly class TimelineEntrant
{
    /**
     * @internal a tournament gives its timeline
     *
     * @param TEntrant $entrant
     * @param int      $firstStart       the minute their first game starts
     * @param int      $end              the minute their last game ends, when they're done
     * @param int      $longestWait      the most minutes from the end of one of their games to the start of their next
     *                                   one, breaks included; 0 with only one game
     * @param int      $longestWaitGames the most games of others between two of theirs, 0 with only one game; it can
     *                                   be another wait than the longest one in minutes
     * @param int      $mostInARow       the most games they play one right after another in the order of the games,
     *                                   whatever breaks are between them
     */
    public function __construct(
        public Entrant $entrant,
        public int $firstStart,
        public int $end,
        public int $longestWait,
        public int $longestWaitGames,
        public int $mostInARow,
    ) {}
}
