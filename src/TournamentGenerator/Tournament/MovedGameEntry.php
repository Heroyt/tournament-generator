<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * A game was moved by hand. The move is repeated when the games are ordered anew, see Schedule::repeated().
 *
 * @internal
 */
final readonly class MovedGameEntry implements Entry
{
    public const string KIND = 'movedGame';

    /**
     * @param string      $game     the id of the moved game
     * @param null|string $before   the id of the game it was put before, null if it was moved to the end
     * @param list<int>   $finished the indices of the rounds that were finished when it was moved, so that reopening
     *                              one of them knows that the move came after it
     */
    public function __construct(
        public string $game,
        public ?string $before,
        public array $finished,
    ) {}

    public function toState() : array {
        return ['type' => self::KIND, 'game' => $this->game, 'beforeGame' => $this->before, 'finishedBefore' => $this->finished];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }

    public function finishedBefore() : array {
        return $this->finished;
    }

    public function withFinishedBefore(array $rounds) : self {
        return new self($this->game, $this->before, $rounds);
    }
}
