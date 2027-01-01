<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;
use TournamentGenerator\SavedState;

/**
 * What was decided when a round was finished, who moved on and which ties the seeding decided, and what reopening the
 * round needs to undo the rest: everything else follows from the results.
 *
 * @internal
 */
final readonly class Finishing
{
    /**
     * @param list<list<int|string>>                        $moved     who moved on, for each of the plan's rules of
     *                                                                 the round
     * @param list<array{null|int|string,list<int|string>}> $ties      the group of level entrants, null if they're of
     *                                                                 different groups
     * @param list<string>                                  $cancelled ids of the games that finishing the round
     *                                                                 cancelled, as it was stopped
     * @param list<array{Game,null|string}>                 $removed   the deciding games that weren't needed, each with
     *                                                                 the id of the game it came after, null if it was
     *                                                                 the first one; in the order they had
     * @param null|list<string>                             $order     ids of games in the order they had before the
     *                                                                 round was finished, those whose order that
     *                                                                 changed; null if it isn't known, then reopening
     *                                                                 orders them anew
     */
    public function __construct(
        public array $moved,
        public array $ties,
        public array $cancelled = [],
        public array $removed = [],
        public ?array $order = [],
    ) {}

    /**
     * @param list<string>                  $cancelled
     * @param list<array{Game,null|string}> $removed
     * @param null|list<string>             $order
     */
    public function withUndo(array $cancelled, array $removed, ?array $order) : self {
        return new self($this->moved, $this->ties, $cancelled, $removed, $order);
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot after the round is finished
     *
     * @return null|string what's wrong if an entrant would be in one round twice
     */
    public static function twice(Plan $plan, array $lineups) : ?string {
        $twice = self::duplicate($lineups, $plan);
        if (null === $twice) {
            return null;
        }
        [$round, $id, $first, $second] = $twice;

        return $first === $second
            ? sprintf('the entrant %s would be in group %s of %s twice.', Id::shown($id), Id::shown($first), $plan->roundName($round))
            : sprintf(
                'the entrant %s would be in %s twice, in group %s and in group %s.',
                Id::shown($id),
                $plan->roundName($round),
                Id::shown($first),
                Id::shown($second),
            );
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     *
     * @return null|array{int,int|string,int|string,int|string} the round an entrant would be in twice, its id and the
     *                                                          two groups
     */
    public static function duplicate(array $lineups, Plan $plan) : ?array {
        foreach ($plan->rounds as $number => $round) {
            $seats = [];
            foreach ($round->groups as $group) {
                foreach ($lineups[$group->id] as $id) {
                    if ($id instanceof OpenSpot) {
                        continue;
                    }
                    if (isset($seats[$id])) {
                        return [$number, $id, $seats[$id], $group->id];
                    }
                    $seats[$id] = $group->id;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    public function toState(Plan $plan, int $round) : array {
        $moved = [];
        foreach ($plan->progressions->rulesAfter($round) as $n => [$group, $entry]) {
            $moved[] = ['group' => $group->id, 'rule' => $entry, 'entrants' => $this->moved[$n]];
        }

        $category = $plan->categoryOfRound($round);

        return [
            ...(null === $category ? [] : ['category' => $category->id]),
            'moved'                => $moved,
            'ties'                 => array_map(static fn (array $tie) : array => ['group' => $tie[0], 'entrants' => $tie[1]], $this->ties),
            'stoppedGames'         => $this->cancelled,
            'removedDecidingGames' => array_map(
                static fn (array $removed) : array => [...$removed[0]->toState(), 'afterGame' => $removed[1]],
                $this->removed,
            ),
            'previousOrder' => $this->order,
        ];
    }

    /**
     * A finished round as it was saved. What it says happened: it isn't decided again, and a correction, a withdrawal or a
     * changed plan can have made it differ from what the rules would take now. It only has to be something the code can
     * work with, which names the rules of the round and entrants of their groups, no more of them than there are spots,
     * and nobody twice in a round.
     *
     * @param int              $round    the index of the round
     * @param array<int,self>  $previous the rounds finished before, by their index
     * @param array<int,Entry> $changes  by their place in the list: what says who has which spot
     */
    public static function fromState(SavedState $state, Plan $plan, int $round, array $previous, array $changes) : self {
        $state->only(
            'moved',
            'ties',
            'stoppedGames',
            'removedDecidingGames',
            'previousOrder',
            ...([] === $plan->categories ? [] : ['category']),
        );
        $lineups = new Lineups($plan, $previous, $changes)->byGroup;
        $rules = $plan->progressions->rulesAfter($round);
        $entries = $state->maps('moved');
        if (count($entries) !== count($rules)) {
            throw $state->invalid(
                sprintf('%d rules move entrants after %s, not %d.', count($rules), $plan->roundName($round), count($entries)),
                'moved',
            );
        }

        $moved = [];
        foreach ($entries as $n => $entry) {
            [$group, $place, $rule] = $rules[$n];
            $entry->only('group', 'rule', 'entrants');
            if ($entry->id('group') !== $group->id || $entry->int('rule') !== $place) {
                throw $entry->invalid(
                    sprintf('rule %d of group %s has to be here.', $place, Id::shown($group->id))
                );
            }
            $allowed = [];
            foreach ($rule->sources() as $source) {
                $allowed = array_merge($allowed, $lineups[$source->id]);
            }
            $ids = $entry->ids('entrants');
            $most = $plan->progressions->count($group, $place) ?? $rule->count();
            if (null !== $most && count($ids) > $most) {
                throw $entry->invalid(sprintf('the rule moves at most %d entrants, not %d.', $most, count($ids)), 'entrants');
            }
            $entry->checkMembers($ids, $allowed, 'the source groups of the rule', 'entrants');
            $moved[] = $ids;
        }

        $finished = new self($moved, self::tiesFromState($state, $plan, $round, $lineups));
        $twice = self::twice($plan, new Lineups($plan, $previous + [$round => $finished], $changes)->byGroup);
        if (null !== $twice) {
            throw $state->invalid($twice, 'moved');
        }

        // Whether the games named here fit the others is checked once all of them are read
        $order = $state->isNull('previousOrder') ? null : $state->strings('previousOrder');
        if (null !== $order && count(array_unique($order)) < count($order)) {
            throw $state->invalid('a game is there twice.', 'previousOrder');
        }

        return $finished->withUndo(
            $state->strings('stoppedGames'),
            self::removedFromState($state, $plan, $round, $lineups, $previous),
            $order,
        );
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot, by the id of the group
     * @param array<int,self>                  $previous the rounds finished before, by their index
     *
     * @return list<array{Game,null|string}>
     */
    private static function removedFromState(
        SavedState $state,
        Plan $plan,
        int $round,
        array $lineups,
        array $previous,
    ) : array {
        $removed = [];
        foreach ($state->maps('removedDecidingGames') as $entry) {
            $id = $entry->string('id');
            $game = Game::fromState($entry, $plan, $lineups, $previous, [$id => true], 'afterGame');
            if ($plan->roundOf($game->group) !== $round) {
                throw $entry->invalid(
                    sprintf('only a deciding game of %s can have been removed here.', $plan->roundName($round)),
                    'group',
                );
            }
            $removed[] = [$game, $entry->isNull('afterGame') ? null : $entry->string('afterGame')];
        }

        return $removed;
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     *
     * @return list<array{null|int|string,list<int|string>}>
     */
    private static function tiesFromState(SavedState $state, Plan $plan, int $round, array $lineups) : array {
        $ties = [];
        foreach ($state->maps('ties') as $tie) {
            $tie->only('group', 'entrants');
            $id = $tie->isNull('group') ? null : $tie->id('group');
            $groups = $plan->rounds[$round]->groups;
            if (null !== $id) {
                // Not the text "7" for the group 7, or the id would come back with another type
                $groups = [
                    array_find($groups, static fn (Group $group) : bool => $group->id === $id)
                        ?? throw $tie->invalid(
                            sprintf('%s has no group %s.', $plan->roundName($round), Id::shown($id)),
                            'group',
                        ),
                ];
            }
            $ids = $tie->ids('entrants');
            if (count($ids) < 2) {
                throw $tie->invalid('a tie is between two or more entrants.', 'entrants');
            }
            $tie->checkMembers(
                $ids,
                array_merge([], ...array_map(static fn (Group $group) : array => $lineups[$group->id], $groups)),
                null === $id ? 'the groups of ' . $plan->roundName($round) : 'group ' . Id::shown($id),
                'entrants',
            );
            $ties[] = [$id, $ids];
        }

        return $ties;
    }
}
