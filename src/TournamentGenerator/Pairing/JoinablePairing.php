<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;

/**
 * A pairing that a late entrant can join while the group is playing, see Tournament::addLateEntrant(). The games there are
 * stay as they are, the pairing only says which new ones the newcomer brings. A pairing without this refuses late
 * entrants.
 */
interface JoinablePairing extends Pairing
{
    /**
     * The games that are new when somebody joins.
     *
     * @param int             $spots      how many spots the group has with the one who joins
     * @param int             $joining    which of them is new; no game so far has it
     * @param list<list<int>> $games      the spots of the games of the group that are played or still will be, without
     *                                    cancelled and deciding ones
     * @param Randomizer      $randomizer the only chance a pairing may use
     *
     * @return list<list<int>> the spots that meet in each new game, the spot $joining among them
     *
     * @throws InvalidPlanException if nobody can join such a group, the tournament adds the group to the message
     */
    public function join(int $spots, int $joining, array $games, Randomizer $randomizer) : array;
}
