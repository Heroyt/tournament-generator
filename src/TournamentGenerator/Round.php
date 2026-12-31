<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

final readonly class Round
{
    /** @var list<Group> */
    public array $groups;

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
     */
    public static function fromState(SavedState $state) : self {
        $state->only('groups');
        $groups = array_map(Group::fromState(...), $state->maps('groups'));

        try {
            return new self(...$groups);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'groups', $e);
        }
    }
}
