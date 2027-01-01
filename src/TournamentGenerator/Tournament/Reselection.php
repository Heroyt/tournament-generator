<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Progression\Selection;
use TournamentGenerator\TableDifference;

/**
 * Who moves on after a finished round as its results are by now, which a correction can have changed.
 *
 * @internal
 */
final readonly class Reselection
{
    public function __construct(private State $state) {}

    /**
     * @param array<int,Finishing> $previous the rounds finished before the given one, by their index
     *
     * @return Selection who moves after the round, by the rules and the tables as they are now. Who has left since the
     *                   round was finished keeps a spot that a rule has moved them into and still does, and gets no
     *                   other one, see Selection::keeping()
     */
    public function selection(int $round, array $previous) : Selection {
        $state = $this->state;
        $tables = new TableBuilder($state);
        $selection = new Selection(
            $state->plan,
            $round,
            $state->lineups,
            $state->changes,
            static fn (array $groups, bool $byHand) : array => $tables->ofGroups($groups, $byHand),
            static fn (array $rows, array $orders) : array => $tables->across($round, $rows, $orders),
            new Ties($state)->ordersAcross($round),
            $previous,
            $state->leftDuring($round),
        );
        $finished = $state->finished[$round] ?? null;
        if (null === $finished) {
            return $selection;
        }
        $sources = [];
        foreach ($state->plan->progressions->rulesAfter($round) as [, , $rule]) {
            foreach ($rule->sources() as $source) {
                $sources[$source->id] = $source;
            }
        }

        return $selection->keeping($state->leftSince($round, $sources, $state->lineups), $finished->moved);
    }

    /**
     * @return array<int,Finishing> the finished rounds without this one and those that couldn't start before it
     */
    public function before(int $round) : array {
        $dependents = $this->state->plan->dependentRounds($round);

        return array_filter(
            $this->state->finished,
            static fn (int $other) : bool => $other !== $round && !isset($dependents[$other]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return null|list<list<int|string>> who the tables of the finished round move, for each of its rules, a tie that
     *                                     decides this in the order of the seeding; null if the rules can't select
     */
    public function byTable(int $round) : ?array {
        $moved = $this->selection($round, $this->before($round))->selected();

        return is_array($moved) ? $moved : null;
    }

    /**
     * @return array<int,true> by index: the finished rounds with a corrected result
     */
    public function correctedRounds() : array {
        $corrected = [];
        foreach ($this->state->changes as $change) {
            if ($change instanceof CorrectionEntry) {
                $round = $this->state->plan->roundOf($this->state->anyGameOrRemoved($change->game)->group);
                if (isset($this->state->finished[$round])) {
                    $corrected[$round] = true;
                }
            }
        }

        return $corrected;
    }

    /**
     * See Tournament::differencesFromTables().
     *
     * @return list<TableDifference>
     */
    public function differences() : array {
        $finished = $this->state->finished;
        foreach (array_keys($this->correctedRounds()) as $round) {
            $moved = $this->byTable($round);
            if (null !== $moved) {
                $finished[$round] = new Finishing($moved, []);
            }
        }
        if ($finished === $this->state->finished) {
            return [];
        }
        $plan = $this->state->plan;
        $expected = new Lineups($plan, $finished, $this->state->changes);
        $differences = [];
        foreach ($plan->groups as $group) {
            $entrants = array_map($plan->entrant(...), $this->state->lineups->known($group->id));
            $should = array_map($plan->entrant(...), $expected->known($group->id));
            $more = self::without($entrants, $should);
            $missing = self::without($should, $entrants);
            if ([] !== $more || [] !== $missing) {
                $differences[] = new TableDifference($group->id, $more, $missing);
            }
        }

        return $differences;
    }

    /**
     * @param list<Entrant> $entrants
     * @param list<Entrant> $others
     *
     * @return list<Entrant> those among the first who aren't among the others
     */
    private static function without(array $entrants, array $others) : array {
        return array_values(
            array_filter($entrants, static fn (Entrant $entrant) : bool => !in_array($entrant, $others, true))
        );
    }

    /**
     * @param array<int|OpenSpot|string> $lineup
     * @param array<int|OpenSpot|string> $other
     *
     * @return bool whether both have the same entrants, in whatever order
     */
    public static function sameEntrants(array $lineup, array $other) : bool {
        return self::sorted($lineup) === self::sorted($other);
    }

    /**
     * @param array<int|OpenSpot|string> $lineup
     *
     * @return list<string> the ids in it
     */
    private static function sorted(array $lineup) : array {
        $ids = [];
        foreach ($lineup as $id) {
            if (!$id instanceof OpenSpot) {
                $ids[] = (string) $id;
            }
        }
        sort($ids, SORT_STRING);

        return $ids;
    }
}
