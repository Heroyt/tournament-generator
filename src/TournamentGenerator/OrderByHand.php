<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;

/**
 * An order of level entrants that the organiser set, and why: of a group, or of entrants of different groups whom a
 * progression rule compares.
 *
 * It counts whenever exactly these entrants are level after the ranking rules and the deciding games. So it doesn't
 * count while one of them isn't level with the others or somebody else is level with them, and it counts again once
 * the same tie is back.
 *
 * Across groups, different rules can compare different groups, so the same entrants can be level in one comparison and
 * only some of them in another one. While an order counts, it also orders such a smaller tie, unless that one has an
 * order of its own.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class OrderByHand implements Change
{
    /**
     * @internal a tournament makes it
     *
     * @param null|int|string  $group    id of the group, null for entrants of different groups
     * @param list<TEntrant>   $entrants best first
     * @param list<int|string> $ids      their ids as they were when the tournament started
     * @param null|int         $round    only across groups: the index of the round of their groups in $plan->rounds
     * @param list<int|string> $groups   ids of the groups whose entrants were ordered: the one of $group, or across groups
     *                                   those of the entrants, best first
     * @param bool             $counts   whether it decides anything, as the results are now
     */
    public function __construct(
        public int|string|null $group,
        public array $entrants,
        public string $reason,
        private array $ids,
        public ?int $round = null,
        public array $groups = [],
        public bool $counts = true,
    ) {}

    /**
     * @internal
     *
     * @return self<TEntrant> the same, which says whether it counts
     */
    public function counting(bool $counts) : self {
        return $counts === $this->counts
            ? $this
            : new self($this->group, $this->entrants, $this->reason, $this->ids, $this->round, $this->groups, $counts);
    }

    /**
     * How a tie across the groups of a round is settled, for messages.
     *
     * @internal
     */
    public static function howToOrderAcross(Plan $plan, int $round) : string {
        $category = $plan->categoryOfRound($round);

        return null === $category
            ? 'with null in place of the group: orderByHand(null, ...)'
            : sprintf('with their category in place of the group: orderByHand(%s, ...)', Id::shown($category->id));
    }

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
            && $this->round === $other->round
            && count($this->ids) === count($other->ids)
            && [] === array_diff($this->ids, $other->ids);
    }

    /**
     * @internal
     *
     * @return list<int|string> the ids of the entrants, best first
     */
    public function ids() : array {
        return $this->ids;
    }

    /**
     * @internal
     *
     * @return self the same order across groups, as its round is numbered in a changed plan
     */
    public function atRound(Plan $plan, int $round) : self {
        return new self($this->group, array_map($plan->entrant(...), $this->ids), $this->reason, $this->ids, $round, $this->groups);
    }

    /**
     * @internal
     *
     * @param list<int|string> $ids
     *
     * @return self the order of these ones, as it applies after some have left
     */
    public function as(Plan $plan, array $ids) : self {
        return new self($this->group, array_map($plan->entrant(...), $ids), $this->reason, $ids, $this->round, $this->groups);
    }

    /**
     * @internal
     */
    public function names(int|string $id) : bool {
        return in_array($id, $this->ids, true);
    }

    /**
     * @internal
     *
     * @return self the same order, with the objects the plan has for its entrants
     */
    public function of(Plan $plan) : self {
        $entrants = array_map($plan->entrant(...), $this->ids);

        return $entrants === $this->entrants
            ? $this
            : new self($this->group, $entrants, $this->reason, $this->ids, $this->round, $this->groups);
    }

    /**
     * How the order compares the rows of level entrants. It only separates those it's for, and across groups some of
     * them: those orders are only given while they count.
     *
     * @internal
     *
     * @param list<TableRow> $level rows that share a rank
     *
     * @return Closure(TableRow,TableRow):int
     */
    public function comparison(array $level) : Closure {
        $entrants = array_column($level, 'entrant');
        $fits = null === $this->group
            ? array_all($entrants, fn (Entrant $entrant) : bool => in_array($entrant, $this->entrants, true))
            : $this->isFor($entrants);
        if (!$fits) {
            return static fn () : int => 0;
        }

        return fn (TableRow $a, TableRow $b) : int => array_search($a->entrant, $this->entrants, true)
            <=> array_search($b->entrant, $this->entrants, true);
    }
}
