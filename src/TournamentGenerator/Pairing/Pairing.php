<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use TournamentGenerator\Rule;

/**
 * Decides who plays whom in a group.
 */
interface Pairing extends Rule
{
    /**
     * The games of a group, in the order they should be played.
     *
     * A spot is a position in the entrant list of the group, counted from 0 in the order of the seeding.
     * So a pairing needs no ids, and it doesn't matter whether somebody already has the spot.
     *
     * @param int $spots how many spots the group has
     *
     * @return list<list<int>> the spots that meet in each game
     */
    public function games(int $spots) : array;
}
