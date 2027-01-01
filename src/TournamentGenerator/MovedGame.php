<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A game was moved to another place in the order of games, see Tournament::moveGame().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class MovedGame implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param Game<OpenSpot|TEntrant> $game
     * @param null|string             $before the id of the game it was put before, which can be gone by now; null if it
     *                                        was moved to the end
     */
    public function __construct(
        public Game $game,
        public ?string $before,
    ) {}
}
