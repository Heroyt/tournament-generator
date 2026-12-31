<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A spot in a group whose entrant isn't known yet, because it depends on another group. It stands in the place of the
 * entrant in a game.
 */
final readonly class OpenSpot
{
    /**
     * @param Group    $from the group the entrant will come from
     * @param null|int $rank the rank the entrant will have there, null if the rule doesn't go by rank
     */
    public function __construct(
        public Group $from,
        public ?int $rank = null,
    ) {}
}
