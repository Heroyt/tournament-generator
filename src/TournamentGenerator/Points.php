<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What an entrant earns in a table for a game of two.
 */
final readonly class Points
{
    public function __construct(
        public int $win = 3,
        public int $draw = 1,
        public int $loss = 0,
    ) {}

    /**
     * @internal
     *
     * @return array<string,int>
     */
    public function toState() : array {
        return ['win' => $this->win, 'draw' => $this->draw, 'loss' => $this->loss];
    }

    /**
     * @internal
     */
    public static function fromState(SavedState $state) : self {
        $state->only('win', 'draw', 'loss');

        return new self($state->int('win'), $state->int('draw'), $state->int('loss'));
    }
}
