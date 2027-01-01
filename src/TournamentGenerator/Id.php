<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * How messages show ids: 5 for a whole number, '5' for a text.
 *
 * @internal
 */
final class Id
{
    public static function shown(int|string $id) : string {
        return is_int($id) ? (string) $id : var_export($id, true);
    }

    /**
     * @param array<int|string> $ids
     */
    public static function listed(array $ids, string $between = ' and ') : string {
        return implode($between, array_map(self::shown(...), $ids));
    }
}
