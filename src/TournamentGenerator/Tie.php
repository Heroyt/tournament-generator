<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * Entrants of a group whom no ranking rule could separate.
 */
final readonly class Tie
{
    /**
     * @internal a tournament gives its ties
     *
     * @param int|string    $group    id of the group
     * @param list<Entrant> $entrants in the order of their seeding
     */
    public function __construct(
        public int|string $group,
        public array $entrants,
    ) {}
}
