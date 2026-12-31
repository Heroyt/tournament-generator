<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Progressions;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\ScorePerGame;

/**
 * What will be played, without games or results.
 */
final class Plan
{
    /** @var list<Round> in the order they're played */
    public readonly array $rounds;

    /** How the games of a round are ordered. It's only ever set on a plan that nobody else has yet. */
    public private(set) GameOrder $gameOrder;

    /**
     * What decides the order in the tables of groups without rules of their own. It's only ever set on a plan that
     * nobody else has yet.
     *
     * @var list<RankingRule>
     */
    public private(set) array $rankingRules;

    /**
     * @internal
     *
     * @var array<Group> by id
     */
    public readonly array $groups;

    /** @internal */
    public readonly Progressions $progressions;

    /** @var array<int> the index of the round of every group, by its id */
    private readonly array $roundOf;

    /** @var array<Entrant> by id, the one object for each */
    private readonly array $entrants;

    public function __construct(Round ...$rounds) {
        if ([] === $rounds) {
            throw new InvalidPlanException('A plan needs at least one round.');
        }
        $this->rounds = array_values($rounds);
        $this->gameOrder = new TakingTurns();
        $this->rankingRules = [new PointsPerGame(), new ScorePerGame()];

        $groups = $roundOf = [];
        foreach ($this->rounds as $number => $round) {
            foreach ($round->groups as $group) {
                // As keys, 7 and "7" are the same id, and so would be the ids of their games
                if (isset($groups[$group->id])) {
                    throw new InvalidPlanException(
                        sprintf('Group %s: the plan already has a group with this id.', var_export($group->id, true))
                    );
                }
                $groups[$group->id] = $group;
                $roundOf[$group->id] = $number;
            }
        }
        $this->groups = $groups;
        $this->roundOf = $roundOf;

        $this->progressions = new Progressions($this->rounds, $groups, $roundOf);

        $ids = [];
        $entrants = [];
        // Who is certainly in a group, by its id
        $certain = [];
        foreach ($this->rounds as $number => $round) {
            $taken = [];
            foreach ($round->groups as $group) {
                foreach ($group->entries as $i => $id) {
                    // An entry is the id of a fixed entrant or a rule
                    if ($id instanceof ProgressionRule) {
                        continue;
                    }
                    $ids[$id] ??= $id;
                    if ($ids[$id] !== $id) {
                        throw InvalidPlanException::mixedUp($group->id, $id, $ids[$id]);
                    }
                    if (isset($taken[$id])) {
                        throw new InvalidPlanException(
                            sprintf(
                                'Group %s has the entrant %s, who is already in group %s of the same round.',
                                var_export($group->id, true),
                                var_export($id, true),
                                var_export($taken[$id], true),
                            )
                        );
                    }
                    $taken[$id] = $group->id;
                    $certain[$group->id][$id] = $id;
                    // The first object of the application, a plain id never hides one
                    $object = $group->entrants[$i];
                    if ($object instanceof Entrant && (!isset($entrants[$id]) || $entrants[$id] instanceof SimpleEntrant)) {
                        $entrants[$id] = $object;
                    }
                }
            }
            $certain = $this->progressions->checkRound($number, $taken, $certain);
        }
        $this->entrants = $entrants;
    }

    /**
     * The groups whose number of entrants depends on results. They have no games when a tournament starts.
     *
     * @return list<OpenGroup> in the order of the plan
     */
    public function openGroups() : array {
        return $this->progressions->openGroups;
    }

    /**
     * @param GameOrder $order how the games of a round are ordered, by default the groups take turns
     *
     * @return self the plan with this order, this one stays as it is
     */
    #[NoDiscard]
    public function withGameOrder(GameOrder $order) : self {
        $plan = clone $this;
        $plan->gameOrder = $order;

        return $plan;
    }

    /**
     * @param RankingRule ...$rules what decides the order in the tables of groups without rules of their own, one after
     *                              another; by default points per game and then score per game
     *
     * @return self the plan with these rules, this one stays as it is
     */
    #[NoDiscard]
    public function withRankingRules(RankingRule ...$rules) : self {
        if ([] === $rules) {
            throw new InvalidPlanException('A plan needs at least one ranking rule.');
        }
        $plan = clone $this;
        $plan->rankingRules = array_values($rules);

        return $plan;
    }

    /**
     * The object that stands for an entrant of the plan in everything a tournament gives: the first one of the
     * application with this id, in the order of the plan.
     *
     * @internal
     */
    public function entrant(int|string $id) : Entrant {
        return $this->entrants[$id];
    }

    /**
     * @internal
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of a group
     * @param list<int>                 $spots
     *
     * @return list<Entrant|OpenSpot> who has the given spots
     */
    public function entrantsAt(array $lineup, array $spots) : array {
        return array_map(
            fn (int $spot) : Entrant|OpenSpot => $lineup[$spot] instanceof OpenSpot ? $lineup[$spot] : $this->entrant($lineup[$spot]),
            $spots,
        );
    }

    /**
     * @internal
     *
     * @return int the index of the round the group is in
     */
    public function roundOf(int|string $group) : int {
        return $this->roundOf[$group];
    }

    /**
     * @internal
     *
     * @return array<string,mixed> the part of the state that the plan makes up
     */
    public function toState() : array {
        return [
            'gameOrder'    => $this->gameOrder,
            'rankingRules' => $this->rankingRules,
            'rounds'       => array_map(static fn (Round $round) : array => $round->toState(), $this->rounds),
        ];
    }

    /**
     * @internal
     *
     * @param SavedState     $state   the whole state
     * @param array<Entrant> $objects the application's objects, by id
     */
    public static function fromState(SavedState $state, array $objects) : self {
        $order = $state->rule('gameOrder', GameOrder::class);
        $rounds = $groups = [];
        foreach ($state->maps('rounds') as $entry) {
            // A rule finds its source among the groups of the rounds that are loaded already
            $rounds[] = $round = Round::fromState($entry->withGroups($groups), $objects);
            foreach ($round->groups as $group) {
                $groups[$group->id] = $group;
            }
        }

        try {
            $plan = new self(...$rounds)->withGameOrder($order);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rounds', $e);
        }

        // A rule of the plan can refer to any of its groups
        $rankingRules = $state->withGroups($groups)->rules('rankingRules', RankingRule::class);

        try {
            return $plan->withRankingRules(...$rankingRules);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rankingRules', $e);
        }
    }
}
