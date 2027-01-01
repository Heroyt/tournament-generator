<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Absence;
use TournamentGenerator\OpenSpot;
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

    /** @var array<int,ReplacementEntry> by their place among the changes, in the order of time */
    public array $replacements;

    /**
     * @param array<int,Entry> $changes by their place in the list, in the order of time
     */
    public function __construct(array $changes) {
        $this->withdrawals = array_values(
            array_filter($changes, static fn (Entry $change) : bool => $change instanceof WithdrawalEntry)
        );
        $this->replacements = array_filter($changes, static fn (Entry $change) : bool => $change instanceof ReplacementEntry);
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
     * Whether the entrant withdrew while the round wasn't finished, so that it counts in it. Who was replaced during a
     * round has no spot in it anymore, see State::leftDuring().
     */
    public function hasWithdrawnDuring(int|string $id, int $round) : bool {
        $withdrawal = $this->withdrawalOf($id);

        return null !== $withdrawal && !in_array($round, $withdrawal->finished, true);
    }

    /**
     * Whether the entrant has left since the round was finished, so that it can't move them anymore: they have
     * withdrawn, or somebody has come in for them who doesn't take over what they did. Somebody who takes over their
     * results takes their place, as long as they haven't left either. In a round that was finished when they came in,
     * the spot would stay with the one who has left, so there nobody takes their place.
     *
     * @param int       $round   the index of the finished round
     * @param list<int> $targets the indexes of the rounds that the spots are in
     */
    public function hasLeftSince(int|string $id, int $round, array $targets = []) : bool {
        // Of no round in particular: the replacements made since the round was finished
        foreach ($this->succession($id, -1, -1, $round) as $one) {
            if (Replacement::StartsAtZero === $one->results || [] !== array_intersect($targets, $one->finished)) {
                return true;
            }
            $id = $one->by;
        }

        return null !== $this->withdrawalOf($id);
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

    /*
     * Who is this now? A replacement applies to what named the old one before it, never to what was recorded after it:
     * somebody who has been replaced can come back for another one. So whoever asks says since when the id is named:
     *
     * - $place: its place among the changes, for an entry of the list, a late entrant or a name that a change of the
     *   plan gave; -1 for the plan the tournament started with,
     * - $source: for who moved on by a rule, the index of the round whose finishing named them. Only replacements made
     *   after it was finished apply, the others had been made when it was decided.
     */

    /**
     * @param int         $round the index of the round of the spot
     * @param null|string $game  the id of a game with a result, to get who played it
     *
     * @return int|string who has by now the spot that the entrant had, or played the game from it
     */
    public function holder(int|string $id, int $round, int $place, ?int $source, ?string $game = null) : int|string {
        $player = $spot = $id;
        foreach ($this->succession($id, $round, $place, $source) as $one) {
            // A game that stayed with who played it doesn't move on with the spot
            if ($player === $spot && (null === $game || !in_array($game, $one->kept, true))) {
                $player = $one->by;
            }
            $spot = $one->by;
        }

        return $player;
    }

    /**
     * @param int $round the index of the round
     * @param int $place of the entry that names the entrant
     *
     * @return int|string who has the results by now that the entrant had in the round
     */
    public function takenOver(int|string $id, int $round, int $place) : int|string {
        $results = $spot = $id;
        foreach ($this->succession($id, $round, $place, null) as $one) {
            if ($results === $spot && Replacement::TakesOverResults === $one->results) {
                $results = $one->by;
            }
            $spot = $one->by;
        }

        return $results;
    }

    /**
     * @return list<ReplacementEntry> those that gave the spot of the entrant in the round on, each from who the one
     *                                before brought in
     */
    public function succession(int|string $id, int $round, int $place, ?int $source) : array {
        $succession = [];
        foreach ($this->replacements as $at => $one) {
            if (
                $at > $place
                && $one->entrant === $id
                && !in_array($round, $one->finished, true)
                && (null === $source || in_array($source, $one->finished, true))
            ) {
                $succession[] = $one;
                $id = $one->by;
            }
        }

        return $succession;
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
}
