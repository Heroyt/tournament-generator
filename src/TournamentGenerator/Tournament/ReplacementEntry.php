<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Replacement;

/**
 * An entrant was replaced by another one, see Tournament::replace(). Who has which spot and who plays which game follow
 * from it, see Departures.
 *
 * @internal
 */
final readonly class ReplacementEntry implements Entry
{
    public const string KIND = 'replacement';

    /**
     * @param int|string   $entrant  the id of the one who left
     * @param int|string   $by       the id of the one who came in
     * @param list<int>    $finished the indices of the rounds that were finished then, which keep the old one
     * @param list<string> $kept     ids of games that stay with the old one as long as they have a result
     */
    public function __construct(
        public int|string $entrant,
        public int|string $by,
        public Replacement $results,
        public array $finished,
        public array $kept,
    ) {}

    public function toState() : array {
        return [
            'type'           => self::KIND,
            'entrant'        => $this->entrant,
            'by'             => $this->by,
            'resultsAre'     => $this->results->value,
            'finishedBefore' => $this->finished,
            'keptGames'      => $this->kept,
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }

    /**
     * @param array<string,mixed> $games ids of games, as keys
     *
     * @return self the same, without these games staying with the old one: they have no result anymore
     */
    public function withoutKept(array $games) : self {
        $kept = array_values(array_filter($this->kept, static fn (string $id) : bool => !isset($games[$id])));

        return $kept === $this->kept
            ? $this
            : new self($this->entrant, $this->by, $this->results, $this->finished, $kept);
    }

    public function finishedBefore() : array {
        return $this->finished;
    }

    public function withFinishedBefore(array $rounds) : self {
        return new self($this->entrant, $this->by, $this->results, $rounds, $this->kept);
    }
}
