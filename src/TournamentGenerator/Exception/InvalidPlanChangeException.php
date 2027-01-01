<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;

/**
 * The plan of a running tournament can't be changed like this. The properties say why, those that don't apply are empty.
 */
final class InvalidPlanChangeException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param list<int|string>             $groups     ids of the groups that are in the way
     * @param list<int|string>             $entrants   ids of the entrants the refusal is about
     * @param list<Game<Entrant|OpenSpot>> $movedGames the games whose moves by hand would be dropped
     */
    public function __construct(
        string $message,
        public readonly PlanChangeRefusal $refusal,
        public readonly array $groups = [],
        public readonly array $entrants = [],
        public readonly array $movedGames = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
