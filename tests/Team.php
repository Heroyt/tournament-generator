<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use TournamentGenerator\Entrant;

/**
 * An entrant as an application could have it: an object with more than the id, and one that can change.
 */
final class Team implements Entrant
{
    public function __construct(
        public int|string $id,
        public string $name,
    ) {}

    public function id() : int|string {
        return $this->id;
    }
}
