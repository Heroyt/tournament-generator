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

    /**
     * @return self the same, as if the round had never been finished
     */
    public function withoutRound(int $round) : self {
        return new self(
            $this->entrant,
            $this->games,
            array_values(array_filter($this->finished, static fn (int $other) : bool => $other !== $round)),
        );
    }

    public function toState() : array {
        return ['change' => self::KIND, 'entrant' => $this->entrant, 'games' => $this->games->value, 'finished' => $this->finished];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }
}
