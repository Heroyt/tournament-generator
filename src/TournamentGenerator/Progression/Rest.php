<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;

/**
 * Everyone from the groups whom no other rule takes when their round is finished: new Rest($a, $b). They move by
 * their rank, and those of one rank in the order of the groups.
 *
 * A group has only one rest. How many it moves is known from the start if it's certain how many the other rules take.
 */
final readonly class Rest implements ProgressionRule
{
    /** @var non-empty-list<Group> */
    public array $from;

    public function __construct(Group ...$from) {
        $from = array_values($from);
        if ([] === $from) {
            throw new InvalidPlanException('The rest needs a group to take entrants from.');
        }
        foreach ($from as $i => $group) {
            if (array_search($group, $from, true) !== $i) {
                throw new InvalidPlanException(sprintf('The rest names group %s twice.', Id::shown($group->id)));
            }
        }
        $this->from = $from;
    }

    public static function type() : string {
        return 'rest';
    }

    public function toState() : array {
        return ['from' => array_map(static fn (Group $group) : int|string => $group->id, $this->from)];
    }

    public static function fromState(SavedState $state) : static {
        return new self(...$state->groups('from'));
    }

    public function sources() : array {
        return $this->from;
    }

    /**
     * It depends on the other rules, which the plan looks at.
     */
    public function count() : ?int {
        return null;
    }

    public function openSpot(int $number) : OpenSpot {
        return new OpenSpot($this->from);
    }

    public function select(Tables $tables) : array {
        $rows = [];
        foreach ($this->from as $group) {
            array_push($rows, ...$tables->left($group));
        }
        // The sort is stable, so the order of the groups stays within a rank
        usort($rows, static fn (TableRow $a, TableRow $b) : int => $a->rank <=> $b->rank);

        return array_map(static fn (TableRow $row) => $row->entrant, $rows);
    }

    /**
     * @internal
     */
    public function takesFrom(Group $group) : bool {
        return in_array($group, $this->from, true);
    }
}
