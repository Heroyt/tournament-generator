<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;

/**
 * A game can't be added, removed or moved like this. The properties say why, those that don't apply are empty.
 */
final class InvalidGameChangeException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|Game<Entrant|OpenSpot> $game      the game that was to be removed or moved
     * @param null|int|string             $group     the id of the group a game was to be added to
     * @param list<int|string>            $entrants  the ids of the entrants that are wrong
     * @param null|Game<Entrant|OpenSpot> $otherGame the game that a move is in conflict with
     */
    public function __construct(
        string $message,
        public readonly GameChangeRefusal $refusal,
        public readonly ?Game $game = null,
        public readonly int|string|null $group = null,
        public readonly array $entrants = [],
        public readonly ?Game $otherGame = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
