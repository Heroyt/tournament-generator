<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Absence;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\ResultRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;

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
            throw new InvalidResultException(
                sprintf('Game %s is in %s', Id::shown($game->id), $this->state->notStarted($round)),
                ResultRefusal::RoundNotStarted,
                $game,
            );
        }
        $this->refuseFinished($game);
        if (null !== $game->cancelReason) {
            throw new InvalidResultException(
                sprintf(
                    'Game %s is cancelled, it takes no result. Bring it back with restoreGame() first.',
                    Id::shown($game->id),
                ),
                ResultRefusal::Cancelled,
                $game,
            );
        }

        return $this->recorded($game, $result);
    }

    /**
     * Records the result of a game that isn't cancelled, whether its round is finished or not.
     */
    public function recorded(Game $game, Result $result) : State {
        if (!isset($this->state->results[$game->id]) && !$game->isInPlay()) {
            throw new InvalidResultException(
                sprintf(
                    'Game %s takes no result, %s',
                    Id::shown($game->id),
                    [] === $game->withdrawn
                        ? 'one of its spots stays empty.'
                        : sprintf(
                            '%s has withdrawn: %s. restoreEntrant() undoes that.',
                            Id::listed(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->withdrawn)),
                            Absence::DecidedWithoutPlay === $game->absence
                                ? 'it\'s decided without being played'
                                : 'it isn\'t played',
                        ),
                ),
                [] === $game->withdrawn ? ResultRefusal::NotPlayed : ResultRefusal::Withdrawn,
                $this->state->shown($game),
                array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $game->withdrawn),
            );
        }
        $absent = [];
        foreach ($game->entrants as $seat => $entrant) {
            if (!$entrant instanceof Entrant || in_array($entrant, $game->withdrawn, true)) {
                $absent[] = $seat;
            }
        }
        $this->refuseWithdrawnInResult($game, $result);
        $results = $this->state->results;
        $results[$game->id] = $result->recordedFor(
            $game,
            $this->state->lineups->identified($game, isset($results[$game->id]), $absent),
            $this->state->plan->groups[$game->group]->lowestScoreWins,
        );

        return $this->state->with(results: $results, absent: $this->absent($game, $absent));
    }

    public function remove(Game|string $game) : State {
        $game = $this->state->game($game);
        $this->refuseFinished($game, removing: true);

        return $this->removed($game);
    }

    /**
     * Removes the result of a game, whether its round is finished or not.
     */
    public function removed(Game $game) : State {
        $results = $this->state->results;
        unset($results[$game->id]);
        // A game that stayed with who was replaced only did so for its result
        $changes = array_map(
            static fn (Entry $change) : Entry => $change instanceof ReplacementEntry
                ? $change->withoutKept([$game->id => true])
                : $change,
            $this->state->changes,
        );

        return $this->state->with(results: $results, changes: $changes, absent: $this->absent($game, []));
    }

    /**
     * @param list<int> $seats of those who don't play the game
     *
     * @return array<string,list<int>> who didn't play which game, with this one
     */
    private function absent(Game $game, array $seats) : array {
        $absent = $this->state->absent;
        unset($absent[$game->id]);
        if ([] !== $seats) {
            $absent[$game->id] = $seats;
        }

        return $absent;
    }

    private function refuseWithdrawnInResult(Game $game, Result $result) : void {
        foreach ($game->withdrawn as $entrant) {
            $id = (string) $entrant->id();
            if (array_any($result->results, static fn (SingleResult $single) : bool => (string) $single->id === $id)) {
                throw new InvalidResultException(
                    sprintf(
                        "Game %s: %s has withdrawn and doesn't play in it, leave them out of the result.",
                        Id::shown($game->id),
                        Id::shown($entrant->id()),
                    ),
                    ResultRefusal::Withdrawn,
                    $game,
                    [$entrant->id()],
                );
            }
        }
    }

    private function refuseFinished(Game $game, bool $removing = false) : void {
        $round = $this->state->plan->roundOf($game->group);
        if (isset($this->state->finished[$round])) {
            throw new InvalidResultException(
                sprintf(
                    "Game %s is in %s, which is finished: its result can't be changed anymore. %s",
                    Id::shown($game->id),
                    $this->state->plan->roundName($round),
                    $removing
                        ? "If the game wasn't played after all, correction() with null and the reason shows what that "
                        . 'would change, and correct() applies it.'
                        : 'To correct it, correction() shows what another result would change, and correct() applies it.',
                ),
                ResultRefusal::RoundFinished,
                $game,
            );
        }
    }
}
