<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\DecidingGames;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;

/**
 * Makes the rows of a table of a group: counts the results, ranks the entrants by ranking rules and then applies what
 * settles the ties that are left. It also ranks rows that entrants of different groups have in their own tables.
 *
 * @internal
 */
final readonly class Ranker
{
    /** Whether the entrants are of different groups, and so have no games among each other */
    public bool $acrossGroups;

    /**
     * @param list<Entrant>        $entrants by spot of the group, which is the order of their seeding
     * @param list<int|string>     $ids      their ids as they were when the tournament started
     * @param list<Game>           $games    the played games of the group, without the deciding ones
     * @param array<string,Result> $results  by the id of the game, at least those of the played games
     * @param list<Game>           $deciding the played deciding games of the group
     * @param list<int|string>     $groups   only for entrants of different groups: the id of the group of each, by spot;
     *                                       $group is then one of them
     */
    public function __construct(
        public Group $group,
        public int $seed,
        private array $entrants,
        private array $ids,
        public array $games,
        public array $results,
        private array $deciding = [],
        private array $groups = [],
    ) {
        $this->acrossGroups = [] !== $groups;
    }

    /**
     * @param list<RankingRule> $rules
     * @param list<OrderByHand> $orders of the group
     *
     * @return list<TableRow> best first, level entrants in the order of their seeding
     */
    public function rows(array $rules, array $orders = []) : array {
        return $this->ranked($this->count($this->games), $rules, $orders);
    }

    /**
     * @param list<TableRow>    $rows   of all the entrants, not ranked yet
     * @param list<RankingRule> $rules
     * @param list<OrderByHand> $orders
     *
     * @return list<TableRow> best first, level entrants in the order they came in
     */
    public function ranked(array $rows, array $rules, array $orders = []) : array {
        foreach ($rules as $rule) {
            $rows = $this->separateAll(
                $rows,
                fn (array $level) : Closure => $rule->comparison(new LevelEntrants($level, $this)),
                $rule,
            );
        }
        if ([] !== $this->deciding) {
            // A ranker of its own, so that no ranking rule ever sees a deciding game
            $decider = new self($this->group, $this->seed, $this->entrants, $this->ids, $this->deciding, $this->results);
            $rows = $this->separateAll($rows, $decider->byDecidingGames(...), new DecidingGames());
        }
        foreach ($orders as $order) {
            $rows = $this->separateAll($rows, $order->comparison(...), $order);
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

        $group = $this->groups[$spot] ?? $this->group->id;

        // The one drawn in the group of the entrant, also when it's compared across groups
        return hash('sha256', "{$this->seed} {$group} {$this->ids[$spot]}");
    }

    /**
     * The direct encounter in the deciding games, once everyone who is level has played in one of them: until then
     * nothing is decided between those who have and those who haven't.
     *
     * @param non-empty-list<TableRow> $level
     *
     * @return Closure(TableRow,TableRow):int
     */
    private function byDecidingGames(array $level) : Closure {
        $among = new LevelEntrants($level, $this);
        $played = [];
        foreach ($among->games() as $game) {
            foreach ($game->spots as $spot) {
                $played[$spot] = true;
            }
        }

        return count($played) < count($level) ? static fn () : int => 0 : new DirectEncounter()->comparison($among);
    }

    /**
     * @param list<TableRow>                                                     $rows
     * @param Closure(non-empty-list<TableRow>):(Closure(TableRow,TableRow):int) $comparisonOf
     *
     * @return list<TableRow> with everyone separated who can be, rank by rank
     */
    private function separateAll(array $rows, Closure $comparisonOf, DecidingGames|OrderByHand|RankingRule $by) : array {
        $levels = [];
        foreach ($rows as $row) {
            $levels[$row->rank][] = $row;
        }
        $rows = [];
        foreach ($levels as $level) {
            array_push($rows, ...$this->separate($level, $comparisonOf, $by));
        }

        return $rows;
    }

    /**
     * @param non-empty-list<TableRow>                                           $level        rows that share a rank, in
     *                                                                                         the order of their seeding
     * @param Closure(non-empty-list<TableRow>):(Closure(TableRow,TableRow):int) $comparisonOf how to compare them
     * @param DecidingGames|OrderByHand|RankingRule                              $by           what the comparison is of
     *
     * @return list<TableRow> the same, those who are separated with ranks of their own
     */
    private function separate(array $level, Closure $comparisonOf, DecidingGames|OrderByHand|RankingRule $by) : array {
        if (1 === count($level)) {
            return $level;
        }
        $compare = $comparisonOf($level);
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
            $part[0] = $part[0]->ranked($rank, [] === $rows ? $level[0]->separatedBy : $by);
            for ($i = 1; $i < count($part); ++$i) {
                $part[$i] = $part[$i]->ranked($rank, null);
            }
            array_push($rows, ...$this->separate($part, $comparisonOf, $by));
        }

        return $rows;
    }
}
