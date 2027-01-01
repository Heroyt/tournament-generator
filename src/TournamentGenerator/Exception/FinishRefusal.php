<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why a round couldn't be finished, see CannotFinishRoundException. A correction that moves entrants finishes rounds
 * again, and gives the same reasons in Correction::$cannotMove.
 */
enum FinishRefusal
{
    /** Every round is finished already */
    case TournamentOver;

    /** Every round of the category, see $category, is finished already */
    case CategoryOver;

    /** The category, see $category, waits for another one: none of its rounds has started */
    case CategoryWaits;

    /** Games are open, see $openGames: record their results or cancel them */
    case OpenGames;

    /** The round can't be stopped while a deciding game, see $openGames, still decides between level entrants, $tie */
    case DecidingGameOpen;

    /** A tie, see $tie, decides who moves on or into which group */
    case Tie;

    /** An entrant, see $entrants, would move into the groups, see $groups, and be in one round twice */
    case EntrantTwice;

    /** The rule of a group, see $groups, selects what it can't, see $entrants for those it shouldn't name */
    case ImpossibleSelection;

    /** The pairing or the points of an open group, see $groups, don't fit the number of entrants it gets */
    case Pairing;

    /** The tournament would get too many games */
    case TooManyGames;
}
