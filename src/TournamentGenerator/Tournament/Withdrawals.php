<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\Replacement;
use TournamentGenerator\Withdrawal;

/**
 * Entrants who leave the tournament: withdrawing, undoing that, and replacing. Each is one change, and everything it
 * means follows from it, see Departures.
 *
 * @internal
 */
final readonly class Withdrawals
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::withdraw().
     */
    public function withdraw(Entrant|int|string $entrant, Withdrawal $games) : State {
        $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
        $this->refuseOver($given, 'withdraw');
        $id = $this->member($given);
        $this->refuseReplaced($id, "can't withdraw");
        if (null !== $this->state->lineups->departures->withdrawalOf($id)) {
            throw $this->refused(
                sprintf(
                    'The entrant %s has withdrawn already. To choose differently for their games, undo that with '
                    . 'restoreEntrant() first.',
                    Id::shown($id),
                ),
                LineupRefusal::Withdrawn,
                [$id],
            );
        }

        return $this->state->with(
            changes: [...$this->state->changes, new WithdrawalEntry($id, $games, array_keys($this->state->finished))],
        );
    }

    /**
     * See Tournament::restoreEntrant().
     */
    public function restore(Entrant|int|string $entrant) : State {
        $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
        $id = $this->member($given);
        $departures = $this->state->lineups->departures;
        $this->refuseReplaced($id, "can't come back");
        $withdrawal = $departures->withdrawalOf($id) ?? throw $this->refused(
            sprintf("The entrant %s hasn't withdrawn, there's nothing to undo.", Id::shown($id)),
            LineupRefusal::NotWithdrawn,
            [$id],
        );
        $plan = $this->state->plan;
        foreach (array_keys($this->state->finished) as $round) {
            if (in_array($round, $withdrawal->finished, true)) {
                continue;
            }
            $group = array_find(
                $plan->rounds[$round]->groups,
                fn (Group $group) : bool => in_array($id, $this->state->lineups->held($group->id), true),
            );
            if (null !== $group) {
                $category = $plan->categoryOfRound($round);

                throw $this->refused(
                    sprintf(
                        "The entrant %s can't come back: %s was finished without them. Reopen it with "
                        . 'reopenRound(%s) first.',
                        Id::shown($id),
                        $plan->roundName($round),
                        null === $category ? '' : Id::shown($category->id),
                    ),
                    LineupRefusal::RoundFinished,
                    [$id],
                    group: $group->id,
                );
            }
        }
        $object = $plan->entrant($id);
        $without = array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => isset($this->state->results[$game->id])
                    && in_array($object, $game->withdrawn, true),
            )
        );
        if ([] !== $without) {
            throw $this->refused(
                sprintf(
                    "The entrant %s can't come back, games were played without them: %s. Remove these results with "
                    . 'removeResult() first.',
                    Id::shown($id),
                    Id::ofGames($without),
                ),
                LineupRefusal::HasResult,
                [$id],
                games: $without,
            );
        }

        // A game that another withdrawal deleted since can have been played without them, which doesn't show while it is
        // deleted. Its result can't come back with it, as they're there again
        $results = $this->state->results;
        $absent = $this->state->absent;
        foreach ($this->state->games as $game) {
            if (!$game->isDeleted() || !isset($absent[$game->id])) {
                continue;
            }
            $players = $this->state->lineups->players($game, true);
            if (array_any($absent[$game->id], static fn (int $seat) : bool => $players[$seat] === $id)) {
                unset($results[$game->id], $absent[$game->id]);
            }
        }

        return $this->state->with(
            results: $results,
            changes: array_values(
                array_filter($this->state->changes, static fn (Entry $change) : bool => $change !== $withdrawal)
            ),
            absent: $absent,
        );
    }

    /**
     * See Tournament::replace().
     */
    public function replace(Entrant|int|string $old, Entrant|int|string $new, Replacement $results) : State {
        $state = $this->state;
        $plan = $state->plan;
        $departures = $state->lineups->departures;
        $given = $old instanceof Entrant ? $old->id() : $old;
        $this->refuseOver($given, 'be replaced');
        $old = $this->member($given);
        $this->refuseReplaced($old, "can't be replaced again");

        $identified = IdentifiedEntrant::of($new);
        $id = $identified->id();
        if (is_string($id) && 1 !== preg_match('//u', $id)) {
            throw $this->refused(
                sprintf('The id of an entrant has to be valid UTF-8 text, not the bytes %s.', bin2hex($id)),
                LineupRefusal::InvalidEntrant,
                [$id],
            );
        }
        // As in the whole library, 7 and "7" are the same id
        $id = $this->find($id) ?? $id;
        if ($id === $old) {
            throw $this->refused(
                sprintf("The entrant %s can't replace themselves.", Id::shown($old)),
                LineupRefusal::InvalidEntrant,
                [$id],
            );
        }
        if (null !== $departures->withdrawalOf($id)) {
            throw $this->refused(
                sprintf(
                    "The entrant %s has withdrawn and can't come in for %s. Undo that with restoreEntrant() first.",
                    Id::shown($id),
                    Id::shown($old),
                ),
                LineupRefusal::Withdrawn,
                [$id],
            );
        }

        // Where the old one has a spot that isn't over
        $groups = [];
        foreach ($plan->groups as $group) {
            if (!isset($state->finished[$plan->roundOf($group->id)]) && in_array($old, $state->lineups->known($group->id), true)) {
                $groups[] = $group;
            }
        }
        if ([] === $groups) {
            throw $this->refused(
                sprintf(
                    'The entrant %s has no spot in a current or later round, there is nothing to take over.',
                    Id::shown($old),
                ),
                LineupRefusal::NoSpot,
                [$old],
            );
        }
        foreach ($groups as $group) {
            $round = $plan->roundOf($group->id);
            foreach ($plan->rounds[$round]->groups as $other) {
                if (in_array($id, $state->members($other->id), true)) {
                    // Who the old one came in for is still in the table only for the games that stayed with them
                    $kept = $departures->replacedBy($id) === $old ? $this->playedBy($other, $id) : [];

                    throw $this->refused(
                        sprintf(
                            "The entrant %s can't come in for %s: they already play in group %s of %s. An entrant plays "
                            . 'in one group of a round.%s',
                            Id::shown($id),
                            Id::shown($old),
                            Id::shown($other->id),
                            $plan->roundName($round),
                            [] === $kept ? '' : sprintf(
                                ' To take back a replacement made by mistake, remove the results of %s with '
                                . 'removeResult(), replace %s by %s, and record them again.',
                                Id::ofGames($kept),
                                Id::shown($old),
                                Id::shown($id),
                            ),
                        ),
                        LineupRefusal::AlreadyInRound,
                        [$id],
                        $other->id,
                        $kept,
                    );
                }
            }
        }
        $place = new LineupChanges($state)->placeLater($groups, $id);
        if (null !== $place) {
            [$has, $into, $round] = $place;

            throw $this->refused(
                sprintf(
                    "The entrant %s can't come in for %s: they already have a place in group %s in %s, and a rule of "
                    . 'group %s could give them a second one there.',
                    Id::shown($id),
                    Id::shown($old),
                    Id::shown($has->id),
                    $plan->roundName($round),
                    Id::shown($into->id),
                ),
                LineupRefusal::InLaterRound,
                [$id],
                $has->id,
            );
        }

        $twice = new LineupChanges($state)->certainTwice($plan, $groups, $id);
        if (null !== $twice) {
            [$has, $into, $later] = $twice;

            throw $this->refused(
                sprintf(
                    "The entrant %s can't come in for %s: they play in group %s, and everybody of it and of group %s "
                    . 'moves into %s, so they would be in it twice. Take another entrant, or change the rules of that '
                    . 'round with changePlan() first.',
                    Id::shown($id),
                    Id::shown($old),
                    Id::shown($has->id),
                    Id::shown($into->id),
                    $plan->roundName($later),
                ),
                LineupRefusal::InLaterRound,
                [$id],
                $has->id,
            );
        }

        try {
            $plan = $plan->withSubstitute(new IdentifiedEntrant($id, $identified->entrant));
        } catch (InvalidPlanException $e) {
            throw $this->refused($e->getMessage(), LineupRefusal::InvalidEntrant, [$id]);
        }

        // Games with a result that stay with the old one: all they played if the new one starts at zero, or if they're
        // deleted, otherwise only those played without them
        $object = $state->plan->entrant($old);
        $kept = [];
        foreach ($state->games as $game) {
            if (
                isset($state->results[$game->id])
                && in_array($object, $game->entrants, true)
                && (
                    Replacement::StartsAtZero === $results
                    || $game->isDeleted()
                    || in_array($object, $game->withdrawn, true)
                )
            ) {
                $kept[] = $game->id;
            }
        }

        // With the objects the plan has now: one can stand in place of a plain id
        $changes = array_map(
            static fn (Entry $change) : Entry => $change instanceof OrderByHandEntry ? $change->of($plan) : $change,
            $state->changes,
        );

        return $state->with(
            changes: [...$changes, new ReplacementEntry($old, $id, $results, array_keys($state->finished), $kept)],
            plan: $plan,
        );
    }

    /**
     * @return list<Game> the games of the group with a result that the entrant played
     */
    private function playedBy(Group $group, int|string $entrant) : array {
        $object = $this->state->plan->entrant($entrant);

        return array_values(
            array_filter(
                $this->state->games($group),
                fn (Game $game) : bool => isset($this->state->results[$game->id])
                    && !$game->isDeleted()
                    && in_array($object, $game->entrants, true),
            )
        );
    }

    /**
     * @return null|int|string the id of the entrant who is or was in the tournament and reads like this one
     */
    private function find(int|string $given) : int|string|null {
        foreach (array_keys($this->state->plan->groups) as $group) {
            $id = Id::among($this->state->lineups->held($group), $given);
            if (null !== $id) {
                return $id;
            }
        }

        // A changed plan can have left somebody who has left without a spot
        return $this->state->lineups->departures->find($given);
    }

    private function member(int|string $given) : int|string {
        return $this->find($given) ?? throw $this->refused(
            sprintf('The tournament has no entrant %s.', Id::shown($given)),
            LineupRefusal::UnknownEntrant,
            [$given],
        );
    }

    private function refuseOver(int|string $entrant, string $what) : void {
        if ($this->state->isOver()) {
            throw $this->refused(
                sprintf("The tournament is over, the entrant %s can't %s anymore.", Id::shown($entrant), $what),
                LineupRefusal::TournamentOver,
                [$entrant],
            );
        }
    }

    private function refuseReplaced(int|string $id, string $consequence) : void {
        $by = $this->state->lineups->departures->replacedBy($id);
        if (null === $by) {
            return;
        }

        throw $this->refused(
            sprintf(
                'The entrant %s %s, as %s has come in for them. Do it with %s instead.',
                Id::shown($id),
                $consequence,
                Id::shown($by),
                Id::shown($by),
            ),
            LineupRefusal::Replaced,
            [$by],
        );
    }

    /**
     * @param list<int|string> $entrants
     * @param list<Game>       $games
     */
    private function refused(
        string $message,
        LineupRefusal $why,
        array $entrants,
        int|string|null $otherGroup = null,
        array $games = [],
        int|string|null $group = null,
    ) : InvalidLineupChangeException {
        return new InvalidLineupChangeException($message, $why, $group, $entrants, $otherGroup, $games);
    }
}
