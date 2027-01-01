<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

/**
 * Looks for another order of the games when somebody would play three in a row. It keeps the guarantee of
 * RestOrder::ofGames(): two games in a row share a spot only if every game left in the pass shares one with the first
 * of them.
 *
 * It takes the games in the same preference as that order, and goes back from dead ends. It keeps the start of the
 * given order if changing its end is enough, and it gives up after a fixed amount of work.
 *
 * @internal
 */
final readonly class NoThreeInARow
{
    /** How much work a search through all games does before it gives up, in places in games it looks at */
    private const int WORK = 10_000_000;

    /** Before that, only so many games before the first run are ordered again, each time with a tenth of the work */
    private const array ENDS = [8, 32, 128];

    /**
     * @param list<list<int>> $games the games of one pass
     * @param list<int>       $order the numbers of these games, pass after pass, as RestOrder::ofGames() would play them
     *
     * @return null|list<int> the order without three games in a row of one spot, null if none was found
     */
    public static function reorder(int $spots, array $games, array $order) : ?array {
        $first = self::firstRun($games, $order);
        if (null === $first) {
            return $order;
        }

        // Of any three games in a row, a spot can be in two. Often that alone says there's no such order
        $played = array_fill(0, $spots, 0);
        foreach ($order as $i) {
            foreach ($games[$i] as $spot) {
                ++$played[$spot];
            }
        }
        $most = count($order) - intdiv(count($order), 3);
        if (array_any($played, static fn (int $games) : bool => $games > $most)) {
            return null;
        }

        foreach (self::ENDS as $end) {
            if ($end < $first) {
                $found = self::search($spots, $games, $order, $first - $end, intdiv(self::WORK, 10));
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return self::search($spots, $games, $order, 0, self::WORK);
    }

    /**
     * @param list<list<int>> $games
     * @param list<int>       $order
     *
     * @return null|int where the first three games with a spot in all of them end
     */
    private static function firstRun(array $games, array $order) : ?int {
        for ($i = 2; $i < count($order); ++$i) {
            if ([] !== array_intersect($games[$order[$i - 2]], $games[$order[$i - 1]], $games[$order[$i]])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<list<int>> $games
     * @param list<int>       $order
     * @param int             $kept  how many games at the start of the order stay
     *
     * @return null|list<int>
     */
    private static function search(int $spots, array $games, array $order, int $kept, int $work) : ?array {
        $total = count($order);
        $inPass = count($games);
        // For each spot the number of its last game, how many it has played and how many are left
        $last = array_fill(0, $spots, -1);
        $played = array_fill(0, $spots, 0);
        $left = array_fill(0, $spots, 0);
        // Which games of each pass are placed
        $used = array_fill(0, intdiv($total, $inPass), []);
        foreach ($order as $number => $i) {
            foreach ($games[$i] as $spot) {
                if ($number < $kept) {
                    $last[$spot] = $number;
                    ++$played[$spot];
                } else {
                    ++$left[$spot];
                }
            }
            if ($number < $kept) {
                $used[intdiv($number, $inPass)][$i] = true;
            }
        }
        $work -= $inPass * count($games[0]);
        $found = array_slice($order, 0, $kept);

        // What the game at each place changed, and its key, to take it back
        /** @var array<int,array<int,int>> $lastBefore */
        $lastBefore = [];
        $keys = [];
        // The key of the game that was tried last at this place and led nowhere
        $tried = $triedKey = null;
        for ($number = $kept; $number < $total;) {
            $pass = intdiv($number, $inPass);
            // Nobody in both of the last two games can be in the next one
            $both = $number > 1
                ? array_flip(array_intersect($games[$found[$number - 1]], $games[$found[$number - 2]]))
                : [];
            $next = $nextKey = null;
            $nextLatest = PHP_INT_MAX;
            // Whether a game is left that nobody of the last one is in
            $apart = false;
            foreach ($games as $i => $game) {
                if (isset($used[$pass][$i])) {
                    continue;
                }
                $latest = -1;
                $count = $waited = 0;
                $third = false;
                foreach ($game as $spot) {
                    $at = $last[$spot];
                    if ($at > $nextLatest) {
                        continue 2;
                    }
                    if ($at > $latest) {
                        $latest = $at;
                    }
                    $count += $played[$spot];
                    $waited += $at;
                    $third = $third || isset($both[$spot]);
                }
                $apart = $apart || $latest < $number - 1;
                $key = [$latest, $count, $waited, $i];
                // The same game listed twice would lead nowhere twice
                if ($third || (null !== $triedKey && ($key <= $triedKey || $game === $tried))) {
                    continue;
                }
                if (null === $nextKey || $key < $nextKey) {
                    [$next, $nextKey, $nextLatest] = [$i, $key, $latest];
                }
            }
            $work -= $inPass * count($games[0]) + $spots;
            if ($work < 0) {
                return null;
            }

            if (null !== $next && !($apart && $nextLatest === $number - 1)) {
                $game = $games[$next];
                $previous = [];
                foreach ($game as $spot) {
                    $previous[$spot] = $last[$spot];
                    $last[$spot] = $number;
                    ++$played[$spot];
                    --$left[$spot];
                }
                // Whether everybody's other games still fit, at most two in every three
                $after = $total - $number - 1;
                $fits = true;
                foreach ($left as $spot => $ofSpot) {
                    $inARow = match (true) {
                        !isset($previous[$spot])        => 0,
                        $previous[$spot] < $number - 1  => 1,
                        default                         => 2,
                    };
                    if ($ofSpot > $after - intdiv($after + $inARow, 3)) {
                        $fits = false;

                        break;
                    }
                }
                if ($fits) {
                    $used[$pass][$next] = true;
                    $lastBefore[$number] = $previous;
                    $keys[$number] = $nextKey;
                    $found[] = $next;
                    ++$number;
                    $tried = $triedKey = null;

                    continue;
                }
                $tried = $game;
                $triedKey = $nextKey;
            } else {
                // Nothing fits here, so the game before has to be another one
                if ($number === $kept) {
                    return null;
                }
                $undone = array_pop($found);
                assert(null !== $undone);
                --$number;
                unset($used[intdiv($number, $inPass)][$undone]);
                $previous = $lastBefore[$number];
                $triedKey = $keys[$number];
                $tried = $games[$undone];
            }
            foreach ($previous as $spot => $at) {
                $last[$spot] = $at;
                --$played[$spot];
                ++$left[$spot];
            }
        }

        return $found;
    }
}
