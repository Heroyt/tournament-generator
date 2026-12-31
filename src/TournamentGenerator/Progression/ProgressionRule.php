<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Entrant;
use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Rule;
use TournamentGenerator\Tables;

/**
 * What decides who moves on into a group. It stands in the entrant list of that group, and its place there is the
 * seeding of those who move.
 *
 * An own rule saves the ids of its source groups and reads them back with SavedState::group().
 */
interface ProgressionRule extends Rule
{
    /**
     * @return list<Group> the groups it takes entrants from, all of earlier rounds; the objects that are in the plan
     */
    public function sources() : array;

    /**
     * @return null|int how many will move, or null if that depends on the results, which isn't supported yet
     */
    public function count() : ?int;

    /**
     * Where one of those who move will come from. It's asked when the plan is made, before anybody is known.
     *
     * @param int $number which of them, from 1 to count()
     */
    public function openSpot(int $number) : OpenSpot;

    /**
     * Who moves, the strongest first. It's also asked with level entrants in another order, to see whether a tie
     * decides anything, so it mustn't depend on anything but the tables.
     *
     * @param Tables $tables those of the source groups
     *
     * @return list<Entrant> as many as count(), each from a source group and nobody twice
     */
    public function select(Tables $tables) : array;
}
