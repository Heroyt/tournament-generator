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

    /**
     * @return self the same, as if the round had never been finished
     */
    public function withoutRound(int $round) : self {
        return new self(
            $this->entrant,
            $this->by,
            $this->results,
            array_values(array_filter($this->finished, static fn (int $other) : bool => $other !== $round)),
            $this->kept,
        );
    }

    public function toState() : array {
        return [
            'change'   => self::KIND,
            'entrant'  => $this->entrant,
            'by'       => $this->by,
            'results'  => $this->results->value,
            'finished' => $this->finished,
            'kept'     => $this->kept,
        ];
    }

    public function isOfGame(string $game) : bool {
        return false;
    }
}
