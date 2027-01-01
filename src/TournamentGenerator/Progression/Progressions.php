<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OpenGroup;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Round;
use TournamentGenerator\Tournament\Finishing;

/**
 * What the progression rules of a plan mean for its groups: how many move by each rule, who has which spot, and what's
 * certain to be impossible. A plan makes it and refuses what it refuses.
 *
 * A rule, a group or a number of entrants is open if only the results say how many there are.
 *
 * @internal
 */
final readonly class Progressions
{
    /**
     * The rules that select once each round is finished, those with their sources in it: the group that receives, the
     * place of the rule in its entrant list and the rule, in the order of the plan.
     *
     * @var list<list<array{Group,int,ProgressionRule}>>
     */
    private array $rules;

    /** @var array<array<int,null|int>> how many move, null if that's open, by receiving group and place in its list */
    private array $counts;

    /** @var array<array<int,list<OpenSpot>>> by receiving group and place in its list, none for an open rule */
    private array $openSpots;

    /** @var array<null|int> how many entrants a group has, null if that's open, by its id */
    private array $sizes;

    /** @var list<OpenGroup> in the order of the plan */
    public array $openGroups;

    public Waiting $waiting;

    /** @var array<int> the category of every round */
    private array $categoryOf;

    /**
     * @param list<Round>             $rounds
     * @param array<Group>            $groups     all of them, by id
     * @param array<int>              $roundOf    the index of the round of each group, by its id
     * @param list<list<int>>         $categories the rounds of each category
     * @param list<string>            $roundNames what each round is called in messages
     * @param array<list<int|string>> $late       the ids of the late entrants of each group, by its id, in the
     *                                            order they joined
     */
    public function __construct(
        private array $rounds,
        private array $groups,
        private array $roundOf,
        array $categories,
        private array $roundNames,
        private array $late = [],
    ) {
        $categoryOf = [];
        foreach ($categories as $category => $own) {
            foreach ($own as $round) {
                $categoryOf[$round] = $category;
            }
        }
        $this->categoryOf = $categoryOf;
        $rules = array_fill(0, count($rounds), []);
        // Which group takes the rest of a group, by its id
        $rests = [];
        foreach ($rounds as $round) {
            foreach ($round->groups as $group) {
                foreach ($group->entries as $i => $rule) {
                    if (!$rule instanceof ProgressionRule) {
                        continue;
                    }
                    $rules[$this->sourceRound($group, $rule)][] = [$group, $i, $rule];
                    if (!$rule instanceof Rest) {
                        continue;
                    }
                    foreach ($rule->from as $source) {
                        if (isset($rests[$source->id])) {
                            throw new InvalidPlanException(
                                sprintf(
                                    'Group %s takes the rest of group %s, which group %s already takes. A group has '
                                    . 'only one rest.',
                                    Id::shown($group->id),
                                    Id::shown($source->id),
                                    Id::shown($rests[$source->id]),
                                )
                            );
                        }
                        $rests[$source->id] = $group->id;
                    }
                }
            }
        }
        $this->rules = $rules;
        $this->waiting = new Waiting($categories, $rules, $roundOf);

        $counts = $openSpots = $sizes = $open = [];
        foreach ($this->waiting->order as $number) {
            // The rules of its groups have their sources in rounds it waits for, so they're counted by now
            foreach ($rounds[$number]->groups as $group) {
                [$size, $waitsFor] = self::sizeOf($group, $counts, count($late[$group->id] ?? []));
                if ([] !== $waitsFor) {
                    $sizes[$group->id] = null;
                    $open[$group->id] = new OpenGroup(
                        $group,
                        array_map(fn (Group $source) : Group => $this->groups[$source->id], $waitsFor),
                    );

                    continue;
                }
                if ($size < 2) {
                    throw new InvalidPlanException(
                        sprintf('Group %s needs at least two entrants, it has %d.', Id::shown($group->id), $size)
                    );
                }
                $sizes[$group->id] = $size;
            }

            // The rest depends on what the others take, so it comes last
            foreach ($rules[$number] as [$group, $i, $rule]) {
                if (!$rule instanceof Rest) {
                    $count = self::countOf($group, $rule, $sizes);
                    $counts[$group->id][$i] = $count;
                    $openSpots[$group->id][$i] = null === $count ? [] : $this->openSpots($group, $rule, $count);
                }
            }
            foreach ($rules[$number] as [$group, $i, $rule]) {
                if ($rule instanceof Rest) {
                    $count = $this->restCount($group, $rule, $rules[$number], $counts, $openSpots, $sizes);
                    $counts[$group->id][$i] = $count;
                    $openSpots[$group->id][$i] = null === $count ? [] : $this->openSpots($group, $rule, $count);
                }
            }
        }
        $this->counts = $counts;
        $this->openSpots = $openSpots;
        $this->sizes = $sizes;
        $inPlanOrder = [];
        foreach (array_keys($groups) as $id) {
            if (isset($open[$id])) {
                $inPlanOrder[] = $open[$id];
            }
        }
        $this->openGroups = $inPlanOrder;
    }

    /**
     * @return list<array{Group,int,ProgressionRule}> the rules that select once the round is finished
     */
    public function rulesAfter(int $round) : array {
        return $this->rules[$round];
    }

    /**
     * @return null|int how many move by the rule at this place of the group's entrant list, null if that's open
     */
    public function count(Group $group, int $entry) : ?int {
        return $this->counts[$group->id][$entry];
    }

    public function isOpen(int|string $group) : bool {
        return null === $this->sizes[$group];
    }

    /**
     * @param array<int,Finishing> $finished by the index of each finished round
     *
     * @return array<list<int|OpenSpot|string>> who has each spot of each group after them, by the id of the group; an
     *                                          open rule that hasn't selected yet has no spot
     */
    public function lineups(array $finished) : array {
        $moved = $this->moved($finished);
        $lineups = [];
        foreach ($this->groups as $id => $group) {
            $lineup = [];
            foreach ($group->entries as $i => $entry) {
                if ($entry instanceof ProgressionRule) {
                    // Places that nobody could take stay empty, so that those after them keep their spots
                    $own = $moved[$id][$i] ?? [];
                    array_push($lineup, ...$own, ...array_slice($this->openSpots[$id][$i], count($own)));
                } else {
                    $lineup[] = $entry;
                }
            }
            // Late entrants are the weakest seeds
            array_push($lineup, ...($this->late[$id] ?? []));
            $lineups[$id] = $lineup;
        }

        return $lineups;
    }

    /**
     * @param array<int,Finishing> $finished by the index of each finished round
     *
     * @return array<array<int,int>> by group and spot of lineups(): the round whose finishing filled the spot, missing
     *                               for the entrants that the plan names
     */
    public function sources(array $finished) : array {
        $from = [];
        foreach ($finished as $round => $done) {
            foreach ($this->rules[$round] as $n => [$group, $entry]) {
                $from[$group->id][$entry] = [$round, count($done->moved[$n])];
            }
        }
        $sources = [];
        foreach ($from as $id => $entries) {
            $spot = 0;
            foreach ($this->groups[$id]->entries as $i => $entry) {
                if (!$entry instanceof ProgressionRule) {
                    ++$spot;

                    continue;
                }
                [$round, $moved] = $entries[$i] ?? [null, 0];
                // As many spots as lineups() gives it
                for ($left = max($moved, count($this->openSpots[$id][$i])); $left > 0; --$left, ++$spot) {
                    if (null !== $round) {
                        $sources[$id][$spot] = $round;
                    }
                }
            }
        }

        return $sources;
    }

    /**
     * The spots that the rules of a finished round fill, as lineups() lays them out.
     *
     * @param array<int,Finishing> $finished by the index of each finished round
     *
     * @return list<array{Group,int,ProgressionRule,null|int|string,?OpenSpot}> for each spot: its group and place in
     *                                                                          it, the rule, who moved into it, null if
     *                                                                          nobody could, and what was expected
     *                                                                          there, null for an open rule
     */
    public function spotsAfter(int $round, array $finished) : array {
        $moved = $this->moved($finished);
        $spots = [];
        foreach ($this->rules[$round] as $n => [$group, $entry, $rule]) {
            $offset = 0;
            foreach (array_slice($group->entries, 0, $entry) as $i => $other) {
                $offset += $other instanceof ProgressionRule
                    ? max(count($moved[$group->id][$i] ?? []), count($this->openSpots[$group->id][$i]))
                    : 1;
            }
            $open = $this->openSpots[$group->id][$entry];
            $done = $finished[$round]->moved[$n];
            for ($k = 0; $k < max(count($done), count($open)); ++$k) {
                $spots[] = [$group, $offset + $k, $rule, $done[$k] ?? null, $open[$k] ?? null];
            }
        }

        return $spots;
    }

    /**
     * @param array<int,Finishing> $finished by the index of each finished round
     *
     * @return array<array<list<int|string>>> who moved, by receiving group and place in its list
     */
    private function moved(array $finished) : array {
        $moved = [];
        foreach ($finished as $round => $done) {
            foreach ($this->rules[$round] as $n => [$group, $entry]) {
                $moved[$group->id][$entry] = $done->moved[$n];
            }
        }

        return $moved;
    }

    /**
     * The spots of a group that it has here and didn't have in the other one, made of the same plan with other late
     * entrants: those of the late entrants, which are the last ones, and those by which a rest has grown.
     *
     * @param int $size how many spots the group has here
     *
     * @return list<int> in ascending order
     */
    public function spotsNotIn(self $other, Group $group, int $size) : array {
        $spots = [];
        $offset = 0;
        foreach ($group->entries as $i => $entry) {
            if (!$entry instanceof ProgressionRule) {
                ++$offset;

                continue;
            }
            // Open rules have no places of their own, and the late entrants don't change them
            $count = $this->counts[$group->id][$i] ?? 0;
            for ($spot = $other->counts[$group->id][$i] ?? 0; $spot < $count; ++$spot) {
                $spots[] = $offset + $spot;
            }
            $offset += $count;
        }
        for ($spot = $size - count($this->late[$group->id] ?? []) + count($other->late[$group->id] ?? []); $spot < $size; ++$spot) {
            $spots[] = $spot;
        }

        return $spots;
    }

    /**
     * Refuses what's certain to go wrong when the rules fill a round: a rank taken twice, more entrants than there
     * are, and an entrant who would certainly be in the round twice. Everything else only shows when the round before
     * is finished.
     *
     * @param array<int|string>        $taken   the group of every fixed entrant of the round, by entrant
     * @param array<array<int|string>> $certain who is certainly in a group, by the id of the group
     *
     * @return array<array<int|string>> the same, with those who certainly move into a group of this round
     */
    public function checkRound(int $number, array $taken, array $certain) : array {
        // Which group of the round takes each rank, by the id of the source group
        $ranks = [];
        // The rules whose number is known, but not from which group and rank
        $unranked = [];
        // The group of the round that takes the rest of a source, and those that take others from it
        $rests = $others = [];
        foreach ($this->rounds[$number]->groups as $group) {
            foreach ($group->entries as $i => $rule) {
                if (!$rule instanceof ProgressionRule) {
                    continue;
                }
                if ($rule instanceof Rest) {
                    foreach ($rule->from as $source) {
                        $rests[$source->id] = $group->id;
                    }

                    continue;
                }
                $count = $this->counts[$group->id][$i];
                $claims = null === $count ? null : $this->claims($this->openSpots[$group->id][$i]);
                if (null !== $claims) {
                    foreach ($claims as [$from, $rank]) {
                        self::takeRank($ranks, $group, $from, $rank, $this->sizes[$from->id]);
                    }

                    continue;
                }
                foreach ($rule->sources() as $source) {
                    $others[$source->id][$group->id] = $group->id;
                }
                if (null !== $count) {
                    $unranked[] = [$group, $rule->sources(), $count, self::sharedRank($this->openSpots[$group->id][$i])];
                }
            }
        }
        $this->checkNumbers($unranked, $ranks);

        $seats = array_map(static fn (int|string $group) : string => 'group ' . Id::shown($group), $taken);
        foreach (array_keys($ranks + $rests) as $from) {
            $source = $this->groups[$from];
            $byRank = $ranks[$from] ?? [];
            // The round takes everyone: every rank, or the rest and no other round takes anybody
            $rest = isset($rests[$from]) && $this->isTakenOnlyBy($source, $number);
            if (!$rest && count($byRank) !== $this->sizes[$from]) {
                continue;
            }
            $takers = array_values(array_unique($byRank));
            if ($rest) {
                $takers = array_values(array_unique([...$takers, $rests[$from], ...array_values($others[$from] ?? [])]));
            }
            $seat = sprintf(
                'group %s from group %s',
                Id::listed($takers, ' or '),
                Id::shown($source->id),
            );
            foreach ($certain[$from] ?? [] as $id) {
                if (isset($seats[$id])) {
                    throw new InvalidPlanException(
                        sprintf(
                            '%s would have the entrant %s twice: in %s and in %s.',
                            ucfirst($this->roundNames[$number]),
                            Id::shown($id),
                            $seats[$id],
                            $seat,
                        )
                    );
                }
                $seats[$id] = $seat;
                // With more than one group taking them, it's not known which one gets whom
                if (1 === count($takers)) {
                    $certain[$takers[0]][$id] = $id;
                }
            }
        }

        return $certain;
    }

    /**
     * The one round of the sources of a rule. They have to be groups of this plan, the very objects, and of an earlier
     * round if they're of the same category, or a tie in a finished round could block the rule for good. Those of
     * another category can be anywhere, as long as nothing waits in a circle.
     */
    private function sourceRound(Group $group, ProgressionRule $rule) : int {
        $first = null;
        foreach ($rule->sources() as $source) {
            $problem = match (true) {
                // By its id: the rule can hold another object of the group, as of the plan before it was changed
                !isset($this->groups[$source->id]) => 'which the plan doesn\'t have.',
                $this->roundOf[$source->id] >= $this->roundOf[$group->id]
                    && $this->categoryOf[$this->roundOf[$source->id]] === $this->categoryOf[$this->roundOf[$group->id]] => 'which is not in an earlier round.',
                default => null,
            };
            if (null !== $problem) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s takes entrants from group %s, %s',
                        Id::shown($group->id),
                        Id::shown($source->id),
                        $problem,
                    )
                );
            }
            $first ??= $source;
            if ($this->roundOf[$source->id] !== $this->roundOf[$first->id]) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: a progression rule takes from groups %s and %s of different rounds. Use one rule '
                        . 'per round.',
                        Id::shown($group->id),
                        Id::shown($first->id),
                        Id::shown($source->id),
                    )
                );
            }
        }
        assert(null !== $first, 'A group refuses a rule without sources.');

        return $this->roundOf[$first->id];
    }

    /**
     * @param array<array<int,null|int>> $counts of the rules of the group, and of others
     * @param int                        $late   how many joined it late
     *
     * @return array{int,list<Group>} how many the group has for certain, and the sources of its open rules
     */
    private static function sizeOf(Group $group, array $counts, int $late) : array {
        $size = $late;
        $waitsFor = [];
        foreach ($group->entries as $i => $entry) {
            if (!$entry instanceof ProgressionRule) {
                ++$size;

                continue;
            }
            $count = $counts[$group->id][$i];
            if (null !== $count) {
                $size += $count;

                continue;
            }
            foreach ($entry->sources() as $source) {
                $waitsFor[$source->id] = $source;
            }
        }

        return [$size, array_values($waitsFor)];
    }

    /**
     * @param array<null|int> $sizes of the groups, by id
     *
     * @return null|int how many move by a rule, null if that's open
     */
    private static function countOf(Group $group, ProgressionRule $rule, array $sizes) : ?int {
        $count = $rule->count();
        if (null !== $count && $count < 1) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s: a progression rule moves at least one entrant, or says null if that depends on the '
                    . 'results, not %d.',
                    Id::shown($group->id),
                    $count,
                )
            );
        }
        $available = 0;
        foreach ($rule->sources() as $source) {
            // Ranks of an open group may not exist, so nothing taken from it can be promised
            if (null === $sizes[$source->id]) {
                return null;
            }
            $available += $sizes[$source->id];
        }
        // Nobody moves twice through one rule. It's checked first, so that no huge number is ever counted through.
        if (null !== $count && $count > $available) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes %d entrants from group %s, but there are only %d spots.',
                    Id::shown($group->id),
                    $count,
                    self::named($rule->sources()),
                    $available,
                )
            );
        }

        return $count;
    }

    /**
     * The rest is known if it's certain how many the other rules take from its groups: all of them are of a known
     * number, take from these groups only, and can't take the same entrant unless their ranks say so.
     *
     * @param list<array{Group,int,ProgressionRule}> $rules     of the round of the sources
     * @param array<array<int,null|int>>             $counts    of the rules but the rests
     * @param array<array<int,list<OpenSpot>>>       $openSpots of the rules but the rests
     * @param array<null|int>                        $sizes     of the groups, by id
     */
    private function restCount(Group $group, Rest $rest, array $rules, array $counts, array $openSpots, array $sizes) : ?int {
        $left = 0;
        foreach ($rest->from as $source) {
            if (null === $sizes[$source->id]) {
                return null;
            }
            $left += $sizes[$source->id];
        }

        // Every rule that takes from the groups of the rest: its number, its spots and the round it takes into
        $takers = [];
        foreach ($rules as [$into, $i, $rule]) {
            if ($rule instanceof Rest || [] === array_filter($rule->sources(), $rest->takesFrom(...))) {
                continue;
            }
            $count = $counts[$into->id][$i];
            if (null === $count || !array_all($rule->sources(), $rest->takesFrom(...))) {
                return null;
            }
            $takers[] = [$count, $openSpots[$into->id][$i], $this->roundOf[$into->id]];
        }

        // Ranks taken from one group can be counted, however many rules take them
        $ranks = [];
        foreach ($takers as $n => [$count, $spots, $round]) {
            if (array_all($spots, static fn (OpenSpot $spot) : bool => 1 === count($spot->from) && null !== $spot->rank)) {
                foreach ($spots as $spot) {
                    $ranks["{$spot->rank} {$spot->from[0]->id}"] = true;
                }

                continue;
            }
            foreach ($takers as $m => [, $otherSpots, $otherRound]) {
                // Nobody is in a round twice, so rules that take into one round take different entrants
                if ($m !== $n && $round !== $otherRound && !self::areApart($spots, $otherSpots)) {
                    return null;
                }
            }
            $left -= $count;
        }
        $left -= count($ranks);
        if ($left < 1) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes the rest of group %s, but the other rules take everybody.',
                    Id::shown($group->id),
                    self::named($rest->from),
                )
            );
        }

        return $left;
    }

    /**
     * Refuses rules that together take more than there are, also if only their ranks say so.
     *
     * @param list<array{Group,list<Group>,int,null|int}> $unranked the group, the sources, the number and the rank of
     *                                                              each rule of a round without a fixed place for
     *                                                              those it takes
     * @param array<array<int,int|string>>                $ranks    the ranks of the round that are taken
     */
    private function checkNumbers(array $unranked, array $ranks) : void {
        foreach ($unranked as $n => [$group, $sources, $count, $rank]) {
            $all = $ofRank = $count;
            $available = $eligible = 0;
            foreach ($sources as $source) {
                // A rule of a known number takes from groups of known sizes only
                $size = (int) $this->sizes[$source->id];
                $available += $size;
                $all += count($ranks[$source->id] ?? []);
                if (null !== $rank && $rank <= $size) {
                    ++$eligible;
                    $ofRank += isset($ranks[$source->id][$rank]) ? 1 : 0;
                }
            }
            foreach ($unranked as $m => [, $otherSources, $otherCount, $otherRank]) {
                if ($m !== $n && array_all($otherSources, static fn (Group $source) : bool => $source->isAmong($sources))) {
                    $all += $otherCount;
                    $ofRank += $rank === $otherRank ? $otherCount : 0;
                }
            }
            if ($all > $available) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: its round takes %d entrants from group %s, but there are only %d spots.',
                        Id::shown($group->id),
                        $all,
                        self::named($sources),
                        $available,
                    )
                );
            }
            if (null !== $rank && $ofRank > $eligible) {
                throw new InvalidPlanException(
                    sprintf(
                        'Group %s: its round takes %d entrants of rank %d from groups %s, but only %d have one.',
                        Id::shown($group->id),
                        $ofRank,
                        $rank,
                        self::named($sources),
                        $eligible,
                    )
                );
            }
        }
    }

    /**
     * @param list<OpenSpot> $spots of a rule
     *
     * @return null|list<array{Group,int}> the ranks the rule certainly takes, null if it isn't certain: every spot has
     *                                     a group and a rank, or it takes a rank of all groups that have it
     */
    private function claims(array $spots) : ?array {
        if (array_all($spots, static fn (OpenSpot $spot) : bool => 1 === count($spot->from) && null !== $spot->rank)) {
            return array_map(static fn (OpenSpot $spot) : array => [$spot->from[0], (int) $spot->rank], $spots);
        }
        $rank = self::sharedRank($spots);
        if (null === $rank) {
            return null;
        }
        $claims = [];
        foreach ($spots[0]->from as $source) {
            if ($rank <= $this->sizes[$source->id]) {
                $claims[] = [$source, $rank];
            }
        }

        return count($claims) === count($spots) ? $claims : null;
    }

    /**
     * Whether every rule that takes from a group takes into the given round.
     */
    private function isTakenOnlyBy(Group $source, int $round) : bool {
        return array_all(
            $this->rules[$this->roundOf[$source->id]],
            fn (array $rule) : bool => $this->roundOf[$rule[0]->id] === $round || !$source->isAmong($rule[2]->sources()),
        );
    }

    /**
     * @param list<OpenSpot> $spots
     *
     * @return null|int the one rank that all of them have among the same groups, null if there's none
     */
    private static function sharedRank(array $spots) : ?int {
        $first = $spots[0];

        return array_all($spots, static fn (OpenSpot $spot) : bool => $spot->rank === $first->rank && $spot->from === $first->from)
            ? $first->rank
            : null;
    }

    /**
     * @param list<OpenSpot> $a
     * @param list<OpenSpot> $b
     *
     * @return bool whether the two can't be the same entrant, as their ranks or groups differ
     */
    private static function areApart(array $a, array $b) : bool {
        return array_all(
            $a,
            static fn (OpenSpot $one) : bool => array_all(
                $b,
                static fn (OpenSpot $other) : bool => null !== $one->rank && null !== $other->rank && (
                    $one->rank !== $other->rank
                    || !array_any($one->from, static fn (Group $group) : bool => in_array($group, $other->from, true))
                ),
            ),
        );
    }

    /**
     * @return list<OpenSpot> one for everybody the rule moves, from the groups of the plan
     */
    private function openSpots(Group $group, ProgressionRule $rule, int $count) : array {
        $sources = $rule->sources();
        $spots = [];
        for ($number = 1; $number <= $count; ++$number) {
            $spot = $rule->openSpot($number);
            foreach ($spot->from as $from) {
                if (!$from->isAmong($sources)) {
                    throw new InvalidPlanException(
                        sprintf(
                            'Group %s: a progression rule has an open spot from group %s, which is none of its sources.',
                            Id::shown($group->id),
                            Id::shown($from->id),
                        )
                    );
                }
            }
            $spots[] = new OpenSpot(array_map(fn (Group $from) : Group => $this->groups[$from->id], $spot->from), $spot->rank);
        }

        return $spots;
    }

    /**
     * @param array<array<int,int|string>> $ranks the taking group by source and rank, of one round
     */
    private static function takeRank(array &$ranks, Group $group, Group $from, int $rank, ?int $size) : void {
        if ($rank < 1 || $rank > (int) $size) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes rank %d of group %s, which has only %d spots.',
                    Id::shown($group->id),
                    $rank,
                    Id::shown($from->id),
                    (int) $size,
                )
            );
        }
        if (isset($ranks[$from->id][$rank])) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s takes rank %d of group %s, which group %s of the same round already takes.',
                    Id::shown($group->id),
                    $rank,
                    Id::shown($from->id),
                    Id::shown($ranks[$from->id][$rank]),
                )
            );
        }
        $ranks[$from->id][$rank] = $group->id;
    }

    /**
     * @param list<Group> $groups
     */
    private static function named(array $groups) : string {
        return implode(' and ', array_map(static fn (Group $group) : string => Id::shown($group->id), $groups));
    }
}
