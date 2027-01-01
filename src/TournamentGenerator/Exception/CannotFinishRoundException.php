<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use RuntimeException;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Tie;

final class CannotFinishRoundException extends RuntimeException implements TournamentException
{
    /**
     * @param list<Game<Entrant>> $openGames the games that have to be played first, if that's why: record their results
     *                                       or cancel them
     * @param null|Tie            $tie       the level entrants, if a tie decides who moves on, or if stopping the round
     *                                       would skip a deciding game between them
     */
    public function __construct(
        string $message,
        public readonly array $openGames = [],
        public readonly ?Tie $tie = null,
    ) {
        parent::__construct($message);
    }
}
