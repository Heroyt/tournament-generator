<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What the new entrant gets from the one they replace, see Tournament::replace().
 */
enum Replacement : string
{
    /** The new one takes over the spot with everything played from it */
    case TakesOverResults = 'takenOver';

    /** The games already played stay with the old one, the new one gets the open ones and starts at zero */
    case StartsAtZero = 'startsAtZero';
}
