<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\PlanChange;

/**
 * A change of the plan, with what only the tournament has to know about it.
 *
 * @internal
 */
final readonly class PlanChangeEntry implements Entry
{
    public const string KIND = 'planChange';

    /**
     * @param list<int>                          $finished   the indices of the rounds that were finished when the plan was
     *                                                       changed: their order of games from before can't be gone back to
     * @param list<int|string>                   $gone       ids of entrants who had left and have no spot in the changed
     *                                                       plan, whom the tournament only still knows because of this
     * @param list<array{int|string,int|string}> $namedAgain ids of a group and of an entrant who had been replaced before
     *                                                       and is back, whom this change named in the group anew: there
     *                                                       the name means who it says, not who replaced them
     */
    public function __construct(
        public PlanChange $change,
        public array $finished,
        public array $gone,
        public array $namedAgain = [],
    ) {}

    public function finishedBefore() : array {
        return $this->finished;
    }

    public function withFinishedBefore(array $rounds) : self {
        return new self($this->change, $rounds, $this->gone, $this->namedAgain);
    }

    public function toState() : array {
        return [
            'type'                      => self::KIND,
            'addedGroups'               => $this->change->addedGroups,
            'changedGroups'             => $this->change->changedGroups,
            'removedGroups'             => $this->change->removedGroups,
            'rankingRulesChanged'       => $this->change->rankingRules,
            'gameOrderChanged'          => $this->change->gameOrder,
            'parallelCategoriesChanged' => $this->change->parallelCategories,
            'finishedBefore'            => $this->finished,
            'leftWithoutSpot'           => $this->gone,
            'namedAgain'                => array_map(
                static fn (array $one) : array => ['group' => $one[0], 'entrant' => $one[1]],
                $this->namedAgain,
            ),
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }
}
