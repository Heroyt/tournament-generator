<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What happens to the games of an entrant who withdraws, see Tournament::withdraw(). Games in finished rounds always
 * stay as they are.
 */
enum Withdrawal : string
{
    /**
     * The open games are lost: an opponent who's left alone wins without playing, and no scores are made up. In a game
     * of three or more, the others still play, and whoever withdrew is last.
     */
    case OpenGamesLost = 'lost';

    /**
     * All games are deleted, the played ones too, as if the entrant had never been drawn against anybody: their results
     * are gone from the tables, also those of the others in games of three or more.
     */
    case AllGamesDeleted = 'deleted';

    /** The open games won't be played and count for nobody, as cancelled ones */
    case OpenGamesUnplayed = 'unplayed';
}
