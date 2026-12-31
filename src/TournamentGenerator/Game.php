<?php

declare(strict_types=1);

namespace TournamentGenerator;

final readonly class Game
{
    /**
     * @param string           $id       the group's id and the number of the game in the group, for example "A-3"
     * @param int|string       $group    id of the group
     * @param list<int|string> $entrants ids of the entrants who meet
     */
    public function __construct(
        public string $id,
        public int|string $group,
        public array $entrants,
    ) {}
}
