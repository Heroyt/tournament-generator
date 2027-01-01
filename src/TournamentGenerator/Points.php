<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

/**
 * What an entrant earns in a table for the position in a game.
 *
 * In games of up to four entrants, the first position earns win and the last one loss. second and third earn the
 * positions in between. So the defaults are 3, 0 for two, 3, 2, 0 for three and 3, 2, 1, 0 for four. draw is
 * what both earn when a game of two is a draw. From three entrants up, sharedPosition says what those earn who share a
 * position: by default the average of the points of the positions they fill, rounded up. Games of five or more need
 * their points in largerGames.
 */
final readonly class Points
{
    /** @var list<list<int>> the points of each position, best first, one list for each size of game from five up */
    public array $largerGames;

    /**
     * @param array<array<int>> $largerGames for games of five or more entrants, which have no default: one list of the
     *                                       points of each position, best first, for each size of game
     */
    public function __construct(
        public int $win = 3,
        public int $draw = 1,
        public int $loss = 0,
        public int $second = 2,
        public int $third = 1,
        array $largerGames = [],
        public SharedPosition $sharedPosition = SharedPosition::Average,
    ) {
        $sizes = [];
        foreach ($largerGames as $points) {
            $size = count($points);
            if ($size < 5) {
                throw new InvalidPlanException(
                    "Points for larger games are for five entrants or more, not {$size}. Games of up to four use "
                    . 'win, second, third and loss.'
                );
            }
            if (isset($sizes[$size])) {
                throw new InvalidPlanException("There are two lists of points for games of {$size} entrants.");
            }
            $sizes[$size] = true;
            if ($size > Limits::ENTRANTS_PER_GAME) {
                throw new InvalidPlanException(
                    sprintf('A game has at most %d entrants, not %d.', Limits::ENTRANTS_PER_GAME, $size)
                );
            }
        }
        $this->largerGames = array_values(array_map(array_values(...), $largerGames));

        foreach ([$win, $draw, $loss, $second, $third, ...array_merge(...$this->largerGames)] as $points) {
            if (abs($points) > Limits::POINTS) {
                throw new InvalidPlanException(
                    sprintf('Points are at most %d, above or below zero, not %s.', Limits::POINTS, $points)
                );
            }
        }
    }

    /**
     * @internal
     *
     * @return list<int> the points of each position in a game of so many entrants, best first
     *
     * @throws InvalidPlanException if there are none for games of this size
     */
    public function ofGame(int $entrants) : array {
        return match ($entrants) {
            2       => [$this->win, $this->loss],
            3       => [$this->win, $this->second, $this->loss],
            4       => [$this->win, $this->second, $this->third, $this->loss],
            default => array_find($this->largerGames, static fn (array $points) : bool => count($points) === $entrants)
                ?? throw new InvalidPlanException(
                    sprintf(
                        'There are no points for a game of %1$d entrants, give a list of %1$d in the largerGames of '
                        . 'its points.',
                        $entrants,
                    )
                ),
        };
    }

    /**
     * What an entrant earns for a position in a game.
     *
     * @internal
     *
     * @param int $entrants how many play in the game
     * @param int $sharers  how many have this position
     */
    public function earned(int $entrants, int $position, int $sharers) : int {
        $points = $this->ofGame($entrants);
        if (2 === $entrants && $sharers > 1) {
            return $this->draw;
        }
        if (1 === $sharers || SharedPosition::Best === $this->sharedPosition) {
            return $points[$position - 1];
        }
        $sum = array_sum(array_slice($points, $position - 1, $sharers));

        // Rounded up. intdiv() rounds towards zero, which already is up for a sum below zero.
        return intdiv($sum, $sharers) + ($sum % $sharers > 0 ? 1 : 0);
    }

    /**
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return [
            'win'            => $this->win,
            'draw'           => $this->draw,
            'loss'           => $this->loss,
            'second'         => $this->second,
            'third'          => $this->third,
            'largerGames'    => $this->largerGames,
            'sharedPosition' => $this->sharedPosition->value,
        ];
    }

    /**
     * @internal
     */
    public static function fromState(SavedState $state) : self {
        $state->only('win', 'draw', 'loss', 'second', 'third', 'largerGames', 'sharedPosition');
        $name = $state->string('sharedPosition');
        $sharedPosition = SharedPosition::tryFrom($name) ?? throw $state->invalid(
            sprintf("has to be 'average' or 'best', not %s.", var_export($name, true)),
            'sharedPosition',
        );

        try {
            return new self(
                $state->int('win'),
                $state->int('draw'),
                $state->int('loss'),
                $state->int('second'),
                $state->int('third'),
                $state->intLists('largerGames'),
                $sharedPosition,
            );
        } catch (InvalidPlanException $e) {
            $key = array_find(
                ['win', 'draw', 'loss', 'second', 'third'],
                static fn (string $key) : bool => abs($state->int($key)) > Limits::POINTS,
            );

            throw $state->invalid($e->getMessage(), $key ?? 'largerGames', $e);
        }
    }
}
