<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Random\Randomizer;
use TournamentGenerator\Pairing\JoinablePairing;
use TournamentGenerator\SavedState;

/**
 * A pairing of an application that a late entrant can join: everyone plays the next one in the seeding, and whoever
 * joins plays the one above.
 */
final readonly class ChainPairing implements JoinablePairing
{
    /**
     * @param bool $forgetful whether it forgets the one who joins, to check that this is refused
     */
    public function __construct(private bool $forgetful = false) {}

    public static function type() : string {
        return 'chain';
    }

    public function toState() : array {
        return ['forgetful' => $this->forgetful];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->bool('forgetful'));
    }

    public function fewestEntrants() : int {
        return 2;
    }

    public function games(int $spots, Randomizer $randomizer) : array {
        return array_map(static fn (int $spot) : array => [$spot, $spot + 1], range(0, $spots - 2));
    }

    public function join(int $spots, int $joining, array $games, Randomizer $randomizer) : array {
        return [$this->forgetful ? [0, 1] : [$joining - 1, $joining]];
    }
}
