<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidResultException;

/**
 * How a game ended: a position for every entrant, with or without their scores.
 *
 * A result that's given to a tournament needs a score of every entrant or of none, and the same for positions.
 * One that the tournament gives back has a position for everyone, in the order of the entrants of the game.
 */
final readonly class Result
{
    /** @var list<SingleResult> */
    public array $results;

    public function __construct(SingleResult ...$results) {
        $this->results = array_values($results);
    }

    /**
     * A result that a tournament gives back has a position for everyone who played in the game.
     */
    public function position(Entrant|int|string $entrant) : int {
        return $this->of($entrant)->position ?? throw new InvalidResultException(
            sprintf('The result has no position for %s.', var_export($entrant instanceof Entrant ? $entrant->id() : $entrant, true))
        );
    }

    /**
     * @return null|int null if the result has no score for the entrant
     */
    public function score(Entrant|int|string $entrant) : ?int {
        return $this->of($entrant)?->score;
    }

    /**
     * A recorded result of the game as plain data, positions and scores in the order of its entrants.
     *
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState(Game $game) : array {
        return [
            'game'      => $game->id,
            'positions' => array_column($this->results, 'position'),
            // Either all have a score or nobody has one
            'scores'    => null === $this->results[0]->score ? null : array_column($this->results, 'score'),
        ];
    }

    /**
     * The result of the game as it was saved, checked like one that's recorded.
     *
     * @internal
     *
     * @param list<int|string> $ids of the entrants of the game
     */
    public static function fromState(SavedState $state, Game $game, array $ids, bool $lowestScoreWins) : self {
        $state->only('game', 'positions', 'scores');
        $positions = self::ofEveryone($state, 'positions', $game);
        $scores = $state->isNull('scores') ? null : self::ofEveryone($state, 'scores', $game);

        $results = [];
        foreach ($game->entrants as $i => $entrant) {
            $results[] = new SingleResult(
                new IdentifiedEntrant($ids[$i], $entrant),
                $scores[$i] ?? null,
                $positions[$i],
            );
        }

        try {
            return new self(...$results)->recordedFor($game, $ids, $lowestScoreWins);
        } catch (InvalidResultException $e) {
            throw $state->invalid($e->getMessage(), previous: $e);
        }
    }

    /**
     * The result as it's recorded for a game: checked, with the positions worked out, in the order of the entrants of
     * the game and with their objects.
     *
     * @internal
     *
     * @param list<int|string> $ids of the entrants of the game
     */
    public function recordedFor(Game $game, array $ids, bool $lowestScoreWins) : self {
        $given = $this->bySeat($game, $ids);
        $hasScores = array_any($given, static fn (SingleResult $single) : bool => null !== $single->score);
        $hasPositions = array_any($given, static fn (SingleResult $single) : bool => null !== $single->position);

        $scores = $positions = [];
        foreach ($ids as $seat => $id) {
            $single = $given[$seat] ?? null;
            if ($hasScores) {
                $scores[$seat] = $single->score ?? throw self::lacks($game, 'score', $id);
            }
            // A result without any score has to have positions
            if ($hasPositions || !$hasScores) {
                $positions[$seat] = $single->position ?? throw self::lacks($game, 'position', $id);
            }
        }

        if ($hasPositions) {
            self::checkPositions($game, $positions);
        } else {
            $positions = self::positionsFrom($scores, $lowestScoreWins);
        }

        $results = [];
        foreach ($game->entrants as $seat => $entrant) {
            $results[] = new SingleResult(
                new IdentifiedEntrant($ids[$seat], $entrant),
                $scores[$seat] ?? null,
                $positions[$seat],
            );
        }

        return new self(...$results);
    }

    private static function lacks(Game $game, string $what, int|string $entrant) : InvalidResultException {
        return new InvalidResultException(
            sprintf('Game %s: the result has no %s for %s.', $game->id, $what, var_export($entrant, true))
        );
    }

    private function of(Entrant|int|string $entrant) : ?SingleResult {
        // As in the whole library, 7 and "7" are the same id
        $id = (string) ($entrant instanceof Entrant ? $entrant->id() : $entrant);

        return array_find($this->results, static fn (SingleResult $single) : bool => (string) $single->id === $id);
    }

    /**
     * @param list<int|string> $ids of the entrants of the game
     *
     * @return array<SingleResult> by the place of the entrant in the game, nobody twice and no strangers
     */
    private function bySeat(Game $game, array $ids) : array {
        $given = [];
        foreach ($this->results as $single) {
            $id = (string) $single->id;
            $seat = array_find_key($ids, static fn (int|string $other) : bool => (string) $other === $id)
                ?? throw new InvalidResultException(
                    sprintf(
                        'Game %s: the result names %s, who does not play in it.',
                        $game->id,
                        var_export($single->id, true),
                    )
                );
            if (isset($given[$seat])) {
                throw new InvalidResultException(
                    sprintf('Game %s: the result has %s twice.', $game->id, var_export($ids[$seat], true))
                );
            }
            $given[$seat] = $single;
        }

        return $given;
    }

    /**
     * @return list<int> the saved numbers, one for every entrant of the game
     */
    private static function ofEveryone(SavedState $state, string $key, Game $game) : array {
        $numbers = $state->ints($key);
        if (count($numbers) !== count($game->entrants)) {
            throw $state->invalid(
                sprintf('game %s is for %d entrants, not %d.', $game->id, count($game->entrants), count($numbers)),
                $key,
            );
        }

        return $numbers;
    }

    /**
     * The best position is 1. After a position shared by k entrants, k - 1 positions are left out: 1, 1, 3.
     *
     * @param array<int> $positions
     */
    private static function checkPositions(Game $game, array $positions) : void {
        sort($positions);
        $previous = null;
        foreach ($positions as $before => $position) {
            if ($position !== $before + 1 && $position !== $previous) {
                throw new InvalidResultException(
                    sprintf(
                        'Game %s: the positions %s are impossible. The best one is 1, and after a position shared by '
                        . 'k entrants, k - 1 positions are left out, as in 1, 1, 3.',
                        $game->id,
                        implode(', ', $positions),
                    )
                );
            }
            $previous = $position;
        }
    }

    /**
     * @param array<int> $scores
     *
     * @return array<int> equal scores share a position
     */
    private static function positionsFrom(array $scores, bool $lowestScoreWins) : array {
        $positions = [];
        foreach ($scores as $seat => $score) {
            $better = array_filter(
                $scores,
                static fn (int $other) : bool => $lowestScoreWins ? $other < $score : $other > $score,
            );
            $positions[$seat] = 1 + count($better);
        }

        return $positions;
    }
}
