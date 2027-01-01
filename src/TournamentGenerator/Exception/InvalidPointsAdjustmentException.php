<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

/**
 * Points can't be added, taken or taken back like this.
 */
final class InvalidPointsAdjustmentException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param int|string $group   id of the group
     * @param int|string $entrant id of the entrant
     */
    public function __construct(
        string $message,
        public readonly PointsRefusal $refusal,
        public readonly int|string $group,
        public readonly int|string $entrant,
    ) {
        parent::__construct($message);
    }
}
