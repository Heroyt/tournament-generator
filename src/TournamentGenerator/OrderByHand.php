<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Tournament\Entry;
use TournamentGenerator\Tournament\Reason;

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
final readonly class OrderByHand implements Change, Entry
{
    /** The kind of change in a saved state */
    public const string KIND = 'orderByHand';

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

    /**
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        $round = null === $this->group ? ['round' => $this->round] : [];

        return [
            'change'   => self::KIND,
            'group'    => $this->group,
            ...$round,
            'entrants' => $this->ids,
            'reason'   => $this->reason,
        ];
    }

    /**
     * @internal
     */
    public function isOfGame(string $game) : bool {
        return false;
    }

    /**
     * An order as it was saved. Whether it counts follows from the results, so they don't have to be level.
     *
     * @internal
     *
     * @param array<list<int|OpenSpot|string>> $lineups  who has or had each spot, by the id of the group
     * @param array<int,mixed>                 $finished by the index of each finished round
     */
    public static function fromState(SavedState $state, Plan $plan, array $lineups, array $finished) : self {
        $across = $state->isNull('group');
        $state->only('change', 'group', 'entrants', 'reason', ...($across ? ['round'] : []));
        $group = $across ? null : $state->startedGroup('group', $plan, $finished);
        $round = $across ? self::comparingRound($state, $plan, $finished) : null;
        $ids = $state->ids('entrants');
        if (count($ids) < 2) {
            throw $state->invalid('an order is of two or more entrants.', 'entrants');
        }
        if (null === $group) {
            $groupOf = $allowed = [];
            foreach ($plan->rounds[(int) $round]->groups as $other) {
                foreach ($lineups[$other->id] as $id) {
                    if (!$id instanceof OpenSpot) {
                        $allowed[] = $id;
                        $groupOf[$id] = $other->id;
                    }
                }
            }
            $state->checkMembers($ids, $allowed, 'the groups of ' . $plan->roundName((int) $round), 'entrants');
            $groups = array_map(static fn (int|string $id) : int|string => $groupOf[$id], $ids);
            if (count(array_unique($groups)) !== count($ids)) {
                throw $state->invalid('an order across groups is of entrants of different groups.', 'entrants');
            }
        } else {
            $state->checkMembers($ids, $lineups[$group->id], 'group ' . Id::shown($group->id), 'entrants');
            $groups = [$group->id];
        }
        $reason = $state->string('reason');
        $problem = Reason::problem($reason, 'an order by hand');
        if (null !== $problem) {
            throw $state->invalid($problem, 'reason');
        }

        return new self($group?->id, array_map($plan->entrant(...), $ids), $reason, $ids, $round, $groups);
    }

    /**
     * The round of an order across groups: one that has started and has a rule that compares across.
     *
     * @param array<int,mixed> $finished
     */
    private static function comparingRound(SavedState $state, Plan $plan, array $finished) : int {
        $round = $state->int('round');
        if ($round < 0 || $round >= count($plan->rounds) || !$plan->hasStarted($round, $finished)) {
            throw $state->invalid(sprintf('there is no started round with the index %d.', $round), 'round');
        }
        if (!array_any($plan->progressions->rulesAfter($round), static fn (array $rule) : bool => $rule[2] instanceof BestAcross)) {
            throw $state->invalid(sprintf('no rule compares across the groups of %s.', $plan->roundName($round)), 'round');
        }

        return $round;
    }
}
