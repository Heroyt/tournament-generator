<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use Closure;
use Generator;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\Rules;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;
use TournamentGenerator\Tie;
use TournamentGenerator\Tournament\Entry;
use TournamentGenerator\Tournament\Finishing;
use TournamentGenerator\Tournament\Lineups;

/**
 * Lets the rules of a round select, its games must all be played or cancelled.
 *
 * Level entrants are in a table of a group, or among those a rule compares across groups. A tie decides something if
 * the level entrants in another order would not all move into the same groups, and then the round is refused. If it
 * only changes their order, the order of their seeding counts: in a group that of the group, across groups that of the
 * groups in the rule.
 *
 * Which ties decide is found by ordering those who are level in other ways, an "ordering": the tables of the groups and
 * how those who stay level across groups are ordered.
 *
 * With the rules of the library only, progression rules and the ranking rules of the plan, every tie that can change
 * anything is found. Whether somebody gets into a group depends only on their place in their own table and on those
 * whom they're compared with there, and it can only get harder the better those are. So it's enough to try everybody at
 * every place of their tie that a rule tells apart, once with the best and once with the worst of the others.
 *
 * A rule of the application can do anything with the tables. Then every order an organiser could give is tried if there
 * are at most self::EVERY_ORDER of them, which finds every tie that can change anything. With more, tried are: every two level entrants of a
 * group the other way round (only neighbours in ties of more than self::LARGE_TIE), everybody compared across groups
 * first and last among those who are level there, and everybody at every place of their tie (in ties of up to
 * self::LARGE_TIE) with the best and the worst of the others. A tie that only changes something together with
 * particular orders of several others can then be missed, and the order of the seeding counts in it.
 *
 * @internal
 */
final readonly class Selection
{
    /** How many orders of all level entrants together are tried one by one */
    private const int EVERY_ORDER = 5040;

    /** The largest tie whose entrants are tried at every place of it with rules of the application */
    private const int LARGE_TIE = 32;

    /** @var list<array{Group,int,ProgressionRule}> */
    private array $rules;

    /** @var array<int,array{Group,int,ProgressionRule}> those that select, by the same numbers */
    private array $selecting;

    /** @var array<int,Finishing> */
    private array $previous;

    /** @var array<Group> the source groups of all rules, by id */
    private array $sources;

    /** @var array<Table> of the source groups, by id */
    private array $tables;

    /** @var Closure(list<TableRow>,list<OrderByHand>):list<TableRow> ranks rows of different groups */
    private Closure $across;

    /** @var list<OrderByHand> those across groups that count */
    private array $orders;

    /** @var Closure(TableRow...):list<TableRow> ranks rows of different groups, then by the orders by hand */
    private Closure $ordered;

    /** @var Closure(TableRow...):list<TableRow> ranks rows of different groups without the orders by hand */
    private Closure $plain;

    /** @var array<true> who is in an order by hand across groups, by the object of the entrant */
    private array $inOrders;

    /**
     * The application may change the ids of its objects, so the ids from the start are found by the object.
     *
     * @var array<int,int|string>
     */
    private array $idOf;

    /**
     * @param Lineups                                                  $lineups  who has each spot before the round is finished
     * @param list<Entry>                                              $changes  what was done by hand, which says who has left
     * @param Closure(array<Group>,bool):array<Table>                  $byHand   tables of groups, by id, with their orders by
     *                                                                           hand or without them
     * @param Closure(list<TableRow>,list<OrderByHand>):list<TableRow> $across   ranks rows of different groups of the round
     * @param list<OrderByHand>                                        $orders   those across groups that count
     * @param array<int,Finishing>                                     $previous the rounds finished before, by their index
     * @param null|array<int,true>                                     $gone     who left during the round, by the object of
     *                                                                           the entrant; without it everyone who has left
     * @param array<int,list<int|string>>                              $decided  whom rules move without selecting, by their
     *                                                                           place among the rules of the round
     */
    public function __construct(
        private Plan $plan,
        private int $round,
        private Lineups $lineups,
        private array $changes,
        private Closure $byHand,
        Closure $across,
        array $orders,
        array $previous,
        private ?array $gone = null,
        private array $decided = [],
    ) {
        $this->previous = $previous;
        $this->rules = $plan->progressions->rulesAfter($round);
        $this->selecting = array_diff_key($this->rules, $decided);
        $sources = $idOf = [];
        foreach ($this->rules as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                if (isset($sources[$source->id])) {
                    continue;
                }
                // The group of the plan, the rule can hold another object of it
                $sources[$source->id] = $source = $plan->groups[$source->id];
                foreach ($lineups->known($source->id) as $id) {
                    $idOf[spl_object_id($plan->entrant($id))] = $id;
                }
            }
        }
        $this->sources = $sources;
        $this->idOf = $idOf;
        // The rules don't see those who have left, so the next ones move on
        $this->tables = array_map(static fn (Table $table) : Table => $table->standing($gone), $byHand($sources, true));
        $this->across = $across;
        $this->orders = $orders;
        $this->ordered = static fn (TableRow ...$rows) : array => $across(array_values($rows), $orders);
        $this->plain = static fn (TableRow ...$rows) : array => $across(array_values($rows), []);
        $inOrders = [];
        foreach ($orders as $order) {
            foreach ($order->entrants as $entrant) {
                $inOrders[spl_object_id($entrant)] = true;
            }
        }
        $this->inOrders = $inOrders;
    }

    /**
     * Who moves after a finished round, some of whose entrants have left since. Those have finished the round, so they
     * stay where they are in its tables, and a spot is never given to one of them: a rule that would give them one takes
     * the next in the table instead. Only who already holds a spot by a rule keeps it, as long as the table still says
     * so, because they moved on before they left.
     *
     * @param array<int,true>             $left  who has left since, by the object of the entrant
     * @param array<int,list<int|string>> $holds whom each rule has moved, by its place among the rules of the round
     *
     * @return self this one, whose tables and decided rules say who moves if they hadn't left, or one that takes that
     *              into account
     */
    public function keeping(array $left, array $holds) : self {
        $picks = [] === $left ? null : $this->selected();
        if (!is_array($picks)) {
            return $this;
        }
        // Every selection tried takes from the same tables, which are made once
        $made = [];
        $byHand = function (array $groups, bool $hand) use (&$made) : array {
            return $made[(int) $hand] ??= ($this->byHand)($this->sources, $hand);
        };
        $held = array_map($this->objects(...), $holds);
        $full = array_map($this->objects(...), $picks);
        $gone = $this->gone ?? [];

        // The rules that can't take whom the tables say with everybody in them, and who is out of the tables for them
        $out = $gone;
        $shifted = [];
        do {
            $selection = $this->with($byHand, $out, $this->decided);
            $current = $selection->selected();
            if (!is_array($current)) {
                return $selection;
            }
            $current = array_map($this->objects(...), $current);
            $before = [count($out), count($shifted)];
            $taken = [];
            foreach (array_keys($shifted) as $n) {
                $taken += array_diff_key($current[$n], $full[$n]);
            }
            foreach (array_keys(array_diff_key($full, $this->decided)) as $n) {
                // Who the rule would be given although they've left
                $departed = array_diff_key(array_intersect_key($full[$n], $left), $held[$n] ?? []);
                if (isset($shifted[$n]) || [] !== $departed || [] !== array_intersect_key($full[$n], $taken)) {
                    $shifted[$n] = true;
                    $out += $departed + array_diff_key(array_intersect_key($current[$n], $left), $held[$n] ?? []);
                }
            }
        } while ($before !== [count($out), count($shifted)]);

        // Who holds nothing is left out where that changes nobody's spot, so that no tie with them has to be settled
        $holding = [] === $held ? [] : array_replace([], ...array_values($held));
        foreach (array_keys(array_diff_key($left, $holding, $out)) as $one) {
            $without = $this->with($byHand, $out + [$one => true], $this->decided)->selected();
            if (is_array($without) && array_map($this->objects(...), $without) === $current) {
                $out[$one] = true;
            }
        }

        $decided = $this->decided;
        foreach ($this->rules as $n => [, , $rule]) {
            if (isset($decided[$n]) || $full[$n] === $current[$n]) {
                continue;
            }
            // The other rules stay with what the tables say with everybody in them, also where leaving some out moves
            // places
            $rest = $rule instanceof Rest;
            if (!$rest && !isset($shifted[$n])) {
                $decided[$n] = $picks[$n];

                continue;
            }
            // Who the table still gives the rule keeps it, also if they're out of the tables because of another one
            $stays = array_intersect_key($full[$n], $left, $held[$n] ?? []);
            if ([] === array_diff_key($stays, $current[$n])) {
                continue;
            }
            $keep = $stays + $current[$n];
            if (!$rest) {
                $keep = array_slice($keep, 0, max(count($stays), count($current[$n])), true);
            }
            $decided[$n] = array_map(fn (int $object) : int|string => $this->idOf[$object], array_keys($keep));
        }

        return $this->with($byHand, $out, $decided);
    }

    /**
     * @param Closure(array<Group>,bool):array<Table> $byHand
     * @param array<int,true>                         $gone
     * @param array<int,list<int|string>>             $decided
     */
    private function with(Closure $byHand, array $gone, array $decided) : self {
        return new self(
            $this->plan,
            $this->round,
            $this->lineups,
            $this->changes,
            $byHand,
            $this->across,
            $this->orders,
            $this->previous,
            $gone,
            $decided,
        );
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int,true> by the object of the entrant, in their order
     */
    private function objects(array $ids) : array {
        $objects = [];
        foreach ($ids as $id) {
            $objects[spl_object_id($this->plan->entrant($id))] = true;
        }

        return $objects;
    }

    /**
     * @return list<list<int|string>>|Problem who the tables move for each rule as they are, ties in the order of the
     *                                        seeding, without any check of who that puts where; or what's wrong
     */
    public function selected() : array|Problem {
        return $this->moved(new Ordering($this->tables, $this->ordered));
    }

    /**
     * @throws CannotFinishRoundException if a tie decides who moves on or into which group, if a rule selects
     *                                    something impossible or if an entrant would be in a later round twice
     */
    public function finish() : Finishing {
        $now = new Ordering($this->tables, $this->ordered);
        $moved = $this->possible($now);
        if ($moved instanceof Problem) {
            throw $this->refusedAsTheyAre($moved);
        }
        $members = $this->members($moved);
        $ties = [];

        // Level neighbours the other way round: the plainest way to see a tie, and who moves in another order
        foreach ($this->tables as $id => $table) {
            foreach (self::levels($table->rows) as [$i, $level]) {
                $tie = new Tie($this->sources[$id]->id, $level);
                $tables = [$id => new Table($table->exchanged($i - 1, $i))] + $this->tables;
                $after = $this->moved(new Ordering($tables, $this->ordered), $moved, $tie->group);
                $this->refuseDeciding($tie, $after, $members);
                if ($after !== $moved) {
                    $ties[serialize([$tie->group, $this->ids($tie)])] = [$tie->group, $this->ids($tie)];
                }
            }
        }
        foreach ($this->compared($this->tables, $this->ordered) as $rows) {
            foreach (self::levels($rows) as [$i, $level]) {
                $tie = new Tie(null, $level);
                $across = $this->exchanging($rows[$i - 1]->entrant, $rows[$i]->entrant);
                $after = $this->moved(new Ordering($this->tables, $across), $moved, acrossChanged: true);
                $this->refuseDeciding($tie, $after, $members);
                if ($after !== $moved) {
                    $ties[serialize([null, $this->ids($tie)])] = [null, $this->ids($tie)];
                }
            }
        }
        // Changes of several ties together
        $tie = $this->isOfTheLibrary() ? $this->tieOfAMember() : $this->tieOfAnOrder($members);
        if (null !== $tie) {
            throw $this->refusedByTie($tie);
        }

        return new Finishing($moved, array_values($ties));
    }

    /**
     * @return bool whether all that selects is the library's, so what it does is known
     */
    private function isOfTheLibrary() : bool {
        return array_all($this->rules, static fn (array $rule) : bool => Rules::isBuiltIn($rule[2]))
            && array_all($this->plan->rankingRules, Rules::isBuiltIn(...));
    }

    /**
     * For rules of the library: a tie because of which somebody can get into other groups than now.
     */
    private function tieOfAMember() : ?Tie {
        $level = false;
        foreach ($this->tables as $table) {
            $level = $level || [] !== $table->ties();
        }
        foreach ($this->compared($this->tables, $this->ordered) as $rows) {
            $level = $level || [] !== new Table($rows)->ties();
        }
        if (!$level) {
            return null;
        }
        $extremes = [];
        foreach ($this->tables as $id => $table) {
            $source = $this->sources[$id];
            // Every position, with the positions of its tie that no rule tells apart, one of each kind
            $places = array_map(static fn (int $position) : array => [$position], array_keys($table->rows));
            foreach (self::blocks($table->rows) as [$start, $size]) {
                $kinds = [];
                for ($place = $start; $place < $start + $size; ++$place) {
                    $kinds[serialize($this->rulesAt($source, $place))] ??= $place;
                }
                for ($position = $start; $position < $start + $size; ++$position) {
                    $places[$position] = array_values($kinds);
                }
            }
            foreach ($table->rows as $position => $row) {
                $into = $this->into($row->entrant, $source, new Ordering($this->tables, $this->ordered));
                foreach ($places[$position] as $place) {
                    $tie = $this->tieOfThePlace($row->entrant, $source, $position, $place, $into, $extremes);
                    if (null !== $tie) {
                        return $tie;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param int                        $position where the entrant is in the table of the group
     * @param int                        $place    another position of their tie, or the same one
     * @param array<true>                $into     the groups they get into now
     * @param array<list<list<Entrant>>> $extremes see extreme()
     */
    private function tieOfThePlace(
        Entrant $entrant,
        Group $source,
        int $position,
        int $place,
        array $into,
        array &$extremes,
    ) : ?Tie {
        $compared = array_any(
            $this->rulesAt($source, $place),
            fn (int $n) : bool => $this->rules[$n][2] instanceof BestAcross,
        );
        foreach ($compared ? [true, false] : [true] as $favoured) {
            $ordering = $this->placed($entrant, $source, $position, $place, $favoured, $this->ordered, $extremes);
            if ($this->into($entrant, $source, $ordering) === $into) {
                continue;
            }

            $tie = $this->decidingTie(
                $this->tables,
                $ordering,
                fn (Ordering $other) : bool => $this->into($entrant, $source, $other) !== $into,
            );
            if (null !== $tie && $this->isSettleable($tie)) {
                return $tie;
            }
        }

        return null;
    }

    /**
     * The ordering in which the entrant is at the place of their tie, and the groups compared there have the worst of
     * their tie at it, or the best one if the entrant isn't favoured.
     *
     * @param array<list<list<Entrant>>> $extremes see extreme()
     */
    private function placed(
        Entrant $entrant,
        Group $source,
        int $position,
        int $place,
        bool $favoured,
        Closure $across,
        array &$extremes,
    ) : Ordering {
        $tables = $this->tables;
        if ($position !== $place) {
            $tables[$source->id] = new Table($tables[$source->id]->exchanged($position, $place));
        }
        foreach ($this->rulesAt($source, $place) as $n) {
            $rule = $this->rules[$n][2];
            if (!$rule instanceof BestAcross) {
                continue;
            }
            foreach ($rule->from as $other) {
                if ($other->id === $source->id) {
                    continue;
                }
                $occupant = $this->extreme($other, $place, !$favoured, $extremes);
                if (null === $occupant) {
                    continue;
                }
                $rows = $this->tables[$other->id]->rows;
                $at = (int) array_search($occupant, array_column($rows, 'entrant'), true);
                if ($at !== $place) {
                    $tables[$other->id] = new Table($this->tables[$other->id]->exchanged($at, $place));
                }
            }
        }

        return new Ordering($tables, self::putting($entrant, $favoured, $across));
    }

    /**
     * @param array<list<list<Entrant>>> $extremes the worst and the best ones at each place, found so far
     *
     * @return null|Entrant who of those level at the place is the best or the worst across groups, null if nobody is
     *                      level there
     */
    private function extreme(Group $group, int $place, bool $best, array &$extremes) : ?Entrant {
        $rows = $this->tables[$group->id]->rows;
        if (!isset($rows[$place])) {
            return null;
        }
        $key = serialize([$group->id, $rows[$place]->rank]);
        if (!isset($extremes[$key])) {
            $block = array_values(array_filter($rows, static fn (TableRow $row) : bool => $row->rank === $rows[$place]->rank));
            if (count($block) < 2) {
                return null;
            }
            $ranked = ($this->plain)(...$block);
            $worstFirst = $ranked[count($ranked) - 1]->rank;
            $extremes[$key] = [
                array_column(array_filter($ranked, static fn (TableRow $row) : bool => $row->rank === $worstFirst), 'entrant'),
                array_column(array_filter($ranked, static fn (TableRow $row) : bool => 1 === $row->rank), 'entrant'),
            ];
        }
        $candidates = $extremes[$key][(int) $best];
        // An order by hand across groups only helps against somebody who isn't in it
        $chosen = array_find($candidates, fn (Entrant $one) : bool => isset($this->inOrders[spl_object_id($one)]) === $best);

        return $chosen ?? $candidates[0];
    }

    /**
     * @return list<int> the rules that take from a place of the group's table: by rank, alone or across groups
     */
    private function rulesAt(Group $group, int $place) : array {
        $at = [];
        foreach ($this->selecting as $n => [, , $rule]) {
            if (
                ($rule instanceof Best && $rule->from->id === $group->id && $place >= $rule->first - 1 && $place < $rule->first - 1 + $rule->count)
                || ($rule instanceof BestAcross && $place === $rule->rank - 1 && $group->isAmong($rule->from))
            ) {
                $at[] = $n;
            }
        }

        return $at;
    }

    /**
     * For rules of the library: the groups that the entrant of a source group gets into.
     *
     * @return array<true> by the id of the group
     */
    private function into(Entrant $entrant, Group $source, Ordering $ordering) : array {
        $place = (int) array_search($entrant, array_column($ordering->tables[$source->id]->rows, 'entrant'), true);
        $into = [];
        foreach ($this->selecting as $n => [$group, , $rule]) {
            if (
                $rule instanceof Rest
                || !$source->isAmong($rule->sources())
                || ($rule instanceof BestAcross && $rule->rank - 1 !== $place)
            ) {
                continue;
            }
            if (in_array($entrant, $rule->select($this->tablesOf($rule, $ordering->tables, $ordering->acrossFor($n))), true)) {
                $into[$group->id] = true;
            }
        }
        if ([] === $into) {
            foreach ($this->rules as [$group, , $rule]) {
                if ($rule instanceof Rest && $rule->takesFrom($source)) {
                    $into[$group->id] = true;
                }
            }
        }

        return $into;
    }

    /**
     * For rules of the application: a tie because of which another order gives other members.
     *
     * @param array<array<true>> $members who moves where now
     */
    private function tieOfAnOrder(array $members) : ?Tie {
        $differs = fn (Ordering $ordering) : bool => $this->differs($this->moved($ordering), $members);
        foreach ($this->orderings($this->tables, $this->ordered) as $ordering) {
            if ($differs($ordering)) {
                $tie = $this->decidingTie($this->tables, $ordering, $differs);
                if (null !== $tie && $this->isSettleable($tie)) {
                    return $tie;
                }
            }
        }

        return null;
    }

    /**
     * Why the round can't be filled as the tables are. If another order of level entrants can, even against an order by
     * hand, that tie is named.
     */
    private function refusedAsTheyAre(Problem $problem) : CannotFinishRoundException {
        $gone = $this->gone;
        $tables = array_map(static fn (Table $table) : Table => $table->standing($gone), ($this->byHand)($this->sources, false));
        $works = fn (Ordering $ordering) : bool => is_array($this->possible($ordering));
        // First the orders of the groups are kept, then the orders across groups, and then neither
        $orderings = (function () use ($tables) : Generator {
            foreach ([[$this->tables, $this->plain], [$tables, $this->ordered], [$tables, $this->plain]] as [$from, $across]) {
                yield new Ordering($from, $across);

                yield from $this->orderings($from, $across);
            }
        })();
        foreach ($orderings as $ordering) {
            $ordering = $this->asByHand($ordering);
            if (!$works($ordering)) {
                continue;
            }
            $tie = $this->decidingTie($tables, $ordering, $works);
            // An order across groups that was set for other places of the tables can't be taken back, and if it can't
            // be set differently either, something else has to change
            if (null !== $tie && (!$this->isOrdered($tie) || $this->isSettleable($tie))) {
                return $this->refusedByTie($tie, " In this order {$problem->message}");
            }
        }

        // Nothing about the results can change this, only the plan of what comes after
        $way = FinishRefusal::EntrantTwice === $problem->refusal
            ? ' Change the rules of the rounds ahead with changePlan(), so that only one of them takes the entrant; a '
              . 'round that has started is first reopened with reopenRound().'
            : '';

        return $this->refused($problem->message . $way, $problem->refusal, groups: $problem->groups, entrants: $problem->entrants);
    }

    /**
     * Only an order by hand can change a table, and it leaves nobody level: a condition on the rank, which takes level
     * entrants together, tells them apart then.
     *
     * @return Ordering with every group that isn't as now ordered by hand
     */
    private function asByHand(Ordering $ordering) : Ordering {
        $tables = [];
        foreach ($ordering->tables as $id => $table) {
            $tables[$id] = $table === $this->tables[$id] ? $table : $table->apart();
        }

        return new Ordering($tables, $ordering->across, $ordering->own);
    }

    /**
     * @return bool whether it's a tie across groups that has an order by hand
     */
    private function isOrdered(Tie $tie) : bool {
        return null === $tie->group && array_any($this->orders, static fn (OrderByHand $order) : bool => $order->isFor($tie->entrants));
    }

    /**
     * Whether an order by hand of the tie can lead to a finished round. A tie of a group always can, as its order can
     * be the one the table has. Across groups, rules that compare the same entrants can put them in other orders, as
     * the groups of the rules differ in order, while an order by hand is the same for all of them. If every such order
     * makes a rule select something impossible, the organiser has nothing to decide, and the order of the seeding
     * counts.
     */
    private function isSettleable(Tie $tie) : bool {
        if (null !== $tie->group) {
            return true;
        }
        $orders = array_values(
            array_filter($this->orders, static fn (OrderByHand $order) : bool => !$order->isFor($tie->entrants))
        );
        $across = fn (TableRow ...$rows) : array => ($this->across)(array_values($rows), $orders);
        foreach ($this->candidates($tie->entrants) as $order) {
            if (is_array($this->possible(new Ordering($this->tables, $this->ordering($order, $orders))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Entrant> $entrants level across groups
     *
     * @return Generator<int,list<Entrant>> the orders of them that are worth trying: all of them, or of a tie with more
     *                                      orders than self::EVERY_ORDER those with each of them first and last
     */
    private function candidates(array $entrants) : Generator {
        // As they are is the likeliest one to work
        yield $entrants;

        $count = 1;
        for ($i = 2; $i <= count($entrants) && $count <= self::EVERY_ORDER; ++$i) {
            $count *= $i;
        }
        if ($count <= self::EVERY_ORDER) {
            yield from self::permutations($entrants);

            return;
        }
        foreach ($entrants as $one) {
            $others = array_values(array_filter($entrants, static fn (Entrant $other) : bool => $other !== $one));

            yield [$one, ...$others];

            yield [...$others, $one];
        }
    }

    /**
     * @param list<Entrant>     $entrants level across groups, best first
     * @param list<OrderByHand> $orders   the other orders that count
     *
     * @return Closure(TableRow...):list<TableRow> ranks across groups as it would with an order by hand of them, which
     *                                             also orders a smaller tie of them, but not a larger one
     */
    private function ordering(array $entrants, array $orders) : Closure {
        $orders[] = new OrderByHand(
            null,
            $entrants,
            'tried',
            array_map(fn (Entrant $entrant) : int|string => $this->idOf[spl_object_id($entrant)], $entrants),
            $this->round,
        );
        // Those of fewer entrants first, as the orders that count are given
        usort($orders, static fn (OrderByHand $a, OrderByHand $b) : int => count($a->entrants) <=> count($b->entrants));

        return fn (TableRow ...$rows) : array => ($this->across)(array_values($rows), $orders);
    }

    /**
     * The one tie to settle of an ordering that makes a difference: first one that's still needed without all the
     * others, of a group if there is one.
     *
     * @param array<Table>           $blocks  tables in which the tie is still there
     * @param Closure(Ordering):bool $differs whether an ordering makes the difference
     *
     * @return null|Tie null if the ordering differs by no tie that could be named
     */
    private function decidingTie(array $blocks, Ordering $ordering, Closure $differs) : ?Tie {
        $tables = $ordering->tables;
        foreach ($tables as $id => $table) {
            if ($table !== $this->tables[$id]) {
                $reverted = [$id => $this->tables[$id]] + $tables;
                if ($differs(new Ordering($reverted, $ordering->across, $ordering->own))) {
                    $tables = $reverted;
                }
            }
        }
        foreach ($tables as $id => $table) {
            if ($table === $this->tables[$id]) {
                continue;
            }
            foreach ($blocks[$id]->rows as $i => $row) {
                $now = $this->tables[$id]->rows[$i];
                // An order by hand can keep everyone in place and still tell level entrants apart
                if ($now->entrant !== $table->rows[$i]->entrant || $now->rank !== $table->rows[$i]->rank) {
                    return new Tie(
                        $this->sources[$id]->id,
                        array_column(
                            array_filter($blocks[$id]->rows, static fn (TableRow $other) : bool => $other->rank === $row->rank),
                            'entrant',
                        ),
                    );
                }
            }
        }

        // Only the order across groups is left. It's kept for every rule that the difference doesn't need another one of
        $own = $ordering->own;
        foreach ($this->selecting as $n => [, , $rule]) {
            $kept = [$n => $this->ordered] + $own;
            if ($rule instanceof BestAcross && $differs(new Ordering($tables, $ordering->across, $kept))) {
                $own = $kept;
            }
        }
        $ordering = new Ordering($tables, $ordering->across, $own);
        foreach ($this->selecting as $n => [, , $rule]) {
            if (!$rule instanceof BestAcross) {
                continue;
            }
            $now = $rule->select($this->tablesOf($rule, $this->tables, $this->ordered));
            $other = $rule->select($this->tablesOf($rule, $this->tables, $ordering->acrossFor($n)));
            $changed = [...array_udiff($now, $other, self::byObject(...)), ...array_udiff($other, $now, self::byObject(...))];
            if ([] === $changed) {
                continue;
            }
            foreach (new Table($rule->compared($this->tablesOf($rule, $this->tables, $this->plain)))->ties() as $level) {
                if (in_array($changed[0], $level, true)) {
                    return new Tie(null, $level);
                }
            }
        }

        return null;
    }

    /**
     * Other orders of those who are level, the plainest first.
     *
     * @param array<Table>                        $tables
     * @param Closure(TableRow...):list<TableRow> $across
     *
     * @return Generator<int,Ordering>
     */
    private function orderings(array $tables, Closure $across) : Generator {
        // Two level entrants of a group the other way round
        foreach ($tables as $id => $table) {
            foreach (self::blocks($table->rows) as [$start, $size]) {
                for ($a = $start; $a < $start + $size; ++$a) {
                    $last = $size > self::LARGE_TIE ? min($a + 1, $start + $size - 1) : $start + $size - 1;
                    for ($b = $a + 1; $b <= $last; ++$b) {
                        yield new Ordering([$id => new Table($table->exchanged($a, $b))] + $tables, $across);
                    }
                }
            }
        }
        // Everyone who is compared across groups, first and last of those who are level there
        foreach ($this->compared($tables, $across) as $rows) {
            foreach ($rows as $row) {
                yield new Ordering($tables, self::putting($row->entrant, true, $across));

                yield new Ordering($tables, self::putting($row->entrant, false, $across));
            }
        }
        // Everyone at every place of their tie
        $extremes = [];
        foreach ($this->tables as $id => $table) {
            foreach (self::blocks($table->rows) as [$start, $size]) {
                if ($size > self::LARGE_TIE) {
                    continue;
                }
                for ($position = $start; $position < $start + $size; ++$position) {
                    for ($place = $start; $place < $start + $size; ++$place) {
                        foreach ([true, false] as $favoured) {
                            $entrant = $table->rows[$position]->entrant;

                            yield $this->placed($entrant, $this->sources[$id], $position, $place, $favoured, $across, $extremes);
                        }
                    }
                }
            }
        }

        yield from $this->everyOrder($tables, $across);
    }

    /**
     * Every order of the level entrants of all groups, and with each every order of those who are level across groups at
     * the last place a rule takes, up to self::EVERY_ORDER of them. Rules that compare the same level entrants order them
     * alike, as an order by hand would. If the groups alone have more orders than that, they stay as they are, and only
     * the orders across groups are tried.
     *
     * @param array<Table>                        $tables
     * @param Closure(TableRow...):list<TableRow> $across
     *
     * @return Generator<int,Ordering>
     */
    private function everyOrder(array $tables, Closure $across) : Generator {
        $count = 1;
        $blocks = [];
        foreach ($tables as $id => $table) {
            foreach (self::blocks($table->rows) as [$start, $size]) {
                for ($i = 2; $i <= $size && $count <= self::EVERY_ORDER; ++$i) {
                    $count *= $i;
                }
                $blocks[] = [$id, $start, $size];
            }
        }
        if ($count > self::EVERY_ORDER) {
            $blocks = [];
        }

        $left = self::EVERY_ORDER;
        foreach (self::orders($tables, $blocks) as $ordered) {
            // Those who are level at the last place of a rule, and the rules that compare them
            $levels = $rulesOf = [];
            foreach ($this->rules as $n => [, , $rule]) {
                if (!$rule instanceof BestAcross) {
                    continue;
                }
                $rows = $rule->compared($this->tablesOf($rule, $ordered, $across));
                if (count($rows) <= $rule->count || $rows[$rule->count - 1]->rank !== $rows[$rule->count]->rank) {
                    continue;
                }
                $rank = $rows[$rule->count]->rank;
                $level = array_column(array_filter($rows, static fn (TableRow $row) : bool => $row->rank === $rank), 'entrant');
                $same = array_map(spl_object_id(...), $level);
                sort($same);
                $key = implode(' ', $same);
                $levels[$key] = $level;
                $rulesOf[$key][] = $n;
            }
            $choices = [[]];
            foreach ($levels as $key => $level) {
                $next = [];
                foreach (self::permutations($level) as $permutation) {
                    $arranged = $this->arranging($permutation, $across);
                    foreach ($choices as $own) {
                        foreach ($rulesOf[$key] as $n) {
                            $own[$n] = $arranged;
                        }
                        $next[] = $own;
                        if (count($next) > $left) {
                            break 2;
                        }
                    }
                }
                $choices = $next;
            }
            foreach ($choices as $own) {
                if (0 === $left--) {
                    return;
                }

                yield new Ordering($ordered, $across, $own);
            }
        }
    }

    /**
     * @param array<Table>                    $tables
     * @param list<array{int|string,int,int}> $blocks the ties of these tables: group, first position and size
     *
     * @return Generator<int,array<Table>> the tables with every order of those ties
     */
    private static function orders(array $tables, array $blocks, int $block = 0) : Generator {
        if (!isset($blocks[$block])) {
            yield $tables;

            return;
        }
        [$id, $start, $size] = $blocks[$block];
        foreach (self::orders($tables, $blocks, $block + 1) as $others) {
            yield from self::arrangements($others, $id, $start, $start + $size);
        }
    }

    /**
     * @param array<Table> $tables
     *
     * @return Generator<int,array<Table>> the tables with every order of the positions from $start to before $end of one
     */
    private static function arrangements(array $tables, int|string $id, int $start, int $end) : Generator {
        if ($start >= $end - 1) {
            yield $tables;

            return;
        }
        for ($first = $start; $first < $end; ++$first) {
            $next = $first === $start ? $tables : [$id => new Table($tables[$id]->exchanged($start, $first))] + $tables;

            yield from self::arrangements($next, $id, $start + 1, $end);
        }
    }

    /**
     * @param list<Entrant> $entrants
     *
     * @return Generator<int,list<Entrant>> every order of them
     */
    private static function permutations(array $entrants) : Generator {
        if (count($entrants) < 2) {
            yield $entrants;

            return;
        }
        foreach ($entrants as $i => $first) {
            $others = $entrants;
            array_splice($others, $i, 1);
            foreach (self::permutations($others) as $permutation) {
                yield [$first, ...$permutation];
            }
        }
    }

    /**
     * Who every rule moves, if that can be done: every rule selects something possible and nobody would be in a later
     * round twice.
     *
     * @return list<list<int|string>>|Problem who moves for each rule, or what's wrong
     */
    private function possible(Ordering $ordering) : array|Problem {
        $moved = $this->moved($ordering);
        if ($moved instanceof Problem) {
            return $moved;
        }
        $lineups = new Lineups($this->plan, $this->previous + [$this->round => new Finishing($moved, [])], $this->changes)->byGroup;

        $twice = Finishing::duplicate($lineups, $this->plan);
        if (null === $twice) {
            return $moved;
        }
        [, $id, $first, $second] = $twice;

        return new Problem(
            (string) Finishing::twice($this->plan, $lineups),
            FinishRefusal::EntrantTwice,
            [$first, $second],
            [$id],
        );
    }

    /**
     * Who every rule moves. After a change only the rules that it can reach select again.
     *
     * @param null|list<list<int|string>> $before        what was selected without the change
     * @param null|int|string             $changed       the group with another table
     * @param bool                        $acrossChanged whether the order across groups changed
     *
     * @return list<list<int|string>>|Problem for each rule, or what's wrong
     */
    private function moved(
        Ordering $ordering,
        ?array $before = null,
        int|string|null $changed = null,
        bool $acrossChanged = false,
    ) : array|Problem {
        $moved = $rests = $taken = $into = [];
        foreach ($this->rules as $n => [$group, , $rule]) {
            if ($rule instanceof Rest) {
                $rests[] = $n;
                $moved[] = [];

                continue;
            }
            $unchanged = null !== $before
                && (null === $changed || !array_any($rule->sources(), static fn (Group $source) : bool => $source->id === $changed))
                && !($acrossChanged && $rule instanceof BestAcross);
            $ids = $this->decided[$n] ?? ($unchanged ? $before[$n] : $this->select($n, $ordering));
            if ($ids instanceof Problem) {
                return $ids;
            }
            $moved[] = $ids;
            $round = $this->plan->roundOf($group->id);
            foreach ($ids as $id) {
                $other = $into[$round][$id] ?? null;
                if (null !== $other) {
                    return new Problem(
                        sprintf(
                            'the entrant %s would move into %s twice%s.',
                            Id::shown($id),
                            $other === $group->id ? 'group ' . Id::shown($group->id) : $this->plan->roundName($round),
                            $other === $group->id
                                ? ''
                                : sprintf(', into group %s and into group %s', Id::shown($other), Id::shown($group->id)),
                        ),
                        FinishRefusal::EntrantTwice,
                        $other === $group->id ? [$group->id] : [$other, $group->id],
                        [$id],
                    );
                }
                $into[$round][$id] = $group->id;
                $taken[spl_object_id($this->plan->entrant($id))] = true;
            }
        }
        foreach ($rests as $n) {
            $ids = $this->decided[$n] ?? $this->select($n, $ordering, $taken);
            if ($ids instanceof Problem) {
                return $ids;
            }
            $moved[$n] = $ids;
        }

        return $moved;
    }

    /**
     * What one rule selects, checked: an own rule can give back anything.
     *
     * @param array<true> $taken those the other rules take, only for the rest
     *
     * @return list<int|string>|Problem the ids, or what's wrong with them
     */
    private function select(int $n, Ordering $ordering, array $taken = []) : array|Problem {
        [$group, $entry, $rule] = $this->rules[$n];
        $allowed = [];
        foreach ($rule->sources() as $source) {
            foreach ($this->lineups->known($source->id) as $id) {
                if (!$this->lineups->departures->hasWithdrawnDuring($id, $this->round)) {
                    $allowed[$id] = $id;
                }
            }
        }

        $ids = $wrong = [];
        $problem = null;
        foreach ($rule->select($this->tablesOf($rule, $ordering->tables, $ordering->acrossFor($n), $taken)) as $entrant) {
            // An own rule may give back another object with the id of an entrant
            $id = $this->idOf[spl_object_id($entrant)] ?? $entrant->id();
            $found = match (true) {
                ($allowed[$id] ?? null) !== $id => sprintf('%s, who is in none of its source groups', Id::shown($id)),
                in_array($id, $ids, true)       => sprintf('%s twice', Id::shown($id)),
                default                         => null,
            };
            if (null !== $found) {
                $problem ??= $found;
                $wrong[] = $id;
            }
            $ids[] = $id;
        }
        $count = $this->plan->progressions->count($group, $entry);
        $most = $count ?? $rule->count();
        if (null === $problem && null !== $count && count($ids) !== $count && (count($ids) > $count || !$this->isShort($rule))) {
            $problem = sprintf('%d entrants instead of %d', count($ids), $count);
        } elseif (null === $problem && null !== $most && count($ids) > $most) {
            $problem = sprintf('%d entrants, more than its %d', count($ids), $most);
        }

        return null === $problem ? $ids : new Problem(
            sprintf('the rule %s of group %s moved %s.', var_export($rule::type(), true), Id::shown($group->id), $problem),
            FinishRefusal::ImpossibleSelection,
            [$group->id],
            $wrong,
        );
    }

    /**
     * Whether a source of the rule has fewer to choose from than it has spots, as entrants have left or spots stayed
     * empty. Then the rule may move fewer, and the places it can't fill stay empty.
     */
    private function isShort(ProgressionRule $rule) : bool {
        return array_any(
            $rule->sources(),
            fn (Group $source) : bool => count($this->tables[$source->id]->rows) < count($this->lineups->byGroup[$source->id]),
        );
    }

    /**
     * @param array<Table>                        $tables of the sources of all rules
     * @param Closure(TableRow...):list<TableRow> $across
     * @param array<true>                         $taken  by the object of the entrant
     */
    private function tablesOf(ProgressionRule $rule, array $tables, Closure $across, array $taken = []) : Tables {
        $own = [];
        foreach ($rule->sources() as $source) {
            $own[$source->id] = $tables[$source->id];
        }

        return new Tables($own, $across, $taken);
    }

    /**
     * @param array<Table>                        $tables
     * @param Closure(TableRow...):list<TableRow> $across
     *
     * @return list<list<TableRow>> what each rule that compares across groups has ranked
     */
    private function compared(array $tables, Closure $across) : array {
        $compared = [];
        foreach ($this->rules as [, , $rule]) {
            if ($rule instanceof BestAcross) {
                $compared[] = $rule->compared($this->tablesOf($rule, $tables, $across));
            }
        }

        return $compared;
    }

    /**
     * @param Closure(TableRow...):list<TableRow> $across
     *
     * @return Closure(TableRow...):list<TableRow> the same ranking, with this one first or last among those who are
     *                                             level
     */
    private static function putting(Entrant $entrant, bool $first, Closure $across) : Closure {
        return static function (TableRow ...$rows) use ($entrant, $first, $across) : array {
            // Those who stay level keep the order they come in
            $put = static fn (TableRow $row) : int => ($row->entrant === $entrant) === $first ? 0 : 1;
            usort($rows, static fn (TableRow $a, TableRow $b) : int => $put($a) <=> $put($b));

            return $across(...$rows);
        };
    }

    /**
     * @param list<Entrant>                       $order  some of those who are compared
     * @param Closure(TableRow...):list<TableRow> $across
     *
     * @return Closure(TableRow...):list<TableRow> ranks across groups with these in this order where they're level
     */
    private function arranging(array $order, Closure $across) : Closure {
        return static function (TableRow ...$rows) use ($order, $across) : array {
            // They take each other's places in the rows, which those who stay level keep
            $places = $own = [];
            foreach ($rows as $place => $row) {
                $at = array_search($row->entrant, $order, true);
                if (false !== $at) {
                    $places[] = $place;
                    $own[$at] = $row;
                }
            }
            ksort($own);
            foreach (array_values($own) as $i => $row) {
                $rows[$places[$i]] = $row;
            }

            return $across(...$rows);
        };
    }

    /**
     * @return Closure(TableRow...):list<TableRow> ranks across groups with two level ones the other way round
     */
    private function exchanging(Entrant $one, Entrant $other) : Closure {
        $ranked = $this->ordered;

        return static function (TableRow ...$rows) use ($one, $other, $ranked) : array {
            $rows = $ranked(...$rows);
            $entrants = array_column($rows, 'entrant');
            $a = array_search($one, $entrants, true);
            $b = array_search($other, $entrants, true);

            return false !== $a && false !== $b && $rows[$a]->rank === $rows[$b]->rank
                ? new Table($rows)->exchanged($a, $b)
                : $rows;
        };
    }

    /**
     * @param list<list<int|string>> $moved
     *
     * @return array<array<true>> who moves into each group, whatever the order
     */
    private function members(array $moved) : array {
        $members = [];
        foreach ($this->rules as $n => [$group]) {
            $members[$group->id] ??= [];
            foreach ($moved[$n] as $id) {
                $members[$group->id][$id] = true;
            }
        }

        return $members;
    }

    /**
     * @param list<list<int|string>>|Problem $after   what is selected with level entrants in another order
     * @param array<array<true>>             $members who moves where otherwise
     */
    private function differs(array|Problem $after, array $members) : bool {
        return $after instanceof Problem || $this->members($after) != $members;
    }

    /**
     * @param list<list<int|string>>|Problem $after
     * @param array<array<true>>             $members
     */
    private function refuseDeciding(Tie $tie, array|Problem $after, array $members) : void {
        if ($this->differs($after, $members) && $this->isSettleable($tie)) {
            throw $this->refusedByTie($tie);
        }
    }

    private function refusedByTie(Tie $tie, string $more = '') : CannotFinishRoundException {
        $names = Id::listed($this->ids($tie));
        $where = null === $tie->group ? 'across groups' : 'in group ' . Id::shown($tie->group);

        $how = null === $tie->group
            ? ' Set their order by hand, ' . OrderByHand::howToOrderAcross($this->plan, $this->round) . '.'
            : ' Set their order with orderByHand(), or add a deciding game with addDecidingGame().';

        return $this->refused(
            "{$names} are level {$where}, and that decides who moves on or into which group.{$more}{$how}",
            FinishRefusal::Tie,
            $tie,
        );
    }

    /**
     * @return list<int|string> the ids of the level entrants
     */
    private function ids(Tie $tie) : array {
        return array_map(fn (Entrant $entrant) : int|string => $this->idOf[spl_object_id($entrant)], $tie->entrants);
    }

    /**
     * @param list<int|string> $groups
     * @param list<int|string> $entrants
     */
    private function refused(
        string $problem,
        FinishRefusal $refusal,
        ?Tie $tie = null,
        array $groups = [],
        array $entrants = [],
    ) : CannotFinishRoundException {
        return new CannotFinishRoundException(
            sprintf("%s can't be finished: %s", ucfirst($this->plan->roundName($this->round)), $problem),
            $refusal,
            tie: $tie,
            groups: $groups,
            entrants: $entrants,
        );
    }

    private static function byObject(Entrant $a, Entrant $b) : int {
        return spl_object_id($a) <=> spl_object_id($b);
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return list<array{int,int}> the first position and the size of every tie
     */
    private static function blocks(array $rows) : array {
        $blocks = [];
        $start = 0;
        for ($i = 1; $i <= count($rows); ++$i) {
            if ($i === count($rows) || $rows[$i]->rank !== $rows[$start]->rank) {
                if ($i - $start > 1) {
                    $blocks[] = [$start, $i - $start];
                }
                $start = $i;
            }
        }

        return $blocks;
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return iterable<array{int,list<Entrant>}> every row that's level with the one above, and all entrants of its rank
     */
    private static function levels(array $rows) : iterable {
        foreach (self::blocks($rows) as [$start, $size]) {
            $level = array_column(array_slice($rows, $start, $size), 'entrant');
            for ($i = $start + 1; $i < $start + $size; ++$i) {
                yield [$i, $level];
            }
        }
    }
}
