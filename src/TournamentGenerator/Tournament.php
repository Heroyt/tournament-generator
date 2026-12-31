<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;

/**
 * A plan that has started.
 */
final readonly class Tournament
{
    /** The version of the saved state */
    private const int STATE_VERSION = 1;

    /**
     * @param list<Game>           $games
     * @param array<string,Result> $results by the id of the game, only of played games
     */
    private function __construct(
        public Plan $plan,
        public int $seed,
        private array $games,
        private array $results = [],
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
     * The tournament that was saved with toState(). Its games are taken from the state, not made again.
     *
     * @param array<mixed>              $state
     * @param array<class-string<Rule>> $rules the application's own rule classes
     *
     * @throws InvalidStateException if the state is damaged, or of a version or with a rule that isn't known
     */
    public static function fromState(array $state, array $rules = []) : self {
        $saved = new SavedState($state, new Rules($rules));
        $version = $saved->value('version');
        if (self::STATE_VERSION !== $version) {
            throw $saved->invalid(
                sprintf(
                    'the state has version %s, but this library only reads version %d.',
                    is_scalar($version) ? var_export($version, true) : get_debug_type($version),
                    self::STATE_VERSION,
                ),
                'version',
            );
        }
        $saved->only('version', 'seed', 'rounds', 'games', 'results');
        $seed = $saved->int('seed');
        $plan = Plan::fromState($saved);
        $groups = self::groupsById($plan);

        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $groups);
            if (isset($games[$game->id])) {
                throw $entry->invalid(sprintf('the state already has a game %s.', var_export($game->id, true)), 'id');
            }
            $games[$game->id] = $game;
        }

        $results = [];
        foreach ($saved->maps('results') as $entry) {
            $id = $entry->string('game');
            $game = $games[$id]
                ?? throw $entry->invalid(sprintf('the state has no game %s.', var_export($id, true)), 'game');
            if (isset($results[$id])) {
                throw $entry->invalid(
                    sprintf('the state already has a result of game %s.', var_export($id, true)),
                    'game',
                );
            }
            $results[$id] = Result::fromState($entry, $game, $groups[$game->group]->lowestScoreWins);
        }

        return new self($plan, $seed, array_values($games), $results);
    }

    /**
     * Everything to save the tournament: plain data that JSON gives back unchanged. It holds what was decided and
     * what happened, so no tables.
     *
     * @return array<string,mixed>
     *
     * @throws InvalidStateException if an own rule saves something that wouldn't come back
     */
    public function toState() : array {
        $spots = array_map(static fn (Group $group) : array => array_flip($group->entrants), self::groupsById($this->plan));

        $games = $results = [];
        foreach ($this->games as $game) {
            $games[] = $game->toState($spots[$game->group]);
            if (isset($this->results[$game->id])) {
                $results[] = $this->results[$game->id]->toState($game);
            }
        }

        return new Rules()->plain([
            'version' => self::STATE_VERSION,
            'seed'    => $this->seed,
            ...$this->plan->toState(),
            'games'   => $games,
            'results' => $results,
        ]);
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
     * @param null|Group|int|string $group only the games of this group
     *
     * @return list<Game> the games without a result, in the order they should be played
     */
    public function openGames(Group|int|string|null $group = null) : array {
        return array_values(
            array_filter($this->games($group), fn (Game $game) : bool => !isset($this->results[$game->id]))
        );
    }

    /**
     * @param null|Group|int|string $group only the games of this group
     *
     * @return list<Game> the games with a result, in the order of the games, not in which they were played
     */
    public function playedGames(Group|int|string|null $group = null) : array {
        return array_values(
            array_filter($this->games($group), fn (Game $game) : bool => isset($this->results[$game->id]))
        );
    }

    /**
     * @param Game|string $game the game or its id
     *
     * @return null|Result null as long as the game is open
     */
    public function result(Game|string $game) : ?Result {
        return $this->results[$this->game($game)->id] ?? null;
    }

    /**
     * Records the result of a game. It replaces an earlier one completely.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament with the result, this one stays as it is
     */
    #[NoDiscard]
    public function record(Game|string $game, Result $result) : self {
        $game = $this->game($game);
        $results = $this->results;
        $results[$game->id] = $result->recordedFor($game, $this->group($game->group)->lowestScoreWins);

        return new self($this->plan, $this->seed, $this->games, $results);
    }

    /**
     * Removes the result of a game, so that it's open again. Nothing changes if it already is.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament without the result, this one stays as it is
     */
    #[NoDiscard]
    public function removeResult(Game|string $game) : self {
        $results = $this->results;
        unset($results[$this->game($game)->id]);

        return new self($this->plan, $this->seed, $this->games, $results);
    }

    /**
     * The table of a group, as the results so far make it.
     */
    public function table(Group|int|string $group) : Table {
        $group = $this->group($group);
        $played = [];
        foreach ($this->playedGames($group) as $game) {
            $played[] = [$game, $this->results[$game->id]];
        }

        return new Table($group, $played);
    }

    /**
     * The game of the tournament with the id of the given one.
     */
    private function game(Game|string $game) : Game {
        $id = $game instanceof Game ? $game->id : $game;
        foreach ($this->games as $candidate) {
            if ($candidate->id === $id) {
                return $candidate;
            }
        }

        throw new UnknownGameException(sprintf('The tournament has no game %s.', var_export($id, true)));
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
     * @return array<Group>
     */
    private static function groupsById(Plan $plan) : array {
        $groups = [];
        foreach ($plan->rounds as $round) {
            foreach ($round->groups as $group) {
                $groups[$group->id] = $group;
            }
        }

        return $groups;
    }

    /**
     * @return list<Game>
     */
    private static function gamesOf(Group $group) : array {
        $count = count($group->entrants);

        $games = [];
        foreach ($group->pairing->games($count) as $spots) {
            // The pairing can be the application's own
            $entrants = Game::entrantsAt($group, $spots) ?? throw new InvalidPlanException(
                sprintf(
                    'Group %s: its pairing made a game of the spots [%s], but a game needs two or more different spots from 0 to %d.',
                    var_export($group->id, true),
                    implode(', ', $spots),
                    $count - 1,
                )
            );
            $games[] = new Game($group->id . '-' . (count($games) + 1), $group->id, $entrants);
        }

        return $games;
    }
}
