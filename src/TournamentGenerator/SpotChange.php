<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * One spot of a later group that a correction would fill differently.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class SpotChange
{
    /**
     * @internal a tournament gives it in a correction
     *
     * @param int|string    $group id of the group
     * @param int           $spot  the place in the group, by seeding, from 0
     * @param null|TEntrant $in    who moves into the spot, null if it's open or empty then
     * @param null|TEntrant $out   who has it now, null if it's open or empty
     */
    public function __construct(
        public int|string $group,
        public int $spot,
        public ?Entrant $in,
        public ?Entrant $out,
    ) {}
}
