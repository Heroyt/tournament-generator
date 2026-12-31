<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\Entrant;
use TournamentGenerator\Game;

/**
 * Keeps those who are in several groups, as in two parallel categories, from playing two games in a row. The games come
 * in blocks that are played one after the other, and a game stays in its block. The order stays as it is as long as it
 * does that already.
 *
 * @internal
 */
final readonly class Resting
{
    /** How often the search goes back from a dead end before it only does what it can game by game */
    private const int DEAD_ENDS = 10_000;

    /**
     * @param list<list<Game>> $blocks   the games of each block, in the order they'd be played
     * @param null|Game        $previous the game before them
     *
     * @return list<list<Game>> the same ones, moved only as far as needed
     */
    public static function apply(array $blocks, ?Game $previous) : array {
        $games = array_merge([], ...$blocks);
        $groupOf = $shared = [];
        foreach (null === $previous ? $games : [$previous, ...$games] as $game) {
            foreach ($game->entrants as $entrant) {
                if (!$entrant instanceof Entrant) {
                    continue;
                }
                $key = spl_object_id($entrant);
                $groupOf[$key] ??= $game->group;
                if ($groupOf[$key] !== $game->group) {
                    $shared[$key] = true;
                }
            }
        }
        if ([] === $shared) {
            return $blocks;
        }
        $players = array_map(static fn (Game $game) : array => self::players($game, $shared), $games);
        $before = null === $previous ? [] : self::players($previous, $shared);

        // Where each block ends, for every game of it
        $ends = [];
        foreach ($blocks as $block) {
            $end = count($ends) + count($block);
            $ends = array_pad($ends, $end, $end);
        }
        $order = self::search($players, $ends, $before);
        if (null === $order) {
            // It can't be kept everywhere, so block by block it's kept as far as possible
            $order = [];
            $start = 0;
            foreach ($blocks as $block) {
                $own = array_slice($players, $start, count($block));
                $places = self::search($own, array_fill(0, count($own), count($own)), $before) ?? self::oneByOne($own, $before);
                foreach ($places as $i) {
                    $order[] = $start + $i;
                }
                if ([] !== $places) {
                    $before = $own[$places[count($places) - 1]];
                }
                $start += count($block);
            }
        }

        $moved = [];
        $next = 0;
        foreach ($blocks as $block) {
            $own = [];
            for ($i = 0; $i < count($block); ++$i) {
                $own[] = $games[$order[$next++]];
            }
            $moved[] = $own;
        }

        return $moved;
    }

    /**
     * @param array<int,true> $shared
     *
     * @return array<int,true> the shared entrants of the game
     */
    private static function players(Game $game, array $shared) : array {
        $players = [];
        foreach ($game->entrants as $entrant) {
            if ($entrant instanceof Entrant && isset($shared[spl_object_id($entrant)])) {
                $players[spl_object_id($entrant)] = true;
            }
        }

        return $players;
    }

    /**
     * @param list<array<int,true>> $players
     *
     * @return array<int,int> how many of the games each one is in
     */
    private static function counts(array $players) : array {
        $counts = [];
        foreach ($players as $game) {
            foreach ($game as $key => $in) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * The first order without anybody twice in a row, taking the games as early as they are whenever that's possible.
     *
     * @param list<array<int,true>> $players the shared entrants of each game
     * @param list<int>             $ends    for each game, where its block ends
     * @param array<int,true>       $before  those of the game before
     *
     * @return null|list<int> null if there's none, or it wasn't found
     */
    private static function search(array $players, array $ends, array $before) : ?array {
        // How many of the games that aren't placed yet each one is in
        $left = self::counts($players);
        $count = count($players);
        $order = $placed = [];
        $first = $from = $deadEnds = 0;
        while (count($order) < $count) {
            // The first game that isn't placed, which says whose block it's the turn of
            while (isset($placed[$first])) {
                ++$first;
            }
            $last = [] === $order ? $before : $players[$order[count($order) - 1]];
            $after = $count - count($order) - 1;
            for ($i = max($from, $first); $i < $ends[$first]; ++$i) {
                if (!isset($placed[$i]) && [] === array_intersect_key($players[$i], $last) && self::fits($left, $players[$i], $after)) {
                    break;
                }
            }
            if ($i < $ends[$first]) {
                $order[] = $i;
                $placed[$i] = true;
                foreach ($players[$i] as $key => $in) {
                    --$left[$key];
                }
                $from = 0;

                continue;
            }
            if ([] === $order || ++$deadEnds > self::DEAD_ENDS) {
                return null;
            }
            $undone = array_pop($order);
            unset($placed[$undone]);
            foreach ($players[$undone] as $key => $in) {
                ++$left[$key];
            }
            $first = min($first, $undone);
            $from = $undone + 1;
        }

        return $order;
    }

    /**
     * @param array<int,int>  $left
     * @param array<int,true> $next  the shared entrants of the game that would be placed
     * @param int             $after how many games would be left after it
     *
     * @return bool whether everybody's other games can still be kept apart
     */
    private static function fits(array $left, array $next, int $after) : bool {
        foreach ($left as $key => $games) {
            // Somebody in the next game needs a game without them before each of their others
            if (isset($next[$key]) ? 2 * ($games - 1) > $after : 2 * $games > $after + 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * What can be done if somebody has to play twice in a row: always a game that nobody of the last one is in, if
     * there is one, and among those first one of somebody who has no time to lose.
     *
     * @param list<array<int,true>> $players
     * @param array<int,true>       $before
     *
     * @return list<int>
     */
    private static function oneByOne(array $players, array $before) : array {
        $open = $players;
        $left = self::counts($players);
        $order = [];
        for ($remaining = count($players); $remaining > 0; --$remaining) {
            $urgent = array_filter($left, static fn (int $games) : bool => 2 * $games > $remaining);
            $next = $rested = null;
            foreach ($open as $i => $game) {
                if ([] !== array_intersect_key($game, $before)) {
                    continue;
                }
                $rested ??= $i;
                if ([] === $urgent || [] !== array_intersect_key($game, $urgent)) {
                    $next = $i;

                    break;
                }
            }
            $next ??= $rested ?? (int) array_key_first($open);
            $order[] = $next;
            $before = $open[$next];
            foreach ($before as $key => $in) {
                --$left[$key];
            }
            unset($open[$next]);
        }

        return $order;
    }
}
