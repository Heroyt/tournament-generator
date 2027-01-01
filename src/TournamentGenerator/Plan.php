<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Progressions;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Ranking\ScorePerGame;

/**
 * What will be played, without games or results.
 *
 * The template is the entrants of its groups, without the progression rules: Plan<Team>, Plan<string> with plain ids.
 * It's only for static analysis, which takes it from the rounds.
 *
 * @template-covariant TGiven of Entrant|int|string = Entrant|int|string
 */
final class Plan
{
    /** @var list<Round<ProgressionRule|TGiven>> in the order of the plan, those of categories one category after the other */
    public readonly array $rounds;

    /** @var list<Category<ProgressionRule|TGiven>> empty for a plan without categories */
    public readonly array $categories;

    /** Whether the categories run at the same time. It's only ever set on a plan that nobody else has yet. */
    public private(set) bool $parallelCategories = false;

    /** How the games of a round are ordered. It's only ever set on a plan that nobody else has yet. */
    public private(set) GameOrder $gameOrder;

    /**
     * What decides the order in the tables of groups without rules of their own. It's only ever set on a plan that
     * nobody else has yet.
     *
     * @var list<RankingRule>
     */
    public private(set) array $rankingRules;

    /**
     * @internal
     *
     * @var array<Group<ProgressionRule|TGiven>> by id
     */
    public readonly array $groups;

    /** @internal */
    public private(set) Progressions $progressions;

    /** The progressions of the plan as it was made, without late entrants */
    private readonly Progressions $asPlanned;

    /** @var array<int> the index of the round of every group, by its id */
    private readonly array $roundOf;

    /** @var array<Entrant> by id, the one object for each */
    private array $entrants;

    /** @var array<list<IdentifiedEntrant>> the late entrants of each group, by its id, in the order they joined */
    private array $late = [];

    /** @var list<IdentifiedEntrant> those who came in for another one, in the order they did */
    private array $substitutes = [];

    /** @var array<int> the place of every category among them, by its id */
    private readonly array $categoryPlaces;

    /** @var list<list<int>> the rounds of each category, all of them in one for a plan without categories */
    private readonly array $roundsOfCategory;

    /** @var array<int> the place of the category of every round */
    private readonly array $categoryOfRound;

    /** @var list<string> what each round is called in messages */
    private readonly array $roundNames;

    /**
     * @param Category<ProgressionRule|TGiven>|Round<ProgressionRule|TGiven> ...$parts rounds, or categories with their
     *                                                                                 own rounds, never both
     */
    public function __construct(Round|Category ...$parts) {
        if ([] === $parts) {
            throw new InvalidPlanException('A plan needs at least one round.');
        }
        $rounds = $names = $categories = $places = $roundsOfCategory = $categoryOfRound = [];
        foreach (array_values($parts) as $part) {
            if ($part instanceof Round) {
                $rounds[] = $part;

                continue;
            }
            if (isset($places[$part->id])) {
                throw new InvalidPlanException(
                    sprintf('Category %s: the plan already has a category with this id.', Id::shown($part->id))
                );
            }
            $places[$part->id] = $place = count($categories);
            $categories[] = $part;
            foreach ($part->rounds as $i => $round) {
                $roundsOfCategory[$place][] = count($rounds);
                $categoryOfRound[] = $place;
                $names[] = sprintf('round %d of category %s', $i + 1, Id::shown($part->id));
                $rounds[] = $round;
            }
        }
        if ([] === $categories) {
            $roundsOfCategory = [array_keys($rounds)];
            $categoryOfRound = array_fill(0, count($rounds), 0);
            $names = array_map(static fn (int $number) : string => 'round ' . ($number + 1), array_keys($rounds));
        } elseif (count($categoryOfRound) !== count($rounds)) {
            throw new InvalidPlanException('A plan consists of rounds or of categories, not of both.');
        }
        $this->rounds = $rounds;
        $this->categories = $categories;
        $this->categoryPlaces = $places;
        $this->roundsOfCategory = array_values($roundsOfCategory);
        $this->categoryOfRound = $categoryOfRound;
        $this->roundNames = $names;
        $this->gameOrder = new TakingTurns();
        $this->rankingRules = [new PointsPerGame(), new ScorePerGame()];

        $groups = $roundOf = [];
        foreach ($this->rounds as $number => $round) {
            foreach ($round->groups as $group) {
                // As keys, 7 and "7" are the same id, and so would be the ids of their games
                if (isset($groups[$group->id])) {
                    throw new InvalidPlanException(
                        sprintf('Group %s: the plan already has a group with this id.', Id::shown($group->id))
                    );
                }
                $groups[$group->id] = $group;
                $roundOf[$group->id] = $number;
            }
        }
        $this->groups = $groups;
        $this->roundOf = $roundOf;
        foreach ($categories as $category) {
            // Where either one can be given, only the id says which is meant
            if (isset($groups[$category->id])) {
                throw new InvalidPlanException(
                    sprintf(
                        'Category %s: a group of the plan has this id, categories and groups need different ids.',
                        Id::shown($category->id),
                    )
                );
            }
        }

        $this->check();
        $this->asPlanned = $this->progressions;
    }

    /**
     * Who has which spot, and whether the rules can work. It's done again when a late entrant joins a group, as the
     * larger group is checked like the one of a new plan.
     *
     * @throws InvalidPlanException
     */
    private function check() : void {
        $this->progressions = new Progressions(
            $this->rounds,
            $this->groups,
            $this->roundOf,
            $this->roundsOfCategory,
            $this->roundNames,
            array_map(
                static fn (array $late) : array => array_map(static fn (IdentifiedEntrant $entrant) : int|string => $entrant->id(), $late),
                $this->late,
            ),
        );

        $ids = [];
        $entrants = [];
        // Who is certainly in a group, by its id
        $certain = $takenByRound = [];
        // Under which id each object of the application stands
        $idOfObject = [];
        foreach ($this->rounds as $number => $round) {
            $taken = [];
            foreach ($round->groups as $group) {
                $listed = [];
                foreach ($group->entries as $i => $id) {
                    // An entry is the id of a fixed entrant or a rule
                    if (!$id instanceof ProgressionRule) {
                        $object = $group->entrants[$i];
                        assert($object instanceof Entrant);
                        $listed[] = [$id, $object];
                    }
                }
                foreach ($this->late[$group->id] ?? [] as $late) {
                    $listed[] = [$late->id(), $late->entrant];
                }
                foreach ($listed as [$id, $object]) {
                    $ids[$id] ??= $id;
                    if ($ids[$id] !== $id) {
                        throw InvalidPlanException::mixedUp($group->id, $id, $ids[$id]);
                    }
                    if (isset($taken[$id])) {
                        throw new InvalidPlanException(
                            sprintf(
                                'Group %s has the entrant %s, who is already in group %s of the same round.',
                                Id::shown($group->id),
                                Id::shown($id),
                                Id::shown($taken[$id]),
                            )
                        );
                    }
                    $taken[$id] = $group->id;
                    $certain[$group->id][$id] = $id;
                    // The first object of the application, a plain id never hides one
                    $first = $idOfObject[spl_object_id($object)] ??= $id;
                    // Its ties and results would belong to both
                    if ($first !== $id) {
                        throw new InvalidPlanException(
                            sprintf(
                                "Group %s has the entrant %s, whose object the plan already has as %s. One object can't "
                                . 'stand for two entrants.',
                                Id::shown($group->id),
                                Id::shown($id),
                                Id::shown($first),
                            )
                        );
                    }
                    if (!isset($entrants[$id]) || ($entrants[$id] instanceof SimpleEntrant && !$object instanceof SimpleEntrant)) {
                        $entrants[$id] = $object;
                    }
                }
            }
            $takenByRound[$number] = $taken;
        }
        foreach ($this->substitutes as $substitute) {
            $id = $substitute->id();
            $object = $substitute->entrant;
            $ids[$id] ??= $id;
            if ($ids[$id] !== $id) {
                throw new InvalidPlanException(
                    sprintf(
                        'The entrant %s, who came in for another one, is %s in the plan. As keys they would be the same, '
                        . 'so an id has one type.',
                        Id::shown($id),
                        Id::shown($ids[$id]),
                    )
                );
            }
            $first = $idOfObject[spl_object_id($object)] ??= $id;
            if ($first !== $id) {
                throw new InvalidPlanException(
                    sprintf(
                        "The entrant %s has the object that the plan already has as %s. One object can't stand for two "
                        . 'entrants.',
                        Id::shown($id),
                        Id::shown($first),
                    )
                );
            }
            if (!isset($entrants[$id]) || ($entrants[$id] instanceof SimpleEntrant && !$object instanceof SimpleEntrant)) {
                $entrants[$id] = $object;
            }
        }
        // Who certainly moves on is known once the rounds they come from are checked
        foreach ($this->progressions->waiting->order as $number) {
            $certain = $this->progressions->checkRound($number, $takenByRound[$number], $certain);
        }
        $this->entrants = $entrants;
    }

    /**
     * @internal a tournament adds late entrants to its own plan, the one it was started with stays as it is
     *
     * @return self<Entrant|int|string> the plan with the entrant as the weakest seed of the group
     *
     * @throws InvalidPlanException if the larger group doesn't fit the plan
     */
    public function withLateEntrant(int|string $group, IdentifiedEntrant $entrant) : self {
        $plan = clone $this;
        $plan->late[$group][] = $entrant;
        $plan->check();

        return $plan;
    }

    /**
     * @internal
     *
     * @return self<Entrant|int|string> the plan without the late entrant who joined the group last
     */
    public function withoutLateEntrant(int|string $group) : self {
        $plan = clone $this;
        array_pop($plan->late[$group]);
        if ([] === $plan->late[$group]) {
            unset($plan->late[$group]);
        }
        $plan->check();

        return $plan;
    }

    /**
     * A plan of other rounds with the settings of this one: the order of games, the ranking rules and whether the
     * categories run in parallel. For Tournament::changePlan(), to add or remove rounds or categories: keep those that
     * don't change as they are, for example
     * $plan->withRounds(...[...$plan->rounds, new Round($consolation)]).
     *
     * @template TNew of Entrant|int|string = never
     *
     * @param Category<ProgressionRule|TNew>|Round<ProgressionRule|TNew> ...$parts rounds, or categories with their own
     *                                                                             rounds, never both
     *
     * @return self<TNew>
     *
     * @throws InvalidPlanException as for a new plan
     */
    #[NoDiscard]
    public function withRounds(Round|Category ...$parts) : self {
        $plan = new self(...$parts);
        $plan->gameOrder = $this->gameOrder;
        $plan->rankingRules = $this->rankingRules;
        $plan->parallelCategories = $this->parallelCategories && [] !== $plan->categories;

        return $plan;
    }

    /**
     * The plan with one group changed, in its place: the group with the same id is replaced by the given one. Everything
     * else stays, also the rules that take from it, as rules find their groups by id.
     *
     * @template TNew of Entrant|int|string = never
     *
     * @param Group<ProgressionRule|TNew> $group
     *
     * @return self<TGiven|TNew>
     *
     * @throws InvalidPlanException if the plan has no group with the id, or doesn't work with this one
     */
    #[NoDiscard]
    public function withGroup(Group $group) : self {
        if (!isset($this->groups[$group->id])) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s: the plan has no group with this id to replace. Add a group to a round with withRounds().',
                    Id::shown($group->id),
                )
            );
        }
        $replaced = $this->groups[$group->id];
        $swap = static fn (Round $round) : Round => in_array($replaced, $round->groups, true)
            ? new Round(
                ...array_map(static fn (Group $other) : Group => $other === $replaced ? $group : $other, $round->groups)
            )
            : $round;

        /** @var self<TGiven|TNew> $plan the rounds don't say who's in their groups */
        $plan = $this->withRounds(
            ...([] === $this->categories
                ? array_map($swap, $this->rounds)
                : array_map(
                    static fn (Category $category) : Category => new Category($category->id, ...array_map($swap, $category->rounds)),
                    $this->categories,
                ))
        );

        return $plan;
    }

    /**
     * @internal
     *
     * @return array<Entrant> by id, the object that stands for each entrant
     */
    public function objects() : array {
        return $this->entrants;
    }

    /**
     * @internal
     *
     * @param array<Entrant> $objects by id; those of entrants the plan doesn't have are ignored
     *
     * @return self<Entrant|int|string> the plan with these objects for its entrants
     */
    public function withObjects(array $objects) : self {
        $plan = clone $this;
        foreach (array_intersect_key($objects, $this->entrants) as $id => $object) {
            $plan->entrants[$id] = $object;
        }

        return $plan;
    }

    /**
     * @internal a tournament adds those who replace others to its own plan, and those who have left and lose their spot
     * with a change of the plan
     *
     * @return self<Entrant|int|string> the plan that knows the entrant too, who has no spot of its own
     *
     * @throws InvalidPlanException if the object of the entrant stands for another one already
     */
    public function withSubstitute(IdentifiedEntrant $entrant) : self {
        $plan = clone $this;
        $plan->substitutes[] = $entrant;
        $plan->check();

        return $plan;
    }

    /**
     * @internal
     *
     * @return list<IdentifiedEntrant> who joined the group late, in the order they did
     */
    public function lateEntrants(int|string $group) : array {
        return $this->late[$group] ?? [];
    }

    /**
     * @internal
     *
     * @param int $size how many spots the group has by now
     *
     * @return list<int> the spots of the group that it didn't have in the plan as it was made, in ascending order
     */
    public function spotsSinceStart(Group $group, int $size) : array {
        return $this->progressions->spotsNotIn($this->asPlanned, $group, $size);
    }

    /**
     * The groups whose number of entrants depends on results. They have no games when a tournament starts.
     *
     * @return list<OpenGroup> in the order of the plan
     */
    public function openGroups() : array {
        return $this->progressions->openGroups;
    }

    /**
     * By default the categories run one after the other, in the order of the plan. In parallel, a round only waits for
     * the round before it in its category and for the rounds its groups take entrants from.
     *
     * @return self<TGiven> the plan with its categories running in parallel, this one stays as it is
     */
    #[NoDiscard]
    public function withParallelCategories() : self {
        if ([] === $this->categories) {
            throw new InvalidPlanException('A plan without categories has none to run in parallel.');
        }
        $plan = clone $this;
        $plan->parallelCategories = true;

        return $plan;
    }

    /**
     * For a plan that was made with parallel categories, for example to change a running tournament when there's only one
     * court left. The categories are then played one after the other, in the order of the plan.
     *
     * @return self<TGiven> the plan with its categories running one after another, this one stays as it is
     */
    #[NoDiscard]
    public function withoutParallelCategories() : self {
        $plan = clone $this;
        $plan->parallelCategories = false;

        return $plan;
    }

    /**
     * @param Category|int|string $category the category or its id
     *
     * @return Category<ProgressionRule|TGiven> the category of this plan with that id
     *
     * @throws UnknownCategoryException
     */
    public function category(Category|int|string $category) : Category {
        $id = $category instanceof Category ? $category->id : $category;
        $place = $this->categoryPlaces[$id] ?? throw new UnknownCategoryException(
            sprintf(
                isset($this->groups[$id]) ? '%s is a group, not a category.' : 'The plan has no category %s.',
                Id::shown($id),
            ),
            $id,
        );

        return $this->categories[$place];
    }

    /**
     * The group with this id, for example to change it with Group::with() or to take entrants from it with a new rule.
     * Late entrants of a running tournament aren't among its entrants: they're those of the plan as it was made.
     *
     * @param Group|int|string $group the group or its id
     *
     * @return Group<ProgressionRule|TGiven> the group of this plan with that id
     *
     * @throws UnknownGroupException
     */
    public function group(Group|int|string $group) : Group {
        $id = $group instanceof Group ? $group->id : $group;

        return $this->groups[$id] ?? throw new UnknownGroupException(
            sprintf(
                $this->hasCategory($id) ? '%s is a category, not a group.' : 'The plan has no group %s.',
                Id::shown($id),
            ),
            $id,
        );
    }

    /**
     * @internal
     */
    public function hasCategory(int|string $id) : bool {
        return isset($this->categoryPlaces[$id]);
    }

    /**
     * @param GameOrder $order how the games of a round are ordered, by default the groups take turns
     *
     * @return self<TGiven> the plan with this order, this one stays as it is
     */
    #[NoDiscard]
    public function withGameOrder(GameOrder $order) : self {
        $plan = clone $this;
        $plan->gameOrder = $order;

        return $plan;
    }

    /**
     * @param RankingRule ...$rules what decides the order in the tables of groups without rules of their own, one after
     *                              another; by default points per game and then score per game
     *
     * @return self<TGiven> the plan with these rules, this one stays as it is
     */
    #[NoDiscard]
    public function withRankingRules(RankingRule ...$rules) : self {
        if ([] === $rules) {
            throw new InvalidPlanException('A plan needs at least one ranking rule.');
        }
        $plan = clone $this;
        $plan->rankingRules = array_values($rules);

        return $plan;
    }

    /**
     * The object that stands for an entrant of the plan in everything a tournament gives: the first one of the
     * application with this id, in the order of the plan.
     *
     * @internal
     */
    public function entrant(int|string $id) : Entrant {
        return $this->entrants[$id];
    }

    /**
     * @internal
     */
    public function hasEntrant(int|string $id) : bool {
        return isset($this->entrants[$id]);
    }

    /**
     * @internal
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of a group
     * @param list<int>                 $spots
     *
     * @return list<Entrant|OpenSpot> who has the given spots
     */
    public function entrantsAt(array $lineup, array $spots) : array {
        return array_map(
            fn (int $spot) : Entrant|OpenSpot => $lineup[$spot] instanceof OpenSpot ? $lineup[$spot] : $this->entrant($lineup[$spot]),
            $spots,
        );
    }

    /**
     * @internal
     *
     * @return int the index of the round the group is in
     */
    public function roundOf(int|string $group) : int {
        return $this->roundOf[$group];
    }

    /**
     * @internal
     *
     * @return int the place of the round among those of its category, from 1
     */
    public function roundNumber(int $round) : int {
        return 1 + (int) array_search($round, $this->roundsOfCategory[$this->categoryOfRound[$round]], true);
    }

    /**
     * @internal
     *
     * @return string what the round is called in messages, for example "round 2" or "round 2 of category 'a'"
     */
    public function roundName(int $round) : string {
        return $this->roundNames[$round];
    }

    /**
     * @internal
     *
     * @return null|Category the category of the round, null for a plan without categories
     */
    public function categoryOfRound(int $round) : ?Category {
        return $this->categories[$this->categoryOfRound[$round]] ?? null;
    }

    /**
     * @internal
     *
     * @return list<int> the indices of the rounds of the category
     */
    public function roundsOf(Category $category) : array {
        return $this->roundsOfCategory[$this->categoryPlaces[$category->id]];
    }

    /**
     * @internal
     *
     * @return int the stage of the round as the plan has it: rounds of one stage are side by side, the stages one after
     *             the other, when nothing is finished yet
     */
    public function stage(int $round) : int {
        return $this->parallelCategories ? $this->progressions->waiting->depth[$round] : $round;
    }

    /**
     * @internal
     *
     * @return list<list<int>> the rounds of each stage, in the order of the stages
     */
    public function stages() : array {
        $stages = [];
        foreach (array_keys($this->rounds) as $round) {
            $stages[$this->stage($round)][] = $round;
        }
        ksort($stages);

        return array_values($stages);
    }

    /**
     * @internal
     *
     * @param array<int,mixed> $finished by the index of each finished round
     *
     * @return list<int> the rounds that are being played, in the order of the categories
     */
    public function currentRounds(array $finished) : array {
        if (!$this->parallelCategories) {
            // One after the other, so the finished rounds are the first ones
            return count($finished) < count($this->rounds) ? [count($finished)] : [];
        }
        $current = [];
        foreach ($this->roundsOfCategory as $rounds) {
            $next = array_find($rounds, static fn (int $round) : bool => !isset($finished[$round]));
            if (
                null !== $next
                && array_all($this->progressions->waiting->needs[$next], static fn (int $need) : bool => isset($finished[$need]))
            ) {
                $current[] = $next;
            }
        }

        return $current;
    }

    /**
     * @internal
     *
     * @param array<int,mixed> $finished by the index of each finished round
     *
     * @return array<int> for every round that isn't finished, how many unfinished rounds have to come before it, by the
     *                    longest chain of them: 0 for those being played
     */
    public function depths(array $finished) : array {
        $depths = [];
        // Each round comes after those it waits for
        foreach ($this->progressions->waiting->order as $round) {
            if (isset($finished[$round])) {
                continue;
            }
            if (!$this->parallelCategories) {
                $depths[$round] = $round - count($finished);

                continue;
            }
            $depth = 0;
            foreach ($this->progressions->waiting->needs[$round] as $need) {
                if (!isset($finished[$need])) {
                    $depth = max($depth, $depths[$need] + 1);
                }
            }
            $depths[$round] = $depth;
        }

        return $depths;
    }

    /**
     * @internal
     *
     * @param array<int,mixed> $finished by the index of each finished round
     */
    public function hasStarted(int $round, array $finished) : bool {
        return isset($finished[$round]) || in_array($round, $this->currentRounds($finished), true);
    }

    /**
     * @internal
     *
     * @param array<int,mixed> $finished by the index of each finished round
     *
     * @return int the round that's being played and has to be finished before the given one, which hasn't started
     */
    public function blockingRound(int $round, array $finished) : int {
        if (!$this->parallelCategories) {
            return count($finished);
        }
        do {
            $need = array_find($this->progressions->waiting->needs[$round], static fn (int $need) : bool => !isset($finished[$need]));
            $round = $need ?? $round;
        } while (null !== $need);

        return $round;
    }

    /**
     * @internal
     *
     * @return array<int,true> by index: the rounds that can't start before the given one is finished, directly or
     *                         through others
     */
    public function dependentRounds(int $round) : array {
        if (!$this->parallelCategories) {
            return array_fill($round + 1, count($this->rounds) - $round - 1, true);
        }
        $dependents = [];
        // Each round comes after those it waits for
        foreach ($this->progressions->waiting->order as $next) {
            if (array_any(
                $this->progressions->waiting->needs[$next],
                static fn (int $need) : bool => $need === $round || isset($dependents[$need]),
            )) {
                $dependents[$next] = true;
            }
        }

        return $dependents;
    }

    /**
     * One after the other, a category can't take entrants from one that's played after it.
     *
     * @internal
     *
     * @throws InvalidPlanException
     */
    public function refuseLaterSources() : void {
        if ($this->parallelCategories) {
            return;
        }
        foreach ($this->progressions->waiting->order as $source) {
            foreach ($this->progressions->rulesAfter($source) as [$group, , $rule]) {
                if ($source <= $this->roundOf[$group->id]) {
                    continue;
                }
                $from = $rule->sources()[0];

                throw new InvalidPlanException(
                    sprintf(
                        'Group %s takes entrants from group %s of category %s, which is played after category %s. Put '
                        . 'that category first, or run the categories in parallel.',
                        Id::shown($group->id),
                        Id::shown($from->id),
                        Id::shown($this->categories[$this->categoryOfRound[$source]]->id),
                        Id::shown($this->categories[$this->categoryOfRound[$this->roundOf[$group->id]]]->id),
                    )
                );
            }
        }
    }

    /**
     * @internal
     *
     * @return list<list<int|string>> the ids of the groups that are equally far for GotFurther, the less far first
     */
    public function steps() : array {
        $steps = [];
        foreach ($this->rounds as $number => $round) {
            foreach ($round->groups as $group) {
                $steps[$this->progressions->waiting->step[$number]][] = $group->id;
            }
        }
        ksort($steps);

        return array_values($steps);
    }

    /**
     * Where somebody from the given groups can get: their categories and those that take entrants from them.
     *
     * @internal
     *
     * @param array<Group> $groups
     *
     * @return list<Group> the groups of these categories, those that are less far first, otherwise as in the plan
     */
    public function groupsReachedFrom(array $groups) : array {
        $categories = [];
        foreach ($groups as $group) {
            $categories += $this->progressions->waiting->takers[$this->categoryOfRound[$this->roundOf[$group->id]]];
        }
        $rounds = array_filter(
            array_keys($this->rounds),
            fn (int $round) : bool => isset($categories[$this->categoryOfRound[$round]]),
        );
        $step = $this->progressions->waiting->step;
        usort($rounds, static fn (int $a, int $b) : int => $step[$a] <=> $step[$b]);
        $reached = [];
        foreach ($rounds as $round) {
            array_push($reached, ...$this->rounds[$round]->groups);
        }

        return $reached;
    }

    /**
     * @internal
     *
     * @return array<string,mixed> the part of the state that the plan makes up
     */
    public function toState() : array {
        $parts = [] === $this->categories
            ? ['rounds' => array_map(static fn (Round $round) : array => $round->toState(), $this->rounds)]
            : [
                'parallelCategories' => $this->parallelCategories,
                'categories'         => array_map(static fn (Category $category) : array => $category->toState(), $this->categories),
            ];

        return ['gameOrder' => $this->gameOrder, 'rankingRules' => $this->rankingRules, ...$parts];
    }

    /**
     * @internal
     *
     * @param SavedState     $state   the whole state
     * @param array<Entrant> $objects the application's objects, by id
     */
    public static function fromState(SavedState $state, array $objects) : self {
        $order = $state->rule('gameOrder', GameOrder::class);
        $categorised = $state->has('categories');
        $parallel = $categorised && $state->bool('parallelCategories');
        $parts = $categorised ? self::categoriesFromState($state, $objects) : self::roundsFromState($state, $objects);

        try {
            $plan = new self(...$parts)->withGameOrder($order);
            if ($parallel) {
                $plan = $plan->withParallelCategories();
            }
            $plan->refuseLaterSources();
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), $categorised ? 'categories' : 'rounds', $e);
        }

        // A rule of the plan can refer to any of its groups
        $rankingRules = $state->withGroups($plan->groups)->rules('rankingRules', RankingRule::class);

        try {
            return $plan->withRankingRules(...$rankingRules);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rankingRules', $e);
        }
    }

    /**
     * A rule finds its source among the groups of the rounds that are loaded already.
     *
     * @param array<Entrant> $objects
     *
     * @return list<Round>
     */
    private static function roundsFromState(SavedState $state, array $objects) : array {
        $rounds = $groups = [];
        foreach ($state->maps('rounds') as $entry) {
            $rounds[] = $round = Round::fromState(
                $entry->withGroups($groups),
                static fn (SavedState $group) : Group => Group::fromState($group, $objects),
            );
            foreach ($round->groups as $group) {
                $groups[$group->id] = $group;
            }
        }

        return $rounds;
    }

    /**
     * A category can take entrants from one that's after it, so a group is loaded as soon as a rule asks for it.
     *
     * @param array<Entrant> $objects
     *
     * @return list<Category>
     */
    private static function categoriesFromState(SavedState $state, array $objects) : array {
        $categories = $state->maps('categories');
        $entries = [];
        foreach ($categories as $category) {
            foreach ($category->maps('rounds') as $round) {
                foreach ($round->maps('groups') as $group) {
                    $entries[$group->id('id')] = $group;
                }
            }
        }
        $loaded = [];
        $find = static function (int|string $id) use (&$find, &$loaded, $entries, $objects) : ?Group {
            if (!array_key_exists($id, $loaded) && isset($entries[$id])) {
                // Without a group as long as it's loading, so that no damaged state can go in circles
                $loaded[$id] = null;
                $loaded[$id] = Group::fromState($entries[$id]->withFinder($find), $objects);
            }

            return $loaded[$id] ?? null;
        };
        $load = static function (SavedState $entry) use ($find) : Group {
            $group = $find($entry->id('id'));
            assert(null !== $group);

            return $group;
        };

        return array_map(static fn (SavedState $category) : Category => Category::fromState($category, $load), $categories);
    }
}
