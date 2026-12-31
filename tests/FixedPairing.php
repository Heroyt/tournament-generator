<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Random\Randomizer;
use TournamentGenerator\Pairing\Pairing;
use TournamentGenerator\SavedState;

/**
 * A pairing of an application that plays exactly the games it's given, of any sizes.
 */
final readonly class FixedPairing implements Pairing
{
    /**
     * @param list<list<int>> $spots who meets in each game
     */
    public function __construct(private array $spots) {}

    public static function type() : string {
        return 'fixed';
    }

    public function toState() : array {
        return ['spots' => $this->spots];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->intLists('spots'));
    }

    public function fewestEntrants() : int {
        return 2;
    }

    public function games(int $spots, Randomizer $randomizer) : array {
        return $this->spots;
    }
}
