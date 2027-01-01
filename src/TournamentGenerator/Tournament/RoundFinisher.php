<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\Progression\Selection;
use TournamentGenerator\Tie;

/**
 * Finishing a round: whether it can be finished, who moves on and which games there are after it.
 *
 * @internal
 */
final readonly class RoundFinisher
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::finishRound().
     */
    public function finish(Category|int|string|null $category, ?string $cancelOpenGames) : State {
        $round = $this->roundToFinish($category);
        if (null !== $cancelOpenGames) {
            return $this->stop($round, $cancelOpenGames);
        }
        $this->refuseOpenGames($round);

        return $this->moveOn($round);
    }

    /**
     * Cancels the open games of the round and finishes it. A deciding game that still decides between level entrants
     * is never cancelled by this, that has to be done on purpose.
     */
    private function stop(int $round, string $reason) : State {
        $ties = new Ties($this->state);
        $open = $deciding = $level = [];
        foreach ($this->state->games as $game) {
            if (!$this->state->isOpen($game) || $this->state->plan->roundOf($game->group) !== $round) {
                continue;
            }
            if (!$game->deciding) {
                $open[] = $game;

                continue;
            }
            $tie = $ties->levelIn($game);
            // One that isn't needed anymore is removed with the round
            if (null !== $tie) {
                $deciding[] = $game;
                $level[] = new Tie($game->group, $tie);
            }
        }
        $name = $this->state->plan->roundName($round);
        $stopped = new Cancellations($this->state)->cancelled($open, $reason, "Stopping {$name}");
        if ([] !== $deciding) {
            throw new CannotFinishRoundException(
                sprintf(
                    "%s can't be stopped while deciding game %s is open and %s are still level. Play it, or cancel it "
                    . 'with cancelGame() and settle the tie another way.',
                    ucfirst($name),
                    Id::shown($deciding[0]->id),
                    Id::listed(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $level[0]->entrants)),
                ),
                FinishRefusal::DecidingGameOpen,
                openGames: array_map($this->state->shown(...), $deciding),
                tie: $level[0],
            );
        }

        try {
            return new self($stopped)->moveOn($round, array_column($open, 'id'));
        } catch (CannotFinishRoundException $e) {
            if (null === $e->tie || [] === $open) {
                throw $e;
            }

            throw new CannotFinishRoundException(
                sprintf(
                    '%s No game was cancelled: settle the tie first, with %s, and stop the round again.',
                    $e->getMessage(),
                    null === $e->tie->group ? 'orderByHand()' : 'orderByHand() or addDecidingGame()',
                ),
                FinishRefusal::Tie,
                tie: $e->tie,
                previous: $e,
            );
        }
    }

    /**
     * Finishes a round that has no open games left, apart from deciding games that aren't needed. Their changes stay
     * in the list, so that reopening the round brings them back at their place in time.
     *
     * @param list<string> $cancelled ids of the games that were cancelled to finish it
     */
    private function moveOn(int $round, array $cancelled = []) : State {
        $plan = $this->state->plan;
        $tables = new TableBuilder($this->state);
        $finished = new Selection(
            $plan,
            $round,
            $this->state->lineups,
            $this->state->changes,
            static fn (array $groups, bool $byHand) : array => $tables->ofGroups($groups, $byHand),
            static fn (array $rows, array $orders) : array => $tables->across($round, $rows, $orders),
            new Ties($this->state)->ordersAcross($round),
            $this->state->finished,
        )->finish();
        $done = $this->state->finished;
        $done[$round] = $finished;
        $lineups = new Lineups($plan, $done, $this->state->changes)->byGroup;
        // A deciding game of the round that's still open was not needed. A cancelled one stays, as it was cancelled.
        $removed = $left = [];
        $previous = null;
        foreach ($this->state->games as $game) {
            if ($game->deciding && $this->state->isOpen($game) && $plan->roundOf($game->group) === $round) {
                $removed[] = [$game, $previous];
            } else {
                // The same game, now with those who moved on
                $left[] = $lineups[$game->group] === $this->state->lineups->byGroup[$game->group]
                    ? $game
                    : $game->withEntrants($plan->entrantsAt($lineups[$game->group], $game->spots));
            }
            $previous = $game->id;
        }
        $games = new Schedule($this->state)->afterRound($round, $done, $lineups, $left);
        $done[$round] = $finished->withUndo($cancelled, $removed, self::moved($left, $games));

        return new State(
            $plan,
            $this->state->seed,
            $games,
            $this->state->results,
            $done,
            $this->state->changes,
            $this->state->gameNumbers,
            $this->state->taken,
            $this->state->absent,
            $this->state->removedGroups,
        );
    }

    /**
     * @param list<Game> $before the games in their order
     * @param list<Game> $after  the same ones ordered again, with new ones among them
     *
     * @return list<string> the ids in the order they had, from the first to the last one that's somewhere else now
     */
    private static function moved(array $before, array $after) : array {
        $old = array_column($before, 'id');
        $kept = array_flip($old);
        $new = array_values(
            array_filter(array_column($after, 'id'), static fn (string $id) : bool => isset($kept[$id]))
        );
        $first = 0;
        $end = count($old);
        while ($first < $end && $old[$first] === $new[$first]) {
            ++$first;
        }
        while ($end > $first && $old[$end - 1] === $new[$end - 1]) {
            --$end;
        }

        return array_slice($old, $first, $end - $first);
    }

    /**
     * @return int the current round that's meant
     */
    private function roundToFinish(Category|int|string|null $category) : int {
        if ($this->state->isOver()) {
            throw new CannotFinishRoundException(
                'The tournament is over, every round is finished already.',
                FinishRefusal::TournamentOver,
            );
        }
        if (null !== $category) {
            return $this->roundOf($this->state->plan->category($category));
        }
        if (count($this->state->current) > 1) {
            throw new AmbiguousRoundException(
                sprintf(
                    'Several rounds are being played, say which category\'s to finish: %s.',
                    $this->state->categoriesOf($this->state->current),
                ),
                $this->state->categoryIds($this->state->current),
            );
        }

        return $this->state->current[0];
    }

    private function roundOf(Category $category) : int {
        $round = $this->state->currentOf($category);
        if (null !== $round) {
            return $round;
        }
        $plan = $this->state->plan;
        $name = Id::shown($category->id);
        $next = array_find($plan->roundsOf($category), fn (int $round) : bool => !isset($this->state->finished[$round]));

        throw new CannotFinishRoundException(
            null === $next
                ? "Category {$name} is over, all its rounds are finished already."
                : sprintf(
                    "Category %s has no round to finish: %s hasn't started, %s has to be finished first.",
                    $name,
                    $plan->roundName($next),
                    $plan->roundName($plan->blockingRound($next, $this->state->finished)),
                ),
            null === $next ? FinishRefusal::CategoryOver : FinishRefusal::CategoryWaits,
            category: $category->id,
        );
    }

    private function refuseOpenGames(int $round) : void {
        $ties = new Ties($this->state);
        $open = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => $this->state->isOpen($game)
                    && $this->state->plan->roundOf($game->group) === $round
                    && (!$game->deciding || null !== $ties->levelIn($game)),
            )
        );
        if ([] === $open) {
            return;
        }

        throw new CannotFinishRoundException(
            sprintf(
                "%s can't be finished, these games are open: %s.",
                ucfirst($this->state->plan->roundName($round)),
                Id::ofGames($open),
            ),
            FinishRefusal::OpenGames,
            openGames: array_map($this->state->shown(...), $open),
        );
    }
}
