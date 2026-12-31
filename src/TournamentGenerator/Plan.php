<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Progression\ProgressionRule;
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

        $ids = [];
        $entrants = [];
        // Who is certainly in a group, by its id
        $certain = [];
        foreach ($this->rounds as $number => $round) {
            $taken = [];
            // Which group of this round takes each rank, by the id of the source group
            $ranks = [];
            foreach ($round->groups as $group) {
                foreach ($group->entries as $i => $id) {
                    // An entry is the id of a fixed entrant or a rule
                    if ($id instanceof ProgressionRule) {
                        $this->checkSources($group, $id);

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
                foreach ($group->spots as $spot) {
                    if ($spot instanceof OpenSpot && null !== $spot->rank) {
                        self::takeRank($ranks, $group, $spot->from, $spot->rank);
                    }
                }
            }
            $certain = $this->checkArrivals($number, $taken, $ranks, $certain);
        }
        $this->entrants = $entrants;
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
     * The rules that can select once the round is finished: those whose last source group is in it.
     *
     * @internal
     *
     * @return list<array{Group,int,ProgressionRule}> the group that receives, the place of the rule in its entrant
     *                                                list and the rule, in the order of the plan
     */
    public function rulesAfter(int $round) : array {
        $rules = [];
        foreach (array_slice($this->rounds, $round + 1) as $later) {
            foreach ($later->groups as $group) {
                foreach ($group->entries as $i => $rule) {
                    if (
                        $rule instanceof ProgressionRule
                        && max(0, ...array_map(fn (Group $source) : int => $this->roundOf($source->id), $rule->sources())) === $round
                    ) {
                        $rules[] = [$group, $i, $rule];
                    }
                }
            }
        }

        return $rules;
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

    /**
     * A source of a rule has to be a group of this plan, the very object, in an earlier round.
     */
    private function checkSources(Group $group, ProgressionRule $rule) : void {
        foreach ($rule->sources() as $source) {
            $problem = match (true) {
                !isset($this->groups[$source->id])                        => 'which the plan doesn\'t have.',
                $this->groups[$source->id] !== $source                    => 'but the plan has another group with this id. A rule needs the group object that is in the plan.',
                $this->roundOf($source->id) >= $this->roundOf($group->id) => 'which is not in an earlier round.',
                default                                                   => null,
            };
            if (null !== $problem) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s takes entrants from group %s, %s',
                        var_export($group->id, true),
                        var_export($source->id, true),
                        $problem,
                    )
                );
            }
        }
    }

    /**
     * @param array<array<int,int|string>> $ranks the taking group by source and rank, of one round
     */
    private static function takeRank(array &$ranks, Group $group, Group $from, int $rank) : void {
        if ($rank < 1 || $rank > count($from->spots)) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes rank %d of group %s, which has only %d spots.',
                    var_export($group->id, true),
                    $rank,
                    var_export($from->id, true),
                    count($from->spots),
                )
            );
        }
        if (isset($ranks[$from->id][$rank])) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes rank %d of group %s, which group %s of the same round already takes.',
                    var_export($group->id, true),
                    $rank,
                    var_export($from->id, true),
                    var_export($ranks[$from->id][$rank], true),
                )
            );
        }
        $ranks[$from->id][$rank] = $group->id;
    }

    /**
     * Refuses an entrant who would certainly be in a round twice. It's certain for those who are in a group of which
     * the round takes every rank, everything else only shows when the round before is finished.
     *
     * @param array<int|string>            $taken   the group of every fixed entrant of the round, by entrant
     * @param array<array<int,int|string>> $ranks   the taking group by source and rank, of the round
     * @param array<array<int|string>>     $certain who is certainly in a group, by the id of the group
     *
     * @return array<array<int|string>> the same, with those who certainly move into a group of this round
     */
    private function checkArrivals(int $number, array $taken, array $ranks, array $certain) : array {
        $seats = array_map(static fn (int|string $group) : string => 'group ' . var_export($group, true), $taken);
        foreach ($ranks as $from => $byRank) {
            $source = $this->groups[$from];
            if (count($byRank) < count($source->spots)) {
                continue;
            }
            $takers = array_values(array_unique($byRank));
            $seat = sprintf(
                'group %s from group %s',
                implode(' or ', array_map(static fn (int|string $group) : string => var_export($group, true), $takers)),
                var_export($source->id, true),
            );
            foreach ($certain[$from] ?? [] as $id) {
                if (isset($seats[$id])) {
                    throw new InvalidPlanException(
                        sprintf(
                            'Round %d would have the entrant %s twice: in %s and in %s.',
                            $number + 1,
                            var_export($id, true),
                            $seats[$id],
                            $seat,
                        )
                    );
                }
                $seats[$id] = $seat;
                // With more than one group taking them, it's not known which one gets whom
                if (1 === count($takers)) {
                    $certain[$takers[0]][$id] = $id;
                }
            }
        }

        return $certain;
    }
}
