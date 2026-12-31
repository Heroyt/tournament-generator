<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Game;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;

/**
 * Who has which spot of every group. A spot holds the id an entrant had when the tournament started, or is open.
 *
 * @internal
 */
final readonly class Lineups
{
    /**
     * @param array<list<int|OpenSpot|string>> $byGroup who has each spot so far, by the id of the group
     */
    public function __construct(
        private Plan $plan,
        public array $byGroup,
    ) {}

    /**
     * @return list<int|string> the ids of those who are known in the group, in the order of their spots
     */
    public function known(int|string $group) : array {
        return array_values(
            array_filter($this->byGroup[$group], static fn (int|OpenSpot|string $id) : bool => !$id instanceof OpenSpot)
        );
    }

    /**
     * @return list<IdentifiedEntrant> of the game, whose round has started
     */
    public function identified(Game $game) : array {
        return array_map(
            function (int $spot) use ($game) : IdentifiedEntrant {
                $id = $this->byGroup[$game->group][$spot];
                assert(!$id instanceof OpenSpot);

                return new IdentifiedEntrant($id, $this->plan->entrant($id));
            },
            $game->spots,
        );
    }
}
