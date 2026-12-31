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
}
