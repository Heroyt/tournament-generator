<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Id;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\SavedState;

/**
 * @internal
 */
final readonly class OrderByHandEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'orderByHand';

    public function __construct(public OrderByHand $order) {}

    /**
     * @return self the same, with the order naming the objects the plan has
     */
    public function of(Plan $plan) : self {
        $order = $this->order->of($plan);

        return $order === $this->order ? $this : new self($order);
    }

    public function toState() : array {
        $round = null === $this->order->group ? ['round' => $this->order->round] : [];

        return [
            'type'     => self::KIND,
            'group'    => $this->order->group,
            ...$round,
            'entrants' => $this->order->ids(),
            'reason'   => $this->order->reason,
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }

    /**
     * An order as it was saved. Whether it counts follows from the results, so they don't have to be level.
     *
     * @param array<list<int|OpenSpot|string>> $lineups  who has or had each spot, by the id of the group
     * @param array<int,mixed>                 $finished by the index of each finished round
     */
    public static function fromState(SavedState $state, Plan $plan, array $lineups, array $finished) : OrderByHand {
        $across = $state->isNull('group');
        $state->only('type', 'group', 'entrants', 'reason', ...($across ? ['round'] : []));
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

        return new OrderByHand($group?->id, array_map($plan->entrant(...), $ids), $reason, $ids, $round, $groups);
    }

    /**
     * The round of an order across groups: one that has started. A changed plan may have no rule that compares across
     * its groups anymore, then the order doesn't count.
     *
     * @param array<int,mixed> $finished
     */
    private static function comparingRound(SavedState $state, Plan $plan, array $finished) : int {
        $round = $state->int('round');
        if ($round < 0 || $round >= count($plan->rounds) || !$plan->hasStarted($round, $finished)) {
            throw $state->invalid(sprintf('there is no started round with the index %d.', $round), 'round');
        }

        return $round;
    }
}
