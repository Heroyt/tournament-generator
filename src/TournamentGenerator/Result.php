<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidResultException;

/**
 * How a game ended: a position for every entrant, with or without their scores.
 *
 * Entrants are the keys of the given arrays. PHP turns a key like "22" into 22, both mean the same entrant.
 */
final readonly class Result
{
    /**
     * @param null|array<mixed> $positions null if they follow from the scores
     * @param null|array<mixed> $scores
     */
    private function __construct(
        private ?array $positions,
        private ?array $scores,
    ) {}

    /**
     * The positions follow from the scores when the result is recorded.
     *
     * @param array<mixed> $scores entrant id => score, a whole number
     */
    public static function scores(array $scores) : self {
        return new self(null, $scores);
    }

    /**
     * Given positions count, even if the scores say otherwise.
     *
     * @param array<mixed>      $positions entrant id => position, 1 is the best, entrants with the same one drew
     * @param null|array<mixed> $scores    entrant id => score, a whole number
     */
    public static function positions(array $positions, ?array $scores = null) : self {
        return new self($positions, $scores);
    }

    /**
     * A result that a tournament gives back has a position for everyone who played in the game.
     */
    public function position(int|string $entrant) : int {
        $position = $this->positions[$entrant] ?? null;

        return is_int($position) ? $position : throw new InvalidResultException(
            sprintf('The result has no position for %s.', var_export($entrant, true))
        );
    }

    /**
     * @return null|int null if the result has no score for the entrant
     */
    public function score(int|string $entrant) : ?int {
        $score = $this->scores[$entrant] ?? null;

        return is_int($score) ? $score : null;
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
            'positions' => array_map($this->position(...), $game->entrants),
            'scores'    => null === $this->scores ? null : array_map($this->score(...), $game->entrants),
        ];
    }

    /**
     * The result of the game as it was saved, checked like one that's recorded.
     *
     * @internal
     */
    public static function fromState(SavedState $state, Game $game, bool $lowestScoreWins) : self {
        $state->only('game', 'positions', 'scores');
        $positions = self::byEntrant($state, 'positions', $game);
        $scores = $state->isNull('scores') ? null : self::byEntrant($state, 'scores', $game);

        try {
            return self::positions($positions, $scores)->recordedFor($game, $lowestScoreWins);
        } catch (InvalidResultException $e) {
            throw $state->invalid($e->getMessage(), previous: $e);
        }
    }

    /**
     * The result as it's recorded for a game: checked, and with the positions worked out.
     *
     * @internal
     */
    public function recordedFor(Game $game, bool $lowestScoreWins) : self {
        $scores = null === $this->scores ? null : self::numbers($game, $this->scores, 'score');
        if (null === $this->positions) {
            return new self(self::positionsFrom($scores ?? [], $lowestScoreWins), $scores);
        }
        $positions = self::numbers($game, $this->positions, 'position');
        self::checkPositions($game, $positions);

        return new self($positions, $scores);
    }

    /**
     * @return array<int> the saved numbers, one for every entrant of the game
     */
    private static function byEntrant(SavedState $state, string $key, Game $game) : array {
        $numbers = $state->ints($key);
        if (count($numbers) !== count($game->entrants)) {
            throw $state->invalid(
                sprintf('game %s is for %d entrants, not %d.', $game->id, count($game->entrants), count($numbers)),
                $key,
            );
        }

        return array_combine($game->entrants, $numbers);
    }

    /**
     * @param array<mixed> $given
     *
     * @return array<int> one whole number for every entrant of the game and for nobody else
     */
    private static function numbers(Game $game, array $given, string $what) : array {
        $numbers = [];
        foreach ($game->entrants as $entrant) {
            if (!array_key_exists($entrant, $given)) {
                throw new InvalidResultException(
                    sprintf('Game %s: the result has no %s for %s.', $game->id, $what, var_export($entrant, true))
                );
            }
            $number = $given[$entrant];
            if (!is_int($number)) {
                throw new InvalidResultException(
                    sprintf(
                        'Game %s: the %s of %s has to be a whole number, not %s.',
                        $game->id,
                        $what,
                        var_export($entrant, true),
                        is_scalar($number) ? var_export($number, true) : get_debug_type($number),
                    )
                );
            }
            $numbers[$entrant] = $number;
        }

        $strangers = array_diff_key($given, $numbers);
        if ([] !== $strangers) {
            throw new InvalidResultException(
                sprintf(
                    'Game %s: the result has a %s for %s, who does not play in it.',
                    $game->id,
                    $what,
                    var_export(array_key_first($strangers), true),
                )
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
        foreach ($scores as $entrant => $score) {
            $better = array_filter(
                $scores,
                static fn (int $other) : bool => $lowestScoreWins ? $other < $score : $other > $score,
            );
            $positions[$entrant] = 1 + count($better);
        }

        return $positions;
    }
}
