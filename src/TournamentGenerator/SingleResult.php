<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidResultException;

/**
 * How a game ended for one of its entrants.
 */
final readonly class SingleResult
{
    public Entrant $entrant;

    /**
     * The id of the entrant as it was when this was made.
     *
     * @internal
     */
    public int|string $id;

    /**
     * @param null|int $score    what the entrant achieved
     * @param null|int $position 1 is the best, entrants with the same one drew; null if it follows from the scores
     */
    public function __construct(
        Entrant|int|string $entrant,
        public ?int $score = null,
        public ?int $position = null,
    ) {
        $identified = IdentifiedEntrant::of($entrant);
        $this->entrant = $identified->entrant;
        $this->id = $identified->id();

        if (null === $score && null === $position) {
            throw new InvalidResultException(
                sprintf('The result of %s needs a score, a position or both.', var_export($this->id, true))
            );
        }
        if (null !== $score && ($score > Limits::SCORE || $score < -Limits::SCORE)) {
            throw new InvalidResultException(
                sprintf(
                    'The result of %s: a score is at most %d, above or below zero, not %d.',
                    var_export($this->id, true),
                    Limits::SCORE,
                    $score,
                )
            );
        }
    }
}
