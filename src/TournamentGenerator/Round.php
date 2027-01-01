<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Progression\ProgressionRule;

/**
 * @template-covariant TGiven of Entrant|int|string|ProgressionRule = Entrant|int|string|ProgressionRule what the
 *     entrant lists of its groups hold, see Group
 */
final readonly class Round
{
    /** @var list<Group<TGiven>> */
    public array $groups;

    /**
     * @param Group<TGiven> ...$groups
     */
    public function __construct(Group ...$groups) {
        if ([] === $groups) {
            throw new InvalidPlanException('A round needs at least one group.');
        }
        $this->groups = array_values($groups);
    }

    /**
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return ['groups' => array_map(static fn (Group $group) : array => $group->toState(), $this->groups)];
    }

    /**
     * @internal
     *
     * @param Closure(SavedState):Group $group gives the group that was saved
     */
    public static function fromState(SavedState $state, Closure $group) : self {
        $state->only('groups');
        $groups = array_map($group, $state->maps('groups'));

        try {
            return new self(...$groups);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'groups', $e);
        }
    }
}
