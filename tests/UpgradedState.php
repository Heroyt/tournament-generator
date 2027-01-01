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

        return self::withSharedPosition($state);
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
