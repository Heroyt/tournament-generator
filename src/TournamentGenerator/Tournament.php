<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Ranking\Ranker;

/**
 * A plan that has started.
 *
 * Its rounds are played one after the other: only the current one takes results, and finishing it moves entrants on.
 * A tie that no ranking rule could break is settled by deciding games or by an order by hand.
 */
final readonly class Tournament
{
    /** The version of the saved state */
    private const int STATE_VERSION = 1;

    /**
     * @param array<list<int|OpenSpot|string>> $lineups     who has each spot so far, by the id of the group
     * @param list<Game>                       $games
     * @param array<string,Result>             $results     by the id of the game, only of played games
     * @param list<FinishedRound>              $finished    the first rounds of the plan, in order
     * @param list<OrderByHand>                $orders      in the order they were set, whether they count or not
     * @param array<int>                       $gameNumbers the highest number a game ever had, by the id of the group,
     *                                                      only of groups that had a deciding game
     */
    private function __construct(
        public Plan $plan,
        public int $seed,
        private array $lineups,
        private array $games,
        private array $results = [],
        private array $finished = [],
        private array $orders = [],
        private array $gameNumbers = [],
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

        return new self($plan, $seed, array_map(static fn (Group $group) : array => $group->spots, $plan->groups), $games);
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
        $saved->only(
            'version',
            'seed',
            'gameOrder',
            'rankingRules',
            'rounds',
            'games',
            'gameNumbers',
            'results',
            'ordersByHand',
            'finishedRounds',
        );
        $seed = $saved->int('seed');
        $plan = Plan::fromState($saved, $objects);

        $lineups = array_map(static fn (Group $group) : array => $group->spots, $plan->groups);
        $finished = [];
        foreach ($saved->maps('finishedRounds') as $entry) {
            $round = count($finished);
            if ($round === count($plan->rounds)) {
                throw $entry->invalid(sprintf('the plan has only %d rounds.', $round));
            }
            $finished[] = $done = FinishedRound::fromState($entry, $plan, $round, $lineups);
            $lineups = $done->fill($plan, $round, $lineups);
        }

        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $plan, $lineups);
            if (isset($games[$game->id])) {
                throw $entry->invalid(sprintf('the state already has a game %s.', var_export($game->id, true)), 'id');
            }
            if ($game->deciding) {
                $entry->startedGroup('group', $plan, count($finished));
            }
            $games[$game->id] = $game;
        }
        $gameNumbers = self::gameNumbers($saved, $plan, $games, count($finished));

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
            $round = $plan->roundOf($game->group);
            if ($round > count($finished)) {
                throw $entry->invalid(
                    sprintf("game %s is in round %d, which hasn't started.", var_export($id, true), $round + 1),
                    'game',
                );
            }
            $results[$id] = Result::fromState(
                $entry,
                $game,
                self::identified($plan, $lineups[$game->group], $game),
                $plan->groups[$game->group]->lowestScoreWins,
            );
        }

        foreach ($games as $game) {
            $round = $plan->roundOf($game->group);
            if ($round < count($finished) && !isset($results[$game->id])) {
                throw $saved->invalid(
                    sprintf('round %d is finished, but game %s has no result.', $round + 1, var_export($game->id, true)),
                    'finishedRounds',
                );
            }
        }

        $orders = [];
        foreach ($saved->maps('ordersByHand') as $entry) {
            $order = OrderByHand::fromState($entry, $plan, $lineups, count($finished));
            if (array_any($orders, $order->isOfSameEntrants(...))) {
                throw $entry->invalid('the state already has an order of these entrants.', 'entrants');
            }
            $orders[] = $order;
        }

        return new self($plan, $seed, $lineups, array_values($games), $results, $finished, $orders, $gameNumbers);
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
        $games = $results = $finished = [];
        foreach ($this->games as $game) {
            $games[] = $game->toState();
            if (isset($this->results[$game->id])) {
                $results[] = $this->results[$game->id]->toState($game);
            }
        }
        foreach ($this->finished as $round => $done) {
            $finished[] = $done->toState($this->plan, $round);
        }
        $gameNumbers = [];
        foreach ($this->gameNumbers as $group => $last) {
            $gameNumbers[] = ['group' => $this->plan->groups[$group]->id, 'last' => $last];
        }

        return new Rules()->plain([
            'version' => self::STATE_VERSION,
            'seed'    => $this->seed,
            ...$this->plan->toState(),
            'games'          => $games,
            'gameNumbers'    => $gameNumbers,
            'results'        => $results,
            'ordersByHand'   => array_map(static fn (OrderByHand $order) : array => $order->toState(), $this->orders),
            'finishedRounds' => $finished,
        ]);
    }

    /**
     * The round that's being played, null when the tournament is over.
     */
    public function currentRound() : ?Round {
        return $this->plan->rounds[count($this->finished)] ?? null;
    }

    /**
     * Whether every round is finished.
     */
    public function isOver() : bool {
        return count($this->finished) === count($this->plan->rounds);
    }

    /**
     * Closes the current round: its results can't be changed anymore, and entrants move on by the rules. Deciding games
     * that don't have to be played anymore are removed.
     *
     * @return self the tournament in the next round, or over; this one stays as it is
     *
     * @throws CannotFinishRoundException while games of the round are open, if a tie decides who moves on or into which
     *                                    group, if an entrant would be in a later round twice, or if the tournament
     *                                    is over. A deciding game has to be played as long as its entrants are level.
     */
    #[NoDiscard]
    public function finishRound() : self {
        if ($this->isOver()) {
            throw new CannotFinishRoundException('The tournament is over, every round is finished already.');
        }
        $round = count($this->finished);
        $open = array_values(
            array_filter(
                $this->playableGames(),
                fn (Game $game) : bool => !$game->deciding || $this->isLevel($game),
            )
        );
        if ([] !== $open) {
            $more = count($open) - 5;

            throw new CannotFinishRoundException(
                sprintf(
                    "Round %d can't be finished, these games are open: %s%s.",
                    $round + 1,
                    implode(', ', array_map(static fn (Game $game) : string => $game->id, array_slice($open, 0, 5))),
                    $more > 0 ? " and {$more} more" : '',
                ),
                openGames: $open,
            );
        }

        $finished = FinishedRound::of($this->plan, $round, $this->table(...), $this->lineups);
        $lineups = $finished->fill($this->plan, $round, $this->lineups);
        // The same games, now with those who moved on. A deciding game that's still open was not needed.
        $games = array_map(
            fn (Game $game) : Game => $lineups[$game->group] === $this->lineups[$game->group]
                ? $game
                : new Game($game->id, $game->group, $this->plan->entrantsAt($lineups[$game->group], $game->spots), $game->spots),
            array_values(
                array_filter($this->games, fn (Game $game) : bool => !$game->deciding || isset($this->results[$game->id]))
            ),
        );

        return new self(
            $this->plan,
            $this->seed,
            $lineups,
            $games,
            $this->results,
            [...$this->finished, $finished],
            $this->orders,
            $this->gameNumbers,
        );
    }

    /**
     * The ties of the finished rounds in which the seeding decided the order of those who moved on.
     *
     * @return list<Tie> in the order they were decided
     */
    public function tiesDecidedBySeeding() : array {
        $ties = [];
        foreach ($this->finished as $round) {
            foreach ($round->ties as [$group, $ids]) {
                $ties[] = new Tie($group, array_map($this->plan->entrant(...), $ids));
            }
        }

        return $ties;
    }

    /**
     * The games in the order they should be played, those of later rounds with open spots until the entrants are known.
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
     * @return list<Entrant> in the order of their seeding; those with an open spot are listed once they're known
     */
    public function playingFewer(Group|int|string $group) : array {
        $group = $this->group($group);
        $games = array_fill(0, count($group->spots), 0);
        foreach ($this->games($group) as $game) {
            if ($game->deciding) {
                continue;
            }
            foreach ($game->spots as $spot) {
                ++$games[$spot];
            }
        }

        $most = max(0, ...$games);
        $fewer = [];
        foreach ($this->lineups[$group->id] as $spot => $id) {
            if ($games[$spot] < $most && !$id instanceof OpenSpot) {
                $fewer[] = $this->plan->entrant($id);
            }
        }

        return $fewer;
    }

    /**
     * Sets the order of entrants of a group of the current round who are level in its table, after the deciding games.
     *
     * The order counts whenever exactly these entrants are level, see OrderByHand. It replaces an earlier order of the
     * same entrants.
     *
     * @param array<Entrant|int|string> $entrants all who are level with each other, best first
     * @param string                    $reason   why, not empty
     *
     * @return self the tournament with the order, this one stays as it is
     */
    #[NoDiscard]
    public function orderByHand(Group|int|string $group, array $entrants, string $reason) : self {
        $group = $this->group($group);
        $this->refuseSettling($group);
        if ('' === trim($reason)) {
            throw new InvalidSettlementException(
                sprintf('Group %s: an order by hand needs a reason.', var_export($group->id, true))
            );
        }
        $ids = $this->membersOf($group, $entrants);
        $chosen = array_map($this->plan->entrant(...), $ids);
        $tie = $this->tieToSettle($group, $chosen);
        $missing = array_values(
            array_filter($tie, static fn (Entrant $entrant) : bool => !in_array($entrant, $chosen, true))
        );
        if ([] !== $missing) {
            throw new InvalidSettlementException(
                sprintf(
                    'Group %s: an order by hand needs all who are level, also %s, not only %s.',
                    var_export($group->id, true),
                    self::named($missing),
                    self::named($chosen),
                )
            );
        }

        $order = new OrderByHand($group->id, $chosen, $reason, $ids);
        $orders = array_values(
            array_filter($this->orders, static fn (OrderByHand $other) : bool => !$order->isOfSameEntrants($other))
        );

        return $this->with(orders: [...$orders, $order]);
    }

    /**
     * @return list<OrderByHand> those that change nothing, as the results are now: their entrants aren't level anymore,
     *                           or somebody else is level with them
     */
    public function ordersByHandNotCounting() : array {
        return array_values(
            array_filter(
                $this->orders,
                fn (OrderByHand $order) : bool => !array_any(
                    $this->ranked($this->group($order->group))->ties(),
                    $order->isFor(...),
                ),
            )
        );
    }

    /**
     * Adds a game between entrants of a group of the current round who are level in its table. It can be played at once,
     * and it only orders those who play in it: it counts for nothing else in the table.
     *
     * @param array<Entrant|int|string> $entrants two or more who are level with each other
     *
     * @return self the tournament with the game, listed after the others of the round; this one stays as it is
     *
     * @throws InvalidPlanException if the group has no points for a game of so many entrants
     */
    #[NoDiscard]
    public function addDecidingGame(Group|int|string $group, array $entrants) : self {
        $group = $this->group($group);
        $this->refuseSettling($group);
        $ids = $this->membersOf($group, $entrants);
        $this->tieToSettle($group, array_map($this->plan->entrant(...), $ids));

        $lineup = $this->lineups[$group->id];
        // Without a number that was kept, no game of the group was ever removed
        $number = 1 + ($this->gameNumbers[$group->id] ?? max(
            0,
            ...array_map(static fn (Game $game) : int => $game->number(), $this->games($group)),
        ));
        $spots = array_map(static fn (int|string $id) : int => (int) array_search($id, $lineup, true), $ids);
        $game = Game::at($this->plan, $group, $lineup, "{$group->id}-{$number}", $spots, deciding: true);
        assert(null !== $game);

        $round = count($this->finished);
        $games = $this->games;
        $after = array_find_key($games, fn (Game $other) : bool => $this->plan->roundOf($other->group) > $round);
        array_splice($games, $after ?? count($games), 0, [$game]);
        $gameNumbers = $this->gameNumbers;
        $gameNumbers[$group->id] = $number;

        return $this->with(games: $games, gameNumbers: $gameNumbers);
    }

    /**
     * Removes a deciding game that has no result. Its id isn't used again.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament without the game, this one stays as it is
     */
    #[NoDiscard]
    public function removeDecidingGame(Game|string $game) : self {
        $game = $this->game($game);
        if (!$game->deciding) {
            throw new InvalidSettlementException(
                sprintf("Game %s isn't a deciding game, only those can be removed.", $game->id)
            );
        }
        $this->refuseSettling($this->group($game->group));
        if (isset($this->results[$game->id])) {
            throw new InvalidSettlementException(
                sprintf('Game %s has a result, which has to be removed first.', $game->id)
            );
        }

        return $this->with(
            games: array_values(array_filter($this->games, static fn (Game $other) : bool => $other !== $game)),
        );
    }

    /**
     * @return list<Game> the deciding games that change nothing, because the ranking rules separate their entrants by
     *                    now; they don't have to be played
     */
    public function decidingGamesNotCounting() : array {
        return array_values(
            array_filter(
                $this->games,
                fn (Game $game) : bool => $game->deciding && !$this->isLevel($game, deciding: false),
            )
        );
    }

    /**
     * @param null|Group|int|string $group only the games of this group
     *
     * @return list<Game> the games without a result, of all rounds, in the order they should be played
     */
    public function openGames(Group|int|string|null $group = null) : array {
        return array_values(
            array_filter($this->games($group), fn (Game $game) : bool => !isset($this->results[$game->id]))
        );
    }

    /**
     * The games that can be played now: the open ones of the current round. All their entrants are known.
     *
     * @param null|Group|int|string $group only the games of this group
     *
     * @return list<Game> in the order they should be played
     */
    public function playableGames(Group|int|string|null $group = null) : array {
        $round = count($this->finished);

        return array_values(
            array_filter($this->openGames($group), fn (Game $game) : bool => $this->plan->roundOf($game->group) === $round)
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
     * Records the result of a game of the current round. It replaces an earlier one completely.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament with the result, this one stays as it is
     */
    #[NoDiscard]
    public function record(Game|string $game, Result $result) : self {
        $game = $this->game($game);
        $round = $this->plan->roundOf($game->group);
        if ($round > count($this->finished)) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in round %d, which hasn't started: round %d has to be finished first.",
                    $game->id,
                    $round + 1,
                    count($this->finished) + 1,
                )
            );
        }
        $this->refuseFinished($game);
        $results = $this->results;
        $results[$game->id] = $result->recordedFor(
            $game,
            self::identified($this->plan, $this->lineups[$game->group], $game),
            $this->plan->groups[$game->group]->lowestScoreWins,
        );

        return $this->with(results: $results);
    }

    /**
     * Removes the result of a game, so that it's open again. Nothing changes if it already is. A finished round keeps
     * its results.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament without the result, this one stays as it is
     */
    #[NoDiscard]
    public function removeResult(Game|string $game) : self {
        $game = $this->game($game);
        $this->refuseFinished($game);
        $results = $this->results;
        unset($results[$game->id]);

        return $this->with(results: $results);
    }

    /**
     * The table of a group, as the results so far make it, ordered by its ranking rules, then by its deciding games and
     * its orders by hand. A group with open spots has rows only for those who are known already, so it's empty as long
     * as nobody is.
     */
    public function table(Group|int|string $group) : Table {
        $group = $this->group($group);

        return $this->ranked(
            $group,
            array_values(array_filter($this->orders, static fn (OrderByHand $order) : bool => $order->group === $group->id)),
        );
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
     * The tournament with something changed within its current round.
     *
     * @param null|list<Game>           $games
     * @param null|array<string,Result> $results
     * @param null|list<OrderByHand>    $orders
     * @param null|array<int>           $gameNumbers
     */
    private function with(
        ?array $games = null,
        ?array $results = null,
        ?array $orders = null,
        ?array $gameNumbers = null,
    ) : self {
        return new self(
            $this->plan,
            $this->seed,
            $this->lineups,
            $games ?? $this->games,
            $results ?? $this->results,
            $this->finished,
            $orders ?? $this->orders,
            $gameNumbers ?? $this->gameNumbers,
        );
    }

    /**
     * The table of a group. Without orders by hand it's the one that says who is level when it comes to settling.
     *
     * @param list<OrderByHand> $orders   those to apply
     * @param bool              $deciding whether the deciding games separate anybody
     */
    private function ranked(Group $group, array $orders = [], bool $deciding = true) : Table {
        $entrants = $ids = [];
        foreach ($this->lineups[$group->id] as $id) {
            if (!$id instanceof OpenSpot) {
                $ids[] = $id;
                $entrants[] = $this->plan->entrant($id);
            }
        }
        $games = $decidingGames = [];
        foreach ($this->playedGames($group) as $game) {
            if (!$game->deciding) {
                $games[] = $game;
            } elseif ($deciding) {
                $decidingGames[] = $game;
            }
        }
        // A group with an open spot has no results, so the spots of the played games fit the entrants
        $ranker = new Ranker($group, $this->seed, $entrants, $ids, $games, $this->results, $decidingGames);

        return new Table($ranker->rows($group->rankingRules ?? $this->plan->rankingRules, $orders));
    }

    /**
     * Whether those who play in a deciding game are level, so that it can decide between them.
     *
     * @param bool $deciding whether other deciding games count for that
     */
    private function isLevel(Game $game, bool $deciding = true) : bool {
        return null !== self::tieOf($this->ranked($this->group($game->group), deciding: $deciding), $game->entrants);
    }

    /**
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return null|list<Entrant> the tie of the table that all of them are in, null if they aren't level
     */
    private static function tieOf(Table $table, array $entrants) : ?array {
        return array_find(
            $table->ties(),
            static fn (array $tie) : bool => array_all(
                $entrants,
                static fn (Entrant|OpenSpot $entrant) : bool => in_array($entrant, $tie, true),
            ),
        );
    }

    /**
     * @param non-empty-list<Entrant> $entrants of the group
     *
     * @return list<Entrant> everyone who is level with them
     */
    private function tieToSettle(Group $group, array $entrants) : array {
        return self::tieOf($this->ranked($group), $entrants) ?? throw new InvalidSettlementException(
            sprintf("Group %s: %s aren't level.", var_export($group->id, true), self::named($entrants))
        );
    }

    /**
     * @param array<Entrant|int|string> $entrants two or more of the group, whose round has started
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private function membersOf(Group $group, array $entrants) : array {
        $lineup = array_filter(
            $this->lineups[$group->id],
            static fn (int|OpenSpot|string $id) : bool => !$id instanceof OpenSpot,
        );
        $ids = [];
        foreach ($entrants as $entrant) {
            // As in the whole library, 7 and "7" are the same id
            $given = (string) ($entrant instanceof Entrant ? $entrant->id() : $entrant);
            $id = array_find($lineup, static fn (int|string $id) : bool => (string) $id === $given)
                ?? throw new InvalidSettlementException(
                    sprintf('Group %s has no entrant %s.', var_export($group->id, true), var_export($given, true))
                );
            if (in_array($id, $ids, true)) {
                throw new InvalidSettlementException(
                    sprintf('Group %s: the entrant %s is named twice.', var_export($group->id, true), var_export($id, true))
                );
            }
            $ids[] = $id;
        }
        if (count($ids) < 2) {
            throw new InvalidSettlementException(
                sprintf('Group %s: it takes two or more entrants, not %d.', var_export($group->id, true), count($ids))
            );
        }

        return $ids;
    }

    /**
     * @param array<Entrant> $entrants
     */
    private static function named(array $entrants) : string {
        return implode(
            ' and ',
            array_map(static fn (Entrant $entrant) : string => var_export($entrant->id(), true), $entrants),
        );
    }

    private function refuseSettling(Group $group) : void {
        $round = $this->plan->roundOf($group->id);
        $current = count($this->finished);
        if ($round === $current) {
            return;
        }

        throw new InvalidSettlementException(
            sprintf(
                $round < $current
                    ? "Group %s is in round %d, which is finished: its ties can't be settled anymore."
                    : "Group %s is in round %d, which hasn't started: round %d has to be finished first.",
                var_export($group->id, true),
                $round + 1,
                $current + 1,
            )
        );
    }

    /**
     * @param array<Game> $games the saved ones, by id
     *
     * @return array<int> the highest number a game ever had, by the id of the group
     */
    private static function gameNumbers(SavedState $saved, Plan $plan, array $games, int $current) : array {
        $numbers = [];
        foreach ($saved->maps('gameNumbers') as $entry) {
            $entry->only('group', 'last');
            $group = $entry->startedGroup('group', $plan, $current);
            if (isset($numbers[$group->id])) {
                throw $entry->invalid(
                    sprintf('the state already has a number of group %s.', var_export($group->id, true)),
                    'group',
                );
            }
            $highest = 1;
            foreach ($games as $game) {
                if ($game->group === $group->id) {
                    $highest = max($highest, $game->number());
                }
            }
            $last = $entry->int('last');
            if ($last < $highest || $last > 999_999_999) {
                throw $entry->invalid(
                    sprintf(
                        'the last number of a game of group %s is from %d to 999999999, not %d.',
                        var_export($group->id, true),
                        $highest,
                        $last,
                    ),
                    'last',
                );
            }
            $numbers[$group->id] = $last;
        }

        foreach ($games as $game) {
            if ($game->deciding && !isset($numbers[$game->group])) {
                throw $saved->invalid(
                    sprintf('game %s is a deciding one, but the number of its group is missing.', $game->id),
                    'gameNumbers',
                );
            }
        }

        return $numbers;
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

        return $this->plan->groups[$id]
            ?? throw new UnknownGroupException(sprintf('The tournament has no group %s.', var_export($id, true)));
    }

    private function refuseFinished(Game $game) : void {
        $round = $this->plan->roundOf($game->group);
        if ($round < count($this->finished)) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in round %d, which is finished: its result can't be changed anymore.",
                    $game->id,
                    $round + 1,
                )
            );
        }
    }

    /**
     * @param list<int|OpenSpot|string> $lineup of the group of the game, whose round has started
     *
     * @return list<IdentifiedEntrant> of the game
     */
    private static function identified(Plan $plan, array $lineup, Game $game) : array {
        return array_map(
            static function (int $spot) use ($plan, $lineup) : IdentifiedEntrant {
                $id = $lineup[$spot];
                assert(!$id instanceof OpenSpot);

                return new IdentifiedEntrant($id, $plan->entrant($id));
            },
            $game->spots,
        );
    }

    /**
     * @return list<Game>
     */
    private static function gamesOf(Plan $plan, Group $group, int $seed) : array {
        $count = count($group->spots);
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
            $games[] = Game::at($plan, $group, $group->spots, $group->id . '-' . (count($games) + 1), $spots) ?? throw new InvalidPlanException(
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
