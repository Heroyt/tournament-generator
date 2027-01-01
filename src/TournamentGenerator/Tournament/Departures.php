<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Absence;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;
use TournamentGenerator\Replacement;
use TournamentGenerator\Withdrawal;

/**
 * Who has left the tournament and what that means: the withdrawals and replacements among the changes. Nothing they do
 * is saved twice: who has which spot, who plays which game and which games aren't played follow from them.
 *
 * @internal
 */
final readonly class Departures
{
    /** @var list<WithdrawalEntry> in the order of time */
    public array $withdrawals;

    /** @var list<ReplacementEntry> in the order of time */
    public array $replacements;

    /**
     * @param list<Entry> $changes
     */
    public function __construct(array $changes) {
        $this->withdrawals = array_values(
            array_filter($changes, static fn (Entry $change) : bool => $change instanceof WithdrawalEntry)
        );
        $this->replacements = array_values(
            array_filter($changes, static fn (Entry $change) : bool => $change instanceof ReplacementEntry)
        );
    }

    public function isEmpty() : bool {
        return [] === $this->withdrawals && [] === $this->replacements;
    }

    public function withdrawalOf(int|string $id) : ?WithdrawalEntry {
        return array_find($this->withdrawals, static fn (WithdrawalEntry $one) : bool => $one->entrant === $id);
    }

    /**
     * @return null|int|string who has come in for the entrant, null if nobody has or the entrant has come back since
     */
    public function replacedBy(int|string $id) : int|string|null {
        $by = null;
        foreach ($this->replacements as $one) {
            if ($one->entrant === $id) {
                $by = $one->by;
            } elseif ($one->by === $id) {
                $by = null;
            }
        }

        return $by;
    }

    /**
     * @return null|int|string for whom the entrant came in, null if they didn't
     */
    public function replacing(int|string $id) : int|string|null {
        $old = null;
        foreach ($this->replacements as $one) {
            if ($one->by === $id) {
                $old = $one->entrant;
            }
        }

        return $old;
    }

    public function hasLeft(int|string $id) : bool {
        return null !== $this->withdrawalOf($id) || null !== $this->replacedBy($id);
    }

    /**
     * Whether the entrant left while the round wasn't finished, so that it counts in it.
     */
    public function hasLeftDuring(int|string $id, int $round) : bool {
        $withdrawal = $this->withdrawalOf($id);
        if (null !== $withdrawal && !in_array($round, $withdrawal->finished, true)) {
            return true;
        }

        return null !== $this->replacedBy($id) && array_any(
            $this->replacements,
            static fn (ReplacementEntry $one) : bool => $one->entrant === $id && !in_array($round, $one->finished, true),
        );
    }

    /**
     * @return null|int|string the id among those who have left that reads like the given one, as 7 and "7" are the same
     */
    public function find(int|string $given) : int|string|null {
        foreach ([...$this->withdrawals, ...$this->replacements] as $one) {
            if ((string) $one->entrant === (string) $given && $this->hasLeft($one->entrant)) {
                return $one->entrant;
            }
        }

        return null;
    }

    /**
     * Who has a spot by now that the entrant had.
     *
     * @param int|string  $id    who had it without any replacement
     * @param int         $round the index of the round of its group
     * @param null|string $game  the id of a game with a result, to get who played it
     */
    public function holder(int|string $id, int $round, ?string $game = null) : int|string {
        foreach ($this->replacements as $one) {
            if (
                $one->entrant === $id
                && !in_array($round, $one->finished, true)
                && (null === $game || !in_array($game, $one->kept, true))
            ) {
                $id = $one->by;
            }
        }

        return $id;
    }

    /**
     * Orders by hand follow those who take over results, and those who left during the round drop out of them.
     *
     * @param list<int|string> $ids of an order
     *
     * @return list<int|string>
     */
    public function standing(array $ids, int $round) : array {
        $standing = [];
        foreach ($ids as $id) {
            $id = $this->takenOver($id, $round);
            if (!$this->hasLeftDuring($id, $round)) {
                $standing[] = $id;
            }
        }

        return $standing;
    }

    /**
     * @param int $round the index of the round
     *
     * @return int|string who has the results by now that the entrant had in the round
     */
    public function takenOver(int|string $id, int $round) : int|string {
        foreach ($this->replacements as $one) {
            if (Replacement::TakesOverResults === $one->results && $one->entrant === $id && !in_array($round, $one->finished, true)) {
                $id = $one->by;
            }
        }

        return $id;
    }

    /**
     * Whether a game of the round between these is deleted.
     *
     * @param list<int|OpenSpot|string> $players who plays in it
     */
    public function isDeleted(array $players, int $round) : bool {
        return array_any(
            $this->withdrawals,
            static fn (WithdrawalEntry $one) : bool => Withdrawal::AllGamesDeleted === $one->games
                && !in_array($round, $one->finished, true)
                && in_array($one->entrant, $players, true),
        );
    }

    /**
     * Who is missing in a game that has no result and isn't cancelled. The withdrawals are looked at in the order of
     * time: once a game is decided or not played, a later one changes nothing about it.
     *
     * @param list<int|OpenSpot|string> $players who plays in it
     * @param bool                      $started whether its round has, so that an open spot stays empty
     *
     * @return array{null|Absence,list<int>} and the places among the players of those who are missing because they
     *                                       withdrew
     */
    public function absence(array $players, int $round, bool $started) : array {
        $vacant = $started ? count(array_filter($players, static fn (mixed $one) : bool => $one instanceof OpenSpot)) : 0;
        $left = count($players) - $vacant;
        if ($left < 2) {
            return [Absence::NotPlayed, []];
        }
        $gone = [];
        foreach ($this->withdrawals as $one) {
            $seat = in_array($round, $one->finished, true) ? false : array_search($one->entrant, $players, true);
            if (false === $seat) {
                continue;
            }
            $gone[] = $seat;
            --$left;
            if (Withdrawal::OpenGamesUnplayed === $one->games) {
                return [Absence::NotPlayed, $gone];
            }
            if ($left < 2) {
                return [Absence::DecidedWithoutPlay, $gone];
            }
        }

        return [[] === $gone ? null : Absence::OthersPlay, $gone];
    }

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot without any replacement, by the id of the group
     *
     * @return array<list<int|OpenSpot|string>> who has each spot by now
     */
    public function substituted(Plan $plan, array $lineups) : array {
        if ([] === $this->replacements) {
            return $lineups;
        }
        foreach ($lineups as $group => $lineup) {
            $round = $plan->roundOf($group);
            $lineups[$group] = array_map(
                fn (int|OpenSpot|string $id) : int|OpenSpot|string => $id instanceof OpenSpot ? $id : $this->holder($id, $round),
                $lineup,
            );
        }

        return $lineups;
    }
}
