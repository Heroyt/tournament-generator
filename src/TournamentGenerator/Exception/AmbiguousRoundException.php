<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

/**
 * Several rounds are being played, and it isn't said which one is meant.
 */
final class AmbiguousRoundException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param list<int|string> $categories ids of the categories one of which has to be named
     */
    public function __construct(
        string $message,
        public readonly array $categories,
    ) {
        parent::__construct($message);
    }
}
