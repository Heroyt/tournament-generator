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

    public function __construct(Round ...$rounds) {
        if ([] === $rounds) {
            throw new InvalidPlanException('A plan needs at least one round.');
        }
        $this->rounds = array_values($rounds);

        $groups = [];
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

                foreach ($group->entrants as $entrant) {
                    $entrants[$entrant] ??= $entrant;
                    if ($entrants[$entrant] !== $entrant) {
                        throw InvalidPlanException::mixedUp($group->id, $entrant, $entrants[$entrant]);
                    }
                }
            }
        }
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
     * @param SavedState $state the whole state
     */
    public static function fromState(SavedState $state) : self {
        $rounds = array_map(Round::fromState(...), $state->maps('rounds'));

        try {
            return new self(...$rounds);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rounds', $e);
        }
    }
}
