<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Exception\CancellationRefusal;
use TournamentGenerator\Exception\InvalidCancellationException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;

/**
 * Cancelling games of the current rounds and bringing them back.
 *
 * @internal
 */
final readonly class Cancellations
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::cancelGame().
     */
    public function cancel(Game|string $game, string $reason) : State {
        $game = $this->state->game($game);
        $name = Id::shown($game->id);
        $round = $this->state->plan->roundOf($game->group);
        if (isset($this->state->finished[$round])) {
            throw $this->refusedByFinishedRound(
                $game,
                "can't be cancelled anymore. If it wasn't played after all, correction() with null and the reason "
                . 'takes its result back',
            );
        }
        if (!$this->state->hasStarted($round)) {
            throw new InvalidCancellationException(
                sprintf(
                    'Game %s is in %s Only games of a round that\'s being played can be cancelled.',
                    $name,
                    $this->state->notStarted($round),
                ),
                CancellationRefusal::RoundNotStarted,
                $game,
            );
        }
        if (null !== $game->cancelReason) {
            throw new InvalidCancellationException(
                "Game {$name} is cancelled already, restoreGame() brings it back.",
                CancellationRefusal::AlreadyCancelled,
                $game,
            );
        }
        if (isset($this->state->results[$game->id])) {
            throw new InvalidCancellationException(
                "Game {$name} has a result. To cancel the game, remove the result with removeResult() first.",
                CancellationRefusal::HasResult,
                $game,
            );
        }

        if (!$game->isInPlay()) {
            throw new InvalidCancellationException(
                "Game {$name} can't be cancelled: it isn't played anyway, as an entrant has withdrawn or its spot "
                . 'stays empty.',
                CancellationRefusal::Withdrawn,
                $game,
            );
        }

        return $this->cancelled([$game], $reason, "Game {$name}", $game);
    }

    /**
     * Cancels open games of a round that's being played, all with the same reason.
     *
     * @param list<Game> $games   in the order of the games
     * @param string     $subject what's being done, for the message
     * @param null|Game  $game    the one that was asked for, if it's only one
     */
    public function cancelled(array $games, string $reason, string $subject, ?Game $game = null) : State {
        $problem = Reason::problem($reason, 'a cancellation');
        if (null !== $problem) {
            throw new InvalidCancellationException(
                "{$subject}: {$problem}",
                CancellationRefusal::InvalidReason,
                $game,
            );
        }
        $cancelled = $changes = [];
        foreach ($games as $open) {
            $cancelled[$open->id] = $open->withCancelReason($reason);
            $changes[] = new CancellationEntry($open->id, $reason);
        }

        return $this->state->with(
            games: array_map(static fn (Game $other) : Game => $cancelled[$other->id] ?? $other, $this->state->games),
            changes: [...$this->state->changes, ...$changes],
        );
    }

    /**
     * See Tournament::restoreGame().
     */
    public function restore(Game|string $game) : State {
        $game = $this->state->game($game);
        if (null === $game->cancelReason) {
            throw new InvalidCancellationException(
                sprintf("Game %s isn't cancelled, there's nothing to bring back.", Id::shown($game->id)),
                CancellationRefusal::NotCancelled,
                $game,
            );
        }
        if (isset($this->state->finished[$this->state->plan->roundOf($game->group)])) {
            throw $this->refusedByFinishedRound(
                $game,
                "can't be brought back anymore. If it was played after all, give its result with correction()",
            );
        }

        return $this->state->with(
            games: array_map(
                static fn (Game $other) : Game => $other->id === $game->id ? $other->withCancelReason(null) : $other,
                $this->state->games,
            ),
            changes: array_values(
                array_filter(
                    $this->state->changes,
                    static fn (Entry $change) : bool => !$change instanceof CancellationEntry || $change->game !== $game->id,
                )
            ),
        );
    }

    private function refusedByFinishedRound(Game $game, string $consequence) : InvalidCancellationException {
        return new InvalidCancellationException(
            sprintf(
                'Game %s is in %s, which is finished: it %s.',
                Id::shown($game->id),
                $this->state->plan->roundName($this->state->plan->roundOf($game->group)),
                $consequence,
            ),
            CancellationRefusal::RoundFinished,
            $game,
        );
    }
}
