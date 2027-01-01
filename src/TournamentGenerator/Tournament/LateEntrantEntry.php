<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\LateEntrant;

/**
 * @internal
 */
final readonly class LateEntrantEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'lateEntrant';

    /**
     * @param LateEntrant<Entrant> $late
     */
    public function __construct(public LateEntrant $late) {}

    public function toState() : array {
        return ['type' => self::KIND, 'group' => $this->late->group, 'entrant' => $this->late->id()];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }
}
