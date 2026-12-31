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
    /** @var list<TableRow> best first, level entrants in the order of their seeding */
    public array $rows;

    /**
     * @internal a tournament gives its tables
     *
     * @param list<array{Game,Result}> $played
     */
    public function __construct(Group $group, array $played) {
        $games = $wins = $draws = $losses = $score = array_fill_keys($group->entrants, 0);
        foreach ($played as [$game, $result]) {
            $positions = [];
            foreach ($game->entrants as $entrant) {
                $positions[] = $result->position($entrant);
            }
            $sharers = array_count_values($positions);
            foreach ($game->entrants as $entrant) {
                $position = $result->position($entrant);
                ++$games[$entrant];
                if ($sharers[$position] > 1) {
                    ++$draws[$entrant];
                } elseif (1 === $position) {
                    ++$wins[$entrant];
                } else {
                    ++$losses[$entrant];
                }
                $score[$entrant] += $result->score($entrant) ?? 0;
            }
        }

        $points = [];
        foreach ($group->entrants as $entrant) {
            $points[$entrant] = $wins[$entrant] * $group->points->win
                + $draws[$entrant] * $group->points->draw
                + $losses[$entrant] * $group->points->loss;
        }

        // Below zero if a ranks above b, zero if they're level. Averages are compared by cross multiplication,
        // which is exact, unlike floats.
        $direction = $group->lowestScoreWins ? -1 : 1;
        $compare = static function (int|string $a, int|string $b) use ($games, $points, $score, $direction) : int {
            $gamesOfA = max(1, $games[$a]);
            $gamesOfB = max(1, $games[$b]);

            return ($points[$b] * $gamesOfA <=> $points[$a] * $gamesOfB)
                ?: $direction * ($score[$b] * $gamesOfA <=> $score[$a] * $gamesOfB);
        };
        // The sort is stable, so level entrants stay in the order of their seeding
        $order = $group->entrants;
        usort($order, $compare);

        $rows = [];
        $rank = 1;
        foreach ($order as $i => $entrant) {
            if ($i > 0 && 0 !== $compare($order[$i - 1], $entrant)) {
                $rank = $i + 1;
            }
            $rows[] = new TableRow(
                $entrant,
                $rank,
                $games[$entrant],
                $wins[$entrant],
                $draws[$entrant],
                $losses[$entrant],
                $points[$entrant],
                $score[$entrant],
            );
        }
        $this->rows = $rows;
    }

    /**
     * Who is level with whom: nothing has decided between the entrants of one tie, although one row comes first.
     *
     * @return list<list<int|string>> the ids of each tie, best tie first
     */
    public function ties() : array {
        $ranks = [];
        foreach ($this->rows as $row) {
            $ranks[$row->rank][] = $row->entrant;
        }

        return array_values(array_filter($ranks, static fn (array $entrants) : bool => count($entrants) > 1));
    }
}
