<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a result of a finished round couldn't be corrected.
 */
enum CorrectionRefusal
{
    /** The round of the game isn't finished: record() and removeResult() change its results */
    case RoundNotFinished;

    /** The game has no result to correct or to remove, as it was cancelled or isn't played anyway */
    case NothingToCorrect;

    /** The reason why the game wasn't played is missing, invalid, or given together with a result */
    case InvalidReason;

    /** The correction was made from the tournament before another change, calculate it again */
    case Stale;

    /** The correction changes later rounds, so it has to be said what happens to them */
    case ChoiceNeeded;

    /** A tie decides who moves on and has to be settled first, see $tie */
    case Tie;

    /** The entrants can't move as the corrected table says, only keeping the later rounds is possible */
    case CannotMove;
}
