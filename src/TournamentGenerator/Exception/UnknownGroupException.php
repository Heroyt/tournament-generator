<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

final class UnknownGroupException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param int|string $id the id that no group has
     */
    public function __construct(
        string $message,
        public readonly int|string $id,
    ) {
        parent::__construct($message);
    }
}
