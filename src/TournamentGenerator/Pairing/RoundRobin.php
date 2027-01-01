<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Limits;
use TournamentGenerator\SavedState;

/**
 * Everyone against everyone: every possible combination of so many entrants as one game has plays once in every pass.
 *
 * With two per game: between two games of the same spot lie at least floor((spots - 3) / 2) other games, also over
 * the border of two passes. No order of a single pass can guarantee more.
 *
 * With more per game, the next game is always the one whose entrants have rested longest. So two games in a row share
 * an entrant only if every game left in the pass shares one with the first of them. The number of games grows fast:
 * 12 entrants make 220 games of three and 495 games of four per pass.
 *
 * Nobody plays three games in a row if that can be avoided with this rest. With three or more per game, that's looked
 * for by a search of limited length, which can give up in unusually large groups or games.
 */
final readonly class RoundRobin implements JoinablePairing
{
    /**
     * @param int $passes          how often every combination plays
     * @param int $entrantsPerGame how many entrants play in one game
     */
    public function __construct(
        public int $passes = 1,
        public int $entrantsPerGame = 2,
    ) {
        if ($passes < 1) {
            throw new InvalidPlanException("Everyone has to meet at least once, not {$passes} times.");
        }
        if ($entrantsPerGame < 2) {
            throw new InvalidPlanException("A game needs at least two entrants, not {$entrantsPerGame}.");
        }
        if ($passes > Limits::PASSES) {
            throw new InvalidPlanException(sprintf('Everyone meets at most %d times, not %d.', Limits::PASSES, $passes));
        }
        if ($entrantsPerGame > Limits::ENTRANTS_PER_GAME) {
            throw new InvalidPlanException(
                sprintf('A game has at most %d entrants, not %d.', Limits::ENTRANTS_PER_GAME, $entrantsPerGame)
            );
        }
    }

    public static function type() : string {
        return 'round-robin';
    }

    public function toState() : array {
        return ['passes' => $this->passes, 'entrantsPerGame' => $this->entrantsPerGame];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('passes'), $state->int('entrantsPerGame'));
    }

    public function fewestEntrants() : int {
        return $this->entrantsPerGame;
    }

    public function games(int $spots, Randomizer $randomizer) : array {
        if ($spots < $this->entrantsPerGame) {
            throw new InvalidPlanException(
                sprintf('One game needs %d entrants, there are only %d.', $this->entrantsPerGame, $spots)
            );
        }

        // How many combinations there are, only until there are too many for a group
        $combinations = 1;
        for ($i = 1; $i <= $this->entrantsPerGame && $combinations <= Limits::GAMES_OF_GROUP; ++$i) {
            $combinations = intdiv($combinations * ($spots - $this->entrantsPerGame + $i), $i);
        }
        Limits::refuseTooManyGames($combinations * $this->passes, $this->entrantsPerGame);

        if (2 === $this->entrantsPerGame) {
            return RestOrder::ofPairs($spots, $this->passes * intdiv($spots * ($spots - 1), 2));
        }

        // The stronger seeds first, which the order falls back to
        return RestOrder::ofGames($spots, self::combinations($spots, $this->entrantsPerGame), $this->passes);
    }

    /**
     * The games of the larger group that have the one who joins: against every choice of the others, as often as
     * everyone meets.
     */
    public function join(int $spots, int $joining, array $games, Randomizer $randomizer) : array {
        return array_values(
            array_filter(
                $this->games($spots, $randomizer),
                static fn (array $game) : bool => in_array($joining, $game, true),
            )
        );
    }

    /**
     * @return list<list<int>> every choice of so many different spots, the stronger seeds first
     */
    private static function combinations(int $spots, int $size) : array {
        $combinations = [[]];
        for ($seat = 0; $seat < $size; ++$seat) {
            $longer = [];
            foreach ($combinations as $combination) {
                $first = 0 === $seat ? 0 : $combination[$seat - 1] + 1;
                // Enough spots have to be left for the seats after this one
                for ($spot = $first; $spot <= $spots - $size + $seat; ++$spot) {
                    $longer[] = [...$combination, $spot];
                }
            }
            $combinations = $longer;
        }

        return $combinations;
    }
}
