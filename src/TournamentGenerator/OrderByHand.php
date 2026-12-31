<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;

/**
 * An order of level entrants of a group that the organiser set, and why.
 *
 * It counts whenever exactly these entrants are level after the ranking rules and the deciding games. So it doesn't
 * count while one of them isn't level with the others or somebody else is level with them, and it counts again once
 * the same tie is back.
 */
final readonly class OrderByHand
{
    /**
     * @internal a tournament makes it
     *
     * @param int|string       $group    id of the group
     * @param list<Entrant>    $entrants best first
     * @param list<int|string> $ids      their ids as they were when the tournament started
     */
    public function __construct(
        public int|string $group,
        public array $entrants,
        public string $reason,
        private array $ids,
    ) {}

    /**
     * @internal
     *
     * @param list<Entrant> $tie level ones
     */
    public function isFor(array $tie) : bool {
        return count($tie) === count($this->entrants)
            && array_all($tie, fn (Entrant $entrant) : bool => in_array($entrant, $this->entrants, true));
    }

    /**
     * @internal
     */
    public function isOfSameEntrants(self $other) : bool {
        return $this->group === $other->group
            && count($this->ids) === count($other->ids)
            && [] === array_diff($this->ids, $other->ids);
    }

    /**
     * How the order compares the rows of level entrants. It only separates those it's for.
     *
     * @internal
     *
     * @param list<TableRow> $level rows that share a rank
     *
     * @return Closure(TableRow,TableRow):int
     */
    public function comparison(array $level) : Closure {
        if (!$this->isFor(array_column($level, 'entrant'))) {
            return static fn () : int => 0;
        }

        return fn (TableRow $a, TableRow $b) : int => array_search($a->entrant, $this->entrants, true)
            <=> array_search($b->entrant, $this->entrants, true);
    }

    /**
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return ['group' => $this->group, 'entrants' => $this->ids, 'reason' => $this->reason];
    }

    /**
     * An order as it was saved. Whether it counts follows from the results, so they don't have to be level.
     *
     * @internal
     *
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     * @param int                              $current the index of the current round
     */
    public static function fromState(SavedState $state, Plan $plan, array $lineups, int $current) : self {
        $state->only('group', 'entrants', 'reason');
        $group = $state->startedGroup('group', $plan, $current);
        $ids = $state->ids('entrants');
        if (count($ids) < 2) {
            throw $state->invalid('an order is of two or more entrants.', 'entrants');
        }
        $state->checkMembers($ids, $lineups[$group->id], 'group ' . var_export($group->id, true), 'entrants');
        $reason = $state->string('reason');
        if ('' === trim($reason)) {
            throw $state->invalid('an order by hand needs a reason.', 'reason');
        }

        return new self($group->id, array_map($plan->entrant(...), $ids), $reason, $ids);
    }
}
