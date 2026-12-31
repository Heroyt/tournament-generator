<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\SavedState;

/**
 * Everyone against everyone: every possible combination of so many entrants as one game has plays once in every pass.
 *
 * With two per game: between two games of the same spot lie at least floor((spots - 3) / 2) other games, also over
 * the border of two passes. No order of a single pass can guarantee more.
 *
 * With more per game, the next game is always the one whose entrants have rested longest. So two games in a row share
 * an entrant only if every game left in the pass shares one with the first of them. The number of games grows fast:
 * 12 entrants make 220 games of three and 495 games of four per pass.
 */
final readonly class RoundRobin implements Pairing
{
    /**
     * @param int $passes          how often every combination plays
     * @param int $entrantsPerGame how many entrants play in one game
     */
    public function __construct(
        public int $passes = 1,
        public int $entrantsPerGame = 2,
    ) {
        if ($passes < 1) {
            throw new InvalidPlanException("Everyone has to meet at least once, not {$passes} times.");
        }
        if ($entrantsPerGame < 2) {
            throw new InvalidPlanException("A game needs at least two entrants, not {$entrantsPerGame}.");
        }
    }

    public static function type() : string {
        return 'round-robin';
    }

    public function toState() : array {
        return ['passes' => $this->passes, 'entrantsPerGame' => $this->entrantsPerGame];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('passes'), $state->int('entrantsPerGame'));
    }

    public function games(int $spots) : array {
        if ($spots < $this->entrantsPerGame) {
            throw new InvalidPlanException(
                sprintf('One game needs %d entrants, there are only %d.', $this->entrantsPerGame, $spots)
            );
        }

        return 2 === $this->entrantsPerGame ? $this->inTurns($spots) : $this->byRest($spots);
    }

    /**
     * Games of two.
     *
     * All spots but the last one stand in a circle, the last one stays in the middle. The games of one turn
     * connect spots across the circle, and each turn moves one step further around it.
     *
     * With an even number of spots, one turn is one game for everybody (the circle method). With an odd number,
     * one turn is a loop from the middle through all spots and back, which zigzags across the circle
     * (Walecki's construction). Every other edge of the loop is played first, then the ones left out.
     * The circle method with a break would not give enough rest here.
     *
     * @return list<list<int>>
     */
    private function inTurns(int $spots) : array {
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
     * Games of any size. From the combinations left in a pass, the next one is
     * 1. the one whose least rested entrant has waited longest,
     * 2. then the one whose entrants have played the fewest games, so that nobody falls behind,
     * 3. then the one whose entrants have waited longest altogether,
     * 4. then the one with the stronger seeds.
     *
     * @return list<list<int>>
     */
    private function byRest(int $spots) : array {
        $combinations = self::combinations($spots, $this->entrantsPerGame);
        // For each spot the number of its last game, and how many it has played
        $last = array_fill(0, $spots, -1);
        $played = array_fill(0, $spots, 0);

        $games = [];
        for ($pass = 0; $pass < $this->passes; ++$pass) {
            $left = $combinations;
            while ([] !== $left) {
                $next = 0;
                $nextLatest = $nextPlayed = $nextWaited = PHP_INT_MAX;
                foreach ($left as $index => $game) {
                    $latest = -1;
                    $count = $waited = 0;
                    foreach ($game as $spot) {
                        $latest = max($latest, $last[$spot]);
                        $count += $played[$spot];
                        $waited += $last[$spot];
                    }
                    if ((($latest <=> $nextLatest) ?: ($count <=> $nextPlayed) ?: ($waited <=> $nextWaited)) < 0) {
                        [$next, $nextLatest, $nextPlayed, $nextWaited] = [$index, $latest, $count, $waited];
                    }
                }

                foreach ($left[$next] as $spot) {
                    $last[$spot] = count($games);
                    ++$played[$spot];
                }
                $games[] = $left[$next];
                unset($left[$next]);
            }
        }

        return $games;
    }

    /**
     * @return list<list<int>> every choice of so many different spots, the stronger seeds first
     */
    private static function combinations(int $spots, int $size) : array {
        $combinations = [[]];
        for ($seat = 0; $seat < $size; ++$seat) {
            $longer = [];
            foreach ($combinations as $combination) {
                $first = 0 === $seat ? 0 : $combination[$seat - 1] + 1;
                // Enough spots have to be left for the seats after this one
                for ($spot = $first; $spot <= $spots - $size + $seat; ++$spot) {
                    $longer[] = [...$combination, $spot];
                }
            }
            $combinations = $longer;
        }

        return $combinations;
    }

    /**
     * @return list<int> the stronger seed first
     */
    private static function game(int $a, int $b) : array {
        return $a < $b ? [$a, $b] : [$b, $a];
    }
}
