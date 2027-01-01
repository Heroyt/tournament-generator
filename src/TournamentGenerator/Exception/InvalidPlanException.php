<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use TournamentGenerator\Id;

final class InvalidPlanException extends InvalidArgumentException implements TournamentException
{
    /**
     * Two entrant ids like 22 and "22", which PHP can't keep apart as array keys.
     *
     * @internal
     */
    public static function mixedUp(int|string $group, int|string $entrant, int|string $other) : self {
        return new self(
            sprintf(
                'Group %s has the entrant %s, but the plan also has %s. They are too easy to mix up.',
                Id::shown($group),
                Id::shown($entrant),
                Id::shown($other),
            )
        );
    }
}
