<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

/**
 * Why points can't be added or taken, see InvalidPointsAdjustmentException.
 */
enum PointsRefusal
{
    /** The round of the group is finished, its table has decided who moved on */
    case RoundFinished;

    /** The round of the group isn't being played yet */
    case RoundNotStarted;

    /** The entrant isn't in the table of the group */
    case NotInGroup;

    /** No points, or more than a position can be worth */
    case InvalidPoints;

    /** The reason is empty or not valid UTF-8 text */
    case InvalidReason;

    /** The tournament has no such adjustment to take back */
    case NoSuchAdjustment;
}
