<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\SavedState;
use TournamentGenerator\SimpleEntrant;

/**
 * The saved list of what was done by hand, and what it says about the games.
 *
 * @internal
 */
final readonly class SavedChanges
{
    /**
     * Late entrants are read before everything else that depends on who has which spot.
     *
     * @param array<Entrant> $objects the application's objects, by id
     *
     * @return array{Plan,array<LateEntrant>} the plan with them, and the changes by their place in the list
     */
    public static function lateEntrants(SavedState $saved, Plan $plan, array $objects) : array {
        $late = [];
        foreach ($saved->maps('changes') as $place => $entry) {
            if (LateEntrant::KIND !== $entry->string('change')) {
                continue;
            }
            $entry->only('change', 'group', 'entrant');
            $groupId = $entry->id('group');
            // Not the text "7" for the group 7, or the id would come back with another type
            if (($plan->groups[$groupId] ?? null)?->id !== $groupId) {
                throw $entry->invalid(sprintf('the plan has no group %s.', Id::shown($groupId)), 'group');
            }
            $id = $entry->id('entrant');
            if (is_string($id) && 1 !== preg_match('//u', $id)) {
                throw $entry->invalid('an id has to be valid UTF-8 text.', 'entrant');
            }

            try {
                $plan = $plan->withLateEntrant($groupId, new IdentifiedEntrant($id, $objects[$id] ?? new SimpleEntrant($id)));
            } catch (InvalidPlanException $e) {
                throw $entry->invalid($e->getMessage(), 'entrant', $e);
            }
            $late[$place] = [$groupId, $id];
        }

        // The objects are only now the final ones, a late one can stand in place of a plain id
        return [
            $plan,
            array_map(
                static fn (array $one) : LateEntrant => new LateEntrant($one[0], $plan->entrant($one[1]), $one[1]),
                $late,
            ),
        ];
    }

    /**
     * @param array<int,string>                $paths    where the entries were in a converted state, by their place in the list
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot, by the id of the group
     * @param array<int,mixed>                 $finished by the index of each finished round
     * @param array<Game>                      $games    the saved ones, by id
     * @param array<Game>                      $removed  deciding games that finishing a round removed, by id: the
     *                                                   changes that added them stay
     * @param array<string,Result>             $results  by the id of the game
     * @param array<LateEntrant>               $late     see lateEntrants()
     *
     * @return array{list<Change>,array<Game>} the changes, and the games with what they say about them; whether the
     *                                         games named by moves were there is checked later
     */
    public static function read(
        SavedState $saved,
        array $paths,
        Plan $plan,
        array $lineups,
        array $finished,
        array $games,
        array $removed,
        array $results,
        array $late,
    ) : array {
        $changes = $orders = $added = $moved = [];
        foreach ($saved->maps('changes') as $place => $entry) {
            if (isset($paths[$place])) {
                $entry = $entry->at($paths[$place]);
            }
            $kind = $entry->string('change');

            switch ($kind) {
                case OrderByHand::KIND:
                    $order = OrderByHand::fromState($entry, $plan, $lineups, $finished);
                    if (array_any($orders, $order->isOfSameEntrants(...))) {
                        throw $entry->invalid('the state already has an order of these entrants.', 'entrants');
                    }
                    $changes[] = $orders[] = $order;

                    break;

                case LateEntrant::KIND:
                    $change = $late[$place];
                    $round = $plan->roundOf($change->group);
                    if (!$plan->hasStarted($round, $finished)) {
                        throw $entry->invalid(
                            sprintf(
                                'group %s is in %s, which hasn\'t started.',
                                Id::shown($change->group),
                                $plan->roundName($round),
                            ),
                            'group',
                        );
                    }
                    $changes[] = $change;

                    break;

                case AddedDecidingGame::KIND:
                    $entry->only('change', 'game');
                    $game = self::game($entry, $games + $removed);
                    if (!$game->deciding) {
                        throw $entry->invalid(sprintf("game %s isn't a deciding one.", Id::shown($game->id)), 'game');
                    }
                    if (isset($added[$game->id])) {
                        throw $entry->invalid(
                            sprintf('game %s is added already.', Id::shown($game->id)),
                            'game',
                        );
                    }
                    if (isset($moved[$game->id])) {
                        throw $entry->invalid(
                            sprintf('game %s is moved, the change that adds it has to come first.', Id::shown($game->id)),
                            'game',
                        );
                    }
                    $added[$game->id] = true;
                    $changes[] = new AddedDecidingGame($game->id);

                    break;

                case AddedGame::KIND:
                    $entry->only('change', 'game');
                    $game = self::game($entry, $games);
                    $name = Id::shown($game->id);
                    $round = $plan->roundOf($game->group);
                    $problem = match (true) {
                        !$plan->hasStarted($round, $finished) => "game {$name} is in {$plan->roundName($round)}, which hasn't started.",
                        $game->deciding                      => "game {$name} is a deciding one.",
                        $game->added                         => "game {$name} is added already.",
                        null !== $game->cancelReason          => "game {$name} is cancelled, the change that adds it has to come first.",
                        isset($moved[$game->id])             => "game {$name} is moved, the change that adds it has to come first.",
                        default                               => null,
                    };
                    if (null !== $problem) {
                        throw $entry->invalid($problem, 'game');
                    }
                    $games[$game->id] = $game->asAdded();
                    $changes[] = new AddedGame($game->id);

                    break;

                case MovedGame::KIND:
                    $entry->only('change', 'game', 'before', 'finished');
                    $game = self::game($entry, $games + $removed);
                    $before = $entry->isNull('before') ? null : $entry->string('before');
                    if ($before === $game->id) {
                        throw $entry->invalid("a game isn't moved before itself.", 'before');
                    }
                    $rounds = $entry->ints('finished');
                    foreach ($rounds as $i => $round) {
                        if (!isset($finished[$round]) || array_search($round, $rounds, true) !== $i) {
                            throw $entry->invalid(
                                sprintf('%d has to be a different finished round.', $round),
                                "finished.{$i}",
                            );
                        }
                    }
                    $moved[$game->id] = true;
                    $changes[] = new MovedGame($game->id, $before, $rounds);

                    break;

                case Cancellation::KIND:
                    $entry->only('change', 'game', 'reason');
                    $game = self::game($entry, $games);
                    $name = Id::shown($game->id);
                    $round = $plan->roundOf($game->group);
                    $problem = match (true) {
                        !$plan->hasStarted($round, $finished) => "game {$name} is in {$plan->roundName($round)}, which hasn't started.",
                        null !== $game->cancelReason          => "game {$name} is cancelled already.",
                        isset($results[$game->id])            => "game {$name} has a result, so it can't be cancelled.",
                        $game->deciding && !isset($added[$game->id]) => "game {$name} is a deciding one, the change that adds it has to come first.",
                        default                               => null,
                    };
                    if (null !== $problem) {
                        throw $entry->invalid($problem, 'game');
                    }
                    $reason = $entry->string('reason');
                    $problem = Reason::problem($reason, 'a cancellation');
                    if (null !== $problem) {
                        throw $entry->invalid($problem, 'reason');
                    }
                    $games[$game->id] = $game->withCancelReason($reason);
                    $changes[] = new Cancellation($game->id, $reason);

                    break;

                default:
                    throw $entry->invalid(
                        sprintf('there is no change of the kind %s.', var_export($kind, true)),
                        'change',
                    );
            }
        }

        foreach ($games + $removed as $game) {
            if ($game->deciding && !isset($added[$game->id])) {
                throw $saved->invalid(
                    sprintf('game %s is a deciding one, but no change adds it.', Id::shown($game->id)),
                    'changes',
                );
            }
        }

        return [$changes, $games];
    }

    /**
     * @param array<Game> $games by id
     */
    private static function game(SavedState $entry, array $games) : Game {
        $id = $entry->string('game');

        return $games[$id] ?? throw $entry->invalid(sprintf('the state has no game %s.', Id::shown($id)), 'game');
    }
}
