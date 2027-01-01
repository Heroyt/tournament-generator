<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPointsAdjustmentException;
use TournamentGenerator\Exception\PointsRefusal;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
use TournamentGenerator\PointsAdjustment;

/**
 * Points added or taken by hand in the groups of the current rounds.
 *
 * @internal
 */
final readonly class Adjustments
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::adjustPoints().
     */
    public function add(Group|int|string $group, Entrant|int|string $entrant, int $points, string $reason) : State {
        $group = $this->state->group($group);
        $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
        $this->refuseOtherThanCurrent($group, $given);
        $name = Id::shown($group->id);
        // As in the whole library, 7 and "7" are the same id
        $id = array_find(
            $this->state->members($group->id),
            static fn (int|string $one) : bool => (string) $one === (string) $given,
        );
        if (null === $id) {
            $by = $this->state->lineups->departures->replacedBy($given);

            throw new InvalidPointsAdjustmentException(
                null === $by
                    ? sprintf('Group %s has no entrant %s.', $name, Id::shown($given))
                    : sprintf(
                        'Group %s: the entrant %s has been replaced by %s, who is in its table now.',
                        $name,
                        Id::shown($given),
                        Id::shown($by),
                    ),
                PointsRefusal::NotInGroup,
                $group->id,
                $given,
            );
        }
        $problem = Reason::problem($reason, 'adding or taking points');
        if (0 === $points || $points > Limits::POINTS || $points < -Limits::POINTS) {
            throw new InvalidPointsAdjustmentException(
                sprintf(
                    'Group %s: add or take from 1 to %d points of %s, not %d.',
                    $name,
                    Limits::POINTS,
                    Id::shown($id),
                    $points,
                ),
                PointsRefusal::InvalidPoints,
                $group->id,
                $id,
            );
        }
        if (null !== $problem) {
            throw new InvalidPointsAdjustmentException("Group {$name}: {$problem}", PointsRefusal::InvalidReason, $group->id, $id);
        }

        return $this->state->with(
            changes: [
                ...$this->state->changes,
                new PointsAdjustment($group->id, $this->state->plan->entrant($id), $points, $reason, $id),
            ],
        );
    }

    /**
     * See Tournament::removeAdjustment().
     *
     * @param PointsAdjustment<Entrant> $adjustment
     */
    public function remove(PointsAdjustment $adjustment) : State {
        $group = $this->state->group($adjustment->group);
        $id = $adjustment->id();
        $this->refuseOtherThanCurrent($group, $id);
        // Two that say the same are as good as each other, the later one goes
        $found = array_find_key(
            array_reverse($this->state->changes, true),
            static fn (Change $change) : bool => $change instanceof PointsAdjustment
                && $change->toState() === $adjustment->toState(),
        );
        if (null === $found) {
            throw new InvalidPointsAdjustmentException(
                sprintf(
                    'The tournament has no adjustment of %d points of %s in group %s for this reason. changes() lists '
                    . 'those there are.',
                    $adjustment->points,
                    Id::shown($id),
                    Id::shown($group->id),
                ),
                PointsRefusal::NoSuchAdjustment,
                $group->id,
                $id,
            );
        }
        $changes = $this->state->changes;
        unset($changes[$found]);

        return $this->state->with(changes: array_values($changes));
    }

    private function refuseOtherThanCurrent(Group $group, int|string $entrant) : void {
        $plan = $this->state->plan;
        $round = $plan->roundOf($group->id);
        if (in_array($round, $this->state->current, true)) {
            return;
        }
        $name = Id::shown($group->id);
        $category = $plan->categoryOfRound($round);

        throw isset($this->state->finished[$round])
            ? new InvalidPointsAdjustmentException(
                sprintf(
                    'Group %s is in %s, which is finished: its table has decided who moved on. Reopen it with '
                    . 'reopenRound(%s), change the points and finish it again.',
                    $name,
                    $plan->roundName($round),
                    null === $category ? '' : Id::shown($category->id),
                ),
                PointsRefusal::RoundFinished,
                $group->id,
                $entrant,
            )
            : new InvalidPointsAdjustmentException(
                sprintf(
                    'Group %s is in %s Points can only be added or taken in groups of rounds that are being played.',
                    $name,
                    $this->state->notStarted($round),
                ),
                PointsRefusal::RoundNotStarted,
                $group->id,
                $entrant,
            );
    }
}
