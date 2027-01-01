<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\Result;

/**
 * Which games take a result, and recording and removing it.
 *
 * @internal
 */
final readonly class Results
{
    public function __construct(private State $state) {}

    public function record(Game|string $game, Result $result) : State {
        $game = $this->state->game($game);
        $round = $this->state->plan->roundOf($game->group);
        if (!$this->state->hasStarted($round)) {
            throw new InvalidResultException(sprintf('Game %s is in %s', Id::shown($game->id), $this->state->notStarted($round)));
        }
        $this->refuseFinished($game);
        if (null !== $game->cancelReason) {
            throw new InvalidResultException(
                sprintf(
                    'Game %s is cancelled, it takes no result. Bring it back with restoreGame() first.',
                    Id::shown($game->id),
                ),
                $game,
            );
        }
        $results = $this->state->results;
        $results[$game->id] = $result->recordedFor(
            $game,
            $this->state->lineups->identified($game),
            $this->state->plan->groups[$game->group]->lowestScoreWins,
        );

        return $this->state->with(results: $results);
    }

    public function remove(Game|string $game) : State {
        $game = $this->state->game($game);
        $this->refuseFinished($game);
        $results = $this->state->results;
        unset($results[$game->id]);

        return $this->state->with(results: $results);
    }

    private function refuseFinished(Game $game) : void {
        $round = $this->state->plan->roundOf($game->group);
        if (isset($this->state->finished[$round])) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in %s, which is finished: its result can't be changed anymore.",
                    Id::shown($game->id),
                    $this->state->plan->roundName($round),
                )
            );
        }
    }
}
