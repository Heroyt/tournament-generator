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

        return $games;
    }

    /**
     * The games after a round was finished, with those of the open groups of the rounds that start now.
     *
     * @param int                              $finished the index of the round that was finished
     * @param array<int,FinishedRound>         $done     all finished rounds by now
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot by now
     * @param list<Game>                       $games    those that are left, with who plays in them by now
     *
     * @return list<Game>
     */
    public function afterRound(int $finished, array $done, array $lineups, array $games) : array {
        $plan = $this->state->plan;
        $stages = $created = [];
        foreach (array_diff($plan->currentRounds($done), $this->state->current) as $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if ($plan->progressions->isOpen($group->id)) {
                    $created[$group->id] = $this->openGamesOf($group, $lineups[$group->id], $finished);
                    $stages[$plan->stage($round)] = true;
                }
            }
        }
        ksort($stages);
        foreach (array_keys($stages) as $stage) {
            $games = $this->reordered($stage, $games, $created);
        }
        // Who is known only now can be in two groups that are played side by side
        if ($plan->parallelCategories && $plan->gameOrder instanceof TakingTurns) {
            $known = [];
            foreach ($lineups as $group => $lineup) {
                if ($lineup !== $this->state->lineups->byGroup[$group]) {
                    $known[$plan->stage($plan->roundOf($group))] = true;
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
     * @return list<Game> the games with one more: after those of its stage, but not before a played one
     */
    public function adding(Game $game) : array {
        $plan = $this->state->plan;
        $stage = $plan->stage($plan->roundOf($game->group));
        $games = $this->state->games;
        $played = $this->afterLastPlayed($games);
        $after = array_find_key(
            $games,
            static fn (Game $other, int $i) : bool => $i >= $played && $plan->stage($plan->roundOf($other->group)) > $stage,
        );
        array_splice($games, $after ?? count($games), 0, [$game]);

        return $games;
    }

    /**
     * @return list<Entrant> who has fewer games in the group than others there, without the deciding ones; in the order
     *                       of their seeding, without open spots
     */
    public function playingFewer(Group $group) : array {
        $lineup = $this->state->lineups->byGroup[$group->id];
        $games = array_fill(0, count($lineup), 0);
        foreach ($this->state->games($group) as $game) {
            if ($game->deciding) {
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
                $fewer[] = $this->state->plan->entrant($id);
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

        $count = count($this->state->games);
        if (0 === $count) {
            return 0;
        }
        // A pairing of the application can leave a round without games, which then needs no break either
        $stages = [];
        foreach ($this->state->games as $game) {
            $stages[$this->state->plan->stage($this->state->plan->roundOf($game->group))] = true;
        }
        $rounds = count($stages);

        return $count * $perGame + ($count - $rounds) * $betweenGames + ($rounds - 1) * $betweenRounds;
    }

    /**
     * @param list<Game> $games
     *
     * @return int where the games start that can still be moved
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
     * @param list<Game> $before the games before those of the stage that are ordered
     *
     * @return null|Game the last of them if it's of the same stage, as only there nobody should play twice in a row
     */
    private function lastOfStage(int $stage, array $before) : ?Game {
        $last = [] === $before ? null : $before[count($before) - 1];

        return null !== $last && $this->state->plan->stage($this->state->plan->roundOf($last->group)) === $stage ? $last : null;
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
        $plan = $this->state->plan;
        $from = $this->afterLastPlayed($games);
        $before = array_slice($games, 0, $from);
        $rest = $own = $deciding = [];
        $first = $later = null;
        foreach (array_slice($games, $from) as $game) {
            $of = $plan->stage($plan->roundOf($game->group));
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
        foreach ($plan->groupsOfStage($stage) as $group) {
            $side = $created[$group->id] ?? $own[$group->id] ?? [];
            // In the order of the pairing again, which the order of games starts from
            usort($side, static fn (Game $a, Game $b) : int => $a->number() <=> $b->number());
            $sides[] = $side;
        }
        $at = $first ?? $later ?? count($rest);
        array_push($before, ...array_slice($rest, 0, $at));

        return [
            ...$before,
            ...self::ordered($plan->gameOrder, $sides, $this->lastOfStage($stage, $before)),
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
        $plan = $this->state->plan;
        $places = $own = [];
        for ($i = $this->afterLastPlayed($games); $i < count($games); ++$i) {
            if (!$games[$i]->deciding && $plan->stage($plan->roundOf($games[$i]->group)) === $stage) {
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
            return self::gamesOf($this->state->plan, $group, $lineup, $this->state->seed);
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
}
