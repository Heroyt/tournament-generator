<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use TournamentGenerator\Game;

/**
 * A game can't be cancelled or brought back like this.
 */
final class InvalidCancellationException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|Game $game the game, with its cancelReason if it's cancelled; null if the reason for stopping a round
     *                        is what's wrong
     */
    public function __construct(
        string $message,
        public readonly CancellationRefusal $refusal,
        public readonly ?Game $game = null,
    ) {
        parent::__construct($message);
    }
}
