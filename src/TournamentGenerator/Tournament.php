<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Order\GameOrder;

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
        // 31 bits fit into any integer column and survive JSON in every language
        $seed ??= new Randomizer()->getInt(0, 0x7FFFFFFF);

        $games = [];
        foreach ($plan->rounds as $round) {
            $groups = array_map(static fn (Group $group) : array => self::gamesOf($plan, $group, $seed), $round->groups);
            // Round by round, so that no order can mix them
            array_push($games, ...self::ordered($plan->gameOrder, $groups));
        }

        return new self($plan, $seed, $games);
    }

    /**
     * The tournament that was saved with toState(). Its games are taken from the state, not made again.
     *
     * @param array<mixed>              $state
     * @param array<class-string<Rule>> $rules    the application's own rule classes
     * @param array<Entrant>            $entrants the application's objects, matched by their ids; those who don't play
     *                                            are ignored, and who isn't passed comes back as a SimpleEntrant
     *
     * @throws InvalidStateException if the state is damaged, or of a version or with a rule that isn't known, or if two
     *                               of the passed entrants have the same id
     */
    public static function fromState(array $state, array $rules = [], array $entrants = []) : self {
        $objects = [];
        foreach ($entrants as $entrant) {
            $id = $entrant->id();
            if (isset($objects[$id])) {
                throw new InvalidStateException(
                    sprintf('Two of the passed entrants have the id %s.', var_export($id, true))
                );
            }
            $objects[$id] = $entrant;
        }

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
        $saved->only('version', 'seed', 'gameOrder', 'rounds', 'games', 'results');
        $seed = $saved->int('seed');
        $plan = Plan::fromState($saved, $objects);
        $groups = self::groupsById($plan);

        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $plan, $groups);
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
            $group = $groups[$game->group];
            $results[$id] = Result::fromState($entry, $game, $group->idsAt($game->spots), $group->lowestScoreWins);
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
        $games = $results = [];
        foreach ($this->games as $game) {
            $games[] = $game->toState();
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
     * Who has fewer games in a group than others there, for example because the number of games didn't work out evenly.
     *
     * @return list<Entrant> in the order of their seeding
     */
    public function playingFewer(Group|int|string $group) : array {
        $group = $this->group($group);
        $games = array_fill(0, count($group->ids), 0);
        foreach ($this->games($group) as $game) {
            foreach ($game->spots as $spot) {
                ++$games[$spot];
            }
        }

        $most = max(0, ...$games);
        $fewer = [];
        foreach ($games as $spot => $count) {
            if ($count < $most) {
                $fewer[] = $this->plan->entrant($group->ids[$spot]);
            }
        }

        return $fewer;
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
     * @return null|Result null as long as the game is open; otherwise it has every entrant of the game, in their order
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
        $group = $this->group($game->group);
        $results[$game->id] = $result->recordedFor($game, $group->idsAt($game->spots), $group->lowestScoreWins);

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

        return new Table($group, array_map($this->plan->entrant(...), $group->ids), $played);
    }

    /**
     * How long the tournament takes, one game after another, with the breaks in between. Between the last game of a
     * round and the first of the next, only the break between rounds counts. The order of games changes nothing.
     *
     * @param int $perGame       minutes one game takes
     * @param int $betweenGames  minutes of break between two games of a round
     * @param int $betweenRounds minutes of break between two rounds
     *
     * @return int in minutes
     */
    public function totalMinutes(int $perGame, int $betweenGames = 0, int $betweenRounds = 0) : int {
        if (min($perGame, $betweenGames, $betweenRounds) < 0) {
            throw new InvalidPlanException(
                sprintf(
                    "Minutes can't be negative: %d per game, %d between games, %d between rounds.",
                    $perGame,
                    $betweenGames,
                    $betweenRounds,
                )
            );
        }

        $count = count($this->games);
        if (0 === $count) {
            return 0;
        }
        $playing = [];
        foreach ($this->games as $game) {
            $playing[$game->group] = true;
        }
        $rounds = 0;
        foreach ($this->plan->rounds as $round) {
            // A pairing of the application can leave a round without games, which then needs no break either
            if (array_any($round->groups, static fn (Group $group) : bool => isset($playing[$group->id]))) {
                ++$rounds;
            }
        }

        return $count * $perGame + ($count - $rounds) * $betweenGames + ($rounds - 1) * $betweenRounds;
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
    private static function gamesOf(Plan $plan, Group $group, int $seed) : array {
        $count = count($group->ids);
        // Every group has chance of its own, so another group in the plan changes nothing here
        $randomizer = new Randomizer(new Xoshiro256StarStar(hash('sha256', "{$seed} {$group->id}", binary: true)));

        try {
            $meetings = $group->pairing->games($count, $randomizer);
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(sprintf('Group %s: %s', var_export($group->id, true), $e->getMessage()), previous: $e);
        }

        $games = [];
        foreach ($meetings as $spots) {
            // The pairing can be the application's own
            $games[] = Game::at($plan, $group, $group->id . '-' . (count($games) + 1), $spots) ?? throw new InvalidPlanException(
                sprintf(
                    'Group %s: its pairing made a game of the spots [%s], but a game needs two or more different spots from 0 to %d.',
                    var_export($group->id, true),
                    implode(', ', $spots),
                    $count - 1,
                )
            );
        }

        return $games;
    }

    /**
     * @param list<list<Game>> $groups the games of each group that are played side by side
     *
     * @return list<Game> all of them in the order of the plan
     *
     * @throws InvalidPlanException if the order doesn't give back every game exactly once
     */
    private static function ordered(GameOrder $order, array $groups) : array {
        $left = [];
        foreach ($groups as $games) {
            foreach ($games as $game) {
                $left[$game->id] = $game;
            }
        }

        $ordered = [];
        // The order can be the application's own
        foreach ($order->order($groups) as $game) {
            if (($left[$game->id] ?? null) !== $game) {
                throw new InvalidPlanException(
                    sprintf(
                        in_array($game, $ordered, true)
                            ? 'The order of games repeats game %s.'
                            : "The order of games added game %s, which it wasn't given.",
                        var_export($game->id, true),
                    )
                );
            }
            unset($left[$game->id]);
            $ordered[] = $game;
        }
        foreach ($left as $game) {
            throw new InvalidPlanException(sprintf('The order of games lost game %s.', var_export($game->id, true)));
        }

        return $ordered;
    }
}
