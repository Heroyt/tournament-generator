<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Tournament\Entry;

/**
 * The plan of a running tournament was changed, see Tournament::changePlan().
 *
 * @implements Change<never>
 */
final readonly class PlanChange implements Change, Entry
{
    /** The kind of change in a saved state */
    public const string KIND = 'planChange';

    /**
     * @internal a tournament makes it
     *
     * @param list<int|string> $addedGroups        ids of the groups the plan didn't have before
     * @param list<int|string> $changedGroups      ids of those that are another now, or in another round
     * @param list<int|string> $removedGroups      ids of those the plan doesn't have anymore
     * @param bool             $rankingRules       whether the ranking rules of the plan are others
     * @param bool             $gameOrder          whether the order of games is another
     * @param bool             $parallelCategories whether the categories started or stopped running in parallel
     * @param list<int>        $finished           the indices of the rounds that were finished then
     * @param list<int|string> $gone               ids of entrants who had left and have no spot in the changed plan
     */
    public function __construct(
        public array $addedGroups,
        public array $changedGroups,
        public array $removedGroups,
        public bool $rankingRules,
        public bool $gameOrder,
        public bool $parallelCategories,
        private array $finished,
        private array $gone,
    ) {}

    /**
     * @internal
     *
     * @return list<int> the indices of the rounds that were finished when the plan was changed: their order of games
     *                   from before can't be gone back to
     */
    public function finished() : array {
        return $this->finished;
    }

    /**
     * @internal
     *
     * @return list<int|string> those the tournament only still knows because of this change
     */
    public function gone() : array {
        return $this->gone;
    }

    /**
     * @internal
     *
     * @param list<int> $finished
     *
     * @return self the same, with its finished rounds as they're numbered now
     */
    public function withFinished(array $finished) : self {
        return new self(
            $this->addedGroups,
            $this->changedGroups,
            $this->removedGroups,
            $this->rankingRules,
            $this->gameOrder,
            $this->parallelCategories,
            $finished,
            $this->gone,
        );
    }

    /**
     * @internal
     *
     * @return self the same, as if the round had never been finished
     */
    public function withoutRound(int $round) : self {
        return $this->withFinished(array_values(array_filter($this->finished, static fn (int $other) : bool => $other !== $round)));
    }

    /**
     * @internal
     */
    public function toState() : array {
        return [
            'change'             => self::KIND,
            'added'              => $this->addedGroups,
            'changed'            => $this->changedGroups,
            'removed'            => $this->removedGroups,
            'rankingRules'       => $this->rankingRules,
            'gameOrder'          => $this->gameOrder,
            'parallelCategories' => $this->parallelCategories,
            'finished'           => $this->finished,
            'gone'               => $this->gone,
        ];
    }

    /**
     * @internal
     */
    public function isOfGame(string $game) : bool {
        return false;
    }
}
