<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a result couldn't be recorded, removed or made, see InvalidResultException.
 */
enum ResultRefusal
{
    /** The round of the game hasn't started */
    case RoundNotStarted;

    /** The round of the game is finished: correction() and correct() change its results */
    case RoundFinished;

    /** The game is cancelled, restoreGame() brings it back */
    case Cancelled;

    /** One of the spots of the game stays empty, so it takes no result */
    case NotPlayed;

    /** An entrant of the game has withdrawn, see $entrants: the game isn't played, or the result names them */
    case Withdrawn;

    /** The result names somebody who doesn't play in the game, see $entrants */
    case ForeignEntrant;

    /** The result names an entrant twice, see $entrants */
    case EntrantTwice;

    /** An entrant of the result has neither a score nor a position, see $entrants */
    case NoScoreOrPosition;

    /** A score is further from zero than the library takes, see $entrants */
    case ScoreOutOfRange;

    /** Others have a score and this one hasn't, see $entrants */
    case MissingScore;

    /** The result has no position for an entrant, see $entrants */
    case MissingPosition;

    /** The positions can't all be true, as two best ones that don't share the first */
    case ImpossiblePositions;
}
