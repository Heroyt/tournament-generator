<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Exception\GameChangeRefusal;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;

/**
 * Moving games that haven't been played by hand.
 *
 * @internal
 */
final readonly class Moves
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::moveGame().
     */
    public function move(Game|string $game, Game|string|null $before) : State {
        $game = $this->state->game($game);
        $this->refuseUnmovable($game);
        $before = null === $before ? null : $this->target($game, $before);

        $games = array_values(array_filter($this->state->games, static fn (Game $other) : bool => $other !== $game));
        [$first, $last] = new Schedule($this->state)->window($game, $this->state->finished, $games);
        if (null === $before) {
            $place = $last;
        } else {
            $place = (int) array_find_key($games, static fn (Game $other) : bool => $other === $before);
            if ($place < $first) {
                throw $this->waitsFor($game, $before, $games[$first - 1]);
            }
            if ($place > $last) {
                throw $this->waitedFor($game, $before, $games[$last]);
            }
        }
        array_splice($games, $place, 0, [$game]);

        return $this->state->with(
            games: $games,
            changes: [
                ...$this->state->changes,
                new MovedGameEntry($game->id, $before?->id, array_keys($this->state->finished)),
            ],
        );
    }

    /**
     * @return list<Game> see Tournament::movedGamesNotCounting()
     */
    public function notCounting() : array {
        $latest = [];
        foreach ($this->state->moves as $move) {
            $latest[$move->game] = $move;
        }
        $there = array_column($this->state->games, null, 'id');
        $schedule = new Schedule($this->state);

        return array_values(
            array_filter(
                $this->state->shownGames(),
                function (Game $game) use ($latest, $there, $schedule) : bool {
                    $before = ($latest[$game->id] ?? null)?->before;

                    return null !== $before
                        && $this->state->isOpen($game)
                        && (!isset($there[$before]) || $schedule->isOver($there[$before], $this->state->finished));
                },
            )
        );
    }

    private function refuseUnmovable(Game $game) : void {
        $name = Id::shown($game->id);
        $round = $this->state->plan->roundOf($game->group);
        [$why, $message] = match (true) {
            isset($this->state->finished[$round]) => [
                GameChangeRefusal::RoundFinished,
                "Game {$name} is in {$this->state->plan->roundName($round)}, which is finished: it can't be moved anymore.",
            ],
            isset($this->state->results[$game->id]) => [
                GameChangeRefusal::HasResult,
                "Game {$name} has a result, only games that haven't been played can be moved.",
            ],
            null !== $game->cancelReason => [
                GameChangeRefusal::Cancelled,
                "Game {$name} is cancelled, bring it back with restoreGame() to move it.",
            ],
            !$game->isInPlay() => [
                GameChangeRefusal::Withdrawn,
                "Game {$name} isn't played, as an entrant has withdrawn or its spot stays empty: it can't be moved.",
            ],
            default => [null, ''],
        };
        if (null !== $why) {
            throw new InvalidGameChangeException($message, $why, $game);
        }
    }

    private function target(Game $game, Game|string $before) : Game {
        $before = $this->state->game($before);
        if ($before === $game) {
            throw new InvalidGameChangeException(
                sprintf("Game %s can't be moved before itself, name another game or none.", Id::shown($game->id)),
                GameChangeRefusal::BeforeItself,
                $game,
                otherGame: $before,
            );
        }
        if (new Schedule($this->state)->isOver($before, $this->state->finished)) {
            throw new InvalidGameChangeException(
                sprintf(
                    "Game %s can't be moved before game %s, which is over. Name a game that isn't, or none to move it "
                    . 'to the end.',
                    Id::shown($game->id),
                    Id::shown($before->id),
                ),
                GameChangeRefusal::TargetOver,
                $game,
                otherGame: $before,
            );
        }

        return $before;
    }

    private function waitsFor(Game $game, Game $before, Game $awaited) : InvalidGameChangeException {
        $plan = $this->state->plan;

        return new InvalidGameChangeException(
            sprintf(
                "Game %s can't be moved before game %s: it's in %s, which is played after %s. Move it before a game "
                . 'that comes after game %s, or to the end.',
                Id::shown($game->id),
                Id::shown($before->id),
                $plan->roundName($plan->roundOf($game->group)),
                $plan->roundName($plan->roundOf($awaited->group)),
                Id::shown($awaited->id),
            ),
            GameChangeRefusal::WaitsForRound,
            $game,
            otherGame: $awaited,
        );
    }

    private function waitedFor(Game $game, Game $before, Game $waiting) : InvalidGameChangeException {
        $plan = $this->state->plan;

        return new InvalidGameChangeException(
            sprintf(
                "Game %s can't be moved before game %s: %s is played after %s, so the game has to come before game %s. "
                . 'Name an earlier game, or none to move it as far to the end as it can go.',
                Id::shown($game->id),
                Id::shown($before->id),
                $plan->roundName($plan->roundOf($waiting->group)),
                $plan->roundName($plan->roundOf($game->group)),
                Id::shown($waiting->id),
            ),
            GameChangeRefusal::RoundWaitsForIt,
            $game,
            otherGame: $waiting,
        );
    }
}
