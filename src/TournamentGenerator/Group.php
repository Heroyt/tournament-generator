<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Ranking\RankingRule;

/**
 * The template is what the entrant list holds: entrant objects, plain ids and progression rules. Nobody has to write it,
 * static analysis takes the class of the entrants from it, see Tournament.
 *
 * @template-covariant TGiven of Entrant|int|string|ProgressionRule = Entrant|int|string|ProgressionRule
 */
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
     * What decides the order in its table, null if the ranking rules of the plan do.
     *
     * @var null|list<RankingRule>
     */
    public ?array $rankingRules;

    /**
     * @param array<TGiven>           $entrants        in the order of their seeding, strongest first
     * @param bool                    $lowestScoreWins for races and the like
     * @param null|array<RankingRule> $rankingRules    applied one after another, instead of all those of the plan
     */
    public function __construct(
        public int|string $id,
        array $entrants,
        public Pairing $pairing,
        public Points $points = new Points(),
        public bool $lowestScoreWins = false,
        ?array $rankingRules = null,
    ) {
        if (is_string($id) && 1 !== preg_match('//u', $id)) {
            throw new InvalidPlanException(
                sprintf('The id of a group has to be valid UTF-8 text, not the bytes %s.', bin2hex($id))
            );
        }
        if ([] === $rankingRules) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s has an empty list of ranking rules. It needs at least one, or none to use those of the plan.',
                    Id::shown($id),
                )
            );
        }
        $this->rankingRules = null === $rankingRules ? null : array_values($rankingRules);
        // The keys only find an id again, they can't tell 22 from "22"
        $seen = $objects = $entries = [];
        $hasRule = false;
        foreach ($entrants as $given) {
            if ($given instanceof ProgressionRule) {
                if ([] === $given->sources()) {
                    throw new InvalidPlanException(
                        sprintf('Group %s: a progression rule needs a group to take entrants from.', Id::shown($id))
                    );
                }
                $hasRule = true;
                $objects[] = $entries[] = $given;

                continue;
            }
            if (!IdentifiedEntrant::canBe($given)) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: an entrant is an object that implements Entrant, a whole number or a text, not %s.',
                        Id::shown($id),
                        get_debug_type($given),
                    )
                );
            }
            $identified = IdentifiedEntrant::of($given);
            $entrantId = $identified->id();
            if (is_string($entrantId) && 1 !== preg_match('//u', $entrantId)) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: the id of an entrant has to be valid UTF-8 text, not the bytes %s.',
                        Id::shown($id),
                        bin2hex($entrantId),
                    )
                );
            }
            if (isset($seen[$entrantId])) {
                throw $seen[$entrantId] === $entrantId
                    ? new InvalidPlanException(
                        sprintf('Group %s has the entrant %s twice.', Id::shown($id), Id::shown($entrantId))
                    )
                    : InvalidPlanException::mixedUp($id, $entrantId, $seen[$entrantId]);
            }
            $seen[$entrantId] = $entries[] = $entrantId;
            $objects[] = $identified->entrant;
        }
        // How many a rule brings only the plan can say
        if (!$hasRule && count($entries) < 2) {
            throw new InvalidPlanException(
                sprintf('Group %s needs at least two entrants, it has %d.', Id::shown($id), count($entries))
            );
        }
        $this->entrants = $objects;
        $this->entries = $entries;
    }

    /**
     * Whether one of these is this group: groups are recognised by their ids, 7 and "7" are the same one.
     *
     * @internal
     *
     * @param array<Group> $groups
     */
    public function isAmong(array $groups) : bool {
        return array_any($groups, fn (Group $other) : bool => (string) $other->id === (string) $this->id);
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
}
