<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use RuntimeException;
use Throwable;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Tie;

/**
 * A round can't be finished. The properties say why, those that don't apply are empty.
 */
final class CannotFinishRoundException extends RuntimeException implements TournamentException
{
    /**
     * @param list<Game<Entrant>> $openGames the games that have to be played first, if that's why: record their results
     *                                       or cancel them
     * @param null|Tie            $tie       the level entrants, if a tie decides who moves on, or if stopping the round
     *                                       would skip a deciding game between them
     * @param null|int|string     $category  the id of the category whose round was to be finished
     * @param list<int|string>    $groups    ids of the groups that are in the way
     * @param list<int|string>    $entrants  ids of the entrants the refusal is about
     */
    public function __construct(
        string $message,
        public readonly FinishRefusal $refusal,
        public readonly array $openGames = [],
        public readonly ?Tie $tie = null,
        public readonly int|string|null $category = null,
        public readonly array $groups = [],
        public readonly array $entrants = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
