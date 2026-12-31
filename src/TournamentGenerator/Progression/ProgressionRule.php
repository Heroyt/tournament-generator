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
 * An own rule saves the ids of its source groups and reads them back with SavedState::group() or groups().
 */
interface ProgressionRule extends Rule
{
    /**
     * @return list<Group> the groups it takes entrants from, all of one earlier round; the objects that are in the plan
     */
    public function sources() : array;

    /**
     * How many will move, or null if that depends on the results. A rule that takes from a group whose size depends on
     * results moves as many as are there, at most this many.
     *
     * @return null|int at least one
     */
    public function count() : ?int;

    /**
     * Where one of those who move will come from. It's asked when the plan is made, before anybody is known, and only
     * if the number of those who move is certain then.
     *
     * @param int $number which of them, from 1 to that number
     */
    public function openSpot(int $number) : OpenSpot;

    /**
     * Who moves, the strongest first. It's also asked with level entrants in another order, to see whether a tie
     * decides anything, so it mustn't depend on anything but the tables. With a rule of the application, every order
     * that an organiser could give is tried if there are at most 5040 of them. With more, not every combination is, so
     * a tie that only decides together with particular orders of several other ones can be missed, and the order of
     * the seeding counts in it.
     *
     * @param Tables $tables those of the source groups
     *
     * @return list<Entrant> as many as count(), each from a source group and nobody twice
     */
    public function select(Tables $tables) : array;
}
