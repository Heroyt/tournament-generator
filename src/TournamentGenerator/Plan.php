<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

/**
 * What will be played, without games or results.
 */
final readonly class Plan
{
    /** @var list<Round> in the order they're played */
    public array $rounds;

    /** @var array<Entrant> by id, the one object for each */
    private array $entrants;

    public function __construct(Round ...$rounds) {
        if ([] === $rounds) {
            throw new InvalidPlanException('A plan needs at least one round.');
        }
        $this->rounds = array_values($rounds);

        $groups = [];
        $ids = [];
        $entrants = [];
        foreach ($rounds as $round) {
            foreach ($round->groups as $group) {
                // As keys, 7 and "7" are the same id, and so would be the ids of their games
                if (isset($groups[$group->id])) {
                    throw new InvalidPlanException(
                        sprintf('Group %s: the plan already has a group with this id.', var_export($group->id, true))
                    );
                }
                $groups[$group->id] = true;

                foreach ($group->ids as $spot => $id) {
                    $ids[$id] ??= $id;
                    if ($ids[$id] !== $id) {
                        throw InvalidPlanException::mixedUp($group->id, $id, $ids[$id]);
                    }
                    // The first object of the application, a plain id never hides one
                    if (!isset($entrants[$id]) || $entrants[$id] instanceof SimpleEntrant) {
                        $entrants[$id] = $group->entrants[$spot];
                    }
                }
            }
        }
        $this->entrants = $entrants;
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
     * @return array<string,mixed> the part of the state that the plan makes up
     */
    public function toState() : array {
        return ['rounds' => array_map(static fn (Round $round) : array => $round->toState(), $this->rounds)];
    }

    /**
     * @internal
     *
     * @param SavedState     $state   the whole state
     * @param array<Entrant> $objects the application's objects, by id
     */
    public static function fromState(SavedState $state, array $objects) : self {
        $rounds = array_map(
            static fn (SavedState $round) : Round => Round::fromState($round, $objects),
            $state->maps('rounds'),
        );

        try {
            return new self(...$rounds);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rounds', $e);
        }
    }
}
