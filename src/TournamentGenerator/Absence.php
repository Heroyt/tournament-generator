<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * Why a game isn't played by everybody it was made for, see Game::$absence. Somebody is missing because they have
 * withdrawn, or because their spot stayed empty, as too few could move on into it.
 */
enum Absence
{
    /**
     * Nobody plays it: the one who's left wins without a score. It takes no result, and result() has it once its round
     * has started.
     */
    case DecidedWithoutPlay;

    /** It won't be played and counts for nobody, as a cancelled game */
    case NotPlayed;

    /** The others play it, whoever has withdrawn is last in it */
    case OthersPlay;

    /**
     * It was deleted with the withdrawal of one of its entrants. The tournament doesn't give such a game out anymore.
     *
     * @internal
     */
    case Deleted;
}
