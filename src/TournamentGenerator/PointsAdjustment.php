<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Tournament\Entry;
use TournamentGenerator\Tournament\TimelessEntry;

/**
 * Points added or taken in a group by hand, see Tournament::adjustPoints().
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of the entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class PointsAdjustment implements Change, Entry
{
    use TimelessEntry;

    /** The kind of change in a saved state */
    public const string KIND = 'pointsAdjustment';

    /**
     * @internal a tournament makes it
     *
     * @param int|string $group   id of the group
     * @param TEntrant   $entrant
     * @param int        $points  added, or taken if they're below zero; never zero
     * @param int|string $id      the entrant's id as it was when the points were given
     */
    public function __construct(
        public int|string $group,
        public Entrant $entrant,
        public int $points,
        public string $reason,
        private int|string $id,
    ) {}

    /**
     * @internal
     *
     * @return int|string the entrant's id as it was when the points were given
     */
    public function id() : int|string {
        return $this->id;
    }

    /**
     * @internal
     *
     * @return self<Entrant> the same with the object the plan has for the entrant
     */
    public function of(Plan $plan) : self {
        return new self($this->group, $plan->entrant($this->id), $this->points, $this->reason, $this->id);
    }

    /**
     * @internal
     */
    public function toState() : array {
        return [
            'type'        => self::KIND,
            'group'       => $this->group,
            'entrant'     => $this->id,
            'addedPoints' => $this->points,
            'reason'      => $this->reason,
        ];
    }

    /**
     * @internal
     */
    public function isOfGame(string $game) : bool {
        return false;
    }
}
