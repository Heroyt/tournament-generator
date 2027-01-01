<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

/**
 * The largest numbers a plan, a result or a saved state can have. They're far above what a real event needs, and small
 * enough that no number the library works out leaves the range of a whole number (about 9.2 * 10^18):
 *
 * - A table adds up the games of one entrant, at most GAMES of them. So the sum of the points and the sum of the scores
 *   are each at most GAMES * SCORE = 5 * 10^13 in size.
 * - Averages are compared by cross multiplication, a sum times the games of another row: at most
 *   GAMES * SCORE * GAMES = 2.5 * 10^18. SCORE and POINTS are equal, so this holds for both.
 * - The points of a shared position are added up over one game: at most ENTRANTS_PER_GAME * POINTS = 10^12.
 * - totalMinutes() is at most GAMES * 2 * MINUTES + rounds * MINUTES, about 10^11.
 *
 * The limits of games, of places in games and ENTRANTS_OF_LARGER_GAMES also keep a small saved state from taking very
 * long or running out of memory when an open group gets its games. Ordering games of three or more takes time in
 * proportion to the games of the group times its places in them.
 */
final class Limits
{
    /** The largest score, above or below zero: a time of eleven days in milliseconds */
    public const int SCORE = 1_000_000_000;

    /** The most points for a position, above or below zero */
    public const int POINTS = 1_000_000_000;

    /** The most minutes of a game, of a break, and of the time games are to fit into */
    public const int MINUTES = 1_000_000;

    /** The most passes of everyone against everyone */
    public const int PASSES = 1_000;

    /** The most games everyone can be given to play in a group */
    public const int GAMES_PER_ENTRANT = 1_000;

    /** The most entrants of one game */
    public const int ENTRANTS_PER_GAME = 1_000;

    /** The highest rank a progression rule can take, and the most entrants it can take by rank */
    public const int RANK = 100_000;

    /** The most entrants of a group in which everyone plays a number of games of three or more */
    public const int ENTRANTS_OF_LARGER_GAMES = 1_000;

    /** The most games of one group */
    public const int GAMES_OF_GROUP = 20_000;

    /** The most entrants over all games of one group, so that one game of 1000 or 1000 games of 60 are possible */
    public const int PLACES_OF_GROUP = 60_000;

    /** The most games of a tournament */
    public const int GAMES = 50_000;

    /** The most entrants over all games of a tournament */
    public const int PLACES = 500_000;

    /** The highest number of a game in its group, the end of its id */
    public const int GAME_NUMBER = 999_999_999;

    /**
     * @internal
     *
     * @param non-empty-array<string,int> $minutes by what they are, for example "per game"
     *
     * @throws InvalidPlanException if one is negative or too large
     */
    public static function refuseMinutes(array $minutes) : void {
        $negative = min($minutes) < 0;
        if (!$negative && max($minutes) <= self::MINUTES) {
            return;
        }
        $listed = implode(', ', array_map(
            static fn (string $what, int $number) : string => "{$number} {$what}",
            array_keys($minutes),
            $minutes,
        ));

        throw new InvalidPlanException(
            $negative
                ? "Minutes can't be negative: {$listed}."
                : sprintf('Minutes are at most %d: not %s.', self::MINUTES, $listed)
        );
    }

    /**
     * @internal
     *
     * @param int $games           how many games one group would have, at least that many
     * @param int $entrantsPerGame how many play in each
     *
     * @throws InvalidPlanException
     */
    public static function refuseTooManyGames(int $games, int $entrantsPerGame) : void {
        if ($games > self::GAMES_OF_GROUP) {
            throw new InvalidPlanException(sprintf('A group has at most %d games, this one would have more.', self::GAMES_OF_GROUP));
        }
        if ($games * $entrantsPerGame > self::PLACES_OF_GROUP) {
            throw new InvalidPlanException(
                sprintf(
                    'The games of a group have at most %d entrants altogether, these would have more.',
                    self::PLACES_OF_GROUP,
                )
            );
        }
    }

    /**
     * @internal
     *
     * @param list<Game> $games all games of a tournament
     *
     * @throws InvalidPlanException
     */
    public static function refuseTooMany(array $games) : void {
        self::refuseTotals(
            count($games),
            array_sum(array_map(static fn (Game $game) : int => count($game->spots), $games)),
        );
    }

    /**
     * @internal
     *
     * @param int $games  how many games a tournament has
     * @param int $places how many entrants they have altogether
     *
     * @throws InvalidPlanException
     */
    public static function refuseTotals(int $games, int $places) : void {
        if ($games > self::GAMES) {
            throw new InvalidPlanException(sprintf('A tournament has at most %d games, not %d.', self::GAMES, $games));
        }
        if ($places > self::PLACES) {
            throw new InvalidPlanException(
                sprintf('The games of a tournament have at most %d entrants altogether, these would have more.', self::PLACES)
            );
        }
    }
}
