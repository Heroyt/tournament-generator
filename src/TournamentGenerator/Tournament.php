<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\UnknownGroupException;

/**
 * A plan that has started.
 */
final readonly class Tournament
{
    /**
     * @param list<Game> $games
     */
    private function __construct(
        public Plan $plan,
        public int $seed,
        private array $games,
    ) {}

    /**
     * @param null|int $seed everything that's left to chance follows from it, one is picked if it isn't given
     */
    public static function start(Plan $plan, ?int $seed = null) : self {
        $games = [];
        foreach ($plan->rounds as $round) {
            foreach ($round->groups as $group) {
                $games = [...$games, ...self::gamesOf($group)];
            }
        }

        // 31 bits fit into any integer column and survive JSON in every language
        return new self($plan, $seed ?? new Randomizer()->getInt(0, 0x7FFFFFFF), $games);
    }

    /**
     * The games in the order they should be played.
     *
     * @param null|Group|int|string $group only the games of this group
     *
     * @return list<Game>
     */
    public function games(Group|int|string|null $group = null) : array {
        if (null === $group) {
            return $this->games;
        }
        $id = $this->group($group)->id;

        return array_values(array_filter($this->games, static fn (Game $game) : bool => $game->group === $id));
    }

    /**
     * The group of the plan with the id of the given one. As in the whole library, 7 and "7" are the same id.
     */
    private function group(Group|int|string $group) : Group {
        $id = $group instanceof Group ? $group->id : $group;
        foreach ($this->plan->rounds as $round) {
            foreach ($round->groups as $candidate) {
                if ((string) $candidate->id === (string) $id) {
                    return $candidate;
                }
            }
        }

        throw new UnknownGroupException(sprintf('The tournament has no group %s.', var_export($id, true)));
    }

    /**
     * @return list<Game>
     */
    private static function gamesOf(Group $group) : array {
        $count = count($group->entrants);

        $games = [];
        foreach ($group->pairing->games($count) as $spots) {
            // The pairing can be the application's own
            if (count($spots) < 2 || min($spots) < 0 || max($spots) >= $count || count(array_unique($spots)) < count($spots)) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: its pairing made a game of the spots [%s], but a game needs two or more different spots from 0 to %d.',
                        var_export($group->id, true),
                        implode(', ', $spots),
                        $count - 1,
                    )
                );
            }

            $entrants = [];
            foreach ($spots as $spot) {
                $entrants[] = $group->entrants[$spot];
            }
            $games[] = new Game($group->id . '-' . (count($games) + 1), $group->id, $entrants);
        }

        return $games;
    }
}
