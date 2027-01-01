<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Correction;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CorrectionRefusal;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Exception\InvalidCorrectionException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SpotChange;
use TournamentGenerator\Tie;

/**
 * Correcting a result of a finished round: the corrected results, what moving the entrants would do to later rounds,
 * and the difference between both.
 *
 * @internal
 */
final readonly class Corrections
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::correction().
     *
     * @param list<array{null|Group|int|string,array<Entrant|int|string>,string}> $settlements the orders by hand to
     *                                                                                         settle ties with, see
     *                                                                                         Correction::settle()
     */
    public function correction(Game|string $game, ?Result $result, ?string $reason, array $settlements = []) : Correction {
        $game = $this->state->game($game);
        $round = $this->state->plan->roundOf($game->group);
        if (!isset($this->state->finished[$round])) {
            throw $this->refused(
                $game,
                CorrectionRefusal::RoundNotFinished,
                $this->state->hasStarted($round)
                    ? sprintf(
                        "is in %s, which isn't finished: record() and removeResult() change its results.",
                        $this->state->plan->roundName($round),
                    )
                    : sprintf('is in %s', $this->state->notStarted($round)),
            );
        }
        $corrected = $this->corrected($game, $round, $result, $reason);
        foreach ($settlements as [$group, $entrants, $why]) {
            $corrected = new Ties($corrected)->orderInFinished($round, $group, $entrants, $why);
        }

        $moved = $tie = $cannotMove = null;

        try {
            $moved = $this->changesNothing($game, $round, $corrected, $settlements)
                ? $corrected
                : new MovingEntrants($corrected, $round)->moved();
        } catch (CannotFinishRoundException $e) {
            $tie = $e->tie;
            $cannotMove = null === $tie ? $e : null;
        } catch (InvalidLineupChangeException $e) {
            $cannotMove = $e;
        } catch (InvalidPlanException $e) {
            $cannotMove = new CannotFinishRoundException($e->getMessage(), FinishRefusal::TooManyGames, previous: $e);
        }

        return $this->effect($game, $round, $result, $reason, $settlements, $corrected, $moved, $tie, $cannotMove);
    }

    /**
     * Whether the correction says what the result says already. Then the later rounds stay as they are, also where that
     * isn't what the table says by now, as after a change of the plan. Only a correction of the round that kept the
     * later rounds can be made up for this way, by moving the entrants after all.
     *
     * @param list<mixed> $settlements
     */
    private function changesNothing(Game $game, int $round, State $corrected, array $settlements) : bool {
        return [] === $settlements
            && ($this->state->results[$game->id] ?? null)?->toState($game)
                === ($corrected->results[$game->id] ?? null)?->toState($game)
            && !array_any(
                $this->state->changes,
                fn (Entry $change) : bool => $change instanceof CorrectionEntry
                    && LaterRounds::Keep === $change->laterRounds
                    && $this->state->plan->roundOf($this->state->anyGameOrRemoved($change->game)->group) === $round,
            );
    }

    /**
     * The tournament with the result as it is corrected and everything else as it was played.
     */
    private function corrected(Game $game, int $round, ?Result $result, ?string $reason) : State {
        $state = $this->state;
        $id = $game->id;
        $had = isset($state->results[$id]);
        if (null === $result) {
            if (!$had) {
                throw $this->refused(
                    $game,
                    CorrectionRefusal::NothingToCorrect,
                    null !== $game->cancelReason
                        ? "is cancelled, so there's no result to remove."
                        : "has no result to remove: it was decided without being played, or isn't played.",
                );
            }
            $problem = null === $reason
                ? "needs the reason why it wasn't played."
                : Reason::problem($reason, 'a cancellation');
            if (null !== $problem) {
                throw $this->refused($game, CorrectionRefusal::InvalidReason, ": {$problem}");
            }
            assert(null !== $reason);
            $state = new Results($state)->removed($game);
            $state = $state->with(
                games: array_map(
                    static fn (Game $other) : Game => $other->id === $id ? $other->withCancelReason($reason) : $other,
                    $state->games,
                ),
                changes: [...$state->changes, new CancellationEntry($id, $reason)],
            );
        } else {
            if (null !== $reason) {
                throw $this->refused(
                    $game,
                    CorrectionRefusal::InvalidReason,
                    ": a reason is only given for a game that wasn't played, without a result.",
                );
            }
            if (null !== $game->cancelReason) {
                // It was played after all
                $done = $state->finished;
                $done[$round] = $done[$round]->withUndo(
                    array_values(array_diff($done[$round]->cancelled, [$id])),
                    $done[$round]->removed,
                    $done[$round]->order,
                );
                $state = $state->with(
                    games: array_map(
                        static fn (Game $other) : Game => $other->id === $id ? $other->withCancelReason(null) : $other,
                        $state->games,
                    ),
                    changes: array_values(
                        array_filter(
                            $state->changes,
                            static fn (Entry $change) : bool => !$change instanceof CancellationEntry || $change->game !== $id,
                        )
                    ),
                    finished: $done,
                );
                $game = $state->game($id);
                if (!$game->isInPlay()) {
                    throw $this->refused(
                        $game,
                        CorrectionRefusal::NothingToCorrect,
                        "takes no result: it isn't played anyway, as an entrant has withdrawn or its spot stays empty.",
                    );
                }
            } elseif (!$had) {
                throw $this->refused(
                    $game,
                    CorrectionRefusal::NothingToCorrect,
                    "has no result to correct: it was decided without being played, or isn't played.",
                );
            }
            $state = new Results($state)->recorded($game, $result);
        }

        $before = $this->state->results[$id] ?? null;

        return $state->with(changes: [...$state->changes, new CorrectionEntry($id, $before, $state->results[$id] ?? null, $reason)]);
    }

    private function refused(Game $game, CorrectionRefusal $refusal, string $problem) : InvalidCorrectionException {
        $name = 'Game ' . Id::shown($game->id);

        return new InvalidCorrectionException(
            str_starts_with($problem, ':') ? $name . $problem : "{$name} {$problem}",
            $refusal,
            $this->state->shown($game),
        );
    }

    /**
     * What differs between the corrected tournament and the one in which the entrants have moved.
     *
     * @param list<array{null|Group|int|string,array<Entrant|int|string>,string}> $settlements
     * @param null|State                                                          $moved       null if the entrants
     *                                                                                         can't move
     */
    private function effect(
        Game $game,
        int $round,
        ?Result $result,
        ?string $reason,
        array $settlements,
        State $corrected,
        ?State $moved,
        ?Tie $tie,
        CannotFinishRoundException|InvalidLineupChangeException|null $cannotMove,
    ) : Correction {
        /** @var Plan<Entrant> $plan ids are SimpleEntrants in the plan of a tournament */
        $plan = $this->state->plan;
        $after = $moved?->lineups->byGroup;
        if (null === $after && null === $tie) {
            // Still said: whom the table would move into the next round
            $selected = new Reselection($corrected)->byTable($round);
            if (null !== $selected) {
                $finished = $corrected->finished;
                $finished[$round] = new Finishing($selected, []);
                $after = new Lineups($plan, $finished, $corrected->changes)->byGroup;
            }
        }
        $changes = [];
        $regrouped = false;
        foreach (array_keys($plan->dependentRounds($round)) as $later) {
            foreach ($plan->rounds[$later]->groups as $group) {
                $old = $corrected->lineups->byGroup[$group->id];
                $new = $after[$group->id] ?? $old;
                $regrouped = $regrouped || !Reselection::sameEntrants($old, $new);
                for ($spot = 0; $spot < max(count($old), count($new)); ++$spot) {
                    $out = self::entrantIn($corrected, $old, $spot);
                    $in = self::entrantIn($corrected, $new, $spot);
                    if ($in !== $out) {
                        $changes[] = new SpotChange($group->id, $spot, $in, $out);
                    }
                }
            }
        }

        $lost = $unfinished = $cancelled = $deciding = $added = $orders = $late = $adjustments = [];
        if (null !== $moved) {
            // Also hidden: a withdrawal made after a round was finished applies to it once it isn't anymore
            $stay = [];
            foreach ($moved->games as $other) {
                if (isset($moved->results[$other->id]) && !$other->isDeleted()) {
                    $stay[$other->id] = true;
                }
            }
            foreach ($corrected->games as $other) {
                if (isset($corrected->results[$other->id]) && !$other->isDeleted() && !isset($stay[$other->id])) {
                    $lost[] = $corrected->shown($other);
                }
            }
            foreach (array_keys(array_diff_key($corrected->finished, $moved->finished)) as $other) {
                $unfinished[] = $plan->rounds[$other];
            }
            // Cancellations made by stopping a round are undone with it, which isn't a change by hand of its own
            $stopped = [];
            foreach (array_diff_key($corrected->finished, $moved->finished) as $done) {
                $stopped += array_flip($done->cancelled);
            }
            $stay = [];
            foreach ($moved->changes as $change) {
                if ($change instanceof CancellationEntry || $change instanceof AddedGameEntry || $change instanceof AddedDecidingGameEntry) {
                    $stay[$change::class . $change->game] = true;
                } elseif ($change instanceof LateEntrantEntry) {
                    $stay[$change::class . serialize([$change->late->group, $change->late->id()])] = true;
                }
            }
            foreach ($corrected->changes as $change) {
                if ($change instanceof CancellationEntry) {
                    if (!isset($stay[$change::class . $change->game]) && !isset($stopped[$change->game])) {
                        $cancelled[] = $corrected->shown($corrected->anyGameOrRemoved($change->game));
                    }
                } elseif ($change instanceof AddedDecidingGameEntry) {
                    if (!isset($stay[$change::class . $change->game])) {
                        $deciding[] = $corrected->shown($corrected->anyGameOrRemoved($change->game));
                    }
                } elseif ($change instanceof AddedGameEntry) {
                    if (!isset($stay[$change::class . $change->game])) {
                        $added[] = $corrected->shown($corrected->anyGameOrRemoved($change->game));
                    }
                } elseif ($change instanceof LateEntrantEntry && !isset($stay[$change::class . serialize([$change->late->group, $change->late->id()])])) {
                    $late[] = $change->late;
                }
            }
            foreach ($corrected->changes as $change) {
                if ($change instanceof PointsAdjustmentEntry && !in_array($change, $moved->changes, true)) {
                    $adjustments[] = $change->adjustment;
                }
            }
            $orders = array_values(
                array_filter(
                    $corrected->orders,
                    static fn (OrderByHand $order) : bool => !array_any($moved->orders, $order->isOfSameEntrants(...)),
                )
            );
            $orders = array_map(new Ties($this->state)->marked(...), $orders);
        }

        return new Correction(
            $this->state,
            $corrected,
            $moved,
            $settlements,
            $this->state->shown($game),
            $result,
            $corrected->counted[$game->id] ?? null,
            $reason,
            $tie,
            $cannotMove,
            $changes,
            $lost,
            $unfinished,
            $cancelled,
            $deciding,
            $added,
            $orders,
            $late,
            $adjustments,
            null !== $cannotMove || $regrouped
            || [] !== [...$lost, ...$unfinished, ...$cancelled, ...$deciding, ...$added, ...$orders, ...$late, ...$adjustments],
        );
    }

    /**
     * @param list<int|OpenSpot|string> $lineup
     */
    private static function entrantIn(State $state, array $lineup, int $spot) : ?Entrant {
        $id = $lineup[$spot] ?? null;

        return null === $id || $id instanceof OpenSpot ? null : $state->plan->entrant($id);
    }
}
