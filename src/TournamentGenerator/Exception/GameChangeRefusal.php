<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a game couldn't be added, removed or moved.
 */
enum GameChangeRefusal
{
    /** The round of the group or of the game is finished */
    case RoundFinished;

    /** The round of the group hasn't started, games are only added to a round that's being played */
    case RoundNotStarted;

    /** An entrant isn't in the group, see $entrants */
    case ForeignEntrant;

    /** An entrant is named twice, see $entrants */
    case EntrantTwice;

    /** A game needs two or more entrants */
    case TooFewEntrants;

    /** The points of the group or the library have no game of so many entrants */
    case GameSize;

    /** The tournament, or the numbers of the group's games, have no room for another one */
    case TooManyGames;

    /** Only added games can be removed */
    case NotAdded;

    /** The game has a result */
    case HasResult;

    /** A cancelled game can't be moved */
    case Cancelled;

    /** A game can't be moved before a game that's over, see $otherGame */
    case TargetOver;

    /** A game can't be moved before itself */
    case BeforeItself;

    /** The game would be played before a game its round waits for, see $otherGame */
    case WaitsForRound;

    /** The game would be played after a game whose round waits for its round, see $otherGame */
    case RoundWaitsForIt;

    /** The entrant has left the tournament, or the game isn't played as an entrant has or its spot stays empty */
    case Withdrawn;
}
