<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * The plan of a running tournament was changed, see Tournament::changePlan().
 *
 * @implements Change<never>
 */
final readonly class PlanChange implements Change
{
    /**
     * @internal a tournament makes it
     *
     * @param list<int|string> $addedGroups        ids of the groups the plan didn't have before
     * @param list<int|string> $changedGroups      ids of those that are another now, or in another round
     * @param list<int|string> $removedGroups      ids of those the plan doesn't have anymore
     * @param bool             $rankingRules       whether the ranking rules of the plan are others
     * @param bool             $gameOrder          whether the order of games is another
     * @param bool             $parallelCategories whether the categories started or stopped running in parallel
     */
    public function __construct(
        public array $addedGroups,
        public array $changedGroups,
        public array $removedGroups,
        public bool $rankingRules,
        public bool $gameOrder,
        public bool $parallelCategories,
    ) {}
}
