<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\InvalidTableException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\Resting;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Selection;
use TournamentGenerator\Ranking\GotFurther;
use TournamentGenerator\Ranking\HowFar;
use TournamentGenerator\Ranking\Ranker;
use TournamentGenerator\Ranking\RankingRule;

/**
 * A plan that has started.
 *
 * Its rounds are played one after the other: only the current one takes results, and finishing it moves entrants on.
 * A tie that no ranking rule could break is settled by deciding games or by an order by hand.
 *
 * Categories are played one after the other too, unless the plan runs them in parallel. Then every category has a
 * current round of its own, and each round is finished by itself. A round starts when the round before it in its
 * category and all rounds its groups take entrants from are finished; until then its category waits.
 *
 * A group whose number of entrants depends on results is open: it gets its games when its round starts.
 */
final readonly class Tournament
{
    /** The version of the saved state */
    private const int STATE_VERSION = 1;

    /** @var list<int> the indices of the rounds that are being played, in the order of the categories */
    private array $current;

    /**
     * @param array<list<int|OpenSpot|string>> $lineups     who has each spot so far, by the id of the group
     * @param list<Game>                       $games
     * @param array<string,Result>             $results     by the id of the game, only of played games
     * @param array<int,FinishedRound>         $finished    by the index of the round, in the order they were finished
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
    ) {
        $this->current = $plan->currentRounds($finished);
    }

    /**
     * @param null|int $seed everything that's left to chance follows from it, one is picked if it isn't given
     *
     * @throws InvalidPlanException if a category takes entrants from one that's only played after it
     */
    public static function start(Plan $plan, ?int $seed = null) : self {
        $plan->refuseLaterSources();
        // 31 bits fit into any integer column and survive JSON in every language
        $seed ??= new Randomizer()->getInt(0, 0x7FFFFFFF);

        $lineups = $plan->progressions->lineups([]);
        $games = [];
        // Stage by stage, so that no order can mix them
        foreach ($plan->stages() as $rounds) {
            $sides = [];
            foreach ($rounds as $round) {
                foreach ($plan->rounds[$round]->groups as $group) {
                    $sides[] = $plan->progressions->isOpen($group->id)
                        ? []
                        : self::gamesOf($plan, $group, $lineups[$group->id], $seed);
                }
            }
            array_push($games, ...self::ordered($plan->gameOrder, $sides, null));
        }

        return new self($plan, $seed, $lineups, $games);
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
            ...($saved->has('categories') ? ['parallelCategories', 'categories'] : ['rounds']),
            ...['games',
                'gameNumbers',
                'results',
                'ordersByHand',
                'finishedRounds'],
        );
        $seed = $saved->int('seed');
        $plan = Plan::fromState($saved, $objects);

        $finished = [];
        foreach ($saved->maps('finishedRounds') as $entry) {
            $round = self::roundToFinish($entry, $plan, $finished);
            $finished[$round] = FinishedRound::fromState($entry, $plan, $round, $finished);
        }
        $lineups = $plan->progressions->lineups($finished);

        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $plan, $lineups, $finished);
            if (isset($games[$game->id])) {
                throw $entry->invalid(sprintf('the state already has a game %s.', var_export($game->id, true)), 'id');
            }
            if ($game->deciding) {
                $entry->startedGroup('group', $plan, $finished);
            }
            $games[$game->id] = $game;
        }
        $gameNumbers = self::gameNumbers($saved, $plan, $games, $finished);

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
            if (!$plan->hasStarted($round, $finished)) {
                throw $entry->invalid(
                    sprintf("game %s is in %s, which hasn't started.", var_export($id, true), $plan->roundName($round)),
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
            if (isset($finished[$round]) && !isset($results[$game->id])) {
                throw $saved->invalid(
                    sprintf('%s is finished, but game %s has no result.', $plan->roundName($round), var_export($game->id, true)),
                    'finishedRounds',
                );
            }
        }

        $orders = [];
        foreach ($saved->maps('ordersByHand') as $entry) {
            $order = OrderByHand::fromState($entry, $plan, $lineups, $finished);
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
     *
     * @param null|Category|int|string $category the round of this category, null too while it waits for another one;
     *                                           it has to be named if several rounds are being played
     *
     * @throws AmbiguousRoundException  if several rounds are being played and no category is given
     * @throws UnknownCategoryException
     */
    public function currentRound(Category|int|string|null $category = null) : ?Round {
        if (null !== $category) {
            $round = $this->currentOf($this->plan->category($category));
        } elseif (count($this->current) > 1) {
            throw new AmbiguousRoundException(
                sprintf('Several rounds are being played, name the category: %s.', $this->currentCategories())
            );
        } else {
            $round = $this->current[0] ?? null;
        }

        return null === $round ? null : $this->plan->rounds[$round];
    }

    /**
     * Whether every round is finished.
     *
     * @param null|Category|int|string $category only the rounds of this category
     */
    public function isOver(Category|int|string|null $category = null) : bool {
        if (null === $category) {
            return count($this->finished) === count($this->plan->rounds);
        }

        return array_all(
            $this->plan->roundsOf($this->plan->category($category)),
            fn (int $round) : bool => isset($this->finished[$round]),
        );
    }

    /**
     * Closes a current round: its results can't be changed anymore, and entrants move on by the rules. Deciding games
     * that don't have to be played anymore are removed. Open groups of the rounds that start now get their games, and
     * the games of their stage that come after the last played one are ordered by the plan's order of games. A round
     * without games can be finished at once.
     *
     * @param null|Category|int|string $category whose round to finish; it has to be named if several rounds are being
     *                                           played
     *
     * @return self the tournament after the round; this one stays as it is
     *
     * @throws CannotFinishRoundException while games of the round are open, if a tie decides who moves on or into which
     *                                    group, if a rule selects something impossible, if an entrant would be in a
     *                                    later round twice, if the points or the pairing of an open group don't fit the
     *                                    number of entrants it gets, if the tournament or the category is over, if the
     *                                    category waits for another one or if several rounds are being played and none
     *                                    is named. A deciding game has to be played as long as its entrants are level.
     * @throws UnknownCategoryException
     */
    #[NoDiscard]
    public function finishRound(Category|int|string|null $category = null) : self {
        if ($this->isOver()) {
            throw new CannotFinishRoundException('The tournament is over, every round is finished already.');
        }
        if (null !== $category) {
            $round = $this->roundToFinishOf($this->plan->category($category));
        } elseif (count($this->current) > 1) {
            throw new CannotFinishRoundException(
                sprintf('Several rounds are being played, say which category\'s to finish: %s.', $this->currentCategories())
            );
        } else {
            $round = $this->current[0];
        }
        $open = array_values(
            array_filter(
                $this->playableGames(),
                fn (Game $game) : bool => $this->plan->roundOf($game->group) === $round
                    && (!$game->deciding || $this->isLevel($game)),
            )
        );
        if ([] !== $open) {
            $more = count($open) - 5;

            throw new CannotFinishRoundException(
                sprintf(
                    "%s can't be finished, these games are open: %s%s.",
                    ucfirst($this->plan->roundName($round)),
                    implode(', ', array_map(static fn (Game $game) : string => $game->id, array_slice($open, 0, 5))),
                    $more > 0 ? " and {$more} more" : '',
                ),
                openGames: $open,
            );
        }

        $orders = $this->ordersAcross($round);
        $finished = new Selection(
            $this->plan,
            $round,
            $this->table(...),
            fn (array $rows) : array => $this->across($round, $rows, $orders),
            $this->finished,
        )->finish();
        $done = $this->finished;
        $done[$round] = $finished;
        $lineups = $this->plan->progressions->lineups($done);
        // The same games, now with those who moved on. A deciding game of the round that's still open was not needed.
        $games = array_map(
            fn (Game $game) : Game => $lineups[$game->group] === $this->lineups[$game->group]
                ? $game
                : new Game($game->id, $game->group, $this->plan->entrantsAt($lineups[$game->group], $game->spots), $game->spots),
            array_values(
                array_filter(
                    $this->games,
                    fn (Game $game) : bool => !$game->deciding
                        || isset($this->results[$game->id])
                        || $this->plan->roundOf($game->group) !== $round,
                )
            ),
        );

        return new self(
            $this->plan,
            $this->seed,
            $lineups,
            $this->arranged($round, $done, $lineups, $games),
            $this->results,
            $done,
            $this->orders,
            $this->gameNumbers,
        );
    }

    /**
     * The groups that are still open: they're in rounds that haven't started, and how many enter them depends on results.
     *
     * @return list<OpenGroup> in the order of the plan
     */
    public function openGroups() : array {
        return array_values(
            array_filter(
                $this->plan->openGroups(),
                fn (OpenGroup $open) : bool => !$this->plan->hasStarted($this->plan->roundOf($open->group->id), $this->finished),
            )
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
     * @param null|Category|Group|int|string $of only the games of this group or category; an id is that of a group
     *
     * @return list<Game>
     */
    public function games(Group|Category|int|string|null $of = null) : array {
        if (null === $of) {
            return $this->games;
        }
        $groups = [];
        if ($of instanceof Category) {
            foreach ($this->plan->category($of)->rounds as $round) {
                foreach ($round->groups as $group) {
                    $groups[$group->id] = true;
                }
            }
        } else {
            $groups[$this->group($of)->id] = true;
        }

        return array_values(array_filter($this->games, static fn (Game $game) : bool => isset($groups[$game->group])));
    }

    /**
     * Who has fewer games in a group than others there, for example because the number of games didn't work out evenly.
     *
     * @return list<Entrant> in the order of their seeding; those with an open spot are listed once they're known
     */
    public function playingFewer(Group|int|string $group) : array {
        $group = $this->group($group);
        $games = array_fill(0, count($this->lineups[$group->id]), 0);
        foreach ($this->games($group) as $game) {
            if ($game->deciding) {
                continue;
            }
            foreach ($game->spots as $spot) {
                ++$games[$spot];
            }
        }

        $most = max([0, ...$games]);
        $fewer = [];
        foreach ($this->lineups[$group->id] as $spot => $id) {
            if ($games[$spot] < $most && !$id instanceof OpenSpot) {
                $fewer[] = $this->plan->entrant($id);
            }
        }

        return $fewer;
    }

    /**
     * Sets the order of entrants who are level: of a group of a current round in its table, after the deciding games,
     * or of different groups of a current round, among whom a progression rule compares them.
     *
     * The order counts whenever exactly these entrants are level, see OrderByHand. It replaces an earlier order of the
     * same entrants.
     *
     * @param null|Category|Group|int|string $group    null for entrants of different groups, as Tie::$group is for them;
     *                                                 their category instead, if the same ones are level in the current
     *                                                 rounds of several
     * @param array<Entrant|int|string>      $entrants all who are level with each other, best first
     * @param string                         $reason   why, not empty
     *
     * @return self the tournament with the order, this one stays as it is
     */
    #[NoDiscard]
    public function orderByHand(Group|Category|int|string|null $group, array $entrants, string $reason) : self {
        $category = null;
        if (null === $group || $group instanceof Category) {
            if ($this->isOver()) {
                throw new InvalidSettlementException("The tournament is over, its ties can't be settled anymore.");
            }
            $category = null === $group ? null : $this->plan->category($group);
            $group = null;
            $subject = 'Across groups';
        } else {
            $group = $this->group($group);
            $this->refuseSettling($group);
            $subject = sprintf('Group %s', var_export($group->id, true));
        }
        if ('' === trim($reason)) {
            throw new InvalidSettlementException("{$subject}: an order by hand needs a reason.");
        }
        $round = null === $group ? $this->roundAcross($category, $entrants) : $this->plan->roundOf($group->id);
        $ids = null === $group ? $this->membersOfRound($round, $entrants) : $this->membersOf($group, $entrants);
        $chosen = array_map($this->plan->entrant(...), $ids);
        $tie = null === $group ? $this->tieAcrossToSettle($round, $chosen) : $this->tieToSettle($group, $chosen);
        $missing = array_values(
            array_filter($tie, static fn (Entrant $entrant) : bool => !in_array($entrant, $chosen, true))
        );
        if ([] !== $missing) {
            throw new InvalidSettlementException(
                sprintf(
                    '%s: an order by hand needs all who are level, also %s, not only %s.',
                    $subject,
                    self::named($missing),
                    self::named($chosen),
                )
            );
        }

        $order = new OrderByHand($group?->id, $chosen, $reason, $ids, null === $group ? $round : null);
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
                function (OrderByHand $order) : bool {
                    $ties = null === $order->group
                        ? $this->tiesAcross((int) $order->round)
                        : $this->ranked($this->group($order->group))->ties();

                    return !array_any($ties, $order->isFor(...));
                },
            )
        );
    }

    /**
     * Adds a game between entrants of a group of a current round who are level in its table. It can be played at once,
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
            [0, ...array_map(static fn (Game $game) : int => $game->number(), $this->games($group))],
        ));
        $spots = array_map(static fn (int|string $id) : int => (int) array_search($id, $lineup, true), $ids);
        $game = Game::at($this->plan, $group, $lineup, "{$group->id}-{$number}", $spots, deciding: true);
        assert(null !== $game);

        $stage = $this->plan->stage($this->plan->roundOf($group->id));
        $games = $this->games;
        $played = $this->afterLastPlayed($games);
        $after = array_find_key(
            $games,
            fn (Game $other, int $i) : bool => $i >= $played && $this->plan->stage($this->plan->roundOf($other->group)) > $stage,
        );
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
     * @param null|Category|Group|int|string $of only the games of this group or category; an id is that of a group
     *
     * @return list<Game> the games without a result, of all rounds, in the order they should be played
     */
    public function openGames(Group|Category|int|string|null $of = null) : array {
        return array_values(
            array_filter($this->games($of), fn (Game $game) : bool => !isset($this->results[$game->id]))
        );
    }

    /**
     * The games that can be played now: the open ones of the current rounds. All their entrants are known.
     *
     * @param null|Category|Group|int|string $of only the games of this group or category; an id is that of a group
     *
     * @return list<Game> in the order they should be played
     */
    public function playableGames(Group|Category|int|string|null $of = null) : array {
        return array_values(
            array_filter(
                $this->openGames($of),
                fn (Game $game) : bool => in_array($this->plan->roundOf($game->group), $this->current, true),
            )
        );
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category; an id is that of a group
     *
     * @return list<Game> the games with a result, in the order of the games, not in which they were played
     */
    public function playedGames(Group|Category|int|string|null $of = null) : array {
        return array_values(
            array_filter($this->games($of), fn (Game $game) : bool => isset($this->results[$game->id]))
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
     * Records the result of a game of a current round. It replaces an earlier one completely.
     *
     * @param Game|string $game the game or its id
     *
     * @return self the tournament with the result, this one stays as it is
     */
    #[NoDiscard]
    public function record(Game|string $game, Result $result) : self {
        $game = $this->game($game);
        $round = $this->plan->roundOf($game->group);
        if (!$this->plan->hasStarted($round, $this->finished)) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in %s, which hasn't started: %s has to be finished first.",
                    $game->id,
                    $this->plan->roundName($round),
                    $this->plan->roundName($this->plan->blockingRound($round, $this->finished)),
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
     * The table over several groups, calculated when it's asked for: one row for every entrant who is known in one of
     * them, with what they have from the games of all of them that they're in, counted by the points of each game's
     * group. Deciding games don't count. Entrants have played different numbers of games, so the rules compare per game.
     *
     * $tournament->tableOver() is the table over the whole tournament, $tournament->tableOver($plan->rounds[0]) the one
     * over a round, $tournament->tableOver($plan->category('beginners')) the one over a category and
     * $tournament->tableOver(['A', 'B', 'final']) the one over chosen groups.
     *
     * For GotFurther, a category that takes entrants from another one is further than it, unless each takes from the
     * other. Categories that don't depend on each other are compared round by round: the second round of one is as far
     * as the second round of the other. In the table over a category, only its own rounds and those of the categories
     * that take from it count for who got how far.
     *
     * The order in which the groups are named changes nothing: level entrants are in the order of the groups in the
     * plan and of their seeding there. Orders by hand only count within the tables of their groups, which GotFurther
     * takes over.
     *
     * @param null|array<Group|int|string>|Category|Round $over         the groups, all of a round or category, or null for
     *                                                                  the whole tournament
     * @param null|array<RankingRule>                     $rankingRules for this table, applied one after another; by
     *                                                                  default those of the plan, over a category or the
     *                                                                  whole tournament with GotFurther before them
     *                                                                  unless they place it themselves
     *
     * @throws UnknownCategoryException
     * @throws UnknownGroupException
     * @throws InvalidTableException    if no group or no ranking rule is given, or a group twice
     */
    public function tableOver(Round|Category|array|null $over = null, ?array $rankingRules = null) : Table {
        if ([] === $rankingRules) {
            throw new InvalidTableException('A table needs at least one ranking rule, or none to use those of the plan.');
        }
        if (null === $rankingRules && (null === $over || $over instanceof Category)) {
            $rankingRules = $this->plan->rankingRules;
            if (!array_any($rankingRules, static fn (RankingRule $rule) : bool => $rule instanceof GotFurther)) {
                array_unshift($rankingRules, new GotFurther());
            }
        }
        if (null === $over) {
            $groups = $this->plan->groups;
        } else {
            if ($over instanceof Category) {
                $over = array_merge(
                    ...array_map(static fn (Round $round) : array => $round->groups, $this->plan->category($over)->rounds),
                );
            }
            $chosen = [];
            foreach ($over instanceof Round ? $over->groups : $over as $given) {
                $group = $this->group($given);
                if (isset($chosen[$group->id])) {
                    throw new InvalidTableException(
                        sprintf('A table over several groups names group %s twice.', var_export($group->id, true))
                    );
                }
                $chosen[$group->id] = $group;
            }
            if ([] === $chosen) {
                throw new InvalidTableException('A table over several groups needs at least one group.');
            }
            $groups = array_intersect_key($this->plan->groups, $chosen);
        }

        return $this->rankedOver($groups, array_values($rankingRules ?? $this->plan->rankingRules));
    }

    /**
     * How long the tournament takes, one game after another, with the breaks in between. Between the last game of a
     * round and the first of the next, only the break between rounds counts. The order of games changes nothing.
     *
     * Rounds of parallel categories that are played side by side share one list of games and count as one round here:
     * the games of all of them one after another with the break between games, and one break between rounds before
     * what comes after them.
     *
     * Only the games that exist count: an open group adds its time once it has its games.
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
        // A pairing of the application can leave a round without games, which then needs no break either
        $stages = [];
        foreach ($this->games as $game) {
            $stages[$this->plan->stage($this->plan->roundOf($game->group))] = true;
        }
        $rounds = count($stages);

        return $count * $perGame + ($count - $rounds) * $betweenGames + ($rounds - 1) * $betweenRounds;
    }

    /**
     * The tournament with something changed within its current rounds.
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
        $ranker = new Ranker([$group->id => $group], $this->seed, $entrants, $ids, $games, $this->results, $decidingGames);

        return new Table($ranker->rows($group->rankingRules ?? $this->plan->rankingRules, $orders));
    }

    /**
     * @param array<Group>      $groups       by id, in the order of the plan
     * @param list<RankingRule> $rankingRules
     */
    private function rankedOver(array $groups, array $rankingRules) : Table {
        $known = [];
        foreach ($groups as $group) {
            foreach ($this->lineups[$group->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $known[$id] ??= [$id, $group->id];
                }
            }
        }
        $ids = array_column($known, 0);
        $entrants = array_map($this->plan->entrant(...), $ids);
        // Who got how far is a matter of more than the groups the table is over. The furthest group comes last
        $last = [];
        foreach ($this->plan->groupsReachedFrom($groups) as $group) {
            foreach ($this->lineups[$group->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $last[$id] = $group->id;
                }
            }
        }
        $standings = $tables = [];
        if (array_any($rankingRules, static fn (RankingRule $rule) : bool => $rule instanceof GotFurther)) {
            foreach ($ids as $i => $id) {
                $group = $last[$id];
                if (!isset($tables[$group])) {
                    foreach ($this->table($group)->rows as $row) {
                        $tables[$group][spl_object_id($row->entrant)] = $row->rank;
                    }
                }
                $standings[] = [$group, $tables[$group][spl_object_id($entrants[$i])]];
            }
        }
        // Only worked out if a rule asks for it, and only once
        $progress = null;
        $howFar = function () use (&$progress, $ids, $last) : array {
            if (null === $progress) {
                $far = $this->howFar();
                $progress = array_map(static fn (int|string $id) : int => $far[$last[$id]], $ids);
            }

            return $progress;
        };
        $games = array_values(
            array_filter(
                $this->playedGames(),
                static fn (Game $game) : bool => !$game->deciding && isset($groups[$game->group]),
            )
        );
        $ranker = new Ranker(
            $groups,
            $this->seed,
            $entrants,
            $ids,
            $games,
            $this->results,
            groupOf: array_column($known, 1),
            progress: $howFar,
            standings: $standings,
        );

        return new Table($ranker->rows($rankingRules));
    }

    /**
     * @return array<int> how far each group is, by id, the higher the further, see HowFar
     */
    private function howFar() : array {
        $places = [];
        foreach ($this->finished as $round => $done) {
            // The order of a table is the one in which its entrants moved on, however its ties were settled
            $placeOf = [];
            foreach ($this->plan->rounds[$round]->groups as $group) {
                foreach ($this->table($group)->rows as $position => $row) {
                    $placeOf[spl_object_id($row->entrant)] = [$group->id, $position];
                }
            }
            foreach ($this->plan->progressions->rulesAfter($round) as $n => [$group]) {
                foreach ($done->moved[$n] as $id) {
                    $places[$group->id][] = $placeOf[spl_object_id($this->plan->entrant($id))];
                }
            }
        }

        return HowFar::of($this->plan->steps(), $places);
    }

    /**
     * @return list<OrderByHand> those set for entrants of different groups of the round
     */
    private function ordersAcross(int $round) : array {
        return array_values(
            array_filter(
                $this->orders,
                static fn (OrderByHand $order) : bool => null === $order->group && $order->round === $round,
            )
        );
    }

    /**
     * Ranks rows that entrants of different groups of a round have in their tables, by the ranking rules of the plan
     * and then by orders by hand.
     *
     * @param list<TableRow>    $rows   those who stay level keep this order
     * @param list<OrderByHand> $orders those to apply
     *
     * @return list<TableRow>
     */
    private function across(int $round, array $rows, array $orders) : array {
        if ([] === $rows) {
            return [];
        }
        $places = [];
        foreach ($this->plan->rounds[$round]->groups as $group) {
            foreach ($this->lineups[$group->id] as $id) {
                if (!$id instanceof OpenSpot) {
                    $places[spl_object_id($this->plan->entrant($id))] = [$group->id, $id];
                }
            }
        }
        $entrants = $ids = $groupOf = $groups = $unranked = [];
        foreach ($rows as $row) {
            [$group, $ids[]] = $places[spl_object_id($row->entrant)];
            $groupOf[] = $group;
            $groups[$group] = $this->group($group);
            $entrants[] = $row->entrant;
            $unranked[] = $row->ranked(1, null);
        }
        $ranker = new Ranker($groups, $this->seed, $entrants, $ids, groupOf: $groupOf);

        return $ranker->ranked($unranked, $this->plan->rankingRules, $orders);
    }

    /**
     * Who is level across groups when it comes to settling, so without the orders by hand for them.
     *
     * @return list<list<Entrant>> the ties of everything the rules after the round compare across its groups
     */
    private function tiesAcross(int $round) : array {
        $ties = [];
        foreach ($this->plan->progressions->rulesAfter($round) as [, , $rule]) {
            if (!$rule instanceof BestAcross) {
                continue;
            }
            $tables = [];
            foreach ($rule->from as $source) {
                $tables[$source->id] = $this->table($source);
            }
            $rows = $rule->compared(new Tables($tables, fn (array $rows) : array => $this->across($round, $rows, [])));
            array_push($ties, ...new Table($rows)->ties());
        }

        return $ties;
    }

    /**
     * @param non-empty-list<Entrant> $entrants of different groups of the round
     *
     * @return list<Entrant> everyone who is level with them
     */
    private function tieAcrossToSettle(int $round, array $entrants) : array {
        return array_find(
            $this->tiesAcross($round),
            static fn (array $tie) : bool => array_all(
                $entrants,
                static fn (Entrant $entrant) : bool => in_array($entrant, $tie, true),
            ),
        ) ?? throw new InvalidSettlementException(
            sprintf("Across groups: %s aren't level.", self::named($entrants))
        );
    }

    /**
     * The games after a round was finished, with those of the open groups of the rounds that start now.
     *
     * @param int                              $finished the index of the round that was finished
     * @param array<int,FinishedRound>         $done     all finished rounds by now
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot by now
     * @param list<Game>                       $games
     *
     * @return list<Game>
     */
    private function arranged(int $finished, array $done, array $lineups, array $games) : array {
        $stages = $created = [];
        foreach (array_diff($this->plan->currentRounds($done), $this->current) as $round) {
            foreach ($this->plan->rounds[$round]->groups as $group) {
                if ($this->plan->progressions->isOpen($group->id)) {
                    $created[$group->id] = $this->openGamesOf($group, $lineups[$group->id], $finished);
                    $stages[$this->plan->stage($round)] = true;
                }
            }
        }
        ksort($stages);
        foreach (array_keys($stages) as $stage) {
            $games = $this->reordered($stage, $games, $created);
        }
        // Who is known only now can be in two groups that are played side by side
        if ($this->plan->parallelCategories && $this->plan->gameOrder instanceof TakingTurns) {
            $known = [];
            foreach ($lineups as $group => $lineup) {
                if ($lineup !== $this->lineups[$group]) {
                    $known[$this->plan->stage($this->plan->roundOf($group))] = true;
                }
            }
            ksort($known);
            foreach (array_keys($known) as $stage) {
                $games = $this->rested($stage, $games);
            }
        }

        return $games;
    }

    /**
     * @param list<Game> $games
     *
     * @return int where the games start that can still be moved: a played game never does, nor what's before it
     */
    private function afterLastPlayed(array $games) : int {
        for ($i = count($games) - 1; $i >= 0; --$i) {
            if (isset($this->results[$games[$i]->id])) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * @param list<Game> $before the games before those of the stage that are ordered
     *
     * @return null|Game the last of them if it's of the same stage, as only there nobody should play twice in a row
     */
    private function lastOfStage(int $stage, array $before) : ?Game {
        $last = [] === $before ? null : $before[count($before) - 1];

        return null !== $last && $this->plan->stage($this->plan->roundOf($last->group)) === $stage ? $last : null;
    }

    /**
     * Orders what can still be moved of a stage anew, with the games that were just created. Deciding games stay after
     * the others.
     *
     * @param list<Game>        $games
     * @param array<list<Game>> $created the new games, by the id of the group
     *
     * @return list<Game>
     */
    private function reordered(int $stage, array $games, array $created) : array {
        $from = $this->afterLastPlayed($games);
        $before = array_slice($games, 0, $from);
        $rest = $own = $deciding = [];
        $first = $later = null;
        foreach (array_slice($games, $from) as $game) {
            $of = $this->plan->stage($this->plan->roundOf($game->group));
            if ($of === $stage) {
                $first ??= count($rest);
                if ($game->deciding) {
                    $deciding[] = $game;
                } else {
                    $own[$game->group][] = $game;
                }

                continue;
            }
            if ($of > $stage) {
                $later ??= count($rest);
            }
            $rest[] = $game;
        }
        $sides = [];
        foreach ($this->plan->groupsOfStage($stage) as $group) {
            $side = $created[$group->id] ?? $own[$group->id] ?? [];
            // In the order of the pairing again, which the order of games starts from
            usort($side, static fn (Game $a, Game $b) : int => $a->number() <=> $b->number());
            $sides[] = $side;
        }
        $at = $first ?? $later ?? count($rest);
        array_push($before, ...array_slice($rest, 0, $at));

        return [
            ...$before,
            ...self::ordered($this->plan->gameOrder, $sides, $this->lastOfStage($stage, $before)),
            ...$deciding,
            ...array_slice($rest, $at),
        ];
    }

    /**
     * Moves games of a stage that can still be moved only as far as needed, so that nobody has two in a row.
     *
     * @param list<Game> $games
     *
     * @return list<Game>
     */
    private function rested(int $stage, array $games) : array {
        $places = $own = [];
        for ($i = $this->afterLastPlayed($games); $i < count($games); ++$i) {
            if (!$games[$i]->deciding && $this->plan->stage($this->plan->roundOf($games[$i]->group)) === $stage) {
                $places[] = $i;
                $own[] = $games[$i];
            }
        }
        if ([] === $places) {
            return $games;
        }
        $rested = Resting::apply($own, $this->lastOfStage($stage, array_slice($games, 0, $places[0])));
        foreach ($places as $n => $place) {
            $games[$place] = $rested[$n];
        }

        return array_values($games);
    }

    /**
     * @param list<int|OpenSpot|string> $lineup who is in the group
     *
     * @return list<Game> none if the group has fewer entrants than a game needs
     *
     * @throws CannotFinishRoundException if the pairing or the points don't fit so many entrants
     */
    private function openGamesOf(Group $group, array $lineup, int $finished) : array {
        if (count($lineup) < max(2, $group->pairing->fewestEntrants())) {
            return [];
        }

        try {
            return self::gamesOf($this->plan, $group, $lineup, $this->seed);
        } catch (InvalidPlanException $e) {
            throw new CannotFinishRoundException(
                sprintf(
                    "%s can't be finished, %d entrants don't fit. %s Correct the results of this round if they're "
                    . "wrong. If they're right, start a tournament with a plan whose pairing and points fit every number "
                    . 'that can come out, and record the results again.',
                    ucfirst($this->plan->roundName($finished)),
                    count($lineup),
                    $e->getMessage(),
                )
            );
        }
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
        return self::members($this->lineups[$group->id], $entrants, sprintf('Group %s', var_export($group->id, true)));
    }

    /**
     * @param array<Entrant|int|string> $entrants two or more of different groups of the round
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private function membersOfRound(int $round, array $entrants) : array {
        return self::members($this->lineupOfRound($round), $entrants, ucfirst($this->plan->roundName($round)));
    }

    /**
     * @return list<int|OpenSpot|string> who has each spot of the groups of the round
     */
    private function lineupOfRound(int $round) : array {
        $lineup = [];
        foreach ($this->plan->rounds[$round]->groups as $group) {
            array_push($lineup, ...$this->lineups[$group->id]);
        }

        return $lineup;
    }

    /**
     * The current round that an order across groups is for: the one of the category, the only one there is, or the one
     * in which these entrants are level across groups.
     *
     * @param array<Entrant|int|string> $entrants
     */
    private function roundAcross(?Category $category, array $entrants) : int {
        if (null !== $category) {
            return $this->currentOf($category) ?? throw new InvalidSettlementException(
                sprintf("Across groups: category %s has no round that's being played.", var_export($category->id, true))
            );
        }
        if (1 === count($this->current)) {
            return $this->current[0];
        }
        $level = array_values(
            array_filter($this->current, fn (int $round) : bool => $this->isLevelAcross($round, $entrants))
        );
        if (1 === count($level)) {
            return $level[0];
        }
        $names = implode(' and ', array_map(
            static fn (Entrant|int|string $entrant) : string => var_export($entrant instanceof Entrant ? $entrant->id() : $entrant, true),
            $entrants,
        ));

        throw new InvalidSettlementException(
            [] === $level
                ? "Across groups: {$names} aren't level in any round that's being played."
                : sprintf(
                    'Across groups: %s are level in several categories, name one of them in place of the group: %s.',
                    $names,
                    implode(' or ', array_map(
                        fn (int $round) : string => var_export($this->plan->categoryOfRound($round)?->id, true),
                        $level,
                    )),
                )
        );
    }

    /**
     * @param array<Entrant|int|string> $entrants
     */
    private function isLevelAcross(int $round, array $entrants) : bool {
        $lineup = $this->lineupOfRound($round);
        $chosen = [];
        foreach ($entrants as $entrant) {
            $id = self::idAmong($lineup, $entrant);
            if (null === $id) {
                return false;
            }
            $chosen[] = $this->plan->entrant($id);
        }

        return array_any(
            $this->tiesAcross($round),
            static fn (array $tie) : bool => array_all(
                $chosen,
                static fn (Entrant $entrant) : bool => in_array($entrant, $tie, true),
            ),
        );
    }

    /**
     * @param list<int|OpenSpot|string> $lineup
     *
     * @return null|int|string the id in the lineup of the given entrant, null if it isn't there
     */
    private static function idAmong(array $lineup, Entrant|int|string $entrant) : int|string|null {
        // As in the whole library, 7 and "7" are the same id
        $given = (string) ($entrant instanceof Entrant ? $entrant->id() : $entrant);
        foreach ($lineup as $id) {
            if (!$id instanceof OpenSpot && (string) $id === $given) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return null|int the round of the category that's being played
     */
    private function currentOf(Category $category) : ?int {
        return array_find($this->current, fn (int $round) : bool => $this->plan->categoryOfRound($round) === $category);
    }

    /**
     * @return string the categories with a current round, for messages
     */
    private function currentCategories() : string {
        return implode(' or ', array_map(
            fn (int $round) : string => var_export($this->plan->categoryOfRound($round)?->id, true),
            $this->current,
        ));
    }

    private function roundToFinishOf(Category $category) : int {
        $round = $this->currentOf($category);
        if (null !== $round) {
            return $round;
        }
        $name = var_export($category->id, true);
        $next = array_find($this->plan->roundsOf($category), fn (int $round) : bool => !isset($this->finished[$round]));

        throw new CannotFinishRoundException(
            null === $next
                ? "Category {$name} is over, all its rounds are finished already."
                : sprintf(
                    "Category %s has no round to finish: %s hasn't started, %s has to be finished first.",
                    $name,
                    $this->plan->roundName($next),
                    $this->plan->roundName($this->plan->blockingRound($next, $this->finished)),
                )
        );
    }

    /**
     * @param list<int|OpenSpot|string> $lineup   those who can be named
     * @param array<Entrant|int|string> $entrants two or more of them
     * @param string                    $where    what has them, for the messages
     *
     * @return non-empty-list<int|string> their ids as they are in the lineup
     */
    private static function members(array $lineup, array $entrants, string $where) : array {
        $ids = [];
        foreach ($entrants as $entrant) {
            $id = self::idAmong($lineup, $entrant) ?? throw new InvalidSettlementException(
                sprintf(
                    '%s has no entrant %s.',
                    $where,
                    var_export((string) ($entrant instanceof Entrant ? $entrant->id() : $entrant), true),
                )
            );
            if (in_array($id, $ids, true)) {
                throw new InvalidSettlementException(
                    sprintf('%s: the entrant %s is named twice.', $where, var_export($id, true))
                );
            }
            $ids[] = $id;
        }
        if (count($ids) < 2) {
            throw new InvalidSettlementException(
                sprintf('%s: it takes two or more entrants, not %d.', $where, count($ids))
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
        if (in_array($round, $this->current, true)) {
            return;
        }
        $name = var_export($group->id, true);

        throw new InvalidSettlementException(
            isset($this->finished[$round])
                ? sprintf(
                    "Group %s is in %s, which is finished: its ties can't be settled anymore.",
                    $name,
                    $this->plan->roundName($round),
                )
                : sprintf(
                    "Group %s is in %s, which hasn't started: %s has to be finished first.",
                    $name,
                    $this->plan->roundName($round),
                    $this->plan->roundName($this->plan->blockingRound($round, $this->finished)),
                )
        );
    }

    /**
     * @param array<Game>              $games    the saved ones, by id
     * @param array<int,FinishedRound> $finished
     *
     * @return array<int> the highest number a game ever had, by the id of the group
     */
    private static function gameNumbers(SavedState $saved, Plan $plan, array $games, array $finished) : array {
        $numbers = [];
        foreach ($saved->maps('gameNumbers') as $entry) {
            $entry->only('group', 'last');
            $group = $entry->startedGroup('group', $plan, $finished);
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
        if (isset($this->finished[$round])) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in %s, which is finished: its result can't be changed anymore.",
                    $game->id,
                    $this->plan->roundName($round),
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
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group
     *
     * @return list<Game>
     */
    private static function gamesOf(Plan $plan, Group $group, array $lineup, int $seed) : array {
        $count = count($lineup);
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
            $games[] = Game::at($plan, $group, $lineup, $group->id . '-' . (count($games) + 1), $spots) ?? throw new InvalidPlanException(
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
     * @param list<list<Game>> $groups   the games of each group that are played side by side
     * @param null|Game        $previous the game before them
     *
     * @return list<Game> all of them in the order of the plan, by the built-in one with nobody twice in a row if possible
     *
     * @throws InvalidPlanException if the order doesn't give back every game exactly once
     */
    private static function ordered(GameOrder $order, array $groups, ?Game $previous) : array {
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

        // An order of the application is taken as it is
        return $order instanceof TakingTurns ? Resting::apply($ordered, $previous) : $ordered;
    }

    /**
     * The round that the next saved one of the finished rounds belongs to.
     *
     * @param array<int,FinishedRound> $finished those before it
     */
    private static function roundToFinish(SavedState $state, Plan $plan, array $finished) : int {
        if ([] === $plan->categories) {
            return count($finished) < count($plan->rounds)
                ? count($finished)
                : throw $state->invalid(sprintf('the plan has only %d rounds.', count($finished)));
        }
        $id = $state->id('category');
        $category = array_find($plan->categories, static fn (Category $category) : bool => $category->id === $id)
            ?? throw $state->invalid(sprintf('the plan has no category %s.', var_export($id, true)), 'category');
        $rounds = $plan->roundsOf($category);
        $round = array_find($rounds, static fn (int $round) : bool => !isset($finished[$round]))
            ?? throw $state->invalid(
                sprintf('category %s has only %d rounds.', var_export($id, true), count($rounds)),
                'category',
            );
        if (!$plan->hasStarted($round, $finished)) {
            throw $state->invalid(
                sprintf(
                    "%s can't be finished before %s.",
                    $plan->roundName($round),
                    $plan->roundName($plan->blockingRound($round, $finished)),
                ),
                'category',
            );
        }

        return $round;
    }
}
