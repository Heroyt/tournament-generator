<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\SavedState;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;

/**
 * Everyone of a group whose table row meets a condition: Matching::all($a, Column::Wins->is(2)) takes those with two
 * wins, Matching::any($a, Column::Wins->atLeast(2), Column::Points->atLeast(5)) those who meet one of the two. They
 * move in the order of the table, and how many they are is only known once the round is finished.
 *
 * Level entrants share a rank, so a condition on Column::Rank takes or leaves them together.
 */
final readonly class Matching implements ProgressionRule
{
    /**
     * @param non-empty-list<Condition> $conditions
     * @param bool                      $any        whether one of them is enough
     */
    private function __construct(
        public Group $from,
        public array $conditions,
        public bool $any,
    ) {}

    /**
     * Those who meet every condition.
     */
    public static function all(Group $from, Condition ...$conditions) : self {
        return self::of($from, array_values($conditions), false);
    }

    /**
     * Those who meet at least one of the conditions.
     */
    public static function any(Group $from, Condition ...$conditions) : self {
        return self::of($from, array_values($conditions), true);
    }

    public static function type() : string {
        return 'matching';
    }

    public function toState() : array {
        return [
            'from'       => $this->from->id,
            'any'        => $this->any,
            'conditions' => array_map(
                static fn (Condition $condition) : array => [
                    'column'     => $condition->column->value,
                    'comparison' => $condition->comparison->value,
                    'value'      => $condition->value,
                ],
                $this->conditions,
            ),
        ];
    }

    public static function fromState(SavedState $state) : static {
        $conditions = [];
        foreach ($state->maps('conditions') as $entry) {
            $column = $entry->string('column');
            $comparison = $entry->string('comparison');
            $conditions[] = new Condition(
                Column::tryFrom($column)
                    ?? throw $entry->invalid(sprintf('a table has no column %s.', var_export($column, true)), 'column'),
                Comparison::tryFrom($comparison)
                    ?? throw $entry->invalid(sprintf('there is no comparison %s.', var_export($comparison, true)), 'comparison'),
                $entry->int('value'),
            );
        }

        return self::of($state->group('from'), $conditions, $state->bool('any'));
    }

    public function sources() : array {
        return [$this->from];
    }

    public function count() : ?int {
        return null;
    }

    public function openSpot(int $number) : OpenSpot {
        return new OpenSpot($this->from);
    }

    public function select(Tables $tables) : array {
        $selected = [];
        foreach ($tables->of($this->from)->rows as $row) {
            if ($this->isMet($row)) {
                $selected[] = $row->entrant;
            }
        }

        return $selected;
    }

    private function isMet(TableRow $row) : bool {
        $met = static fn (Condition $condition) : bool => $condition->isMet($row);

        return $this->any ? array_any($this->conditions, $met) : array_all($this->conditions, $met);
    }

    /**
     * @param list<Condition> $conditions
     */
    private static function of(Group $from, array $conditions, bool $any) : self {
        if ([] === $conditions) {
            throw new InvalidPlanException(
                sprintf('A rule of group %s needs at least one condition.', Id::shown($from->id))
            );
        }

        return new self($from, $conditions, $any);
    }
}
