<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Absence;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;

/**
 * What a tournament is made of at one moment: what was decided and what happened, with the lookups that several of its
 * parts need. The parts read it and, to change something, make another one.
 *
 * @internal
 */
final readonly class State
{
    /** @var list<int> the indices of the rounds that are being played, in the order of the categories */
    public array $current;

    /**
     * @var list<OrderByHand> those among the changes as they apply by now, whether they count or not: naming who has
     *                        taken over results, without those who have left
     */
    public array $orders;

    /** @var list<MovedGameEntry> those among the changes, in the order of time */
    public array $moves;

    /** Who has which spot */
    public Lineups $lineups;

    /** @var list<Game> in the order they should be played, deleted ones among them */
    public array $games;

    /** @var array<string,Result> what was recorded, by the id of the game: for those who played it, in their order */
    public array $results;

    /** @var array<string,Result> the results that count in tables, by the id of the game, see completed() */
    public array $counted;

    /** @var array<array<int,list<int|string>>> by group and spot: who played from it and doesn't hold it anymore */
    private array $former;

    /**
     * @param list<Game>              $games         in the order they should be played
     * @param array<string,Result>    $results       by the id of the game, only of played games
     * @param array<int,Finishing>    $finished      by the index of the round, in the order they were finished
     * @param list<Entry>             $changes       what was done by hand and still applies, in the order of time
     * @param array<int>              $gameNumbers   the highest number a game added by hand ever had, by the id of the
     *                                               group, only of groups that had one
     * @param array<list<int>>        $taken         by the id of the group: numbers that no game of the pairing gets,
     *                                               because games added by hand had them before a round was reopened; only of
     *                                               open groups, see Tournament::reopenRound()
     * @param array<string,list<int>> $absent        by the id of a played game: the places in it of those who didn't play it
     * @param array<int|string>       $removedGroups the ids of groups that the plan doesn't have anymore and that had
     *                                               games, whose numbers aren't used again, by id
     */
    public function __construct(
        public Plan $plan,
        public int $seed,
        array $games,
        array $results = [],
        public array $finished = [],
        public array $changes = [],
        public array $gameNumbers = [],
        public array $taken = [],
        public array $absent = [],
        public array $removedGroups = [],
    ) {
        $this->current = $plan->currentRounds($finished);
        $this->lineups = new Lineups($plan, $finished, $changes);
        $this->moves = array_values(
            array_filter($changes, static fn (Entry $change) : bool => $change instanceof MovedGameEntry)
        );
        $this->orders = $this->standingOrders();
        [$this->games, $this->results, $this->counted, $this->former] = $this->derived($games, $results);
    }

    /**
     * The state with something changed.
     *
     * @param null|list<Game>              $games
     * @param null|array<string,Result>    $results
     * @param null|list<Entry>             $changes
     * @param null|array<int>              $gameNumbers
     * @param null|array<string,list<int>> $absent
     * @param null|array<int,Finishing>    $finished
     * @param null|array<list<int>>        $taken
     * @param null|array<int|string>       $removedGroups
     */
    public function with(
        ?array $games = null,
        ?array $results = null,
        ?array $changes = null,
        ?array $gameNumbers = null,
        ?array $absent = null,
        ?Plan $plan = null,
        ?array $finished = null,
        ?array $taken = null,
        ?array $removedGroups = null,
    ) : self {
        return new self(
            $plan ?? $this->plan,
            $this->seed,
            $games ?? $this->games,
            $results ?? $this->results,
            $finished ?? $this->finished,
            $changes ?? $this->changes,
            $gameNumbers ?? $this->gameNumbers,
            $taken ?? $this->taken,
            $absent ?? $this->absent,
            $removedGroups ?? $this->removedGroups,
        );
    }

    /**
     * @return array<int,true> those in the tables of the round who don't move on after it, by the object of the entrant:
     *                         who withdrew while it wasn't finished, and who was replaced in it. Somebody replaced can
     *                         come back for another one later, they still don't move on from where they were replaced
     */
    public function leftDuring(int $round) : array {
        $gone = [];
        if ($this->lineups->departures->isEmpty()) {
            return $gone;
        }
        foreach ($this->plan->rounds[$round]->groups as $group) {
            foreach ($this->lineups->known($group->id) as $id) {
                if ($this->lineups->departures->hasWithdrawnDuring($id, $round)) {
                    $gone[spl_object_id($this->plan->entrant($id))] = true;
                }
            }
            foreach ($this->formerMembers($group->id) as [$id]) {
                $gone[spl_object_id($this->plan->entrant($id))] = true;
            }
        }

        return $gone;
    }

    /**
     * @return array<int,true> those who can't get a spot from the finished round anymore, as they have left since, see
     *                         Departures::hasLeftSince(), by the object of the entrant
     */
    public function leftSince(int $round) : array {
        $left = [];
        if ($this->lineups->departures->isEmpty()) {
            return $left;
        }
        $rules = $this->plan->progressions->rulesAfter($round);
        $targets = array_map(fn (array $rule) : int => $this->plan->roundOf($rule[0]->id), $rules);
        foreach ($rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                foreach ($this->lineups->known($source->id) as $id) {
                    if ($this->lineups->departures->hasLeftSince($id, $round, $targets)) {
                        $left[spl_object_id($this->plan->entrant($id))] = true;
                    }
                }
            }
        }

        return $left;
    }

    /**
     * @param int $place its place among the changes, see Departures; as given out by this, it names who is there now
     *
     * @return null|OrderByHand the order as it applies by now: naming who has taken over the results of those it was set
     *                          for, without whom that doesn't leave in the group, null if fewer than two are left of it
     */
    public function standingOrder(OrderByHand $order, int $place = PHP_INT_MAX) : ?OrderByHand {
        $departures = $this->lineups->departures;
        if ($departures->isEmpty()) {
            return $order;
        }
        $round = $order->round ?? $this->plan->roundOf((string) $order->group);
        $there = [];
        foreach ($this->plan->rounds[$round]->groups as $group) {
            if (null === $order->group || $group->id === $order->group) {
                array_push($there, ...$this->lineups->known($group->id));
            }
        }
        $ids = [];
        foreach ($order->ids() as $id) {
            $id = $departures->takenOver($id, $round, $place);
            if (in_array($id, $there, true) && !$departures->hasWithdrawnDuring($id, $round)) {
                $ids[] = $id;
            }
        }

        return match (true) {
            count($ids) < 2          => null,
            $ids === $order->ids()   => $order,
            default                  => $order->as($this->plan, $ids),
        };
    }

    /**
     * @param int $place of the order among the changes
     *
     * @return bool whether the order named the entrant when it was set, or names them by now
     */
    public function names(OrderByHand $order, int $place, int|string $entrant) : bool {
        $round = $order->round ?? $this->plan->roundOf((string) $order->group);

        return $order->names($entrant) || array_any(
            $order->ids(),
            fn (int|string $id) : bool => $this->lineups->departures->takenOver($id, $round, $place) === $entrant,
        );
    }

    /**
     * @param list<Entry> $changes
     * @param int         ...$rounds indices of rounds
     *
     * @return list<Entry> the changes as they are if these rounds had never been finished
     */
    public static function withoutRounds(array $changes, int ...$rounds) : array {
        return array_map(
            static function (Entry $change) use ($rounds) : Entry {
                $before = $change->finishedBefore();

                return null === $before
                    ? $change
                    : $change->withFinishedBefore(array_values(array_diff($before, $rounds)));
            },
            $changes,
        );
    }

    /**
     * @return list<OrderByHand>
     */
    private function standingOrders() : array {
        $orders = [];
        foreach ($this->changes as $place => $change) {
            $order = $change instanceof OrderByHandEntry ? $this->standingOrder($change->order, $place) : null;
            if (null === $order) {
                continue;
            }
            // Where those who left made two alike, the later one counts
            $orders = array_filter($orders, static fn (OrderByHand $other) : bool => !$order->isOfSameEntrants($other));
            $orders[] = $order;
        }

        return array_values($orders);
    }

    /**
     * What the withdrawals and replacements make of the games and results, see the properties $games, $results,
     * $counted and $former.
     *
     * @param list<Game>           $games
     * @param array<string,Result> $results
     *
     * @return array{list<Game>,array<string,Result>,array<string,Result>,array<array<int,list<int|string>>>}
     */
    private function derived(array $games, array $results) : array {
        $departures = $this->lineups->departures;
        if ($departures->isEmpty()) {
            // Also after the last withdrawal was taken back
            foreach ($games as $i => $game) {
                if (null !== $game->absence || $game->isDeleted()) {
                    $games[$i] = $game->withAbsence(null, []);
                }
            }

            return [$games, $results, $results, []];
        }
        $counted = $former = [];
        foreach ($games as $i => $game) {
            $round = $this->plan->roundOf($game->group);
            $result = $results[$game->id] ?? null;
            $players = $this->lineups->players($game, null !== $result);
            $entrants = [];
            foreach ($players as $seat => $id) {
                $entrants[] = $id instanceof OpenSpot ? $id : $this->plan->entrant($id);
                $spot = $game->spots[$seat];
                if (!$id instanceof OpenSpot && $this->lineups->byGroup[$game->group][$spot] !== $id) {
                    $former[$game->group][$spot][] = $id;
                }
            }
            if ($entrants !== $game->entrants) {
                $game = $game->withEntrants($entrants);
            }

            $started = $this->hasStarted($round);
            $seats = [];
            $absence = null;
            $deleted = $departures->isDeleted($players, $round);
            if ($deleted) {
                // Nothing else matters about a game that's gone
            } elseif (null !== $result) {
                $seats = $this->absent[$game->id] ?? [];
                // Empty spots alone leave an ordinary game
                $absence = array_any($seats, static fn (int $seat) : bool => $entrants[$seat] instanceof Entrant)
                    ? Absence::OthersPlay
                    : null;
            } elseif (null === $game->cancelReason) {
                [$absence, $seats] = $departures->absence($players, $round, $started);
            }
            $withdrawn = [];
            foreach ($seats as $seat) {
                if ($entrants[$seat] instanceof Entrant) {
                    $withdrawn[] = $entrants[$seat];
                }
            }
            if ($absence !== $game->absence || $withdrawn !== $game->withdrawn || $deleted !== $game->isDeleted()) {
                $game = $game->withAbsence($absence, $withdrawn, $deleted);
            }
            $games[$i] = $game;

            if (null !== $result) {
                $results[$game->id] = $result = $this->ofPlayers($result, $players, $seats);
            }
            $complete = match (true) {
                $deleted                                             => null,
                null !== $result                                     => [] === $seats ? $result : self::completed($result, $entrants, $players, $seats),
                Absence::DecidedWithoutPlay === $absence && $started => self::completed(null, $entrants, $players, $seats),
                default                                              => null,
            };
            if (null !== $complete) {
                $counted[$game->id] = $complete;
            }
        }

        return [$games, $results, $counted, $former];
    }

    /**
     * @param list<int|OpenSpot|string> $players who plays in the game
     * @param list<int>                 $absent  the places of those who didn't play it
     *
     * @return Result the recorded result, naming who has taken it over
     */
    private function ofPlayers(Result $result, array $players, array $absent) : Result {
        $present = array_values(array_diff_key($players, array_flip($absent)));
        $changed = false;
        $singles = $result->results;
        foreach ($singles as $i => $single) {
            $id = $present[$i] ?? null;
            if (null !== $id && !$id instanceof OpenSpot && $single->id !== $id) {
                $singles[$i] = new SingleResult(new IdentifiedEntrant($id, $this->plan->entrant($id)), $single->score, $single->position);
                $changed = true;
            }
        }

        return $changed ? new Result(...$singles) : $result;
    }

    /**
     * The result with everybody in the game: those who left are last, without a score. In a game that's decided without
     * being played, whoever's left is first.
     *
     * @param null|Result               $result   what those who played have, null if nobody did
     * @param list<Entrant|OpenSpot>    $entrants of the game
     * @param list<int|OpenSpot|string> $players  their ids
     * @param list<int>                 $absent   the places of those who left
     */
    private static function completed(?Result $result, array $entrants, array $players, array $absent) : Result {
        $last = 1 + (null === $result ? 1 : count($result->results));
        $singles = [];
        $next = 0;
        foreach ($entrants as $seat => $entrant) {
            $left = in_array($seat, $absent, true);
            // Nothing for an empty spot
            if (!$entrant instanceof Entrant) {
                continue;
            }
            if (!$left && null !== $result) {
                $singles[] = $result->results[$next++];

                continue;
            }
            $id = $players[$seat];
            assert(!$id instanceof OpenSpot);
            $singles[] = new SingleResult(new IdentifiedEntrant($id, $entrant), null, $left ? $last : 1);
        }

        return new Result(...$singles);
    }

    /**
     * @return list<array{int|string,int|string}> those who played from a spot of the group and don't hold one there
     *                                            anymore, each with who holds the spot now
     */
    public function formerMembers(int|string $group) : array {
        $known = $this->lineups->known($group);
        $former = [];
        foreach ($this->former[$group] ?? [] as $spot => $ids) {
            $holder = $this->lineups->byGroup[$group][$spot];
            assert(!$holder instanceof OpenSpot);
            foreach ($ids as $id) {
                if (!in_array($id, $known, true)) {
                    $former[] = [$id, $holder];
                }
            }
        }

        return $former;
    }

    /**
     * @return list<int|string> the ids of those in the table of the group, in the order of their spots: those who hold
     *                          one, and after each who played from it before being replaced
     */
    public function members(int|string $group) : array {
        if ([] === ($this->former[$group] ?? [])) {
            return $this->lineups->known($group);
        }
        $members = [];
        foreach ($this->lineups->byGroup[$group] as $spot => $id) {
            foreach ([$id, ...($this->former[$group][$spot] ?? [])] as $one) {
                if (!$one instanceof OpenSpot && !in_array($one, $members, true)) {
                    $members[] = $one;
                }
            }
        }

        return $members;
    }

    /**
     * The number of the next game added by hand to the group: above every game there is and every one added by hand
     * there was, so that no id is used again. After a reopened round, games of the pairing can have larger numbers than
     * those, which they skipped.
     */
    public function nextNumber(Group $group) : int {
        return 1 + max(
            0,
            $this->gameNumbers[$group->id] ?? 0,
            ...array_map(static fn (Game $game) : int => $game->number(), $this->games($group)),
        );
    }

    /**
     * Whether the game still waits for a result: it has none, isn't cancelled and somebody has to play it.
     */
    public function isOpen(Game $game) : bool {
        return $game->isInPlay() && !isset($this->results[$game->id]);
    }

    /**
     * @return list<Entry> those that stay when these games are gone
     */
    public function changesWithout(Game ...$games) : array {
        return array_values(
            array_filter(
                $this->changes,
                static fn (Entry $change) : bool => !array_any(
                    $games,
                    static fn (Game $game) : bool => $change->isOfGame($game->id),
                ),
            )
        );
    }

    /**
     * The game of the tournament with the id of the given one.
     */
    public function game(Game|string $game) : Game {
        $found = $this->anyGame($game);
        if ($found->isDeleted()) {
            throw new UnknownGameException(
                sprintf(
                    'The tournament has no game %s anymore: it was deleted with the withdrawal of one of its entrants, '
                    . 'restoreEntrant() brings it back.',
                    Id::shown($found->id),
                ),
                $found->id,
            );
        }

        return $found;
    }

    /**
     * Like game(), also a deleted one.
     */
    public function anyGame(Game|string $game) : Game {
        $id = $game instanceof Game ? $game->id : $game;

        return array_find($this->games, static fn (Game $candidate) : bool => $candidate->id === $id)
            ?? throw new UnknownGameException(sprintf('The tournament has no game %s.', Id::shown($id)), $id);
    }

    /**
     * Like anyGame(), also a deciding game that finishing a round removed.
     */
    public function anyGameOrRemoved(string $id) : Game {
        foreach ($this->finished as $done) {
            foreach ($done->removed as [$game]) {
                if ($game->id === $id) {
                    return $game;
                }
            }
        }

        return $this->anyGame($id);
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game> the games the tournament gives out: without the deleted ones
     */
    public function shownGames(Group|Category|int|string|null $of = null) : array {
        $games = [];
        foreach ($this->games($of) as $game) {
            if (!$game->isDeleted()) {
                $games[] = $this->shown($game);
            }
        }

        return $games;
    }

    /**
     * @return Game the game as the tournament gives it out: without the places that stay empty, if it's played by the
     *              others. Before its round starts, an open spot is one that's still to be filled.
     */
    public function shown(Game $game) : Game {
        return $this->hasStarted($this->plan->roundOf($game->group)) ? $game->withoutEmptySpots() : $game;
    }

    /**
     * The group of the plan with the id of the given one. As in the whole library, 7 and "7" are the same id.
     */
    public function group(Group|int|string $group) : Group {
        $id = $group instanceof Group ? $group->id : $group;

        return $this->plan->groups[$id] ?? throw new UnknownGroupException(
            sprintf(
                $this->plan->hasCategory($id) ? '%s is a category, not a group.' : 'The tournament has no group %s.',
                Id::shown($id),
            ),
            $id,
        );
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game>
     */
    public function games(Group|Category|int|string|null $of = null) : array {
        if (null === $of) {
            return $this->games;
        }
        $groups = [];
        if ($of instanceof Category || (!$of instanceof Group && $this->plan->hasCategory($of))) {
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
     * Whether the round is being played or finished.
     */
    public function hasStarted(int $round) : bool {
        return isset($this->finished[$round]) || in_array($round, $this->current, true);
    }

    /**
     * @return null|array{bool,string} null while the round of the group is being played; otherwise whether it's
     *                                 finished, and the start of a message that refuses something because of that
     */
    public function notPlayed(Group $group) : ?array {
        $round = $this->plan->roundOf($group->id);
        if (in_array($round, $this->current, true)) {
            return null;
        }
        $finished = isset($this->finished[$round]);

        return [
            $finished,
            sprintf(
                'Group %s is in %s',
                Id::shown($group->id),
                $finished ? "{$this->plan->roundName($round)}, which is finished" : $this->notStarted($round),
            ),
        ];
    }

    /**
     * @return string the end of a message about something in a round that hasn't started
     */
    public function notStarted(int $round) : string {
        return sprintf(
            "%s, which hasn't started: %s has to be finished first.",
            $this->plan->roundName($round),
            $this->plan->roundName($this->plan->blockingRound($round, $this->finished)),
        );
    }

    /**
     * @return null|int the round of the category that's being played
     */
    public function currentOf(Category $category) : ?int {
        return array_find($this->current, fn (int $round) : bool => $this->plan->categoryOfRound($round) === $category);
    }

    /**
     * @param list<int> $rounds of a plan with categories
     *
     * @return list<int|string> the ids of their categories
     */
    public function categoryIds(array $rounds) : array {
        return array_map(
            function (int $round) : int|string {
                $category = $this->plan->categoryOfRound($round);
                assert(null !== $category);

                return $category->id;
            },
            $rounds,
        );
    }

    /**
     * @param list<int> $rounds of a plan with categories
     *
     * @return string their categories, for messages
     */
    public function categoriesOf(array $rounds) : string {
        return Id::listed($this->categoryIds($rounds), ' or ');
    }
}
