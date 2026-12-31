<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\SavedState;

/**
 * The groups take turns: the first game of each, then the second of each and so on. A group that has run out of games
 * is skipped. Inside a group the games stay as its pairing made them.
 */
final readonly class TakingTurns implements GameOrder
{
    public static function type() : string {
        return 'taking-turns';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function order(array $groups) : array {
        $games = [];
        // array_column() leaves out the groups that have no game of this turn
        for ($turn = 0; [] !== $next = array_column($groups, $turn); ++$turn) {
            array_push($games, ...$next);
        }

        return $games;
    }
}
