<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;

/**
 * A result can't be made, recorded or removed like this. The properties say why, those that don't apply are empty.
 */
final class InvalidResultException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|Game<Entrant|OpenSpot> $game     the game of the result, null while it's only being made
     * @param list<int|string>            $entrants ids of the entrants the refusal is about
     */
    public function __construct(
        string $message,
        public readonly ResultRefusal $refusal,
        public readonly ?Game $game = null,
        public readonly array $entrants = [],
    ) {
        parent::__construct($message);
    }
}
