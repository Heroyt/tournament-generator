<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Game;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Progression\Selection;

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
    public function finish(Category|int|string|null $category) : State {
        $plan = $this->state->plan;
        $round = $this->roundToFinish($category);
        $this->refuseOpenGames($round);

        $tables = new TableBuilder($this->state);
        $orders = array_values(
            array_filter(
                $this->state->orders,
                static fn (OrderByHand $order) : bool => null === $order->group && $order->round === $round,
            )
        );
        $finished = new Selection(
            $plan,
            $round,
            $this->state->lineups,
            $tables->ofGroups(...),
            static fn (array $rows) : array => $tables->across($round, $rows, $orders),
            $this->state->finished,
        )->finish();
        $done = $this->state->finished;
        $done[$round] = $finished;
        $lineups = $plan->progressions->lineups($done);
        // The same games, now with those who moved on. A deciding game of the round that's still open was not needed.
        $games = array_map(
            fn (Game $game) : Game => $lineups[$game->group] === $this->state->lineups->byGroup[$game->group]
                ? $game
                : new Game($game->id, $game->group, $plan->entrantsAt($lineups[$game->group], $game->spots), $game->spots),
            array_values(
                array_filter(
                    $this->state->games,
                    fn (Game $game) : bool => !$game->deciding
                        || isset($this->state->results[$game->id])
                        || $plan->roundOf($game->group) !== $round,
                )
            ),
        );

        return new State(
            $plan,
            $this->state->seed,
            new Lineups($plan, $lineups),
            new Schedule($this->state)->afterRound($round, $done, $lineups, $games),
            $this->state->results,
            $done,
            $this->state->orders,
            $this->state->gameNumbers,
        );
    }

    /**
     * @return int the current round that's meant
     */
    private function roundToFinish(Category|int|string|null $category) : int {
        if ($this->state->isOver()) {
            throw new CannotFinishRoundException('The tournament is over, every round is finished already.');
        }
        if (null !== $category) {
            return $this->roundOf($this->state->plan->category($category));
        }
        if (count($this->state->current) > 1) {
            throw new CannotFinishRoundException(
                sprintf(
                    'Several rounds are being played, say which category\'s to finish: %s.',
                    $this->state->currentCategories(),
                )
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
        $name = var_export($category->id, true);
        $next = array_find($plan->roundsOf($category), fn (int $round) : bool => !isset($this->state->finished[$round]));

        throw new CannotFinishRoundException(
            null === $next
                ? "Category {$name} is over, all its rounds are finished already."
                : sprintf(
                    "Category %s has no round to finish: %s hasn't started, %s has to be finished first.",
                    $name,
                    $plan->roundName($next),
                    $plan->roundName($plan->blockingRound($next, $this->state->finished)),
                )
        );
    }

    private function refuseOpenGames(int $round) : void {
        $ties = new Ties($this->state);
        $open = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => !isset($this->state->results[$game->id])
                    && $this->state->plan->roundOf($game->group) === $round
                    && (!$game->deciding || $ties->isLevel($game)),
            )
        );
        if ([] === $open) {
            return;
        }
        $more = count($open) - 5;

        throw new CannotFinishRoundException(
            sprintf(
                "%s can't be finished, these games are open: %s%s.",
                ucfirst($this->state->plan->roundName($round)),
                implode(', ', array_map(static fn (Game $game) : string => $game->id, array_slice($open, 0, 5))),
                $more > 0 ? " and {$more} more" : '',
            ),
            openGames: $open,
        );
    }
}
