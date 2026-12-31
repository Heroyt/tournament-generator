<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A group whose number of entrants depends on results. It has no games until its round starts.
 */
final readonly class OpenGroup
{
    /**
     * @internal a plan makes them
     *
     * @param list<Group> $waitsFor the groups whose results say how many enter it
     */
    public function __construct(
        public Group $group,
        public array $waitsFor,
    ) {}
}
