<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A game was cancelled, see Tournament::cancelGame() and finishRound(). Restoring it takes the change out again.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class CancelledGame implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param Game<OpenSpot|TEntrant> $game
     * @param bool                    $byFinishing whether finishRound() cancelled it, as the round was stopped with
     *                                             games still open
     */
    public function __construct(
        public Game $game,
        public string $reason,
        public bool $byFinishing,
    ) {}
}
