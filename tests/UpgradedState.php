<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

/**
 * What a state of version 1 is saved as after loading: the same, with what version 2 adds.
 */
final class UpgradedState
{
    /**
     * @param array<mixed> $state of version 1
     *
     * @return array<mixed>
     */
    public static function of(array $state) : array {
        $state['version'] = 2;
        if (is_array($state['finishedRounds'])) {
            foreach ($state['finishedRounds'] as $i => $round) {
                if (is_array($round)) {
                    // What reopening a round needs and version 1 didn't know
                    $state['finishedRounds'][$i] = [...$round, 'stoppedGames' => [], 'removedDecidingGames' => [], 'previousOrder' => null];
                }
            }
        }
        $upgraded = [];
        foreach ($state as $key => $value) {
            if ('ordersByHand' === $key) {
                // One list of all changes by hand: the deciding games, then the orders
                $key = 'changes';
                $value = self::changes($state['games'], $value);
            }
            if ('games' === $key && is_array($value)) {
                // Which games are deciding ones is said by the changes only
                $value = array_map(
                    static fn (mixed $game) : mixed => is_array($game) ? array_diff_key($game, ['deciding' => true]) : $game,
                    $value,
                );
            }
            $upgraded[$key] = $value;
        }

        return self::withSharedPosition($upgraded);
    }

    /**
     * @return list<array<mixed>>
     */
    private static function changes(mixed $games, mixed $orders) : array {
        assert(is_array($games) && is_array($orders));
        $changes = [];
        foreach ($games as $game) {
            assert(is_array($game));
            if ($game['deciding']) {
                $changes[] = ['type' => 'decidingGame', 'game' => $game['id']];
            }
        }
        foreach ($orders as $order) {
            assert(is_array($order));
            $changes[] = ['type' => 'orderByHand', ...$order];
        }

        return $changes;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed> the data with the default way of sharing a position in the points of every group
     */
    private static function withSharedPosition(array $data) : array {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = 'points' === $key
                    ? [...$value, 'sharedPosition' => 'average']
                    : self::withSharedPosition($value);
            }
        }

        return $data;
    }
}
