<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * One game of a Timeline.
 *
 * @template-covariant TEntrant of Entrant|OpenSpot = Entrant|OpenSpot as in Game
 */
final readonly class TimelineGame
{
    /**
     * @internal a tournament gives its timeline
     *
     * @param Game<TEntrant> $game
     * @param int            $start minutes from the start of the tournament
     * @param int            $end   when it's over, without the break after it
     */
    public function __construct(public Game $game, public int $start, public int $end) {}
}
