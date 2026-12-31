<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

final readonly class Game
{
    /**
     * @internal a tournament makes its games
     *
     * @param string                 $id       the group's id and the number of the game in the group, for example "A-3"
     * @param int|string             $group    id of the group
     * @param list<Entrant|OpenSpot> $entrants who meet, with an open spot where nobody is known yet
     * @param list<int>              $spots    the spots of the group that meet, in the order of the entrants
     */
    public function __construct(
        public string $id,
        public int|string $group,
        public array $entrants,
        public array $spots,
    ) {}

    /**
     * Whether there's no open spot in the game anymore.
     *
     * @phpstan-assert-if-true list<Entrant> $this->entrants
     */
    public function allEntrantsKnown() : bool {
        return array_all($this->entrants, static fn (Entrant|OpenSpot $entrant) : bool => $entrant instanceof Entrant);
    }

    /**
     * A game is made of two or more different spots of its group.
     *
     * @internal
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group
     * @param array<int>                $spots
     *
     * @return null|self null if no game can be made of the spots
     *
     * @throws InvalidPlanException if the group has no points for a game of so many entrants
     */
    public static function at(Plan $plan, Group $group, array $lineup, string $id, array $spots) : ?self {
        if (count($spots) < 2 || count(array_unique($spots)) < count($spots)) {
            return null;
        }
        foreach ($spots as $spot) {
            if (!isset($lineup[$spot])) {
                return null;
            }
        }
        $spots = array_values($spots);

        try {
            $group->points->ofGame(count($spots));
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(
                sprintf('Group %s: game %s: %s', var_export($group->id, true), $id, $e->getMessage()),
                previous: $e,
            );
        }

        return new self($id, $group->id, $plan->entrantsAt($lineup, $spots), $spots);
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
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     */
    public static function fromState(SavedState $state, Plan $plan, array $lineups) : self {
        $state->only('id', 'group', 'spots');
        $id = $state->string('id');
        $groupId = $state->id('group');
        $group = $plan->groups[$groupId] ?? null;
        // Not the text "7" for the group 7, or the id would come back with another type
        if ($group?->id !== $groupId) {
            throw $state->invalid(sprintf('the plan has no group %s.', var_export($groupId, true)), 'group');
        }

        $spots = $state->ints('spots');

        try {
            $game = self::at($plan, $group, $lineups[$groupId], $id, $spots);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'spots', $e);
        }

        return $game ?? throw $state->invalid(
            sprintf('a game needs two or more different spots from 0 to %d.', count($group->spots) - 1),
            'spots',
        );
    }
}
