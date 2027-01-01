<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a round couldn't be reopened, see CannotReopenRoundException.
 */
enum ReopenRefusal
{
    /** No round is finished, or none of the category, see $category */
    case NothingFinished;

    /** Games that came after the round have results, see $playedGames: remove them, after reopening $reopenFirst */
    case LaterResults;

    /** A round that couldn't start before it is finished: reopen the one of the category $reopenFirst first */
    case LaterRoundFinished;

    /** Results that a withdrawal has deleted since would be lost, see $playedGames: dropChanges drops them */
    case DeletedResults;

    /** Something done by hand would be lost, see the lists of the exception: dropChanges drops it */
    case ChangedByHand;

    /** A replacement made since would put an entrant, see $entrants, into the round twice, in the groups $groups */
    case EntrantTwice;

    /** The late entrants of later rounds can't be taken out of them again */
    case LateEntrants;

    /** The tournament would get too many games */
    case TooManyGames;
}
