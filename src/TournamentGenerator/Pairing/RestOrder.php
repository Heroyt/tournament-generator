<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

/**
 * Orders of games that give everyone as much rest as possible. The built-in pairings share them.
 *
 * @internal
 */
final readonly class RestOrder
{
    /**
     * The first games of everyone against everyone with two per game, pass after pass.
     *
     * Between two games of the same spot lie at least floor((spots - 3) / 2) other games, also over the border of two
     * passes. No order of a single pass can guarantee more. After floor(spots * n / 2) games, every spot has played
     * n times, only one has played n - 1 times if spots * n is odd. So no two meet more often than others, but once.
     * From 3 spots on, nobody plays three games in a row, however many there are.
     *
     * All spots but the last one stand in a circle, the last one stays in the middle. The games of one turn
     * connect spots across the circle, and each turn moves one step further around it. Only three spots meet in the
     * same order in every turn: going around would bring one of them three times in a row.
     *
     * With an even number of spots, one turn is one game for everybody (the circle method). With an odd number,
     * one turn is a loop from the middle through all spots and back, which zigzags across the circle
     * (Walecki's construction). Every other edge of the loop is played first, then the ones left out.
     * The circle method with a break would not give enough rest here.
     *
     * @param int $spots at least 2
     * @param int $count how many games
     *
     * @return list<list<int>> the stronger seed first in every game
     */
    public static function ofPairs(int $spots, int $count) : array {
        $circle = $spots - 1;
        $half = intdiv($circle, 2);
        $odd = 1 === $spots % 2;

        $games = [];
        for ($turn = 0; count($games) < $count; ++$turn) {
            $r = 3 === $spots ? 0 : $turn % $circle;
            $games[] = [$r, $circle];
            // Across the circle, around the spot $r
            for ($j = 1; $j <= ($odd ? $half - 1 : $half); ++$j) {
                $games[] = self::pair(($r - $j + $circle) % $circle, ($r + $j) % $circle);
            }
            if (!$odd) {
                continue;
            }
            // The second half of the path, around the gap between $r and the next spot
            $games[] = [($r + $half) % $circle, $circle];
            for ($j = 0; $j < $half; ++$j) {
                $games[] = self::pair(($r - $j + $circle) % $circle, ($r + 1 + $j) % $circle);
            }
        }
        // The count can end in the middle of a turn
        array_splice($games, $count);

        return $games;
    }

    /**
     * Games of any size. From the games left in a pass, the next one is
     * 1. the one whose least rested entrant has waited longest,
     * 2. then the one whose entrants have played the fewest games, so that nobody falls behind,
     * 3. then the one whose entrants have waited longest altogether,
     * 4. then the one that's listed first.
     *
     * So two games in a row share a spot only if every game left in the pass shares one with the first of them.
     * If somebody would play three games in a row like that, NoThreeInARow looks for an order without it.
     *
     * @param list<list<int>> $games  the games of one pass
     * @param int             $passes how often all of them play
     *
     * @return list<list<int>>
     */
    public static function ofGames(int $spots, array $games, int $passes = 1) : array {
        $order = self::longestRested($spots, $games, $passes);
        $order = NoThreeInARow::reorder($spots, $games, $order) ?? $order;

        return array_map(static fn (int $number) : array => $games[$number], $order);
    }

    /**
     * @param list<list<int>> $games
     *
     * @return list<int> the numbers of the games, pass after pass, each next one as ofGames() prefers them
     */
    private static function longestRested(int $spots, array $games, int $passes) : array {
        // For each spot the number of its last game, and how many it has played
        $last = array_fill(0, $spots, -1);
        $played = array_fill(0, $spots, 0);

        $order = [];
        for ($pass = 0; $pass < $passes; ++$pass) {
            $left = $games;
            while ([] !== $left) {
                $next = 0;
                $nextLatest = $nextPlayed = $nextWaited = PHP_INT_MAX;
                foreach ($left as $index => $game) {
                    $latest = -1;
                    $count = $waited = 0;
                    foreach ($game as $spot) {
                        $at = $last[$spot];
                        // Most games have somebody who has rested too little, and nothing else matters then
                        if ($at > $nextLatest) {
                            continue 2;
                        }
                        if ($at > $latest) {
                            $latest = $at;
                        }
                        $count += $played[$spot];
                        $waited += $at;
                    }
                    if ((($latest <=> $nextLatest) ?: ($count <=> $nextPlayed) ?: ($waited <=> $nextWaited)) < 0) {
                        [$next, $nextLatest, $nextPlayed, $nextWaited] = [$index, $latest, $count, $waited];
                    }
                }

                foreach ($left[$next] as $spot) {
                    $last[$spot] = count($order);
                    ++$played[$spot];
                }
                $order[] = $next;
                unset($left[$next]);
            }
        }

        return $order;
    }

    /**
     * @return list<int> the stronger seed first
     */
    private static function pair(int $a, int $b) : array {
        return $a < $b ? [$a, $b] : [$b, $a];
    }
}
