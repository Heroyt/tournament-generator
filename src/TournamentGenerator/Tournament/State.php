<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;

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

    /** @var list<OrderByHand> those among the changes, whether they count or not */
    public array $orders;

    /** @var list<MovedGame> those among the changes, in the order of time */
    public array $moves;

    /**
     * @param list<Game>               $games       in the order they should be played
     * @param array<string,Result>     $results     by the id of the game, only of played games
     * @param array<int,FinishedRound> $finished    by the index of the round, in the order they were finished
     * @param list<Change>             $changes     what was done by hand and still applies, in the order of time
     * @param array<int>               $gameNumbers the highest number a game added by hand ever had, by the id of the
     *                                              group, only of groups that had one
     * @param array<list<int>>         $taken       by the id of the group: numbers that no game of the pairing gets,
     *                                              because games added by hand had them before a round was reopened; only of
     *                                              open groups, see Tournament::reopenRound()
     */
    public function __construct(
        public Plan $plan,
        public int $seed,
        public Lineups $lineups,
        public array $games,
        public array $results = [],
        public array $finished = [],
        public array $changes = [],
        public array $gameNumbers = [],
        public array $taken = [],
    ) {
        $this->current = $plan->currentRounds($finished);
        $this->orders = array_values(
            array_filter($changes, static fn (Change $change) : bool => $change instanceof OrderByHand)
        );
        $this->moves = array_values(
            array_filter($changes, static fn (Change $change) : bool => $change instanceof MovedGame)
        );
    }

    /**
     * The state with something changed within its current rounds.
     *
     * @param null|list<Game>           $games
     * @param null|array<string,Result> $results
     * @param null|list<Change>         $changes
     * @param null|array<int>           $gameNumbers
     */
    public function with(
        ?array $games = null,
        ?array $results = null,
        ?array $changes = null,
        ?array $gameNumbers = null,
    ) : self {
        return new self(
            $this->plan,
            $this->seed,
            $this->lineups,
            $games ?? $this->games,
            $results ?? $this->results,
            $this->finished,
            $changes ?? $this->changes,
            $gameNumbers ?? $this->gameNumbers,
            $this->taken,
        );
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
     * Whether the game still waits for a result: it has none and isn't cancelled.
     */
    public function isOpen(Game $game) : bool {
        return null === $game->cancelReason && !isset($this->results[$game->id]);
    }

    /**
     * @return list<Change> those that stay when these games are gone
     */
    public function changesWithout(Game ...$games) : array {
        return array_values(
            array_filter(
                $this->changes,
                static fn (Change $change) : bool => !array_any(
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
        $id = $game instanceof Game ? $game->id : $game;
        foreach ($this->games as $candidate) {
            if ($candidate->id === $id) {
                return $candidate;
            }
        }

        throw new UnknownGameException(sprintf('The tournament has no game %s.', Id::shown($id)));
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
            )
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
     * @return string the categories with a current round, for messages
     */
    public function currentCategories() : string {
        return $this->categoriesOf($this->current);
    }

    /**
     * @param list<int> $rounds of a plan with categories
     *
     * @return string their categories, for messages
     */
    public function categoriesOf(array $rounds) : string {
        return Id::listed(
            array_map(
                function (int $round) : int|string {
                    $category = $this->plan->categoryOfRound($round);
                    assert(null !== $category);

                    return $category->id;
                },
                $rounds,
            ),
            ' or ',
        );
    }
}
