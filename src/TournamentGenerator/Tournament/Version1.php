<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use Closure;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Rules;
use TournamentGenerator\SavedState;
use TournamentGenerator\SharedPosition;

/**
 * The one conversion of a saved state of version 1 into one of version 2. It works on the plain array before anything
 * is checked: it adds what version 1 didn't have and leaves whatever isn't shaped as expected to the checks.
 *
 * Everything that version 2 adds to the state gets its value for version 1 here, with add().
 *
 * @internal
 */
final readonly class Version1
{
    /**
     * @param array<mixed> $state of version 1
     *
     * @return array{array<mixed>,array<int,string>} the same tournament as a state of version 2, and where the entries of
     *                                               its list of changes were in version 1, by their place in the list, so
     *                                               that a refusal can name what's in the state that was passed
     *
     * @throws InvalidStateException if it already has a key that version 1 didn't know, or its orders by hand aren't a
     *                               list of maps
     */
    public static function toVersion2(array $state) : array {
        $state['version'] = 2;
        $state = self::each($state, 'categories', self::rounds(...));
        $state = self::each($state, 'finishedRounds', self::finishedRound(...));

        return self::changes(self::rounds($state));
    }

    /**
     * Version 1 didn't say what finishing a round changed besides who moved on. It couldn't cancel games, a deciding
     * game it removed is gone, and the order the games had before isn't known.
     *
     * @param array<mixed> $round
     *
     * @return array<mixed>
     */
    private static function finishedRound(array $round, string $path) : array {
        $round = self::add($round, 'stoppedGames', [], $path);
        $round = self::add($round, 'removedDecidingGames', [], $path);

        return self::add($round, 'previousOrder', null, $path);
    }

    /**
     * Version 2 has one list of all that was done by hand, in the order of time. Version 1 said at each game whether it's
     * a deciding one, which version 2 only says by the change that added it, and had the orders by hand in a list of
     * their own, without an order between the two: the deciding games come first, in the order of the games, then the
     * orders by hand in their order.
     *
     * @param array<mixed> $state
     *
     * @return array{array<mixed>,array<int,string>}
     */
    private static function changes(array $state) : array {
        // The orders have to be a list of maps before they can be moved
        $saved = new SavedState($state, new Rules());
        $saved->maps('ordersByHand');
        $orders = $saved->value('ordersByHand');
        assert(is_array($orders));
        $changes = $paths = [];
        foreach ($saved->maps('games') as $game) {
            if ($game->bool('deciding')) {
                $changes[] = ['type' => AddedDecidingGameEntry::KIND, 'game' => $game->string('id')];
            }
        }
        $games = $state['games'];
        assert(is_array($games));
        foreach ($games as $i => $game) {
            assert(is_array($game));
            unset($game['deciding']);
            $games[$i] = $game;
        }
        $state['games'] = $games;
        foreach ($orders as $i => $order) {
            assert(is_array($order));
            $paths[count($changes)] = "ordersByHand.{$i}";
            $changes[] = self::add($order, 'type', OrderByHand::KIND, "ordersByHand.{$i}.");
        }
        unset($state['ordersByHand']);

        return [self::add($state, 'changes', $changes, ''), $paths];
    }

    /**
     * @param array<mixed> $map  the state or a category
     * @param string       $path of the map in the state, ending with a dot unless it's the whole state
     *
     * @return array<mixed>
     */
    private static function rounds(array $map, string $path = '') : array {
        return self::each(
            $map,
            'rounds',
            static fn (array $round, string $path) : array => self::each($round, 'groups', self::group(...), $path),
            $path,
        );
    }

    /**
     * @param array<mixed> $group
     *
     * @return array<mixed>
     */
    private static function group(array $group, string $path) : array {
        if (is_array($group['points'] ?? null) && !array_is_list($group['points'])) {
            $group['points'] = self::add($group['points'], 'sharedPosition', SharedPosition::Average->value, "{$path}points.");
        }

        return $group;
    }

    /**
     * Converts every array in the list at the key, if there is such a list.
     *
     * @param array<mixed>                                $map
     * @param Closure(array<mixed>, string): array<mixed> $convert takes an entry of the list and its path
     *
     * @return array<mixed>
     */
    private static function each(array $map, string $key, Closure $convert, string $path = '') : array {
        $list = $map[$key] ?? null;
        if (!is_array($list)) {
            return $map;
        }
        foreach ($list as $index => $entry) {
            if (is_array($entry)) {
                $list[$index] = $convert($entry, "{$path}{$key}.{$index}.");
            }
        }
        $map[$key] = $list;

        return $map;
    }

    /**
     * Adds a key that version 1 didn't have. A state of version 1 that has it all the same is damaged, like with any
     * other unknown key.
     *
     * @param array<mixed> $map
     *
     * @return array<mixed>
     */
    private static function add(array $map, string $key, mixed $value, string $path) : array {
        if (array_key_exists($key, $map)) {
            throw new InvalidStateException("{$path}{$key}: unknown key.");
        }
        $map[$key] = $value;

        return $map;
    }
}
