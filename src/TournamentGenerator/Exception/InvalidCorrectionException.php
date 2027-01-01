<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Tie;

/**
 * A result of a finished round can't be corrected like this. The properties say why, those that don't apply are null.
 */
final class InvalidCorrectionException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param Game<Entrant|OpenSpot> $game the game whose result was to be corrected
     * @param null|Tie               $tie  the tie that has to be settled first
     */
    public function __construct(
        string $message,
        public readonly CorrectionRefusal $refusal,
        public readonly Game $game,
        public readonly ?Tie $tie = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
