<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A game was added to a group by hand, see Tournament::addGame(). Removing it takes the change out again.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class AddedGame implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param Game<OpenSpot|TEntrant> $game
     */
    public function __construct(public Game $game) {}
}
