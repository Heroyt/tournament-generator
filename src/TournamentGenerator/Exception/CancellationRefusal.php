<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a game couldn't be cancelled or brought back.
 */
enum CancellationRefusal
{
    /** The game has a result, which has to be removed first */
    case HasResult;

    /** The game is cancelled already */
    case AlreadyCancelled;

    /** The game isn't cancelled, so there's nothing to bring back */
    case NotCancelled;

    /** The round of the game is finished */
    case RoundFinished;

    /** The round of the game hasn't started */
    case RoundNotStarted;

    /** The reason is empty or not valid UTF-8 text */
    case InvalidReason;

    /** The game isn't played anyway: an entrant of it has withdrawn, or one of its spots stays empty */
    case Withdrawn;
}
