<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What happens to later rounds with a correction that changes them, see Tournament::correct().
 */
enum LaterRounds : string
{
    /** The entrants move as the corrected table says, and played games that no longer fit lose their results */
    case MoveEntrants = 'move';

    /** The later rounds stay as they were played, only the table of the finished round is corrected */
    case Keep = 'keep';
}
