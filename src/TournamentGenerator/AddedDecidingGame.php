<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A deciding game was added, see Tournament::addDecidingGame(). Removing it takes the change out again.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class AddedDecidingGame implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param Game<OpenSpot|TEntrant> $game
     * @param bool                    $removed whether finishing its round removed the game, as it wasn't needed anymore:
     *                                         games() doesn't have it then
     */
    public function __construct(
        public Game $game,
        public bool $removed,
    ) {}
}
