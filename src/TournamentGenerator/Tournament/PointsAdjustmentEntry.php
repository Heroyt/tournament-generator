<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\PointsAdjustment;

/**
 * @internal
 */
final readonly class PointsAdjustmentEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'pointsAdjustment';

    /**
     * @param PointsAdjustment<Entrant> $adjustment
     */
    public function __construct(public PointsAdjustment $adjustment) {}

    public function toState() : array {
        return [
            'type'        => self::KIND,
            'group'       => $this->adjustment->group,
            'entrant'     => $this->adjustment->id(),
            'addedPoints' => $this->adjustment->points,
            'reason'      => $this->adjustment->reason,
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }
}
