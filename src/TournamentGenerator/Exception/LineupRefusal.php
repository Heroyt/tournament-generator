<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why somebody couldn't join a group late or be removed from it, couldn't withdraw or be replaced, or couldn't come
 * back.
 */
enum LineupRefusal
{
    /** The round of the group is finished; to undo a withdrawal, a round with the entrant was finished since */
    case RoundFinished;

    /** The round of the group hasn't started, only groups of rounds that are being played can be joined */
    case RoundNotStarted;

    /** The id of the entrant can't be used, it has to be valid UTF-8 text or a whole number */
    case InvalidEntrant;

    /** The entrant already plays in the group $otherGroup of the same round */
    case AlreadyInRound;

    /**
     * The entrant has a place in group $otherGroup of a later round, and could move there a second time; or plays in
     * group $otherGroup and would move into a later round from it and from the one they're to get into.
     */
    case InLaterRound;

    /** The pairing of the group doesn't say how somebody joins it, see Pairing\JoinablePairing */
    case NotJoinable;

    /** The pairing of the group, or of the later group $otherGroup, has no games for one more */
    case Pairing;

    /** The plan with the larger group doesn't work, for example a later rule takes the entrant twice */
    case Plan;

    /** The tournament, or the numbers of a group's games, have no room for more */
    case TooManyGames;

    /** The entrant didn't join the group late */
    case NotLateEntrant;

    /** Somebody joined the group after the entrant, see $entrants, and has to be removed first */
    case JoinedSince;

    /** The entrant has results, see $games */
    case HasResult;

    /** Games were added for the entrant by hand, see $games, and have to be removed first */
    case ChangedByHand;

    /** The tournament has no such entrant */
    case UnknownEntrant;

    /** The entrant has withdrawn */
    case Withdrawn;

    /** The entrant has been replaced, see $entrants for who has their spots now */
    case Replaced;

    /** The entrant hasn't withdrawn, so there's nothing to undo */
    case NotWithdrawn;

    /** The entrant has no spot in a current or later round that could be taken over */
    case NoSpot;

    /** The tournament is over */
    case TournamentOver;
}
