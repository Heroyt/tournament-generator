<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * A game was cancelled. The game itself says so too, see Game::$cancelReason.
 *
 * @internal
 */
final readonly class CancellationEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'cancellation';

    public function __construct(
        public string $game,
        public string $reason,
    ) {}

    public function toState() : array {
        return ['type' => self::KIND, 'game' => $this->game, 'reason' => $this->reason];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }
}
