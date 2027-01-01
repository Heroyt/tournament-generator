<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;

/**
 * A saved state that can't be loaded, or a tournament that can't be saved.
 */
final class InvalidStateException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param list<int|string> $missingEntrants the ids of the entrants of the state that weren't among the passed
     *                                          objects, if that's why
     */
    public function __construct(
        string $message,
        public readonly array $missingEntrants = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
