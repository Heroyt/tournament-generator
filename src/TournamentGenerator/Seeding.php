<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;

/**
 * Helps to prepare the seeding before the groups are made. A plan takes the entrants in the order it gets them.
 */
final readonly class Seeding
{
    private function __construct() {}

    /**
     * Splits entrants into groups in snake order (1 2 3, 6 5 4, 7 8 9), which spreads out the strongest. The sizes of
     * the groups differ by one at most.
     *
     * @template T of Entrant|int|string
     *
     * @param array<T> $entrants in the order of their seeding, strongest first
     *
     * @return list<list<T>> the entrants of each group, again in the order of their seeding
     *
     * @throws InvalidPlanException if there are less entrants than groups, or not a single group
     */
    public static function split(array $entrants, int $groups) : array {
        if ($groups < 1) {
            throw new InvalidPlanException(sprintf('Entrants are split into at least one group, not %d.', $groups));
        }
        if ($groups > count($entrants)) {
            throw new InvalidPlanException(
                sprintf('Fewer entrants than groups (entrants: %d, groups: %d).', count($entrants), $groups)
            );
        }

        $split = array_fill(0, $groups, []);
        foreach (array_values($entrants) as $seed => $entrant) {
            $place = $seed % $groups;
            // Every other pass goes backwards
            $split[0 === intdiv($seed, $groups) % 2 ? $place : $groups - 1 - $place][] = $entrant;
        }

        return $split;
    }

    /**
     * @template T of Entrant|int|string
     *
     * @param array<T> $entrants
     * @param int      $seed     the same seed puts the same entrants in the same order
     *
     * @return list<T>
     */
    public static function shuffled(array $entrants, int $seed) : array {
        return new Randomizer(new Xoshiro256StarStar($seed))->shuffleArray($entrants);
    }
}
