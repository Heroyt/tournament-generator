<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A result of a finished round was corrected, see Tournament::correct(). The results are those of then: a later change
 * can have given the game another one.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class CorrectedResult implements Change
{
    /**
     * @internal a tournament gives it
     *
     * @param Game<OpenSpot|TEntrant> $game
     * @param null|Result             $before      what the game had, null if it was cancelled
     * @param null|Result             $after       what it got, null if the result was taken back
     * @param null|string             $reason      why the game wasn't played, only if the result was taken back; the
     *                                             cancellation is listed as a CancelledGame too
     * @param null|LaterRounds        $laterRounds what was chosen for the later rounds, null if the correction changed
     *                                             nothing there
     */
    public function __construct(
        public Game $game,
        public ?Result $before,
        public ?Result $after,
        public ?string $reason,
        public ?LaterRounds $laterRounds,
    ) {}
}
