<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why the plan of a running tournament can't be changed like this, see InvalidPlanChangeException.
 */
enum PlanChangeRefusal
{
    /** A group of a round that's being played or finished would be another, or its round would have to wait */
    case StartedRound;

    /** The ranking rules of the plan would change after a round was finished */
    case RankingRules;

    /** An entrant who has withdrawn or been replaced would get a new spot */
    case EntrantLeft;

    /** An entrant would be, or could get, into one round twice */
    case EntrantTwice;

    /** The new rules can't take from a finished round: a tie decides who they take, or they select the impossible */
    case FinishedRound;

    /** A group can't be paired, or the tournament would get too many games */
    case Pairing;

    /** The plan doesn't work for this tournament, as with the late entrants of a group */
    case Plan;

    /** Moves made by hand would be dropped */
    case ChangedByHand;
}
