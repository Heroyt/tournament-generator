<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\UnknownGroupException;

/**
 * The tables a progression rule decides by: those of its source groups.
 */
final readonly class Tables
{
    /**
     * @internal a tournament makes them when a round is finished
     *
     * @param array<Table> $tables by the id of the group
     */
    public function __construct(private array $tables) {}

    public function of(Group $group) : Table {
        return $this->tables[$group->id] ?? throw new UnknownGroupException(
            sprintf('There is no table of group %s: a rule only gets those of its sources.', var_export($group->id, true))
        );
    }
}
