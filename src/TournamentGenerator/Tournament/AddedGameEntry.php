<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * A game was added by hand. The game itself is with the others, and says so too, see Game::$added.
 *
 * @internal
 */
final readonly class AddedGameEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'addedGame';

    public function __construct(public string $game) {}

    public function toState() : array {
        return ['type' => self::KIND, 'game' => $this->game];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }
}
