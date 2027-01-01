<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * Entrants whom no ranking rule could separate: in the table of a group, or among those of different groups whom a
 * progression rule compares.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class Tie
{
    /**
     * @internal a tournament gives its ties
     *
     * @param null|int|string $group    id of the group, null if they're of different groups: only an order by hand
     *                                  or a ranking rule can separate those
     * @param list<TEntrant>  $entrants in the order of their seeding, across groups in that of the groups in the rule
     */
    public function __construct(
        public int|string|null $group,
        public array $entrants,
    ) {}
}
