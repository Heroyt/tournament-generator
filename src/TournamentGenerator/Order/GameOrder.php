<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\Game;
use TournamentGenerator\Rule;

/**
 * What decides the order of games, for the whole plan.
 */
interface GameOrder extends Rule
{
    /**
     * Orders games that are played side by side, those of the groups of one round, or of the rounds of parallel
     * categories that can be played at the same time. What comes one after the other stays so.
     *
     * Every game has to come back exactly once, as the object that was given. Within that the order is free, it may
     * also change the order inside a group. The ids of the games don't change with it.
     *
     * @param list<list<Game>> $groups the games of each group in the order of its pairing, the groups as in the round
     *
     * @return list<Game>
     */
    public function order(array $groups) : array;
}
