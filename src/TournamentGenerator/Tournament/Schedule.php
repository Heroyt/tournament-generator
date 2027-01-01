<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\Resting;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Plan;

/**
 * The games of a tournament and the order they should be played in: which there are, where new ones go and what follows
 * from their number. A played game never moves, nor what's before it.
 *
 * @internal
 */
final readonly class Schedule
{
    public function __construct(private State $state) {}

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     *
     * @return list<Game> the games a tournament starts with: those of all groups that aren't open
     */
    public static function start(Plan $plan, int $seed, array $lineups) : array {
        $blocks = [];
        $count = $places = 0;
        // Stage by stage, so that no order of games can mix them
        foreach ($plan->stages() as $rounds) {
            $sides = [];
            foreach ($rounds as $round) {
                foreach ($plan->rounds[$round]->groups as $group) {
                    $sides[] = $games = $plan->progressions->isOpen($group->id)
                        ? []
                        : self::gamesOf($plan, $group, $lineups[$group->id], $seed);
                    // Refused at once, so that many groups of the largest size can't use up all memory
                    foreach ($games as $game) {
                        $places += count($game->spots);
                    }
                    Limits::refuseTotals($count += count($games), $places);
                }
            }
            $blocks[] = [$sides, []];
        }

        return self::arranged($plan, $blocks, null);
    }

    /**
     * The games after a round was finished, with those of the open groups of the rounds that start now. What comes
     * after the last played game is ordered again: first the games of all current rounds together, then those of the
     * rounds after them.
     *
     * @param int                              $finished the index of the round that was finished
     * @param array<int,FinishedRound>         $done     all finished rounds by now
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot by now
     * @param list<Game>                       $games    those that are left, with who plays in them by now
     *
     * @return list<Game>
     *
     * @throws CannotFinishRoundException if the games of the open groups don't fit
     */
    public function afterRound(int $finished, array $done, array $lineups, array $games) : array {
        $plan = $this->state->plan;
        $created = [];
        foreach (array_diff($plan->currentRounds($done), $this->state->current) as $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if ($plan->progressions->isOpen($group->id)) {
                    $created[$group->id] = $this->openGamesOf($group, $lineups[$group->id], $finished);
                }
            }
        }
        // One after the other, what comes later stays as it is while nothing is new
        if (!$plan->parallelCategories && [] === array_filter($created)) {
            return $games;
        }

        try {
            return $this->arrangedAnew($done, $created, $games);
        } catch (InvalidPlanException $e) {
            throw new CannotFinishRoundException(
                sprintf("%s can't be finished. %s", ucfirst($plan->roundName($finished)), $e->getMessage())
            );
        }
    }

    /**
     * The games after a round was reopened, in the order they had before it was finished: those of them that are still
     * behind the last played game. The deciding games that finishing removed come back after the game they were behind.
     *
     * @param null|list<string>             $order   ids in the order they had, null if it isn't known: then they're
     *                                               ordered anew if finishing the round could have moved any
     * @param list<array{Game,null|string}> $removed the removed deciding games, see FinishedRound
     * @param array<int,FinishedRound>      $done    the rounds that are still finished
     * @param list<Game>                    $games   those that are left, with who plays in them by now
     * @param bool                          $dropped whether games of open groups are gone
     *
     * @return list<Game>
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function afterReopening(?array $order, array $removed, array $done, array $games, bool $dropped) : array {
        if (null === $order) {
            array_push($games, ...array_column($removed, 0));
            if ($this->state->plan->parallelCategories || $dropped) {
                return $this->arrangedAnew($done, [], $games);
            }
        } else {
            $games = $this->inOrder($order, $games);
            foreach ($removed as [$game, $after]) {
                $previous = null === $after
                    ? -1
                    : array_find_key($games, static fn (Game $other) : bool => $other->id === $after);
                // The game before it can be a deciding one that was removed by hand since
                array_splice($games, null === $previous ? $this->placeToAdd($done, $games) : $previous + 1, 0, [$game]);
            }
        }
        Limits::refuseTooMany($games);

        return $games;
    }

    /**
     * @param list<string> $order ids of games
     * @param list<Game>   $games
     *
     * @return list<Game> the games, those behind the last played one that the order names swapped among themselves to
     *                    be in it
     */
    private function inOrder(array $order, array $games) : array {
        $rank = array_flip($order);
        $places = $named = [];
        for ($place = $this->afterLastPlayed($games); $place < count($games); ++$place) {
            if (isset($rank[$games[$place]->id])) {
                $places[] = $place;
                $named[$rank[$games[$place]->id]] = $games[$place];
            }
        }
        ksort($named);

        return array_values(array_replace($games, array_combine($places, $named)));
    }

    /**
     * @param array<int,FinishedRound> $done    all finished rounds
     * @param array<list<Game>>        $created the games that are new, by the id of their group
     * @param list<Game>               $games   those there are already
     *
     * @return list<Game> all of them, what comes after the last played game ordered again: first the games of all current
     *                    rounds together, then those of the rounds after them
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    private function arrangedAnew(array $done, array $created, array $games) : array {
        $plan = $this->state->plan;
        $from = $this->afterLastPlayed($games);
        $depths = $plan->depths($done);
        $own = $deciding = $sides = $cancelled = [];
        for ($place = $from; $place < count($games); ++$place) {
            $game = $games[$place];
            if (null !== $game->cancelReason) {
                $cancelled[$place] = $game;
            } elseif ($game->deciding) {
                $deciding[$depths[$plan->roundOf($game->group)]][] = $game;
            } else {
                $own[$game->group][] = $game;
            }
        }
        foreach ($plan->rounds as $number => $round) {
            if (!isset($depths[$number])) {
                continue;
            }
            foreach ($round->groups as $group) {
                $side = $created[$group->id] ?? $own[$group->id] ?? [];
                // In the order of the pairing again, which the order of games starts from
                usort($side, static fn (Game $a, Game $b) : int => $a->number() <=> $b->number());
                $sides[$depths[$number]][] = $side;
            }
        }
        ksort($sides);
        $blocks = [];
        foreach ($sides as $depth => $groups) {
            $blocks[] = [$groups, $deciding[$depth] ?? []];
        }
        $ordered = array_slice($games, 0, $from);
        foreach (self::arranged($plan, $blocks, 0 === $from ? null : $games[$from - 1]) as $game) {
            // Cancelled games keep their place, the others are ordered around them
            while (isset($cancelled[$place = count($ordered)])) {
                $ordered[] = $cancelled[$place];
                unset($cancelled[$place]);
            }
            $ordered[] = $game;
        }
        array_push($ordered, ...array_values($cancelled));
        Limits::refuseTooMany($ordered);

        return $ordered;
    }

    /**
     * @return list<Game> the games with one more: after those of the current rounds, but not before a played one
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function adding(Game $game) : array {
        $games = $this->state->games;
        array_splice($games, $this->placeToAdd($this->state->finished, $games), 0, [$game]);
        Limits::refuseTooMany($games);

        return $games;
    }

    /**
     * @param array<int,FinishedRound> $done  the finished rounds
     * @param list<Game>               $games
     *
     * @return int where another game of a current round goes: after those, but not before a played one
     */
    private function placeToAdd(array $done, array $games) : int {
        $plan = $this->state->plan;
        $played = $this->afterLastPlayed($games);

        return array_find_key(
            $games,
            static fn (Game $other, int $i) : bool => $i >= $played && !$plan->hasStarted($plan->roundOf($other->group), $done),
        ) ?? count($games);
    }

    /**
     * @return array<int,Entrant> who has fewer games in the group than others there, without the deciding and the
     *                            cancelled ones, by their spot, which is the order of their seeding; without open spots
     */
    public function playingFewer(Group $group) : array {
        $lineup = $this->state->lineups->byGroup[$group->id];
        $games = array_fill(0, count($lineup), 0);
        foreach ($this->state->games($group) as $game) {
            if ($game->deciding || null !== $game->cancelReason) {
                continue;
            }
            foreach ($game->spots as $spot) {
                ++$games[$spot];
            }
        }

        $most = max([0, ...$games]);
        $fewer = [];
        foreach ($lineup as $spot => $id) {
            if ($games[$spot] < $most && !$id instanceof OpenSpot) {
                $fewer[$spot] = $this->state->plan->entrant($id);
            }
        }

        return $fewer;
    }

    /**
     * How long the games take, see Tournament::totalMinutes().
     */
    public function totalMinutes(int $perGame, int $betweenGames, int $betweenRounds) : int {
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

        if (max($perGame, $betweenGames, $betweenRounds) > Limits::MINUTES) {
            throw new InvalidPlanException(
                sprintf(
                    'Minutes are at most %d: not %d per game, %d between games, %d between rounds.',
                    Limits::MINUTES,
                    $perGame,
                    $betweenGames,
                    $betweenRounds,
                )
            );
        }

        // A round without games, as a pairing of the application or cancelling can leave it, needs no break either
        $count = 0;
        $stages = [];
        foreach ($this->state->games as $game) {
            if (null === $game->cancelReason) {
                ++$count;
                $stages[$this->state->plan->stage($this->state->plan->roundOf($game->group))] = true;
            }
        }
        if (0 === $count) {
            return 0;
        }
        $rounds = count($stages);

        return $count * $perGame + ($count - $rounds) * $betweenGames + ($rounds - 1) * $betweenRounds;
    }

    /**
     * @param list<Game> $games
     *
     * @return int<0,max> where the games start that can still be moved
     */
    private function afterLastPlayed(array $games) : int {
        for ($i = count($games) - 1; $i >= 0; --$i) {
            if (isset($this->state->results[$games[$i]->id])) {
                return $i + 1;
            }
        }

        return 0;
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
            $taken = $this->state->taken[$group->id] ?? [];

            return self::gamesOf($this->state->plan, $group, $lineup, $this->state->seed, $taken);
        } catch (InvalidPlanException $e) {
            throw new CannotFinishRoundException(
                sprintf(
                    "%s can't be finished, %d entrants don't fit. %s Correct the results of this round if they're "
                    . "wrong. If they're right, start a tournament with a plan whose pairing and points fit every number "
                    . 'that can come out, and record the results again.',
                    ucfirst($this->state->plan->roundName($finished)),
                    count($lineup),
                    $e->getMessage(),
                )
            );
        }
    }

    /**
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group
     * @param list<int>                 $taken  numbers that no game gets
     *
     * @return list<Game>
     */
    private static function gamesOf(Plan $plan, Group $group, array $lineup, int $seed, array $taken = []) : array {
        $count = count($lineup);
        // Every group has chance of its own, so another group in the plan changes nothing here
        $randomizer = new Randomizer(new Xoshiro256StarStar(hash('sha256', "{$seed} {$group->id}", binary: true)));

        try {
            $meetings = $group->pairing->games($count, $randomizer);
            // The pairing can be the application's own
            if (count($meetings) > Limits::GAMES_OF_GROUP) {
                throw new InvalidPlanException(sprintf('A group has at most %d games.', Limits::GAMES_OF_GROUP));
            }
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(sprintf('Group %s: %s', Id::shown($group->id), $e->getMessage()), previous: $e);
        }

        $games = [];
        $number = 0;
        foreach ($meetings as $spots) {
            do {
                ++$number;
            } while (in_array($number, $taken, true));
            // The pairing can be the application's own
            $games[] = Game::at($plan, $group, $lineup, "{$group->id}-{$number}", $spots) ?? throw new InvalidPlanException(
                sprintf(
                    'Group %s: its pairing made a game of the spots [%s], but a game needs two or more different spots from 0 to %d.',
                    Id::shown($group->id),
                    implode(', ', $spots),
                    $count - 1,
                )
            );
        }

        return $games;
    }

    /**
     * @param list<array{list<list<Game>>,list<Game>}> $blocks   those that come after each other: the games of each group
     *                                                           that's played side by side in it, and its deciding games
     * @param null|Game                                $previous the game before them
     *
     * @return list<Game> all of them in the order of the plan, by the built-in one with nobody twice in a row if possible,
     *                    also from one block to the next one
     *
     * @throws InvalidPlanException if the order doesn't give back every game exactly once
     */
    private static function arranged(Plan $plan, array $blocks, ?Game $previous) : array {
        $ordered = array_map(static fn (array $block) : array => self::ordered($plan->gameOrder, $block[0]), $blocks);
        // An order of the application is taken as it is
        if ($plan->gameOrder instanceof TakingTurns) {
            // One after the other, nobody of the game before is in the next round's groups twice, so only in parallel
            $ordered = $plan->parallelCategories
                ? Resting::apply($ordered, $previous)
                : array_map(static fn (array $block) : array => Resting::apply([$block], null)[0], $ordered);
        }
        $games = [];
        foreach ($ordered as $i => $block) {
            array_push($games, ...$block, ...$blocks[$i][1]);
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
                        Id::shown($game->id),
                    )
                );
            }
            unset($left[$game->id]);
            $ordered[] = $game;
        }
        foreach ($left as $game) {
            throw new InvalidPlanException(sprintf('The order of games lost game %s.', Id::shown($game->id)));
        }

        return $ordered;
    }
}
