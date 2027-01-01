<?php

declare(strict_types=1);

namespace TournamentGenerator\Pairing;

use Random\Randomizer;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\GamesThatFit;
use TournamentGenerator\Limits;
use TournamentGenerator\SavedState;

/**
 * Everyone plays so many games. If spots * games can't be divided by the entrants of one game, the rest of that
 * division is how many play one game fewer, which can be several. Chance decides who they are, and who meets whom.
 * It's refused if somebody would play no game at all.
 *
 * With two per game: no two meet more often than others, but once. So nobody meets the same opponent twice as long as
 * there are enough others. Between two games of the same spot lie at least floor((spots - 3) / 2) other games.
 *
 * With more per game, repeated meetings are kept low by swapping entrants between games, without a proof of the
 * best. Two games in a row share an entrant only if every game left shares one with the first of them.
 *
 * Nobody plays three games in a row if that can be avoided with this rest. With three or more per game, that's looked
 * for by a search of limited length, which can give up in unusually large groups or games.
 *
 * A late entrant gets as many new games as everyone plays. The others in them are those who have the fewest games, so
 * those who play one fewer come first, then those the newcomer hasn't met. Nobody loses a game, so the others who are
 * in them without playing one fewer play one more. A strict group refuses somebody if that would happen.
 */
final readonly class GamesPerEntrant implements JoinablePairing
{
    /** How many swaps are tried for every seat in every game, to separate those who meet often */
    private const int SWAPS_PER_SEAT = 40;

    /** Swapping takes longer the larger the games are, so this many swaps times entrants per game squared are tried */
    private const int SWAP_WORK = 10_000_000;

    /**
     * @param int  $games           how many games everyone plays
     * @param int  $entrantsPerGame how many entrants play in one game
     * @param bool $strict          refuse a group in which not everyone can play that many games
     */
    public function __construct(
        public int $games,
        public int $entrantsPerGame = 2,
        public bool $strict = false,
    ) {
        if ($games < 1) {
            throw new InvalidPlanException("Everyone has to play at least one game, not {$games}.");
        }
        if ($entrantsPerGame < 2) {
            throw new InvalidPlanException("A game needs at least two entrants, not {$entrantsPerGame}.");
        }
        if ($games > Limits::GAMES_PER_ENTRANT) {
            throw new InvalidPlanException(
                sprintf('Everyone plays at most %d games, not %d.', Limits::GAMES_PER_ENTRANT, $games)
            );
        }
        if ($entrantsPerGame > Limits::ENTRANTS_PER_GAME) {
            throw new InvalidPlanException(
                sprintf('A game has at most %d entrants, not %d.', Limits::ENTRANTS_PER_GAME, $entrantsPerGame)
            );
        }
    }

    /**
     * How many games everyone of one group can play in a given time, without a tournament: the largest number with
     * which all games of this pairing fit, one after another. Everyone plays that many or one fewer.
     *
     * Only the games of one group are counted, not for example a deciding game or a later round.
     *
     * @param int $minutes      the time there is
     * @param int $entrants     how many are in the group
     * @param int $perGame      minutes of one game
     * @param int $betweenGames minutes of the break between two games
     *
     * @return null|GamesThatFit null if not even one game for everybody fits. As the pairing never leaves somebody
     *                           without a game, that's also so where the entrants of one game don't divide them, one
     *                           game each would fit but two don't.
     *
     * @throws InvalidPlanException if there's no such group, or minutes are negative or too large
     */
    public static function mostThatFit(
        int $minutes,
        int $entrants,
        int $perGame,
        int $betweenGames = 0,
        int $entrantsPerGame = 2,
    ) : ?GamesThatFit {
        Limits::refuseMinutes(['available' => $minutes, 'per game' => $perGame, 'between games' => $betweenGames]);
        $smallest = new self(1, $entrantsPerGame);
        $smallest->refuseTooFew($entrants);
        $smallest->refuseTooMany($entrants);

        // The most games the group can have, and those that fit into the time
        $most = min(Limits::GAMES_OF_GROUP, intdiv(Limits::PLACES_OF_GROUP, $entrantsPerGame));
        if ($perGame + $betweenGames > 0) {
            $most = min($most, intdiv($minutes + $betweenGames, $perGame + $betweenGames));
        }
        // The largest number with intdiv(entrants * number, entrants per game) <= most
        $each = min(Limits::GAMES_PER_ENTRANT, intdiv(($most + 1) * $entrantsPerGame - 1, $entrants));
        if (0 === $each || (1 === $each && 0 !== $entrants % $entrantsPerGame)) {
            return null;
        }
        $games = intdiv($entrants * $each, $entrantsPerGame);

        return new GamesThatFit(
            $each,
            $games,
            $games * $perGame + ($games - 1) * $betweenGames,
            $entrants * $each % $entrantsPerGame,
        );
    }

    public static function type() : string {
        return 'games-per-entrant';
    }

    public function toState() : array {
        return ['games' => $this->games, 'entrantsPerGame' => $this->entrantsPerGame, 'strict' => $this->strict];
    }

    public static function fromState(SavedState $state) : static {
        return new self($state->int('games'), $state->int('entrantsPerGame'), $state->bool('strict'));
    }

    public function fewestEntrants() : int {
        return $this->entrantsPerGame;
    }

    public function games(int $spots, Randomizer $randomizer) : array {
        $this->refuseTooFew($spots);
        if ($this->strict && 0 !== $spots * $this->games % $this->entrantsPerGame) {
            throw $this->uneven($spots);
        }
        $this->refuseTooMany($spots);
        Limits::refuseTooManyGames(intdiv($spots * $this->games, $this->entrantsPerGame), $this->entrantsPerGame);
        // Only with one game each can the rest of the division be left without any
        if (1 === $this->games && 0 !== $spots % $this->entrantsPerGame) {
            throw new InvalidPlanException(
                sprintf(
                    '%d of %d entrants would play no game, with 1 game each and %d in one game. 2 or more games each '
                    . 'would work.',
                    $spots % $this->entrantsPerGame,
                    $spots,
                    $this->entrantsPerGame,
                )
            );
        }

        return 2 === $this->entrantsPerGame
            ? $this->pairs($spots, $randomizer)
            : RestOrder::ofGames($spots, $this->larger($spots, $randomizer));
    }

    public function join(int $spots, int $joining, array $games, Randomizer $randomizer) : array {
        $size = $this->entrantsPerGame;
        $this->refuseTooMany($spots);
        Limits::refuseTooManyGames(count($games) + $this->games, $size);
        $played = array_fill(0, $spots, 0);
        // How often two spots meet
        $met = [];
        foreach ($games as $game) {
            foreach ($game as $a) {
                ++$played[$a];
                foreach ($game as $b) {
                    $met[$a][$b] = ($met[$a][$b] ?? 0) + 1;
                }
            }
        }
        // Chance decides between those who are equal
        $others = $randomizer->shuffleArray(array_values(array_diff(range(0, $spots - 1), [$joining])));

        $new = $more = [];
        for ($number = 0; $number < $this->games; ++$number) {
            $game = [$joining];
            while (count($game) < $size) {
                $best = $key = null;
                foreach ($others as $spot) {
                    if (in_array($spot, $game, true)) {
                        continue;
                    }
                    $among = 0;
                    foreach ($game as $other) {
                        $among += $met[$spot][$other] ?? 0;
                    }
                    // Fewest games, then the one the newcomer met least, then the others in this game
                    $of = [$played[$spot], $met[$spot][$joining] ?? 0, $among];
                    if (null === $key || $of < $key) {
                        [$best, $key] = [$spot, $of];
                    }
                }
                assert(null !== $best, 'A group with a game has enough spots for it.');
                if ($played[$best] >= $this->games) {
                    $more[$best] = true;
                }
                $game[] = $best;
            }
            foreach ($game as $a) {
                ++$played[$a];
                foreach ($game as $b) {
                    $met[$a][$b] = ($met[$a][$b] ?? 0) + 1;
                }
            }
            sort($game);
            $new[] = $game;
        }
        if ($this->strict && [] !== $more) {
            throw new InvalidPlanException(
                sprintf(
                    'Everyone plays %d %s and the group is strict, but %d of the others would play more than that. '
                    . 'Cancel open games of theirs first, so that the newcomer takes their places.',
                    $this->games,
                    1 === $this->games ? 'game' : 'games',
                    count($more),
                )
            );
        }

        return $new;
    }

    /**
     * @throws InvalidPlanException if not even one game can be made
     */
    private function refuseTooFew(int $spots) : void {
        if ($spots < $this->entrantsPerGame) {
            throw new InvalidPlanException(
                sprintf('One game needs %d entrants, there are only %d.', $this->entrantsPerGame, $spots)
            );
        }
    }

    /**
     * @throws InvalidPlanException if games of three or more can't be made for so many
     */
    private function refuseTooMany(int $spots) : void {
        if ($this->entrantsPerGame > 2 && $spots > Limits::ENTRANTS_OF_LARGER_GAMES) {
            throw new InvalidPlanException(
                sprintf(
                    'With games of three or more, a group has at most %d entrants, not %d.',
                    Limits::ENTRANTS_OF_LARGER_GAMES,
                    $spots,
                )
            );
        }
    }

    /**
     * The order of everyone against everyone, cut off when everyone has played enough. Chance decides which spot
     * stands where in it.
     *
     * @return list<list<int>>
     */
    private function pairs(int $spots, Randomizer $randomizer) : array {
        $places = $randomizer->shuffleArray(range(0, $spots - 1));

        $games = [];
        foreach (RestOrder::ofPairs($spots, intdiv($spots * $this->games, 2)) as [$a, $b]) {
            $games[] = $places[$a] < $places[$b] ? [$places[$a], $places[$b]] : [$places[$b], $places[$a]];
        }

        return $games;
    }

    /**
     * @return list<list<int>> the games of three or more, not yet in the order they're played
     */
    private function larger(int $spots, Randomizer $randomizer) : array {
        $size = $this->entrantsPerGame;
        $order = range(0, $spots - 1);
        // How many games every spot still has to play
        $left = array_fill(0, $spots, $this->games);
        foreach (array_slice($randomizer->shuffleArray($order), 0, $spots * $this->games % $size) as $spot) {
            --$left[$spot];
        }

        $games = [];
        for ($number = intdiv($spots * $this->games, $size); $number > 0; --$number) {
            // Those with the most games left play, so the numbers never drift apart and it can't get stuck
            $order = $randomizer->shuffleArray($order);
            usort($order, static fn (int $a, int $b) : int => $left[$b] <=> $left[$a]);
            $game = array_slice($order, 0, $size);
            foreach ($game as $spot) {
                --$left[$spot];
            }
            $games[] = $game;
        }

        $games = array_map(
            static function (array $game) : array {
                sort($game);

                return $game;
            },
            $this->separate($games, $spots, $randomizer),
        );
        // The stronger seeds first, which the order of the games falls back to
        sort($games);

        return $games;
    }

    /**
     * Swaps entrants between two games whenever that doesn't make the meetings less even. It doesn't change how many
     * games anybody plays.
     *
     * @param list<list<int>> $games
     *
     * @return array<array<int>>
     */
    private function separate(array $games, int $spots, Randomizer $randomizer) : array {
        $count = count($games);
        $size = $this->entrantsPerGame;
        // There's nothing to swap with one game, or if everyone is in every game
        if ($count < 2 || $spots === $size) {
            return $games;
        }

        $met = array_fill(0, $spots, array_fill(0, $spots, 0));
        foreach ($games as $game) {
            foreach ($game as $a) {
                foreach ($game as $b) {
                    ++$met[$a][$b];
                }
            }
        }
        // What one more meeting of two costs after so many of them. It grows fast, and it's worst to meet more than
        // once more often than can't be avoided, which is games * (size - 1) / (spots - 1) rounded up.
        $limit = intdiv($this->games * ($size - 1) + $spots - 2, $spots - 1) + 1;
        $cost = [];
        for ($meetings = 0; $meetings <= $this->games; ++$meetings) {
            $cost[] = ($meetings + 1) ** 3 - $meetings ** 3 + ($meetings < $limit ? 0 : 1_000_000);
        }

        $swaps = min(self::SWAPS_PER_SEAT * $count * $size, intdiv(self::SWAP_WORK, $size * $size));
        for ($swap = $swaps; $swap > 0; --$swap) {
            // Two different games and one seat in each
            $i = $randomizer->getInt(0, $count - 1);
            $j = $randomizer->getInt(0, $count - 2);
            if ($j >= $i) {
                ++$j;
            }
            $p = $randomizer->getInt(0, $size - 1);
            $q = $randomizer->getInt(0, $size - 1);
            $a = $games[$i][$p];
            $b = $games[$j][$q];
            if (in_array($a, $games[$j], true) || in_array($b, $games[$i], true)) {
                continue;
            }

            // Only those who are in one of the two games change whom they meet
            $withA = $withB = [];
            $change = 0;
            foreach ($games[$i] as $spot) {
                if ($spot !== $a && !in_array($spot, $games[$j], true)) {
                    $withA[] = $spot;
                    $change += $cost[$met[$b][$spot]] - $cost[$met[$a][$spot] - 1];
                }
            }
            foreach ($games[$j] as $spot) {
                if ($spot !== $b && !in_array($spot, $games[$i], true)) {
                    $withB[] = $spot;
                    $change += $cost[$met[$a][$spot]] - $cost[$met[$b][$spot] - 1];
                }
            }
            if ($change > 0) {
                continue;
            }

            foreach ($withA as $spot) {
                --$met[$a][$spot];
                --$met[$spot][$a];
                ++$met[$b][$spot];
                ++$met[$spot][$b];
            }
            foreach ($withB as $spot) {
                --$met[$b][$spot];
                --$met[$spot][$b];
                ++$met[$a][$spot];
                ++$met[$spot][$a];
            }
            $games[$i][$p] = $b;
            $games[$j][$q] = $a;
        }

        return $games;
    }

    private function uneven(int $spots) : InvalidPlanException {
        $below = $this->games - 1;
        while ($below > 0 && 0 !== $spots * $below % $this->entrantsPerGame) {
            --$below;
        }
        $above = $this->games + 1;
        while (0 !== $spots * $above % $this->entrantsPerGame) {
            ++$above;
        }

        return new InvalidPlanException(
            sprintf(
                "%d entrants can't all play %d %s when %d play in one. %s games each would work.",
                $spots,
                $this->games,
                1 === $this->games ? 'game' : 'games',
                $this->entrantsPerGame,
                $below > 0 ? "{$below} or {$above}" : $above,
            )
        );
    }
}
