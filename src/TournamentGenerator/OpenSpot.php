<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A spot in a group whose entrant isn't known yet, because it depends on another group. It stands in the place of the
 * entrant in a game.
 */
final readonly class OpenSpot
{
    /** @var non-empty-list<Group> the groups the entrant can come from */
    public array $from;

    /**
     * @param Group|non-empty-list<Group> $from the group or groups the entrant can come from
     * @param null|int                    $rank the rank the entrant will have there, null if the rule doesn't go by rank
     */
    public function __construct(
        Group|array $from,
        public ?int $rank = null,
    ) {
        $this->from = $from instanceof Group ? [$from] : $from;
    }
}
