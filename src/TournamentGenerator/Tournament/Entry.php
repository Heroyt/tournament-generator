<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * Something the organiser did by hand. A state keeps all of them in one list, in the order of time, and takes one back
 * out when it's undone, so that the list holds what still applies.
 *
 * Another kind of change is another class of these, with a name of its own that SavedChanges reads, and one that's
 * public as a Change, which History gives out for it.
 *
 * @internal
 *
 * @phpstan-sealed \TournamentGenerator\OrderByHand|\TournamentGenerator\PointsAdjustment|\TournamentGenerator\LateEntrant|\TournamentGenerator\PlanChange|CancellationEntry|AddedGameEntry|MovedGameEntry|AddedDecidingGameEntry|WithdrawalEntry|ReplacementEntry|CorrectionEntry
 */
interface Entry
{
    /**
     * @return array<string,mixed> as it's saved, with the kind of change at the key "type"
     */
    public function toState() : array;

    /**
     * Whether it's a change of this game, and goes away with it.
     */
    public function isOfGame(string $game) : bool;

    /**
     * @return null|list<int> the indices of the rounds that were finished when it was made, null if it doesn't matter
     *                        for the change
     */
    public function finishedBefore() : ?array;

    /**
     * @param list<int> $rounds indices of rounds
     *
     * @return Entry the same change, made when these rounds were finished
     */
    public function withFinishedBefore(array $rounds) : Entry;
}
