<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\IdentifiedEntrant;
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

    /**
     * @param array<int,FinishedRound> $finished by the index of each finished round
     * @param list<Change>             $changes  with the withdrawals and replacements among them
     */
    public function __construct(
        private Plan $plan,
        array $finished,
        array $changes,
    ) {
        $this->departures = new Departures($changes);
        $this->original = $plan->progressions->lineups($finished);
        $this->byGroup = $this->departures->substituted($plan, $this->original);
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
        foreach ($this->original[$group] as $id) {
            if ($id instanceof OpenSpot) {
                continue;
            }
            $held[] = $id;
            foreach ($this->departures->replacements as $one) {
                if ($one->entrant === $id && !in_array($round, $one->finished, true)) {
                    $held[] = $id = $one->by;
                }
            }
        }

        return $held;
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

                return $id instanceof OpenSpot ? $id : $this->departures->holder($id, $round, $played ? $game->id : null);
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
