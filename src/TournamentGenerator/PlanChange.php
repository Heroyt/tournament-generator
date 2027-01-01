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
     * @param list<int|string>                   $addedGroups        ids of the groups the plan didn't have before
     * @param list<int|string>                   $changedGroups      ids of those that are another now, or in another round
     * @param list<int|string>                   $removedGroups      ids of those the plan doesn't have anymore
     * @param bool                               $rankingRules       whether the ranking rules of the plan are others
     * @param bool                               $gameOrder          whether the order of games is another
     * @param bool                               $parallelCategories whether the categories started or stopped running in parallel
     * @param list<int>                          $finished           the indices of the rounds that were finished then
     * @param list<int|string>                   $gone               ids of entrants who had left and have no spot in the changed plan
     * @param list<array{int|string,int|string}> $namedAgain         ids of a group and of an entrant who had been replaced
     *                                                               before and is back, whom this change named in the group anew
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
        private array $namedAgain = [],
    ) {}

    /**
     * @internal
     *
     * @return list<int> the indices of the rounds that were finished when the plan was changed: their order of games
     *                   from before can't be gone back to
     */
    public function finishedBefore() : array {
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
     * @return list<array{int|string,int|string}> the names that mean who they say, not who replaced them earlier
     */
    public function namedAgain() : array {
        return $this->namedAgain;
    }

    /**
     * @internal
     */
    public function withFinishedBefore(array $rounds) : self {
        return new self(
            $this->addedGroups,
            $this->changedGroups,
            $this->removedGroups,
            $this->rankingRules,
            $this->gameOrder,
            $this->parallelCategories,
            $rounds,
            $this->gone,
            $this->namedAgain,
        );
    }

    /**
     * @internal
     */
    public function toState() : array {
        return [
            'type'                      => self::KIND,
            'addedGroups'               => $this->addedGroups,
            'changedGroups'             => $this->changedGroups,
            'removedGroups'             => $this->removedGroups,
            'rankingRulesChanged'       => $this->rankingRules,
            'gameOrderChanged'          => $this->gameOrder,
            'parallelCategoriesChanged' => $this->parallelCategories,
            'finishedBefore'            => $this->finished,
            'leftWithoutSpot'           => $this->gone,
            'namedAgain'                => array_map(
                static fn (array $one) : array => ['group' => $one[0], 'entrant' => $one[1]],
                $this->namedAgain,
            ),
        ];
    }

    /**
     * @internal
     */
    public function isOfGame(string $game) : bool {
        return false;
    }
}
