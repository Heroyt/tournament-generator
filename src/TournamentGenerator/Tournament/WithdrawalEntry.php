<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Withdrawal;

/**
 * An entrant withdrew, see Tournament::withdraw(). What it means for the games follows from it, see Departures.
 *
 * @internal
 */
final readonly class WithdrawalEntry implements Entry
{
    public const string KIND = 'withdrawal';

    /**
     * @param int|string $entrant  its id
     * @param list<int>  $finished the indices of the rounds that were finished when it withdrew, whose games stay as
     *                             they are
     */
    public function __construct(
        public int|string $entrant,
        public Withdrawal $games,
        public array $finished,
    ) {}

    public function toState() : array {
        return [
            'type'           => self::KIND,
            'entrant'        => $this->entrant,
            'gamesAre'       => $this->games->value,
            'finishedBefore' => $this->finished,
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }

    public function finishedBefore() : array {
        return $this->finished;
    }

    public function withFinishedBefore(array $rounds) : self {
        return new self($this->entrant, $this->games, $rounds);
    }
}
