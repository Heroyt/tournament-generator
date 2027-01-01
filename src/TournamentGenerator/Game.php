<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;

/**
 * The template says who can be among the entrants: Game<Team> is a game between teams, Game<Team|OpenSpot> one in
 * which a team may not be known yet.
 *
 * @template-covariant TEntrant of Entrant|OpenSpot = Entrant|OpenSpot
 */
final readonly class Game
{
    /**
     * @internal a tournament makes its games
     *
     * @param string                                          $id           the group's id and the number of the game in the group, for example "A-3"
     * @param int|string                                      $group        id of the group
     * @param list<TEntrant>                                  $entrants     who meet, with an open spot where nobody is known yet
     * @param list<int>                                       $spots        the spots of the group that meet, in the order of the entrants
     * @param bool                                            $deciding     whether it was added to settle a tie: it only orders those who are level,
     *                                                                      and counts for nothing else
     * @param null|string                                     $cancelReason why it was cancelled and won't be played, null if it isn't cancelled; a
     *                                                                      cancelled game counts for nobody
     * @param bool                                            $added        whether the organiser added it with addGame(): it counts like the games of
     *                                                                      the pairing, and it can be removed again
     * @param null|Absence                                    $absence      why it isn't played by everybody: it was decided without being played, it
     *                                                                      isn't played at all or only the others play it; null for any other game
     * @param list<(TEntrant is OpenSpot ? never : TEntrant)> $withdrawn    those among the entrants who don't play it, as they have withdrawn
     * @param bool                                            $deleted      see isDeleted()
     */
    public function __construct(
        public string $id,
        public int|string $group,
        public array $entrants,
        public array $spots,
        public bool $deciding = false,
        public ?string $cancelReason = null,
        public bool $added = false,
        public ?Absence $absence = null,
        public array $withdrawn = [],
        private bool $deleted = false,
    ) {}

    /**
     * @internal
     *
     * @return bool whether a withdrawal deleted it with one of its entrants: the tournament doesn't give it out anymore
     */
    public function isDeleted() : bool {
        return $this->deleted;
    }

    /**
     * @internal
     *
     * @return self<TEntrant> the same game, cancelled for the reason or, with null, not cancelled
     */
    public function withCancelReason(?string $cancelReason) : self {
        return new self(
            $this->id,
            $this->group,
            $this->entrants,
            $this->spots,
            $this->deciding,
            $cancelReason,
            $this->added,
            $this->absence,
            $this->withdrawn,
            $this->deleted,
        );
    }

    /**
     * @internal
     *
     * @param list<int> $spots
     *
     * @return self<TEntrant> the same game between the spots, as they're numbered after its group changed
     */
    public function atSpots(array $spots) : self {
        return new self(
            $this->id,
            $this->group,
            $this->entrants,
            $spots,
            $this->deciding,
            $this->cancelReason,
            $this->added,
            $this->absence,
            $this->withdrawn,
            $this->deleted,
        );
    }

    /**
     * @internal
     *
     * @template TOther of Entrant|OpenSpot
     *
     * @param list<TOther> $entrants those who have its spots
     *
     * @return self<TOther> the same game with them
     */
    public function withEntrants(array $entrants) : self {
        return new self(
            $this->id,
            $this->group,
            $entrants,
            $this->spots,
            $this->deciding,
            $this->cancelReason,
            $this->added,
            $this->absence,
            // Whoever has the same spots now is to be worked out again
            [],
            $this->deleted,
        );
    }

    /**
     * @internal
     *
     * @return self<TEntrant> the same game as one that was added by hand
     */
    public function asAdded() : self {
        return new self(
            $this->id,
            $this->group,
            $this->entrants,
            $this->spots,
            $this->deciding,
            $this->cancelReason,
            true,
            $this->absence,
            $this->withdrawn,
            $this->deleted,
        );
    }

    /**
     * @internal
     *
     * @template TOther of Entrant
     *
     * @param list<TOther> $withdrawn
     *
     * @return self<TEntrant|TOther> the same game with who is missing in it
     */
    public function withAbsence(?Absence $absence, array $withdrawn, bool $deleted = false) : self {
        return new self(
            $this->id,
            $this->group,
            $this->entrants,
            $this->spots,
            $this->deciding,
            $this->cancelReason,
            $this->added,
            $absence,
            $withdrawn,
            $deleted,
        );
    }

    /**
     * @internal
     *
     * @return bool whether somebody plays it or has played it: it isn't cancelled, deleted, decided without being
     *              played or left out
     */
    public function isInPlay() : bool {
        return !$this->deleted && null === $this->cancelReason
            && (null === $this->absence || Absence::OthersPlay === $this->absence);
    }

    /**
     * @internal
     *
     * @return bool whether it takes time and counts for somebody: as isInPlay(), also if it's decided
     */
    public function counts() : bool {
        return !$this->deleted && null === $this->cancelReason && Absence::NotPlayed !== $this->absence;
    }

    /**
     * @internal
     *
     * @return int the number of the game in its group, the end of its id
     */
    public function number() : int {
        return (int) substr($this->id, (int) strrpos($this->id, '-') + 1);
    }

    /**
     * @internal
     *
     * @return self<TEntrant> the game between those who are there, if its round has started and some spot of it stays
     *                        empty: as long as two are left and somebody plays it
     */
    public function withoutEmptySpots() : self {
        if (Absence::NotPlayed === $this->absence || $this->allEntrantsKnown()) {
            return $this;
        }
        $entrants = array_filter($this->entrants, static fn (Entrant|OpenSpot $one) : bool => $one instanceof Entrant);
        if (count($entrants) < 2) {
            return $this;
        }

        return new self(
            $this->id,
            $this->group,
            array_values($entrants),
            array_values(array_intersect_key($this->spots, $entrants)),
            $this->deciding,
            $this->cancelReason,
            $this->added,
            $this->absence,
            $this->withdrawn,
            $this->deleted,
        );
    }

    /**
     * Whether there's no open spot in the game anymore.
     *
     * @phpstan-assert-if-true list<Entrant> $this->entrants
     */
    public function allEntrantsKnown() : bool {
        return array_all($this->entrants, static fn (Entrant|OpenSpot $entrant) : bool => $entrant instanceof Entrant);
    }

    /**
     * A game is made of two or more different spots of its group.
     *
     * @internal
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group
     * @param array<int>                $spots
     *
     * @return null|self null if no game can be made of the spots
     *
     * @throws InvalidPlanException if the group has no points for a game of so many entrants
     */
    public static function at(
        Plan $plan,
        Group $group,
        array $lineup,
        string $id,
        array $spots,
        bool $deciding = false,
    ) : ?self {
        if (count($spots) < 2 || count(array_unique($spots)) < count($spots)) {
            return null;
        }
        if (count($spots) > Limits::ENTRANTS_PER_GAME) {
            throw new InvalidPlanException(
                sprintf(
                    'Group %s: game %s: a game has at most %d entrants, not %d.',
                    Id::shown($group->id),
                    Id::shown($id),
                    Limits::ENTRANTS_PER_GAME,
                    count($spots),
                )
            );
        }
        foreach ($spots as $spot) {
            if (!isset($lineup[$spot])) {
                return null;
            }
        }
        $spots = array_values($spots);

        try {
            $group->points->ofGame(count($spots));
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(
                sprintf('Group %s: game %s: %s', Id::shown($group->id), Id::shown($id), $e->getMessage()),
                previous: $e,
            );
        }

        return new self($id, $group->id, $plan->entrantsAt($lineup, $spots), $spots, $deciding);
    }

    /**
     * A game is saved with the spots that meet, so that it can be saved before it's known who has them.
     *
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return ['id' => $this->id, 'group' => $this->group, 'spots' => $this->spots];
    }

    /**
     * @internal
     *
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot, by the id of the group
     * @param array<int,mixed>                 $finished by the index of each finished round
     * @param array<string,mixed>              $deciding the ids of the deciding games, as keys: which those are is saved
     *                                                   by the changes that added them
     * @param string                           ...$more  other keys that the map has
     */
    public static function fromState(
        SavedState $state,
        Plan $plan,
        array $lineups,
        array $finished,
        array $deciding,
        string ...$more,
    ) : self {
        $state->only('id', 'group', 'spots', ...$more);
        $id = $state->string('id');
        $groupId = $state->id('group');
        $group = $plan->groups[$groupId] ?? null;
        // Not the text "7" for the group 7, or the id would come back with another type
        if ($group?->id !== $groupId) {
            throw $state->invalid(sprintf('the plan has no group %s.', Id::shown($groupId)), 'group');
        }
        $round = $plan->roundOf($groupId);
        if ($plan->progressions->isOpen($groupId) && !$plan->hasStarted($round, $finished)) {
            throw $state->invalid(
                sprintf(
                    'group %s is open, it has no games before %s.',
                    Id::shown($groupId),
                    [] === $plan->categories ? "round {$round} is finished" : $plan->roundName($round) . ' starts',
                ),
                'group',
            );
        }
        // New games are numbered after the others, so the number has to be readable
        $prefix = "{$groupId}-";
        if (!str_starts_with($id, $prefix) || 1 !== preg_match('/^[1-9][0-9]{0,8}$/D', substr($id, strlen($prefix)))) {
            throw $state->invalid(
                sprintf('a game of group %s has an id like %s.', Id::shown($groupId), Id::shown("{$prefix}1")),
                'id',
            );
        }

        $spots = $state->ints('spots');

        try {
            $game = self::at($plan, $group, $lineups[$groupId], $id, $spots, isset($deciding[$id]));
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'spots', $e);
        }

        return $game ?? throw $state->invalid(
            sprintf(
                'a game needs two or more different spots from 0 to %d.',
                count($lineups[$groupId]) - 1,
            ),
            'spots',
        );
    }
}
