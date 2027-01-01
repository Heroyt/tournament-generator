<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use TournamentGenerator\Game;

final class InvalidResultException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|Game $cancelledGame the game, if it's cancelled and so takes no result
     */
    public function __construct(string $message, public readonly ?Game $cancelledGame = null) {
        parent::__construct($message);
    }
}
