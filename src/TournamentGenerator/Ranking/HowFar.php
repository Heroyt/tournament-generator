<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

/**
 * How far the groups of a tournament are, for GotFurther: a group of a later round is further than every group of the
 * rounds before, and within a round one group can be further than another.
 *
 * A place is a position in the table of a group. Two places compare if they're of one group, where the higher position
 * is better, or of two groups of one round of which one is further. A group is further than another one of its round if
 * everybody who moved into it came from a better place than everybody in the other one with whom they compare. What
 * follows from such pairs holds too, except where it leads in a circle: those groups are equally far.
 *
 * @internal
 */
final readonly class HowFar
{
    /**
     * @param list<list<int|string>>             $rounds the ids of the groups of each round
     * @param array<list<array{int|string,int}>> $places by group id: for everyone who moved into it, the group they came
     *                                                   from and their position in its table
     *
     * @return array<int> a number by group id, the higher the further
     */
    public static function of(array $rounds, array $places) : array {
        $far = $better = [];
        $base = 0;
        foreach ($rounds as $groups) {
            $leads = [];
            foreach ($groups as $group) {
                foreach ($groups as $other) {
                    $leads[$group][$other] = self::cameFromBetter($places[$group] ?? [], $places[$other] ?? [], $better);
                }
            }
            foreach ($groups as $via) {
                foreach ($groups as $group) {
                    foreach ($groups as $other) {
                        $leads[$group][$other] = $leads[$group][$other] || ($leads[$group][$via] && $leads[$via][$other]);
                    }
                }
            }
            $above = [];
            foreach ($groups as $group) {
                $above[$group] = [];
                foreach ($groups as $other) {
                    // What leads back too is a circle
                    if ($leads[$other][$group] && !$leads[$group][$other]) {
                        $above[$group][] = $other;
                        $better[$other][$group] = true;
                    }
                }
            }
            // Whoever is above a group has fewer above itself, so it's placed before that group
            uasort($above, static fn (array $a, array $b) : int => count($a) <=> count($b));
            $below = [];
            foreach ($above as $group => $others) {
                $below[$group] = 0;
                foreach ($others as $other) {
                    $below[$group] = max($below[$group], $below[$other] + 1);
                }
            }
            $depth = [] === $below ? 0 : max($below);
            foreach ($below as $group => $steps) {
                $far[$group] = $base + $depth - $steps + 1;
            }
            $base += $depth + 1;
        }

        return $far;
    }

    /**
     * @param list<array{int|string,int}> $places
     * @param list<array{int|string,int}> $others
     * @param array<array<true>>          $better by group id: the groups of its round that it's further than
     *
     * @return bool whether some of the places compare, and each of those is better than the other one
     */
    private static function cameFromBetter(array $places, array $others, array $better) : bool {
        $compared = false;
        foreach ($places as [$group, $position]) {
            foreach ($others as [$other, $otherPosition]) {
                if ($group === $other ? $position > $otherPosition : isset($better[$other][$group])) {
                    return false;
                }
                $compared = $compared || ($group === $other ? $position < $otherPosition : isset($better[$group][$other]));
            }
        }

        return $compared;
    }
}
