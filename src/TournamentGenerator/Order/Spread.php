<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\Game;

/**
 * Puts new games between games whose order stays. The new ones are spread over them, each at most about one step away
 * from its even place. Of those ways, one is looked for in which, first, as few as possible play three games in a row,
 * second, as few as possible play two in a row, and third, the spread is the most even. The search is limited: it keeps
 * only the best beginnings, so it can miss the best way.
 *
 * @internal
 */
final readonly class Spread
{
    /** How many of the new games that are left are tried next */
    private const int CANDIDATES = 12;

    /** How many beginnings are kept at most */
    private const int WIDTH = 64;

    /** Fewer are kept with many games, so that the search doesn't take long: about this many altogether */
    private const int WORK = 20_000;

    /**
     * @param list<Game> $games  they keep their order
     * @param list<Game> $new    in the order they'd be played in by themselves
     * @param list<Game> $before the games played right before them
     * @param list<Game> $after  the games played right after them
     *
     * @return list<Game> the games with the new ones among them, without those before and after
     */
    public static function into(array $games, array $new, array $before = [], array $after = []) : array {
        $count = count($new);
        if (0 === $count) {
            return $games;
        }
        $old = array_map(self::players(...), $games);
        $added = array_map(self::players(...), $new);
        $total = count($old) + $count;
        $width = max(2, min(self::WIDTH, intdiv(self::WORK, $total)));
        // How far the new games can be ahead of or behind an even spread: about the games from one to the next
        $slack = max(1, intdiv($total, $count));

        // What the last two games before are, to start with
        [$first, $previous] = array_slice([[], [], ...array_map(self::players(...), $before)], -2);
        $open = range(0, min(self::CANDIDATES, $count) - 1);
        // Every kept beginning's last game and the place of the one before in this list, -1 for none
        $steps = [];
        // A beginning: how bad it is, how many old games it has, how far it looked into the new ones, those that can be
        // next, the players of its last two games, its last step and, until it's kept, its last game
        $states = [[[0, 0, 0], 0, count($open), $open, $first, $previous, -1, null]];

        for ($place = 0; $place < $total; ++$place) {
            // How many of the new games are due once this place is filled, if they're spread evenly
            $due = intdiv((2 * $place + 2) * $count + $total, 2 * $total);
            $next = [];
            foreach ($states as [$score, $done, $ptr, $open, $first, $previous, $step]) {
                $placed = $place - $done;
                $options = [];
                if ($done < count($old) && ($placed === $count || $due - $placed <= $slack)) {
                    $options[] = [$old[$done], $done + 1, $ptr, $open, $games[$done], abs($due - $placed)];
                }
                $early = $done < count($old) && $placed + 1 - $due > $slack;
                foreach ($early ? [] : $open as $i => $number) {
                    $left = $open;
                    array_splice($left, $i, 1);
                    if ($ptr < $count) {
                        $left[] = $ptr;
                    }
                    $options[] = [$added[$number], $done, min($count, $ptr + 1), $left, $new[$number], abs($due - $placed - 1)];
                }
                foreach ($options as [$players, $reached, $pointer, $left, $game, $uneven]) {
                    [$threes, $twos] = self::cost($first, $previous, $players);
                    $of = [$score[0] + $threes, $score[1] + $twos, $score[2] + $uneven];
                    // The same games are left and the same ones came last: only the best of these beginnings can win
                    $key = $reached . ' ' . implode(',', $left) . ' ' . implode(',', array_keys($previous)) . ' '
                        . implode(',', array_keys($players));
                    if (!isset($next[$key]) || $of < $next[$key][0]) {
                        $next[$key] = [$of, $reached, $pointer, $left, $previous, $players, $step, $game];
                    }
                }
            }
            usort($next, static fn (array $a, array $b) : int => $a[0] <=> $b[0]);
            $states = [];
            foreach (array_slice($next, 0, $width) as [$of, $reached, $pointer, $left, $first, $previous, $step, $game]) {
                $steps[] = [$game, $step];
                $states[] = [$of, $reached, $pointer, $left, $first, $previous, count($steps) - 1, null];
            }
        }

        [$one, $two] = [...array_map(self::players(...), array_slice($after, 0, 2)), [], []];
        $best = null;
        $step = -1;
        foreach ($states as [$score, , , , $first, $previous, $last]) {
            [$threes, $twos] = self::cost($first, $previous, $one);
            [$more] = self::cost($previous, $one, $two);
            $of = [$score[0] + $threes + $more, $score[1] + $twos, $score[2]];
            if (null === $best || $of < $best) {
                [$best, $step] = [$of, $last];
            }
        }

        $ordered = [];
        while ($step >= 0) {
            [$ordered[], $step] = $steps[$step];
        }

        return array_reverse($ordered);
    }

    /**
     * @return array<int,true> who plays in the game; a spot that's still open counts like an entrant
     */
    private static function players(Game $game) : array {
        $players = [];
        foreach ($game->entrants as $entrant) {
            $players[spl_object_id($entrant)] = true;
        }

        return $players;
    }

    /**
     * @param array<int,true> $first    who played in the game before the last one
     * @param array<int,true> $previous who played in the last one
     * @param array<int,true> $players  who play next
     *
     * @return array{int,int} how many of these play three in a row then, and how many two
     */
    private static function cost(array $first, array $previous, array $players) : array {
        $again = array_intersect_key($players, $previous);

        return [count(array_intersect_key($again, $first)), count($again)];
    }
}
