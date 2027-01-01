<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;

/**
 * Who plays can't be changed like this: somebody can't join or leave a group, withdraw, come back or be replaced. The
 * properties say why, those that don't apply are empty.
 */
final class InvalidLineupChangeException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|int|string              $group      the id of the group that was to be joined or left, null for what
     *                                                 concerns the whole tournament, as a withdrawal
     * @param list<int|string>             $entrants   the ids of the entrants the refusal is about
     * @param null|int|string              $otherGroup the id of the other group that's in the way
     * @param list<Game<Entrant|OpenSpot>> $games      the games that are in the way
     */
    public function __construct(
        string $message,
        public readonly LineupRefusal $refusal,
        public readonly int|string|null $group,
        public readonly array $entrants = [],
        public readonly int|string|null $otherGroup = null,
        public readonly array $games = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
