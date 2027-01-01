<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Progression\ProgressionRule;

/**
 * A spot of a later group that a progression rule filled when a round was finished: the move of one entrant, or a spot
 * that stays empty as nobody could take it.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class ProgressionSpot
{
    /**
     * @internal a tournament gives it
     *
     * @param int|string      $group   id of the group of the spot
     * @param int             $spot    the place in the group, by seeding, from 0
     * @param null|TEntrant   $entrant who moved into it as the round was finished, null if it stays empty
     * @param null|int|string $from    id of the group of the finished round they came from; for an empty spot the group
     *                                 it would have come from, null if the rule takes from several
     * @param null|int        $rank    their rank in the table of that group, as it is now; for an empty spot the rank the
     *                                 rule takes, null if it doesn't go by rank
     * @param ProgressionRule $rule    the rule of the plan that moves into the spot
     */
    public function __construct(
        public int|string $group,
        public int $spot,
        public ?Entrant $entrant,
        public int|string|null $from,
        public ?int $rank,
        public ProgressionRule $rule,
    ) {}
}
