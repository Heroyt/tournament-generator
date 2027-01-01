<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;

/**
 * What waits for what: a round waits for the round before it in its category and for the rounds that its groups take
 * entrants from. A plan without categories counts as one category.
 *
 * @internal
 */
final readonly class Waiting
{
    /** @var list<list<int>> the rounds each round waits for */
    public array $needs;

    /** @var list<int> all rounds, each after those it waits for, otherwise as in the plan */
    public array $order;

    /** @var array<int> by round: the length of the longest chain of rounds it waits for */
    public array $depth;

    /**
     * @var array<int> by round: how far it is for GotFurther. It counts up within a category, and a category that takes
     *                 entrants from another one, which doesn't take from it, starts after that one.
     */
    public array $step;

    /** @var array<array<int,true>> by category: the categories that take entrants from it, also through others, and itself */
    public array $takers;

    /**
     * @param list<list<int>>                              $categories the rounds of each one
     * @param list<list<array{Group,int,ProgressionRule}>> $rules      those with their sources in each round
     * @param array<int>                                   $roundOf    the round of each group, by its id
     */
    public function __construct(array $categories, array $rules, array $roundOf) {
        $needs = $categoryOf = [];
        foreach ($categories as $category => $rounds) {
            foreach ($rounds as $i => $round) {
                $categoryOf[$round] = $category;
                $needs[$round] = 0 === $i ? [] : [$rounds[$i - 1] => $rounds[$i - 1]];
            }
        }
        // By round and the round it takes from: a group that does, and the sources of its rule
        $takes = $direct = [];
        foreach ($rules as $source => $after) {
            foreach ($after as [$group, , $rule]) {
                $round = $roundOf[$group->id];
                $needs[$round][$source] = $source;
                $takes[$round][$source] ??= [$group, $rule->sources()];
                $direct[$categoryOf[$source]][$categoryOf[$round]] = true;
            }
        }
        $this->needs = array_values(array_map(array_values(...), $needs));

        $order = $depth = [];
        do {
            $before = count($order);
            foreach ($this->needs as $round => $on) {
                if (!isset($depth[$round]) && array_all($on, static fn (int $need) : bool => isset($depth[$need]))) {
                    $deepest = -1;
                    foreach ($on as $need) {
                        $deepest = max($deepest, $depth[$need]);
                    }
                    $depth[$round] = $deepest + 1;
                    $order[] = $round;
                }
            }
        } while (count($order) > $before);
        if (count($order) < count($this->needs)) {
            throw self::circle($this->needs, $depth, $takes);
        }
        $this->order = $order;
        $this->depth = $depth;

        $takers = [];
        foreach (array_keys($categories) as $category) {
            $takers[$category] = [$category => true];
            $next = [$category];
            while ([] !== $next) {
                foreach (array_keys($direct[array_pop($next)] ?? []) as $taker) {
                    if (!isset($takers[$category][$taker])) {
                        $takers[$category][$taker] = true;
                        $next[] = $taker;
                    }
                }
            }
        }
        $this->takers = $takers;

        // The categories that each one takes from, without those that take from it too
        $below = array_fill(0, count($categories), []);
        foreach ($takers as $source => $others) {
            foreach (array_keys($others) as $taker) {
                if (!isset($takers[$taker][$source])) {
                    $below[$taker][] = $source;
                }
            }
        }
        // Whoever is below a category has fewer below itself, so it's counted before that category
        uasort($below, static fn (array $a, array $b) : int => count($a) <=> count($b));
        $first = $step = [];
        foreach ($below as $category => $sources) {
            $first[$category] = 0;
            foreach ($sources as $source) {
                $first[$category] = max($first[$category], $first[$source] + count($categories[$source]));
            }
            foreach ($categories[$category] as $i => $round) {
                $step[$round] = $first[$category] + $i;
            }
        }
        $this->step = $step;
    }

    /**
     * @param list<list<int>>                        $needs
     * @param array<int>                             $depth of the rounds that can be reached
     * @param array<array<array{Group,list<Group>}>> $takes
     */
    private static function circle(array $needs, array $depth, array $takes) : InvalidPlanException {
        // Every round that can't be reached waits for another one like it, so following them ends in a circle
        $round = (int) array_find_key($needs, static fn (array $on, int $round) : bool => !isset($depth[$round]));
        $path = [];
        while (!isset($path[$round])) {
            $path[$round] = count($path);
            $round = (int) array_find($needs[$round], static fn (int $need) : bool => !isset($depth[$need]));
        }
        $circle = array_slice(array_keys($path), $path[$round]);
        $links = [];
        foreach ($circle as $i => $waiting) {
            $link = $takes[$waiting][$circle[$i + 1] ?? $circle[0]] ?? null;
            if (null !== $link) {
                $links[] = sprintf(
                    'group %s takes entrants from group %s',
                    Id::shown($link[0]->id),
                    implode(' and ', array_map(static fn (Group $source) : string => Id::shown($source->id), $link[1])),
                );
            }
        }

        return new InvalidPlanException(
            sprintf(
                'The rounds would wait for each other in a circle: %s. A round starts only when the round before it and '
                . 'the rounds it takes entrants from are finished.',
                implode(', ', $links),
            )
        );
    }
}
