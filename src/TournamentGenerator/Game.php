<?php

declare(strict_types=1);

namespace TournamentGenerator;

final readonly class Game
{
    /**
     * @param string           $id       the group's id and the number of the game in the group, for example "A-3"
     * @param int|string       $group    id of the group
     * @param list<int|string> $entrants ids of the entrants who meet
     */
    public function __construct(
        public string $id,
        public int|string $group,
        public array $entrants,
    ) {}

    /**
     * A game is made of two or more different spots of its group.
     *
     * @internal
     *
     * @param array<int> $spots
     *
     * @return null|list<int|string> the entrants who have the spots, null if no game can be made of them
     */
    public static function entrantsAt(Group $group, array $spots) : ?array {
        if (count($spots) < 2 || count(array_unique($spots)) < count($spots)) {
            return null;
        }

        $entrants = [];
        foreach ($spots as $spot) {
            if (!isset($group->entrants[$spot])) {
                return null;
            }
            $entrants[] = $group->entrants[$spot];
        }

        return $entrants;
    }

    /**
     * A game is saved with the spots that meet, so that it can be saved before it's known who has them.
     *
     * @internal
     *
     * @param array<int> $spotOf the spot of every entrant of the group, by id
     *
     * @return array<string,mixed>
     */
    public function toState(array $spotOf) : array {
        $spots = [];
        foreach ($this->entrants as $entrant) {
            $spots[] = $spotOf[$entrant];
        }

        return ['id' => $this->id, 'group' => $this->group, 'spots' => $spots];
    }

    /**
     * @internal
     *
     * @param array<Group> $groups the groups of the plan, by id
     */
    public static function fromState(SavedState $state, array $groups) : self {
        $state->only('id', 'group', 'spots');
        $id = $state->string('id');
        $groupId = $state->id('group');
        $group = $groups[$groupId] ?? null;
        // Not the text "7" for the group 7, or the id would come back with another type
        if ($group?->id !== $groupId) {
            throw $state->invalid(sprintf('the plan has no group %s.', var_export($groupId, true)), 'group');
        }

        $entrants = self::entrantsAt($group, $state->ints('spots')) ?? throw $state->invalid(
            sprintf('a game needs two or more different spots from 0 to %d.', count($group->entrants) - 1),
            'spots',
        );

        return new self($id, $group->id, $entrants);
    }
}
