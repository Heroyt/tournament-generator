<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\Absence;
use TournamentGenerator\DecidingGames;
use TournamentGenerator\Departure;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;

/**
 * Makes the rows of a table: counts the results, ranks the entrants by ranking rules and then applies what settles the
 * ties that are left. The table is of one group or over several of them, and it also ranks rows that entrants of
 * different groups have in their own tables.
 *
 * @internal
 */
final readonly class Ranker
{
    /** @var array<int,int> the spot of every entrant, by its object */
    private array $spotOf;

    /** Whether the entrants are of several groups, which can differ in size */
    public bool $acrossGroups;

    /** Whether the lowest score wins, null if it does in only some of the groups */
    public ?bool $lowestScoreWins;

    /**
     * @param array<Group>                             $groups    those whose games count or whose entrants are compared, by id
     * @param list<Entrant>                            $entrants  in the order of their seeding, which in one group is by spot
     * @param list<int|string>                         $ids       their ids as they were when the tournament started
     * @param list<Game>                               $games     the played games of the groups, without the deciding ones
     * @param array<string,Result>                     $results   by the id of the game, at least those of the played games
     * @param list<Game>                               $deciding  the played deciding games, only in the table of a group
     * @param list<int|string>                         $groupOf   only for entrants of several groups: the id of the group in which
     *                                                            each one's lot is drawn, by spot
     * @param null|Closure():list<int>                 $progress  only in a table over several groups: how far each one got, by spot
     * @param list<array{int|string,int}>              $standings only for GotFurther: each one's group of the last round they're in
     *                                                            and the rank in its table, by spot
     * @param array<int,array{bool,?Entrant,?Entrant}> $marks     who has withdrawn, who came in for whom and who came in
     *                                                            for them, by the object of the entrant; only of those it says
     *                                                            something about
     * @param array<int,true>                          $behind    those who have left and come after those they're level with, by the
     *                                                            object of the entrant
     * @param array<int,int>                           $adjusted  points added or taken by hand, by the object of the
     *                                                            entrant; they count in the table, not in the games among
     *                                                            some of them
     */
    public function __construct(
        private array $groups,
        public int $seed,
        private array $entrants,
        private array $ids,
        public array $games = [],
        public array $results = [],
        private array $deciding = [],
        private array $groupOf = [],
        private ?Closure $progress = null,
        private array $standings = [],
        private array $marks = [],
        private array $behind = [],
        private array $adjusted = [],
    ) {
        $spotOf = [];
        foreach ($entrants as $spot => $entrant) {
            $spotOf[spl_object_id($entrant)] = $spot;
        }
        $this->spotOf = $spotOf;
        $this->acrossGroups = [] !== $groupOf;
        $lowest = array_filter($groups, static fn (Group $group) : bool => $group->lowestScoreWins);
        $this->lowestScoreWins = match (count($lowest)) {
            0              => false,
            count($groups) => true,
            default        => null,
        };
    }

    /**
     * @param list<RankingRule> $rules
     * @param list<OrderByHand> $orders of the group
     *
     * @return list<TableRow> best first, level entrants in the order of their seeding
     */
    public function rows(array $rules, array $orders = []) : array {
        $rows = $this->count($this->games);
        if ([] !== $this->adjusted) {
            $rows = array_map(
                fn (TableRow $row) : TableRow => $row->adjusted($this->adjusted[spl_object_id($row->entrant)] ?? 0),
                $rows,
            );
        }

        return $this->ranked($rows, $rules, $orders);
    }

    /**
     * @param list<TableRow>    $rows   of all the entrants, not ranked yet
     * @param list<RankingRule> $rules
     * @param list<OrderByHand> $orders
     *
     * @return list<TableRow> best first, level entrants in the order they came in
     */
    public function ranked(array $rows, array $rules, array $orders = []) : array {
        foreach ($rules as $n => $rule) {
            $rows = $this->separateAll(
                $rows,
                fn (array $level) : Closure => $rule->comparison(new LevelEntrants($level, $this)),
                $rule,
            );
            // The order of the groups has to be kept by all that follows, so the rules after it can't apply on their own.
            // Only tables over several groups have standings, and those have neither deciding games nor orders by hand.
            if ($rule instanceof GotFurther && [] !== $this->standings) {
                return $this->keepingGroupOrder($rows, $rule, array_slice($rules, $n + 1));
            }
        }
        if ([] !== $this->behind) {
            // Before what the organiser settles, so that no tie is between somebody who has left and somebody who stays
            $rows = $this->separateAll(
                $rows,
                fn () : Closure => fn (TableRow $a, TableRow $b) : int => isset($this->behind[spl_object_id($a->entrant)])
                    <=> isset($this->behind[spl_object_id($b->entrant)]),
                new Departure(),
            );
        }
        if ([] !== $this->deciding) {
            // A ranker of its own, so that no ranking rule ever sees a deciding game
            $decider = new self($this->groups, $this->seed, $this->entrants, $this->ids, $this->deciding, $this->results);
            $rows = $this->separateAll($rows, $decider->byDecidingGames(...), new DecidingGames());
        }
        foreach ($orders as $order) {
            $rows = $this->separateAll($rows, $order->comparison(...), $order);
        }

        return $rows;
    }

    /**
     * @param list<Game> $games played ones of the groups
     *
     * @return list<TableRow> what every entrant has from these games, in the order of the seeding and not ranked yet
     */
    public function count(array $games) : array {
        $played = $wins = $seconds = $thirds = $draws = $losses = $points = $score = $unplayed = array_fill(0, count($this->entrants), 0);
        foreach ($games as $game) {
            $result = $this->results[$game->id];
            // A recorded result has a position for everyone
            $sharers = array_count_values(
                array_map(static fn (SingleResult $single) : int => (int) $single->position, $result->results)
            );
            $size = count($game->spots);
            $seat = 0;
            foreach ($game->entrants as $entrant) {
                // Nobody is in an empty spot, and the result has nothing for it
                if (!$entrant instanceof Entrant) {
                    continue;
                }
                $spot = $this->spotOf[spl_object_id($entrant)];
                $single = $result->results[$seat++];
                $position = (int) $single->position;
                $groupPoints = $this->groups[$game->group]->points;
                ++$played[$spot];
                $left = in_array($entrant, $game->withdrawn, true);
                if ($left || Absence::DecidedWithoutPlay === $game->absence) {
                    ++$unplayed[$spot];
                }
                // Whoever left is last and has lost, however many of them there are
                if ($left) {
                    ++$losses[$spot];
                    $points[$spot] += $groupPoints->ofGame($size)[$size - 1];

                    continue;
                }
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
                $points[$spot] += $groupPoints->earned($size, $position, $sharers[$position]);
                $score[$spot] += $single->score ?? 0;
            }
        }

        $rows = [];
        foreach ($this->entrants as $spot => $entrant) {
            [$withdrawn, $replaces, $replacedBy] = $this->marks[spl_object_id($entrant)] ?? [false, null, null];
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
                null,
                $unplayed[$spot],
                $withdrawn,
                $replaces,
                $replacedBy,
            );
        }

        return $rows;
    }

    public function lot(Entrant $entrant) : string {
        $spot = $this->spotOf[spl_object_id($entrant)];

        // In the table of a group there is only that one, by whose id it's kept
        $group = $this->groupOf[$spot] ?? array_key_first($this->groups);

        // The one drawn in the group of the entrant, also when it's compared across groups
        // Serialized, so that no seed, group and entrant can be read as another combination of them
        return hash('sha256', serialize([$this->seed, (string) $group, (string) $this->ids[$spot]]));
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return list<int> how far each of them got, 0 where the table can't tell
     */
    public function progress(array $rows) : array {
        $progress = null === $this->progress ? [] : ($this->progress)();

        return array_map(
            fn (TableRow $row) : int => $progress[$this->spotOf[spl_object_id($row->entrant)]] ?? 0,
            $rows,
        );
    }

    /**
     * The rest of a ranking from GotFurther on. Those who share a rank now got equally far, and every group of their
     * last round keeps the order of its table: of each group only the best not yet ranked are compared by the following
     * rules, and the best of those come next.
     *
     * @param list<TableRow>    $rows  ranked up to GotFurther
     * @param list<RankingRule> $rules those after it
     *
     * @return list<TableRow>
     */
    private function keepingGroupOrder(array $rows, GotFurther $by, array $rules) : array {
        $standingOf = [];
        foreach ($this->entrants as $i => $entrant) {
            $standingOf[spl_object_id($entrant)] = $this->standings[$i];
        }
        $levels = [];
        foreach ($rows as $row) {
            $levels[$row->rank][] = $row;
        }
        $rows = [];
        foreach ($levels as $level) {
            array_push($rows, ...$this->merged($level, $standingOf, $by, $rules));
        }

        return $rows;
    }

    /**
     * @param non-empty-list<TableRow>     $level      rows that share a rank, in the order of their seeding
     * @param array<array{int|string,int}> $standingOf group and rank there, by the object of the entrant
     * @param list<RankingRule>            $rules
     *
     * @return list<TableRow>
     */
    private function merged(array $level, array $standingOf, GotFurther $by, array $rules) : array {
        if (1 === count($level)) {
            return $level;
        }
        $first = $level[0]->rank;
        $separatedBy = $level[0]->separatedBy;
        $merged = $heldBack = [];
        $boundary = null;
        while ([] !== $level) {
            $best = [];
            foreach ($level as $row) {
                [$group, $rank] = $standingOf[spl_object_id($row->entrant)];
                $best[$group] = min($best[$group] ?? $rank, $rank);
            }
            $heads = [];
            foreach ($level as $row) {
                [$group, $rank] = $standingOf[spl_object_id($row->entrant)];
                if ($rank === $best[$group]) {
                    $heads[spl_object_id($row->entrant)] = $row->ranked(1, null);
                }
            }
            $ranked = $this->ranked(array_values($heads), $rules);
            $top = array_values(array_filter($ranked, static fn (TableRow $row) : bool => 1 === $row->rank));
            // Who was compared before was put lower by a following rule, everyone else by the order of the own group
            if ([] !== $merged) {
                $separatedBy = array_any($top, static fn (TableRow $row) : bool => isset($heldBack[spl_object_id($row->entrant)]))
                    ? $boundary
                    : $by;
            }
            $rank = $first + count($merged);
            $taken = [];
            foreach ($top as $i => $row) {
                $merged[] = $row->ranked($rank, 0 === $i ? $separatedBy : null);
                $taken[spl_object_id($row->entrant)] = true;
            }
            $boundary = ($ranked[count($top)] ?? null)?->separatedBy;
            $heldBack = array_diff_key($heads, $taken);
            $level = array_values(
                array_filter($level, static fn (TableRow $row) : bool => !isset($taken[spl_object_id($row->entrant)]))
            );
        }

        return $merged;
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
            foreach ($game->entrants as $entrant) {
                if (!in_array($entrant, $game->withdrawn, true)) {
                    $played[spl_object_id($entrant)] = true;
                }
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
    private function separateAll(array $rows, Closure $comparisonOf, DecidingGames|Departure|OrderByHand|RankingRule $by) : array {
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
     * @param DecidingGames|Departure|OrderByHand|RankingRule                    $by           what the comparison is of
     *
     * @return list<TableRow> the same, those who are separated with ranks of their own
     */
    private function separate(array $level, Closure $comparisonOf, DecidingGames|Departure|OrderByHand|RankingRule $by) : array {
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
