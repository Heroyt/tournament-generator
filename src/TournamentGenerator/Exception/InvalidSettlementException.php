<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;

/**
 * A tie can't be settled like this. The properties say why, those that don't apply are empty.
 */
final class InvalidSettlementException extends InvalidArgumentException implements TournamentException
{
    /**
     * @param null|int|string             $group      the id of the group, null for what concerns entrants of different
     *                                                groups
     * @param list<int|string>            $entrants   ids of the entrants the refusal is about
     * @param null|int|string             $otherGroup the id of the group that an entrant is in
     * @param null|Game<Entrant|OpenSpot> $game       the deciding game that was to be removed
     * @param list<int|string>            $categories ids of the categories the refusal is about
     */
    public function __construct(
        string $message,
        public readonly SettlementRefusal $refusal,
        public readonly int|string|null $group = null,
        public readonly array $entrants = [],
        public readonly int|string|null $otherGroup = null,
        public readonly ?Game $game = null,
        public readonly array $categories = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
