<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\Limits;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\SavedState;
use TournamentGenerator\SimpleEntrant;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Withdrawal;

/**
 * The saved list of what was done by hand, and what it says about the games.
 *
 * @internal
 */
final readonly class SavedChanges
{
    /**
     * Late entrants, withdrawals and replacements are read before everything else that depends on who has which spot,
     * and with them who a change of the plan has left without one.
     *
     * @param array<Entrant> $objects the application's objects, by id
     *
     * @return array{Plan,array<LateEntrant|ReplacementEntry|WithdrawalEntry>,list<int|string>} the plan with the late entrants, those
     *                                                                                          who came in and those without a spot,
     *                                                                                          the changes by their place in the list
     *                                                                                          and the ids of those without a spot
     */
    public static function lineups(SavedState $saved, Plan $plan, array $objects) : array {
        $changes = $late = [];
        // Everyone who has come into the tournament so far, with the type of the id
        $known = [];
        foreach ($plan->groups as $group) {
            foreach ($group->entries as $entry) {
                if (!$entry instanceof ProgressionRule) {
                    $known[] = $entry;
                }
            }
        }
        $gone = [];
        foreach ($saved->maps('changes') as $entry) {
            if (PlanChange::KIND !== $entry->string('change')) {
                continue;
            }
            foreach ($entry->ids('gone') as $i => $id) {
                if (in_array($id, $known, true)) {
                    continue;
                }
                if (is_string($id) && 1 !== preg_match('//u', $id)) {
                    throw $entry->invalid('an id has to be valid UTF-8 text.', "gone.{$i}");
                }

                try {
                    $plan = $plan->withSubstitute(new IdentifiedEntrant($id, $objects[$id] ?? new SimpleEntrant($id)));
                } catch (InvalidPlanException $e) {
                    throw $entry->invalid($e->getMessage(), "gone.{$i}", $e);
                }
                $known[] = $gone[] = $id;
            }
        }
        foreach ($saved->maps('changes') as $place => $entry) {
            $kind = $entry->string('change');
            if (LateEntrant::KIND === $kind) {
                $entry->only('change', 'group', 'entrant');
                $groupId = $entry->id('group');
                // Not the text "7" for the group 7, or the id would come back with another type
                if (($plan->groups[$groupId] ?? null)?->id !== $groupId) {
                    throw $entry->invalid(sprintf('the plan has no group %s.', Id::shown($groupId)), 'group');
                }
                $id = self::newId($entry, 'entrant');
                self::refuseLeft($entry, new Departures(array_values($changes)), $id, 'entrant');

                try {
                    $plan = $plan->withLateEntrant($groupId, new IdentifiedEntrant($id, $objects[$id] ?? new SimpleEntrant($id)));
                } catch (InvalidPlanException $e) {
                    throw $entry->invalid($e->getMessage(), 'entrant', $e);
                }
                $late[$place] = [$groupId, $id];
                $known[] = $id;
                // A placeholder keeps the place, the object follows
                $changes[$place] = new LateEntrant($groupId, new SimpleEntrant($id), $id);
            } elseif (WithdrawalEntry::KIND === $kind) {
                $entry->only('change', 'entrant', 'games', 'finished');
                $id = self::knownId($entry, new Departures(array_values($changes)), $known);
                $name = $entry->string('games');
                $games = Withdrawal::tryFrom($name) ?? throw $entry->invalid(
                    sprintf('there is no withdrawal of the kind %s.', var_export($name, true)),
                    'games',
                );
                $changes[$place] = new WithdrawalEntry($id, $games, self::finishedList($entry));
            } elseif (ReplacementEntry::KIND === $kind) {
                $entry->only('change', 'entrant', 'by', 'results', 'finished', 'kept');
                $departures = new Departures(array_values($changes));
                // Who has withdrawn can be replaced, who has been replaced can't
                $id = $entry->id('entrant');
                if (!in_array($id, $known, true) || null !== $departures->replacedBy($id)) {
                    throw $entry->invalid(
                        sprintf('%s has to be an entrant who has a spot to give up.', Id::shown($id)),
                        'entrant',
                    );
                }
                $by = self::newId($entry, 'by');
                if ((string) $by === (string) $id || null !== $departures->withdrawalOf($by)) {
                    throw $entry->invalid(
                        sprintf("%s can't come in for %s.", Id::shown($by), Id::shown($id)),
                        'by',
                    );
                }
                $name = $entry->string('results');
                $results = Replacement::tryFrom($name) ?? throw $entry->invalid(
                    sprintf('there is no replacement of the kind %s.', var_export($name, true)),
                    'results',
                );
                $kept = $entry->strings('kept');
                if (count(array_unique($kept)) < count($kept)) {
                    throw $entry->invalid('a game is there twice.', 'kept');
                }

                try {
                    $plan = $plan->withSubstitute(new IdentifiedEntrant($by, $objects[$by] ?? new SimpleEntrant($by)));
                } catch (InvalidPlanException $e) {
                    throw $entry->invalid($e->getMessage(), 'by', $e);
                }
                $known[] = $by;
                $changes[$place] = new ReplacementEntry($id, $by, $results, self::finishedList($entry), $kept);
            }
        }
        // The objects are only now the final ones, a late one can stand in place of a plain id
        foreach ($late as $place => [$group, $id]) {
            $changes[$place] = new LateEntrant($group, $plan->entrant($id), $id);
        }

        return [$plan, $changes, $gone];
    }

    /**
     * @param array<int,mixed> $finished by the index of each finished round
     */
    private static function planChange(SavedState $entry, array $finished) : PlanChange {
        $entry->only(
            'change',
            'added',
            'changed',
            'removed',
            'rankingRules',
            'gameOrder',
            'parallelCategories',
            'finished',
            'gone',
        );
        $rounds = self::finishedList($entry);
        foreach ($rounds as $i => $round) {
            if (!isset($finished[$round])) {
                throw $entry->invalid(sprintf('%d has to be a finished round.', $round), "finished.{$i}");
            }
        }

        return new PlanChange(
            $entry->ids('added'),
            $entry->ids('changed'),
            $entry->ids('removed'),
            $entry->bool('rankingRules'),
            $entry->bool('gameOrder'),
            $entry->bool('parallelCategories'),
            $rounds,
            $entry->ids('gone'),
        );
    }

    /**
     * @param array<list<int|string>> $held     who has or had a spot of each group, by its id
     * @param array<int,mixed>        $finished by the index of each finished round
     */
    private static function pointsAdjustment(SavedState $entry, Plan $plan, array $held, array $finished) : PointsAdjustment {
        $entry->only('change', 'group', 'entrant', 'points', 'reason');
        $group = $entry->startedGroup('group', $plan, $finished);
        $id = $entry->id('entrant');
        if (!in_array($id, $held[$group->id], true)) {
            throw $entry->invalid(sprintf('group %s has no entrant %s.', Id::shown($group->id), Id::shown($id)), 'entrant');
        }
        $points = $entry->int('points');
        if (0 === $points || $points > Limits::POINTS || $points < -Limits::POINTS) {
            throw $entry->invalid(
                sprintf('from 1 to %d points are added or taken, not %d.', Limits::POINTS, $points),
                'points',
            );
        }
        $reason = $entry->string('reason');
        $problem = Reason::problem($reason, 'adding or taking points');
        if (null !== $problem) {
            throw $entry->invalid($problem, 'reason');
        }

        return new PointsAdjustment($group->id, $plan->entrant($id), $points, $reason, $id);
    }

    /**
     * What withdrawals and replacements say about rounds and spots has to fit, once the finished rounds are read.
     *
     * @param array<LateEntrant|ReplacementEntry|WithdrawalEntry> $changes  see lineups()
     * @param array<int,mixed>                                    $finished by the index of each finished round
     */
    public static function checkDepartures(
        SavedState $saved,
        Plan $plan,
        Lineups $lineups,
        array $changes,
        array $finished,
    ) : void {
        foreach ($changes as $place => $change) {
            if (!$change instanceof WithdrawalEntry && !$change instanceof ReplacementEntry) {
                continue;
            }
            foreach ($change->finished as $i => $round) {
                if (!isset($finished[$round])) {
                    throw $saved->invalid(
                        sprintf('%d has to be a finished round.', $round),
                        "changes.{$place}.finished.{$i}",
                    );
                }
            }
        }
        $twice = Finishing::twice($plan, $lineups->byGroup);
        if (null !== $twice) {
            throw $saved->invalid($twice, 'changes');
        }
    }

    private static function newId(SavedState $entry, string $key) : int|string {
        $id = $entry->id($key);
        if (is_string($id) && 1 !== preg_match('//u', $id)) {
            throw $entry->invalid('an id has to be valid UTF-8 text.', $key);
        }

        return $id;
    }

    /**
     * @param list<int|string> $known
     */
    private static function knownId(SavedState $entry, Departures $departures, array $known) : int|string {
        $id = $entry->id('entrant');
        if (!in_array($id, $known, true)) {
            throw $entry->invalid(sprintf('the state has no entrant %s.', Id::shown($id)), 'entrant');
        }
        self::refuseLeft($entry, $departures, $id, 'entrant');

        return $id;
    }

    private static function refuseLeft(SavedState $entry, Departures $departures, int|string $id, string $key) : void {
        if (null !== $departures->find($id)) {
            throw $entry->invalid(sprintf('the entrant %s has left already.', Id::shown($id)), $key);
        }
    }

    /**
     * @return list<int> the indices of finished rounds, whether they are is checked once those are read
     */
    private static function finishedList(SavedState $entry) : array {
        $rounds = $entry->ints('finished');
        if (count(array_unique($rounds)) < count($rounds)) {
            throw $entry->invalid('a round is there twice.', 'finished');
        }

        return $rounds;
    }

    /**
     * @param array<int,string>                                   $paths         where the entries were in a converted state, by their place in the list
     * @param Lineups                                             $lineups       who has each spot
     * @param array<int,mixed>                                    $finished      by the index of each finished round
     * @param array<Game>                                         $games         the saved ones, by id
     * @param array<Game>                                         $removed       deciding games that finishing a round removed, by id: the
     *                                                                           changes that added them stay
     * @param array<string,Result>                                $results       by the id of the game
     * @param array<LateEntrant|ReplacementEntry|WithdrawalEntry> $lineupChanges see lineups()
     *
     * @return array{list<Entry>,array<Game>} the changes, and the games with what they say about them; whether the
     *                                        games named by moves were there is checked later
     */
    public static function read(
        SavedState $saved,
        array $paths,
        Plan $plan,
        Lineups $lineups,
        array $finished,
        array $games,
        array $removed,
        array $results,
        array $lineupChanges,
    ) : array {
        $changes = $orders = $added = $moved = [];
        // An order can name somebody who has been replaced since
        $held = [];
        foreach ($plan->groups as $group) {
            $held[$group->id] = $lineups->held($group->id);
        }
        foreach ($saved->maps('changes') as $place => $entry) {
            if (isset($paths[$place])) {
                $entry = $entry->at($paths[$place]);
            }
            $kind = $entry->string('change');

            switch ($kind) {
                case OrderByHand::KIND:
                    $order = OrderByHand::fromState($entry, $plan, $held, $finished);
                    if (array_any($orders, $order->isOfSameEntrants(...))) {
                        throw $entry->invalid('the state already has an order of these entrants.', 'entrants');
                    }
                    $changes[] = $orders[] = $order;

                    break;

                case WithdrawalEntry::KIND:
                case ReplacementEntry::KIND:
                    $changes[] = $lineupChanges[$place];

                    break;

                case PlanChange::KIND:
                    $changes[] = self::planChange($entry, $finished);

                    break;

                case PointsAdjustment::KIND:
                    $changes[] = self::pointsAdjustment($entry, $plan, $held, $finished);

                    break;

                case LateEntrant::KIND:
                    $change = $lineupChanges[$place];
                    assert($change instanceof LateEntrant);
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

                case AddedDecidingGameEntry::KIND:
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
                    $changes[] = new AddedDecidingGameEntry($game->id);

                    break;

                case AddedGameEntry::KIND:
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
                    $changes[] = new AddedGameEntry($game->id);

                    break;

                case MovedGameEntry::KIND:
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
                    $changes[] = new MovedGameEntry($game->id, $before, $rounds);

                    break;

                case CorrectionEntry::KIND:
                    // Also of a round that was reopened since
                    $changes[] = self::correction($entry, $plan, self::game($entry, $games + $removed)->id);

                    break;

                case CancellationEntry::KIND:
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
                    $changes[] = new CancellationEntry($game->id, $reason);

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
     * The results of a correction are what was decided then: they aren't checked against the game as it is now.
     */
    private static function correction(SavedState $entry, Plan $plan, string $game) : CorrectionEntry {
        $entry->only('change', 'game', 'before', 'after', 'reason', 'laterRounds');
        $results = [];
        foreach (['before', 'after'] as $key) {
            if ($entry->isNull($key)) {
                $results[$key] = null;

                continue;
            }
            $singles = [];
            foreach ($entry->maps($key) as $one) {
                $one->only('entrant', 'score', 'position');
                $id = $one->id('entrant');
                if (!$plan->hasEntrant($id)) {
                    throw $one->invalid(sprintf('the tournament has no entrant %s.', Id::shown($id)), 'entrant');
                }
                $position = $one->isNull('position') ? null : $one->int('position');
                if (null !== $position && $position < 1) {
                    throw $one->invalid(sprintf('%d is no position.', $position), 'position');
                }

                try {
                    $singles[] = new SingleResult(
                        new IdentifiedEntrant($id, $plan->entrant($id)),
                        $one->isNull('score') ? null : $one->int('score'),
                        $position,
                    );
                } catch (InvalidResultException $e) {
                    throw $one->invalid($e->getMessage(), previous: $e);
                }
            }
            $results[$key] = new Result(...$singles);
        }
        if (null === $results['before'] && null === $results['after']) {
            throw $entry->invalid('a correction has a result before or after it.', 'after');
        }
        $reason = $entry->isNull('reason') ? null : $entry->string('reason');
        if ((null === $reason) === (null === $results['after'])) {
            throw $entry->invalid('a reason is there exactly if the result was taken back.', 'reason');
        }
        $problem = null === $reason ? null : Reason::problem($reason, 'a cancellation');
        if (null !== $problem) {
            throw $entry->invalid($problem, 'reason');
        }
        $choice = $entry->isNull('laterRounds') ? null : $entry->string('laterRounds');

        return new CorrectionEntry(
            $game,
            $results['before'],
            $results['after'],
            $reason,
            null === $choice ? null : LaterRounds::tryFrom($choice) ?? throw $entry->invalid(
                sprintf('there is no choice of the kind %s.', var_export($choice, true)),
                'laterRounds',
            ),
        );
    }

    /**
     * @param array<Game> $games by id
     */
    private static function game(SavedState $entry, array $games) : Game {
        $id = $entry->string('game');

        return $games[$id] ?? throw $entry->invalid(sprintf('the state has no game %s.', Id::shown($id)), 'game');
    }
}
