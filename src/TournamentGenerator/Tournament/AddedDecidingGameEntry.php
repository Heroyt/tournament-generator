<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * A deciding game was added. The game itself is with the others.
 *
 * @internal
 */
final readonly class AddedDecidingGameEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'decidingGame';

    public function __construct(public string $game) {}

    public function toState() : array {
        return ['type' => self::KIND, 'game' => $this->game];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }
}
