<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;

/**
 * Makes the rows of a table of a group: counts the results and ranks the entrants by ranking rules.
 *
 * @internal
 */
final readonly class Ranker
{
    /**
     * @param list<Entrant>        $entrants by spot of the group, which is the order of their seeding
     * @param list<int|string>     $ids      their ids as they were when the tournament started
     * @param list<Game>           $games    the played games of the group
     * @param array<string,Result> $results  by the id of the game, at least those of the played games
     */
    public function __construct(
        public Group $group,
        public int $seed,
        private array $entrants,
        private array $ids,
        public array $games,
        public array $results,
    ) {}

    /**
     * @param list<RankingRule> $rules
     *
     * @return list<TableRow> best first, level entrants in the order of their seeding
     */
    public function rows(array $rules) : array {
        $rows = $this->count($this->games);
        foreach ($rules as $rule) {
            $levels = [];
            foreach ($rows as $row) {
                $levels[$row->rank][] = $row;
            }
            $rows = [];
            foreach ($levels as $level) {
                array_push($rows, ...$this->separate($level, $rule));
            }
        }

        return $rows;
    }

    /**
     * @param list<Game> $games played ones of the group
     *
     * @return list<TableRow> what every entrant has from these games, by spot and not ranked yet
     */
    public function count(array $games) : array {
        $played = $wins = $seconds = $thirds = $draws = $losses = $points = $score = array_fill(0, count($this->entrants), 0);
        foreach ($games as $game) {
            $result = $this->results[$game->id];
            // A recorded result has a position for everyone
            $sharers = array_count_values(
                array_map(static fn (SingleResult $single) : int => (int) $single->position, $result->results)
            );
            $size = count($game->spots);
            foreach ($game->spots as $i => $spot) {
                $single = $result->results[$i];
                $position = (int) $single->position;
                ++$played[$spot];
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
                $points[$spot] += $this->group->points->earned($size, $position, $sharers[$position]);
                $score[$spot] += $single->score ?? 0;
            }
        }

        $rows = [];
        foreach ($this->entrants as $spot => $entrant) {
            $rows[] = new TableRow(
                $entrant,
                1,
                $played[$spot],
                $wins[$spot],
                $seconds[$spot],
                $thirds[$spot],
                $draws[$spot],
                $losses[$spot],
                $points[$spot],
                $score[$spot],
            );
        }

        return $rows;
    }

    public function lot(Entrant $entrant) : string {
        $spot = (int) array_search($entrant, $this->entrants, true);

        return hash('sha256', "{$this->seed} {$this->group->id} {$this->ids[$spot]}");
    }

    /**
     * @param non-empty-list<TableRow> $level rows that share a rank, in the order of their seeding
     *
     * @return list<TableRow> the same, those whom the rule separates with ranks of their own
     */
    private function separate(array $level, RankingRule $rule) : array {
        if (1 === count($level)) {
            return $level;
        }
        $compare = $rule->comparison(new LevelEntrants($level, $this));
        $sorted = $level;
        // The sort is stable, so those who stay level keep the order of their seeding
        usort($sorted, $compare);

        $parts = [];
        $start = 0;
        for ($end = 1; $end <= count($sorted); ++$end) {
            if ($end === count($sorted) || 0 !== $compare($sorted[$end - 1], $sorted[$end])) {
                $parts[] = array_slice($sorted, $start, $end - $start);
                $start = $end;
            }
        }
        if (1 === count($parts)) {
            return $level;
        }

        $rows = [];
        foreach ($parts as $part) {
            $rank = $level[0]->rank + count($rows);
            // The first part keeps what separated the whole level from the row above
            $part[0] = $part[0]->ranked($rank, [] === $rows ? $level[0]->separatedBy : $rule);
            for ($i = 1; $i < count($part); ++$i) {
                $part[$i] = $part[$i]->ranked($rank, null);
            }
            array_push($rows, ...$this->separate($part, $rule));
        }

        return $rows;
    }
}
