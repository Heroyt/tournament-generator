<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * The ranking of the entrants of a group, calculated from the results of its games.
 *
 * Entrants are ordered by points, then by score, both per game. So it makes no difference to those who have played
 * equally often, and it's fair to those who haven't. An entrant without a game counts as 0 per game.
 */
final readonly class Table
{
    /**
     * @internal a tournament gives its tables
     *
     * @param list<TableRow> $rows best first, level entrants in the order of their seeding
     */
    public function __construct(public array $rows) {}

    /**
     * @internal
     *
     * @param list<Entrant>            $entrants by spot of the group
     * @param list<array{Game,Result}> $played   the results as they were recorded
     */
    public static function of(Group $group, array $entrants, array $played) : self {
        $games = $wins = $seconds = $thirds = $draws = $losses = $points = $score = array_fill(0, count($entrants), 0);
        foreach ($played as [$game, $result]) {
            // A recorded result has a position for everyone
            $sharers = array_count_values(
                array_map(static fn (SingleResult $single) : int => (int) $single->position, $result->results)
            );
            $size = count($game->spots);
            foreach ($game->spots as $i => $spot) {
                $single = $result->results[$i];
                $position = (int) $single->position;
                ++$games[$spot];
                // Every game counts once, the first that applies. Nobody below the last one means a loss.
                if ($sharers[$position] > 1) {
                    ++$draws[$spot];
                } elseif (1 === $position) {
                    ++$wins[$spot];
                } elseif (2 === $position && $size > 2) {
                    ++$seconds[$spot];
                } elseif (3 === $position && $size > 3) {
                    ++$thirds[$spot];
                } else {
                    ++$losses[$spot];
                }
                $points[$spot] += $group->points->earned($size, $position, $sharers[$position]);
                $score[$spot] += $single->score ?? 0;
            }
        }

        // Below zero if a ranks above b, zero if they're level. Averages are compared by cross multiplication,
        // which is exact, unlike floats.
        $direction = $group->lowestScoreWins ? -1 : 1;
        $compare = static function (int $a, int $b) use ($games, $points, $score, $direction) : int {
            $gamesOfA = max(1, $games[$a]);
            $gamesOfB = max(1, $games[$b]);

            return ($points[$b] * $gamesOfA <=> $points[$a] * $gamesOfB)
                ?: $direction * ($score[$b] * $gamesOfA <=> $score[$a] * $gamesOfB);
        };
        // The sort is stable, so level entrants stay in the order of their seeding
        $order = array_keys($entrants);
        usort($order, $compare);

        $rows = [];
        $rank = 1;
        foreach ($order as $i => $spot) {
            if ($i > 0 && 0 !== $compare($order[$i - 1], $spot)) {
                $rank = $i + 1;
            }
            $rows[] = new TableRow(
                $entrants[$spot],
                $rank,
                $games[$spot],
                $wins[$spot],
                $seconds[$spot],
                $thirds[$spot],
                $draws[$spot],
                $losses[$spot],
                $points[$spot],
                $score[$spot],
            );
        }

        return new self($rows);
    }

    /**
     * Who is level with whom: nothing has decided between the entrants of one tie, although one row comes first.
     *
     * @return list<list<Entrant>> the entrants of each tie, best tie first
     */
    public function ties() : array {
        $ranks = [];
        foreach ($this->rows as $row) {
            $ranks[$row->rank][] = $row->entrant;
        }

        return array_values(array_filter($ranks, static fn (array $entrants) : bool => count($entrants) > 1));
    }
}
