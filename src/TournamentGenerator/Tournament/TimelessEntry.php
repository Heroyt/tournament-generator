<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * A change that means the same whichever rounds were finished when it was made.
 *
 * @internal
 */
trait TimelessEntry
{
    public function finishedBefore() : ?array {
        return null;
    }

    public function withFinishedBefore(array $rounds) : Entry {
        return $this;
    }
}
