<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Ranking\RankingRule;

final readonly class Group
{
    /**
     * @var list<Entrant|ProgressionRule> in the order of their seeding, strongest first; a rule stands for those who
     *                                    move on by it
     */
    public array $entrants;

    /**
     * The entrant list as it's saved, with the ids of the entrants as they were when the group was made.
     *
     * @internal
     *
     * @var list<int|ProgressionRule|string>
     */
    public array $entries;

    /**
     * Who has each spot when the tournament starts: the id of an entrant, or an open spot.
     *
     * @internal
     *
     * @var list<int|OpenSpot|string>
     */
    public array $spots;

    /**
     * The first spot of every rule, by its place in the entrant list.
     *
     * @internal
     *
     * @var array<int,int>
     */
    public array $ruleSpots;

    /**
     * What decides the order in its table, null if the ranking rules of the plan do.
     *
     * @var null|list<RankingRule>
     */
    public ?array $rankingRules;

    /**
     * @param array<Entrant|int|ProgressionRule|string> $entrants        in the order of their seeding, strongest first
     * @param bool                                      $lowestScoreWins for races and the like
     * @param null|array<RankingRule>                   $rankingRules    applied one after another, instead of all those
     *                                                                   of the plan
     */
    public function __construct(
        public int|string $id,
        array $entrants,
        public Pairing $pairing,
        public Points $points = new Points(),
        public bool $lowestScoreWins = false,
        ?array $rankingRules = null,
    ) {
        if ([] === $rankingRules) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s has an empty list of ranking rules. It needs at least one, or none to use those of the plan.',
                    var_export($id, true),
                )
            );
        }
        $this->rankingRules = null === $rankingRules ? null : array_values($rankingRules);
        // The keys only find an id again, they can't tell 22 from "22"
        $seen = $objects = $entries = $spots = $ruleSpots = [];
        foreach ($entrants as $given) {
            if ($given instanceof ProgressionRule) {
                $ruleSpots[count($entries)] = count($spots);
                array_push($spots, ...self::openSpots($id, $given));
                $objects[] = $entries[] = $given;

                continue;
            }
            $identified = IdentifiedEntrant::of($given);
            $entrantId = $identified->id();
            if (isset($seen[$entrantId])) {
                throw $seen[$entrantId] === $entrantId
                    ? new InvalidPlanException(
                        sprintf('Group %s has the entrant %s twice.', var_export($id, true), var_export($entrantId, true))
                    )
                    : InvalidPlanException::mixedUp($id, $entrantId, $seen[$entrantId]);
            }
            $seen[$entrantId] = $entries[] = $spots[] = $entrantId;
            $objects[] = $identified->entrant;
        }
        if (count($spots) < 2) {
            throw new InvalidPlanException(
                sprintf('Group %s needs at least two entrants, it has %d.', var_export($id, true), count($spots))
            );
        }
        $this->entrants = $objects;
        $this->entries = $entries;
        $this->spots = $spots;
        $this->ruleSpots = $ruleSpots;
    }

    /**
     * @internal
     *
     * @return array<string,mixed> the pairing and the rules are still objects, Rules turns them into plain data
     */
    public function toState() : array {
        return [
            'id'              => $this->id,
            'entrants'        => $this->entries,
            'pairing'         => $this->pairing,
            'points'          => $this->points->toState(),
            'lowestScoreWins' => $this->lowestScoreWins,
            'rankingRules'    => $this->rankingRules,
        ];
    }

    /**
     * @internal
     *
     * @param array<Entrant> $objects the application's objects, by id
     */
    public static function fromState(SavedState $state, array $objects) : self {
        $state->only('id', 'entrants', 'pairing', 'points', 'lowestScoreWins', 'rankingRules');
        $id = $state->id('id');
        // An object takes the place of the saved id and keeps its type, so that saving again changes nothing
        $entrants = array_map(
            static fn (int|string|ProgressionRule $entry) : Entrant|int|string|ProgressionRule => !$entry instanceof ProgressionRule && isset($objects[$entry])
                ? new IdentifiedEntrant($entry, $objects[$entry])
                : $entry,
            $state->idsOrRules('entrants', ProgressionRule::class),
        );
        $pairing = $state->rule('pairing', Pairing::class);
        $points = Points::fromState($state->map('points'));
        $lowestScoreWins = $state->bool('lowestScoreWins');

        $rankingRules = $state->isNull('rankingRules') ? null : $state->rules('rankingRules', RankingRule::class);

        try {
            return new self($id, $entrants, $pairing, $points, $lowestScoreWins, $rankingRules);
        } catch (InvalidPlanException $e) {
            // Only the entrants and an empty list of rules can be refused here, the types of the rest are checked above
            throw $state->invalid($e->getMessage(), [] === $rankingRules ? 'rankingRules' : 'entrants', $e);
        }
    }

    /**
     * @return list<OpenSpot> one for everybody the rule moves
     */
    private static function openSpots(int|string $group, ProgressionRule $rule) : array {
        $sources = $rule->sources();
        if ([] === $sources) {
            throw new InvalidPlanException(
                sprintf('Group %s: a progression rule needs a group to take entrants from.', var_export($group, true))
            );
        }
        $count = $rule->count();
        if (null === $count || $count < 1) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s: a progression rule has to say how many move on, at least one, not %s.',
                    var_export($group, true),
                    var_export($count, true),
                )
            );
        }
        // Nobody moves twice through one rule. It's checked first, so that no huge number is ever counted through.
        $available = array_sum(array_map(static fn (self $source) : int => count($source->spots), $sources));
        if ($count > $available) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes %d entrants from group %s, but there are only %d spots.',
                    var_export($group, true),
                    $count,
                    implode(' and ', array_map(static fn (self $source) : string => var_export($source->id, true), $sources)),
                    $available,
                )
            );
        }

        $spots = [];
        for ($number = 1; $number <= $count; ++$number) {
            $spot = $rule->openSpot($number);
            if (!in_array($spot->from, $sources, true)) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: a progression rule has an open spot from group %s, which is none of its sources.',
                        var_export($group, true),
                        var_export($spot->from->id, true),
                    )
                );
            }
            $spots[] = $spot;
        }

        return $spots;
    }
}
