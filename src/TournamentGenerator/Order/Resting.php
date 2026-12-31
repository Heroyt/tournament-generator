<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\Entrant;
use TournamentGenerator\Game;

/**
 * Keeps those who are in several of the groups played side by side, as in two categories, from playing two games in a
 * row. The order of games stays as it is as long as it does that already.
 *
 * @internal
 */
final readonly class Resting
{
    /** How often the search goes back from a dead end before it only does what it can game by game */
    private const int DEAD_ENDS = 10_000;

    /**
     * @param list<Game> $games    in the order they'd be played
     * @param null|Game  $previous the game before them
     *
     * @return list<Game> the same ones, moved only as far as needed
     */
    public static function apply(array $games, ?Game $previous) : array {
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
            return $games;
        }
        $players = array_map(static fn (Game $game) : array => self::players($game, $shared), $games);
        $before = null === $previous ? [] : self::players($previous, $shared);
        $order = self::search($players, $before) ?? self::oneByOne($players, $before);

        return array_map(static fn (int $i) : Game => $games[$i], $order);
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
     * The first order without anybody twice in a row, taking the games as early as they are whenever that's possible.
     *
     * @param list<array<int,true>> $players the shared entrants of each game
     * @param array<int,true>       $before  those of the game before
     *
     * @return null|list<int> null if there's none, or it wasn't found
     */
    private static function search(array $players, array $before) : ?array {
        // How many of the games that aren't placed yet each one is in
        $left = [];
        foreach ($players as $game) {
            foreach ($game as $key => $in) {
                $left[$key] = ($left[$key] ?? 0) + 1;
            }
        }
        $count = count($players);
        $order = $placed = [];
        $from = $deadEnds = 0;
        while (count($order) < $count) {
            $last = [] === $order ? $before : $players[$order[count($order) - 1]];
            $after = $count - count($order) - 1;
            for ($i = $from; $i < $count; ++$i) {
                if (!isset($placed[$i]) && [] === array_intersect_key($players[$i], $last) && self::fits($left, $players[$i], $after)) {
                    break;
                }
            }
            if ($i < $count) {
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
        $order = [];
        while ([] !== $open) {
            $left = [];
            foreach ($open as $game) {
                foreach ($game as $key => $in) {
                    $left[$key] = ($left[$key] ?? 0) + 1;
                }
            }
            $rested = array_filter($open, static fn (array $game) : bool => [] === array_intersect_key($game, $before));
            $next = array_find_key(
                $rested,
                static fn (array $game) : bool => array_any(
                    $game,
                    static fn (bool $in, int $key) : bool => 2 * $left[$key] > count($open),
                ),
            ) ?? array_key_first([] === $rested ? $open : $rested);
            $order[] = (int) $next;
            $before = $open[$next];
            unset($open[$next]);
        }

        return $order;
    }
}
