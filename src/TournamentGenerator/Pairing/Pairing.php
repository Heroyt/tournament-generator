<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Rule;

/**
 * Decides who plays whom in a group.
 */
interface Pairing extends Rule
{
    /**
     * How many entrants one game needs. A group whose number of entrants depends on results and comes out smaller has
     * no games.
     */
    public function fewestEntrants() : int;

    /**
     * The games of a group, in the order they should be played.
     *
     * A spot is a position in the entrant list of the group, counted from 0 in the order of the seeding.
     * So a pairing needs no ids, and it doesn't matter whether somebody already has the spot.
     *
     * @param int        $spots      how many spots the group has
     * @param Randomizer $randomizer the only chance a pairing may use. It's the same for the same seed and group, so
     *                               that they give the same games.
     *
     * @return list<list<int>> the spots that meet in each game
     *
     * @throws InvalidPlanException if no games can be made of so many spots, the tournament adds the group to
     *                              the message
     */
    public function games(int $spots, Randomizer $randomizer) : array;
}
