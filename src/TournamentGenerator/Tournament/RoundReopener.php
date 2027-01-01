<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\OrderByHand;

/**
 * Reopening a finished round: whether it can be reopened, and what's undone.
 *
 * @internal
 */
final readonly class RoundReopener
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::reopenRound().
     */
    public function reopen(Category|int|string|null $category, bool $dropChanges) : State {
        $round = $this->roundToReopen($category);
        $plan = $this->state->plan;
        $dependents = $plan->dependentRounds($round);
        $this->refuseDependents($round, $dependents);
        $byHand = $this->doneByHand($dependents);
        if (!$dropChanges && [] !== $byHand) {
            throw $this->refusedToDrop($round, $byHand);
        }

        $done = $this->state->finished[$round];
        $isLast = array_key_last($this->state->finished) === $round;
        $finished = $this->withoutRound($round);
        $lineups = $plan->progressions->lineups($finished);

        $cancelled = array_flip($done->cancelled);
        $games = [];
        $dropped = false;
        foreach ($this->state->games as $game) {
            if (!isset($dependents[$plan->roundOf($game->group)])) {
                $games[] = isset($cancelled[$game->id]) ? $game->withCancelReason(null) : $game;
            } elseif (!$game->deciding && !$plan->progressions->isOpen($game->group)) {
                // Open again, with nobody in the spots that were filled
                $games[] = new Game($game->id, $game->group, $plan->entrantsAt($lineups[$game->group], $game->spots), $game->spots);
            } else {
                $dropped = $dropped || !$game->deciding;
            }
        }

        try {
            $games = new Schedule($this->state)->afterReopening(
                // After another round was finished, the order from before this one doesn't fit anymore
                $isLast ? $done->order : null,
                $done->removed,
                $finished,
                $games,
                $dropped,
            );
        } catch (InvalidPlanException $e) {
            throw new CannotReopenRoundException(
                sprintf("%s can't be reopened. %s", ucfirst($plan->roundName($round)), $e->getMessage())
            );
        }
        [$gameNumbers, $taken] = $this->numbers($dependents);

        return new State(
            $plan,
            $this->state->seed,
            new Lineups($plan, $lineups),
            $games,
            $this->state->results,
            $finished,
            array_values(
                array_filter(
                    $this->state->changes,
                    static fn (Change $change) : bool => !in_array($change, $byHand, true)
                        && !($change instanceof Cancellation && isset($cancelled[$change->game])),
                )
            ),
            $gameNumbers,
            $taken,
        );
    }

    /**
     * @return int the finished round that's meant
     */
    private function roundToReopen(Category|int|string|null $category) : int {
        $plan = $this->state->plan;
        $finished = array_keys($this->state->finished);
        if (null !== $category) {
            $category = $plan->category($category);
            $own = array_values(array_intersect($finished, $plan->roundsOf($category)));

            return $own[count($own) - 1] ?? throw new CannotReopenRoundException(
                sprintf("Category %s has no finished round, there's nothing to reopen.", Id::shown($category->id))
            );
        }
        if ([] === $finished) {
            throw new CannotReopenRoundException("No round is finished yet, there's nothing to reopen.");
        }
        if ($plan->parallelCategories) {
            // The last finished round of every category that has one
            $last = [];
            foreach ($plan->categories as $other) {
                $own = array_values(array_intersect($finished, $plan->roundsOf($other)));
                if ([] !== $own) {
                    $last[] = $own[count($own) - 1];
                }
            }
            if (count($last) > 1) {
                throw new AmbiguousRoundException(
                    sprintf(
                        'Several categories have finished rounds, say which category\'s to reopen: %s.',
                        $this->state->categoriesOf($last),
                    )
                );
            }
        }

        // With one category in parallel, or one after the other, that's the one finished last
        return $finished[count($finished) - 1];
    }

    /**
     * @param array<int,true> $dependents the rounds that couldn't start before this one was finished
     */
    private function refuseDependents(int $round, array $dependents) : void {
        $plan = $this->state->plan;
        $name = ucfirst($plan->roundName($round));
        $later = array_find(
            array_reverse(array_keys($this->state->finished)),
            static fn (int $other) : bool => isset($dependents[$other]),
        );
        $category = null === $later ? null : $plan->categoryOfRound($later);
        $played = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => isset($dependents[$plan->roundOf($game->group)])
                    && isset($this->state->results[$game->id]),
            )
        );
        if ([] !== $played) {
            throw new CannotReopenRoundException(
                sprintf(
                    "%s can't be reopened, games that came after it have results: %s. Remove these results with "
                    . 'removeResult() first%s.',
                    $name,
                    Id::ofGames($played),
                    null === $later ? '' : ', those in a finished round after reopening that round',
                ),
                playedGames: $played,
                reopenFirst: $category,
            );
        }
        if (null === $later) {
            return;
        }
        // Without categories, the round that's meant is the one finished last, so nothing finished can depend on it
        assert(null !== $category);

        throw new CannotReopenRoundException(
            sprintf(
                "%s can't be reopened while %s is finished, which couldn't start before it. Reopen that one first, "
                . 'with reopenRound(%s).',
                $name,
                $plan->roundName($later),
                Id::shown($category->id),
            ),
            reopenFirst: $category,
        );
    }

    /**
     * @param array<int,true> $dependents rounds that haven't started once the round is reopened
     *
     * @return list<Change> what was done by hand in them
     */
    private function doneByHand(array $dependents) : array {
        $plan = $this->state->plan;
        $of = [];
        foreach ($this->state->games as $game) {
            if (isset($dependents[$plan->roundOf($game->group)])) {
                $of[$game->id] = true;
            }
        }

        return array_values(
            array_filter(
                $this->state->changes,
                static fn (Change $change) : bool => $change instanceof OrderByHand
                    ? isset($dependents[null === $change->group ? $change->round : $plan->roundOf($change->group)])
                    : array_any(array_keys($of), $change->isOfGame(...)),
            )
        );
    }

    /**
     * @param non-empty-list<Change> $byHand
     */
    private function refusedToDrop(int $round, array $byHand) : CannotReopenRoundException {
        $cancelled = $deciding = $orders = $named = [];
        foreach ($byHand as $change) {
            if ($change instanceof Cancellation) {
                $cancelled[] = $this->state->game($change->game);
                $named[] = sprintf('the cancellation of game %s', Id::shown($change->game));
            } elseif ($change instanceof AddedDecidingGame) {
                $deciding[] = $this->state->game($change->game);
                $named[] = sprintf('deciding game %s', Id::shown($change->game));
            } else {
                assert($change instanceof OrderByHand);
                $orders[] = $change;
                $named[] = sprintf(
                    'the order by hand of %s %s',
                    Id::listed(array_map(static fn ($entrant) => $entrant->id(), $change->entrants)),
                    null === $change->group ? 'across groups' : 'in group ' . Id::shown($change->group),
                );
            }
        }

        return new CannotReopenRoundException(
            sprintf(
                "%s can't be reopened without losing what was done by hand after it: %s. Drop it with "
                . 'reopenRound(dropChanges: true). Before that, cancelled games can be brought back with restoreGame() '
                . 'and deciding games removed with removeDecidingGame().',
                ucfirst($this->state->plan->roundName($round)),
                implode(', ', $named),
            ),
            cancelledGames: $cancelled,
            decidingGames: $deciding,
            orders: $orders,
        );
    }

    /**
     * @return array<int,FinishedRound> the finished rounds without this one; those finished after it forget where the
     *                                  games were before them, which was with this round finished
     */
    private function withoutRound(int $round) : array {
        $finished = [];
        $after = false;
        foreach ($this->state->finished as $other => $done) {
            if ($other === $round) {
                $after = true;

                continue;
            }
            // Without the order, where a removed game was isn't needed, and the game before it can be gone now
            $finished[$other] = $after
                ? $done->withUndo(
                    $done->cancelled,
                    array_map(static fn (array $removed) : array => [$removed[0], null], $done->removed),
                    null,
                )
                : $done;
        }

        return $finished;
    }

    /**
     * An open group loses its games. They were never played, so the numbers of those of its pairing are free for the
     * games it gets next; the numbers of its deciding games aren't.
     *
     * @param array<int,true> $dependents
     *
     * @return array{array<int>,array<list<int>>} State::$gameNumbers and State::$taken
     */
    private function numbers(array $dependents) : array {
        $plan = $this->state->plan;
        $gameNumbers = $this->state->gameNumbers;
        $taken = $this->state->taken;
        foreach ($gameNumbers as $group => $last) {
            if (!isset($dependents[$plan->roundOf($group)]) || !$plan->progressions->isOpen($group)) {
                continue;
            }
            $paired = [0];
            foreach ($this->state->games as $game) {
                if (!$game->deciding && (string) $game->group === (string) $group) {
                    $paired[] = $game->number();
                }
            }
            $numbers = $taken[$group] ?? [];
            // Deciding games are numbered after all others, so those above are of the ones added since
            for ($number = max(max($paired), max([0, ...$numbers])) + 1; $number <= $last; ++$number) {
                $numbers[] = $number;
            }
            if ([] === $numbers) {
                unset($gameNumbers[$group]);
            } else {
                $taken[$group] = $numbers;
            }
        }

        return [$gameNumbers, $taken];
    }
}
