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
}
