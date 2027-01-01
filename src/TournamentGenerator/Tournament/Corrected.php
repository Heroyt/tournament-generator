<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * The result of a game was corrected after its round was finished. What the correction changed is in the results, games
 * and finished rounds; this keeps its place in time, and the finished rounds named by these changes can have later
 * groups whose entrants differ from their tables, see Reselection.
 *
 * @internal
 */
final readonly class Corrected implements Change
{
    public const string KIND = 'correction';

    public function __construct(public string $game) {}

    public function toState() : array {
        return ['change' => self::KIND, 'game' => $this->game];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }
}
