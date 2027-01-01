<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a tie couldn't be settled like this, by an order by hand or a deciding game, see InvalidSettlementException.
 */
enum SettlementRefusal
{
    /** The tournament is over */
    case TournamentOver;

    /** The round of the group or of the game is finished */
    case RoundFinished;

    /** The round of the group hasn't started */
    case RoundNotStarted;

    /** The group of an order that settles a tie of a correction isn't in the corrected round */
    case OtherRound;

    /** The reason is empty or not valid UTF-8 text */
    case InvalidReason;

    /** An entrant isn't in the group, see $entrants, or in $otherGroup; or in no group of the round */
    case ForeignEntrant;

    /** An entrant has left the tournament, see $entrants */
    case Withdrawn;

    /** An entrant is named twice, see $entrants */
    case EntrantTwice;

    /** It takes two or more entrants */
    case TooFewEntrants;

    /** The entrants, see $entrants, aren't level */
    case NotLevel;

    /** An order needs everyone who is level, $entrants are those that are missing */
    case IncompleteTie;

    /** The category, see $categories, has no round that's being played */
    case NoCurrentRound;

    /** The entrants are level across groups in several categories, see $categories: name one */
    case AmbiguousRound;

    /** The game isn't a deciding game */
    case NotDecidingGame;

    /** The deciding game has a result */
    case HasResult;

    /** The points of the group or the library have no game of so many entrants */
    case GameSize;

    /** The tournament, or the numbers of the group's games, have no room for another one */
    case TooManyGames;
}
