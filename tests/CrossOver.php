<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use TournamentGenerator\Group;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\SavedState;
use TournamentGenerator\Tables;

/**
 * A rule of an application that looks at several tables at once: it takes the winner of the first group if the winners
 * of all of them come in the order of their ids, and its second otherwise. So it can take several ties changed together
 * to see that they decide.
 */
final readonly class CrossOver implements ProgressionRule
{
    /** @var non-empty-list<Group> */
    public array $from;

    public function __construct(Group $first, Group ...$others) {
        $this->from = [$first, ...array_values($others)];
    }

    public static function type() : string {
        return 'cross-over';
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

    public function count() : int {
        return 1;
    }

    public function openSpot(int $number) : OpenSpot {
        return new OpenSpot($this->from);
    }

    public function select(Tables $tables) : array {
        $previous = null;
        $inOrder = true;
        foreach ($this->from as $group) {
            $winner = $tables->of($group)->rows[0]->entrant->id();
            $inOrder = $inOrder && (null === $previous || $previous < $winner);
            $previous = $winner;
        }

        return [$tables->of($this->from[0])->rows[$inOrder ? 0 : 1]->entrant];
    }
}
