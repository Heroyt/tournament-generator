<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

final readonly class Game
{
    /**
     * @internal a tournament makes its games
     *
     * @param string        $id       the group's id and the number of the game in the group, for example "A-3"
     * @param int|string    $group    id of the group
     * @param list<Entrant> $entrants who meet
     * @param list<int>     $spots    the spots of the group that meet, in the order of the entrants
     */
    public function __construct(
        public string $id,
        public int|string $group,
        public array $entrants,
        public array $spots,
    ) {}

    /**
     * A game is made of two or more different spots of its group.
     *
     * @internal
     *
     * @param array<int> $spots
     *
     * @return null|self null if no game can be made of the spots
     *
     * @throws InvalidPlanException if the group has no points for a game of so many entrants
     */
    public static function at(Plan $plan, Group $group, string $id, array $spots) : ?self {
        if (count($spots) < 2 || count(array_unique($spots)) < count($spots)) {
            return null;
        }

        $entrants = [];
        foreach ($spots as $spot) {
            if (!isset($group->ids[$spot])) {
                return null;
            }
            $entrants[] = $plan->entrant($group->ids[$spot]);
        }

        try {
            $group->points->ofGame(count($spots));
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(
                sprintf('Group %s: game %s: %s', var_export($group->id, true), $id, $e->getMessage()),
                previous: $e,
            );
        }

        return new self($id, $group->id, $entrants, array_values($spots));
    }

    /**
     * A game is saved with the spots that meet, so that it can be saved before it's known who has them.
     *
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return ['id' => $this->id, 'group' => $this->group, 'spots' => $this->spots];
    }

    /**
     * @internal
     *
     * @param array<Group> $groups the groups of the plan, by id
     */
    public static function fromState(SavedState $state, Plan $plan, array $groups) : self {
        $state->only('id', 'group', 'spots');
        $id = $state->string('id');
        $groupId = $state->id('group');
        $group = $groups[$groupId] ?? null;
        // Not the text "7" for the group 7, or the id would come back with another type
        if ($group?->id !== $groupId) {
            throw $state->invalid(sprintf('the plan has no group %s.', var_export($groupId, true)), 'group');
        }

        $spots = $state->ints('spots');

        try {
            $game = self::at($plan, $group, $id, $spots);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'spots', $e);
        }

        return $game ?? throw $state->invalid(
            sprintf('a game needs two or more different spots from 0 to %d.', count($group->ids) - 1),
            'spots',
        );
    }
}
