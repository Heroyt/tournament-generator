<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\SavedState;

/**
 * Everyone against everyone.
 *
 * Between two games of the same spot lie at least floor((spots - 3) / 2) other games, also over the border
 * of two passes. No order of a single pass can guarantee more.
 */
final readonly class RoundRobin implements Pairing
{
    /**
     * @param int $passes how often everyone meets everyone
     */
    public function __construct(public int $passes = 1) {
        if ($passes < 1) {
            throw new InvalidPlanException("Everyone has to meet at least once, not {$passes} times.");
        }
    }

    public static function type() : string {
        return 'round-robin';
    }

    public function toState() : array {
        return ['passes' => $this->passes];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('passes'));
    }

    /**
     * All spots but the last one stand in a circle, the last one stays in the middle. The games of one turn
     * connect spots across the circle, and each turn moves one step further around it.
     *
     * With an even number of spots, one turn is one game for everybody (the circle method). With an odd number,
     * one turn is a loop from the middle through all spots and back, which zigzags across the circle
     * (Walecki's construction). Every other edge of the loop is played first, then the ones left out.
     * The circle method with a break would not give enough rest here.
     */
    public function games(int $spots) : array {
        $circle = $spots - 1;
        $half = intdiv($circle, 2);
        $odd = 1 === $spots % 2;
        $turns = $this->passes * ($odd ? $half : $circle);

        $games = [];
        for ($turn = 0; $turn < $turns; ++$turn) {
            $r = $turn % $circle;
            $games[] = [$r, $circle];
            // Across the circle, around the spot $r
            for ($j = 1; $j <= ($odd ? $half - 1 : $half); ++$j) {
                $games[] = self::game(($r - $j + $circle) % $circle, ($r + $j) % $circle);
            }
            if (!$odd) {
                continue;
            }
            // The second half of the path, around the gap between $r and the next spot
            $games[] = [($r + $half) % $circle, $circle];
            for ($j = 0; $j < $half; ++$j) {
                $games[] = self::game(($r - $j + $circle) % $circle, ($r + 1 + $j) % $circle);
            }
        }

        return $games;
    }

    /**
     * @return list<int> the stronger seed first
     */
    private static function game(int $a, int $b) : array {
        return $a < $b ? [$a, $b] : [$b, $a];
    }
}
