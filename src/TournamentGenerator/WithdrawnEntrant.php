<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * An entrant withdrew, see Tournament::withdraw(). Restoring them takes the change out again.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class WithdrawnEntrant implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param TEntrant   $entrant
     * @param Withdrawal $games   what was chosen for their games
     */
    public function __construct(
        public Entrant $entrant,
        public Withdrawal $games,
    ) {}
}
