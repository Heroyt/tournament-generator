<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Game;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;

/**
 * Who has which spot of every group. A spot holds the id an entrant had when they came into the tournament, or is open.
 * In a round that has started, an open spot stays empty.
 *
 * @internal
 */
final readonly class Lineups
{
    /** @var array<list<int|OpenSpot|string>> who has each spot so far, by the id of the group */
    public array $byGroup;

    public Departures $departures;

    /** @var array<list<int|OpenSpot|string>> the same without any replacement */
    private array $original;

    /** @var array<array<int,array{int,?int}>> by group and spot: since when its id is named, see Departures */
    private array $since;

    /**
     * @param array<int,Finishing> $finished by the index of each finished round
     * @param array<int,Entry>     $changes  by their place in the list, with the withdrawals, replacements, late entrants
     *                                       and changes of the plan among them
     */
    public function __construct(
        private Plan $plan,
        array $finished,
        array $changes,
    ) {
        $this->departures = new Departures($changes);
        $this->original = $plan->progressions->lineups($finished);
        if ([] === $this->departures->replacements) {
            $this->since = [];
            $this->byGroup = $this->original;

            return;
        }
        $this->since = $this->named($finished, $changes);
        $byGroup = [];
        foreach ($this->original as $group => $lineup) {
            $round = $plan->roundOf($group);
            foreach ($lineup as $spot => $id) {
                $byGroup[$group][] = $id instanceof OpenSpot
                    ? $id
                    : $this->departures->holder($id, $round, ...$this->since[$group][$spot]);
            }
            $byGroup[$group] ??= [];
        }
        $this->byGroup = $byGroup;
    }

    /**
     * @param array<int,Finishing> $finished
     * @param array<int,Entry>     $changes
     *
     * @return array<array<int,array{int,?int}>> see $since
     */
    private function named(array $finished, array $changes) : array {
        $late = $again = [];
        foreach ($changes as $place => $change) {
            if ($change instanceof LateEntrantEntry) {
                $late[serialize([$change->late->group, $change->late->id()])] = $place;
            } elseif ($change instanceof PlanChangeEntry) {
                foreach ($change->namedAgain as $one) {
                    $again[serialize($one)] = $place;
                }
            }
        }
        $sources = $this->plan->progressions->sources($finished);
        $since = [];
        foreach ($this->original as $group => $lineup) {
            // Late entrants have the last spots
            $first = count($lineup) - count($this->plan->lateEntrants($group));
            $key = $this->plan->groups[$group]->id;
            foreach ($lineup as $spot => $id) {
                if ($id instanceof OpenSpot) {
                    continue;
                }
                $source = $sources[$group][$spot] ?? null;
                $since[$group][$spot] = match (true) {
                    null !== $source => [-1, $source],
                    // One who is joining right now isn't among the changes yet, nothing before applies
                    $spot >= $first  => [$late[serialize([$key, $id])] ?? PHP_INT_MAX, null],
                    default          => [$again[serialize([$key, $id])] ?? -1, null],
                };
            }
        }

        return $since;
    }

    /**
     * @return int|string who has by now the spot that the late entrant got
     */
    public function lateHolder(LateEntrant $late) : int|string {
        $spot = array_search($late->id(), $this->original[$late->group], true);
        assert(false !== $spot);
        $holder = $this->byGroup[$late->group][$spot];
        // Only those who got one have it, so it's no open spot
        assert(!$holder instanceof OpenSpot);

        return $holder;
    }

    /**
     * @return list<int|string> the ids of those who are known in the group, in the order of their spots
     */
    public function known(int|string $group) : array {
        return array_values(
            array_filter($this->byGroup[$group], static fn (int|OpenSpot|string $id) : bool => !$id instanceof OpenSpot)
        );
    }

    /**
     * @return list<int|string> everyone who has or had a spot of the group, as far as replacements go
     */
    public function held(int|string $group) : array {
        $round = $this->plan->roundOf($group);
        $held = [];
        foreach ($this->original[$group] as $spot => $id) {
            if ($id instanceof OpenSpot) {
                continue;
            }
            $held[] = $id;
            if ([] !== $this->departures->replacements) {
                foreach ($this->departures->succession($id, $round, ...$this->since[$group][$spot]) as $one) {
                    $held[] = $one->by;
                }
            }
        }

        return $held;
    }

    /**
     * A replacement that applies to a round again, as once it isn't finished anymore, can give who played a game the
     * results of another one who did.
     *
     * @param list<Game>          $games
     * @param array<string,mixed> $results by the id of the game
     *
     * @return null|array{Game,int|string} the first of the games that somebody would have played twice, and who
     */
    public function playedTwice(array $games, array $results) : ?array {
        if ([] === $this->departures->replacements) {
            return null;
        }
        foreach ($games as $game) {
            if (!isset($results[$game->id])) {
                continue;
            }
            $seen = [];
            foreach ($this->players($game, true) as $id) {
                if ($id instanceof OpenSpot) {
                    continue;
                }
                if (isset($seen[$id])) {
                    return [$game, $id];
                }
                $seen[$id] = true;
            }
        }

        return null;
    }

    /**
     * @param bool $played whether the game has a result, which can keep it with an entrant who was replaced
     *
     * @return list<int|OpenSpot|string> who plays in the game
     */
    public function players(Game $game, bool $played) : array {
        if ([] === $this->departures->replacements) {
            return array_map(fn (int $spot) : int|OpenSpot|string => $this->byGroup[$game->group][$spot], $game->spots);
        }
        $round = $this->plan->roundOf($game->group);

        return array_map(
            function (int $spot) use ($game, $played, $round) : int|OpenSpot|string {
                $id = $this->original[$game->group][$spot];

                if ($id instanceof OpenSpot) {
                    return $id;
                }
                [$place, $source] = $this->since[$game->group][$spot];

                return $this->departures->holder($id, $round, $place, $source, $played ? $game->id : null);
            },
            $game->spots,
        );
    }

    /**
     * @param bool      $played whether the game has a result
     * @param list<int> $absent the places in the game of those who don't play it
     *
     * @return list<IdentifiedEntrant> who plays the game, whose round has started
     */
    public function identified(Game $game, bool $played, array $absent) : array {
        $identified = [];
        foreach ($this->players($game, $played) as $seat => $id) {
            if (!in_array($seat, $absent, true)) {
                assert(!$id instanceof OpenSpot);
                $identified[] = new IdentifiedEntrant($id, $this->plan->entrant($id));
            }
        }

        return $identified;
    }
}
