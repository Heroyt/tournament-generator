<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * An entrant was replaced by another one, see Tournament::replace().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class ReplacedEntrant implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param TEntrant    $entrant who left
     * @param TEntrant    $by      who came in for them
     * @param Replacement $results what was chosen for the results
     */
    public function __construct(
        public Entrant $entrant,
        public Entrant $by,
        public Replacement $results,
    ) {}
}
