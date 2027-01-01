<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A later group whose entrants differ from what the corrected tables say, as it was kept as it was played, see
 * Tournament::differencesFromTables().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class TableDifference
{
    /**
     * @internal a tournament gives it
     *
     * @param int|string     $group    id of the group
     * @param list<TEntrant> $entrants who is in the group, although the tables don't put them there
     * @param list<TEntrant> $instead  whom the tables put there, who isn't in it
     */
    public function __construct(
        public int|string $group,
        public array $entrants,
        public array $instead,
    ) {}
}
