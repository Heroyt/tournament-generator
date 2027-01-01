<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use Closure;
use TournamentGenerator\Exception\InvalidStateException;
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
     * @return array<mixed> the same tournament as a state of version 2
     *
     * @throws InvalidStateException if it already has a key that version 1 didn't know
     */
    public static function toVersion2(array $state) : array {
        $state['version'] = 2;
        $state = self::each($state, 'categories', self::rounds(...));

        return self::rounds($state);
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
