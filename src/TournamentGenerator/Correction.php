<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Throwable;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CorrectionRefusal;
use TournamentGenerator\Exception\InvalidCorrectionException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Tournament\CorrectionEntry;
use TournamentGenerator\Tournament\Corrections;
use TournamentGenerator\Tournament\SavedTournament;
use TournamentGenerator\Tournament\State;

/**
 * What correcting a result of a finished round would do, calculated by Tournament::correction(). It changes nothing:
 * Tournament::correct() of the same tournament applies it.
 *
 * The lists say what letting the entrants move would do, LaterRounds::MoveEntrants. Keeping the later rounds,
 * LaterRounds::Keep, changes only the table of the finished round. While there's a $tie, neither can be done and the
 * lists are empty; settle it with settle(). If the entrants can't move, $cannotMove says why, and only the spots the
 * table would fill differently in the rounds right after are listed.
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class Correction
{
    /**
     * @internal a tournament makes it
     *
     * @param State                                                               $from             the tournament it was made from
     * @param State                                                               $kept             that one with the corrected result
     * @param null|State                                                          $moved            and with the entrants moved, null if they can't
     * @param list<array{null|Group|int|string,array<Entrant|int|string>,string}> $settlements      see settle()
     * @param Game<TEntrant>                                                      $game             the corrected game, as it is now
     * @param null|Result                                                         $given            the result that was given
     * @param null|Result                                                         $result           the result as the game would have it, null if it wasn't played
     * @param null|string                                                         $reason           why it wasn't played
     * @param null|Tie<TEntrant>                                                  $tie              a tie that the corrected result makes and that decides who moves on
     * @param null|CannotFinishRoundException|InvalidLineupChangeException        $cannotMove       why the entrants can't move as the corrected table says: its refusal and ids
     * @param list<SpotChange<TEntrant>>                                          $spotChanges      who would move into which spot of later groups instead of whom
     * @param list<Game<TEntrant>>                                                $lostResults      the played games that would lose their results
     * @param list<Round<ProgressionRule|TEntrant>>                               $unfinishedRounds finished rounds that wouldn't be finished anymore
     * @param list<Game<TEntrant>>                                                $cancelledGames   games whose cancellation would be dropped
     * @param list<Game<TEntrant>>                                                $decidingGames    deciding games added by hand that would be removed
     * @param list<Game<TEntrant>>                                                $addedGames       games added by hand that would be removed
     * @param list<OrderByHand<TEntrant>>                                         $orders           orders by hand that would be dropped
     * @param list<LateEntrant<TEntrant>>                                         $lateEntrants     late entrants who would be removed
     * @param list<PointsAdjustment<TEntrant>>                                    $adjustments      points added or taken by hand that would be dropped
     */
    public function __construct(
        private State $from,
        private State $kept,
        private ?State $moved,
        private array $settlements,
        public Game $game,
        private ?Result $given,
        public ?Result $result,
        public ?string $reason,
        public ?Tie $tie,
        public CannotFinishRoundException|InvalidLineupChangeException|null $cannotMove,
        public array $spotChanges,
        public array $lostResults,
        public array $unfinishedRounds,
        public array $cancelledGames,
        public array $decidingGames,
        public array $addedGames,
        public array $orders,
        public array $lateEntrants,
        public array $adjustments,
        private bool $changesLaterRounds,
    ) {}

    /**
     * @return bool whether it has to be said what happens to the later rounds, as moving the entrants would change one:
     *              other entrants in a group, a lost result, a change by hand that's dropped or a round that isn't
     *              finished anymore. Also true while there's a tie or the entrants can't move.
     */
    public function needsChoice() : bool {
        return null !== $this->tie || $this->changesLaterRounds;
    }

    /**
     * Sets the order of entrants who are level after the corrected round, as Tournament::orderByHand() does in a current
     * one. It's applied with the correction. A deciding game can't be played in a finished round: to have one played,
     * reopen the round instead.
     *
     * @param null|Group|int|string     $group    of the corrected round; null for entrants of different groups
     * @param array<Entrant|int|string> $entrants all who are level with each other, best first
     * @param string                    $reason   why, not empty
     *
     * @return self<TEntrant> the correction with the order, calculated again; this one stays as it is
     *
     * @throws InvalidSettlementException if these entrants aren't level after the correction
     */
    #[NoDiscard]
    public function settle(Group|int|string|null $group, array $entrants, string $reason) : self {
        return new Corrections($this->from)->correction(
            $this->game->id,
            $this->given,
            $this->reason,
            [...$this->settlements, [$group, $entrants, $reason]],
        );
    }

    /**
     * To show the effect first and apply it later, for example after a click on a page: keep this, calculate the
     * correction again from the tournament as it is then and from the same input, and apply it only if this is still
     * the same. It changes with every change of the tournament.
     *
     * @return string a hash of the tournament and the corrected result
     */
    public function fingerprint() : string {
        return hash('xxh128', serialize([SavedTournament::write($this->from), SavedTournament::write($this->kept)]));
    }

    /**
     * @internal see Tournament::correct()
     */
    public function applyTo(State $current, ?LaterRounds $laterRounds) : State {
        $name = Id::shown($this->game->id);
        if ($current !== $this->from) {
            throw $this->refused(
                CorrectionRefusal::Stale,
                "This correction of game {$name} was made from the tournament before another change. Calculate it again "
                . 'with correction().',
            );
        }
        if (null !== $this->tie) {
            $ids = Id::listed(array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $this->tie->entrants));

            throw $this->refused(
                CorrectionRefusal::Tie,
                sprintf(
                    'Correcting game %s leaves %s level %s, which decides who moves on. Settle it first, with '
                    . 'settle(%s, ...) of the correction.',
                    $name,
                    $ids,
                    null === $this->tie->group ? 'across groups' : 'in group ' . Id::shown($this->tie->group),
                    null === $this->tie->group ? 'null' : Id::shown($this->tie->group),
                ),
            );
        }
        if (null !== $this->cannotMove && LaterRounds::MoveEntrants === $laterRounds) {
            throw $this->refused(
                CorrectionRefusal::CannotMove,
                "Correcting game {$name}: the entrants can't move. {$this->cannotMove->getMessage()} Only keeping the later "
                . 'rounds is possible, LaterRounds::Keep.',
                $this->cannotMove,
            );
        }
        if (null === $laterRounds && $this->changesLaterRounds) {
            throw $this->refused(
                CorrectionRefusal::ChoiceNeeded,
                "Correcting game {$name} changes later rounds: say whether the entrants move, LaterRounds::MoveEntrants, "
                . 'or the later rounds stay as they were played, LaterRounds::Keep.'
                . (null === $this->cannotMove ? '' : " The entrants can't move: {$this->cannotMove->getMessage()}"),
                $this->cannotMove,
            );
        }

        $corrected = LaterRounds::Keep === $laterRounds ? $this->kept : $this->moved ?? $this->kept;

        // What was chosen only says something if there was something to choose
        return null === $laterRounds || !$this->changesLaterRounds ? $corrected : self::choosing($corrected, $laterRounds);
    }

    /**
     * @return State the corrected one, whose entry for this correction says what was chosen
     */
    private static function choosing(State $corrected, LaterRounds $laterRounds) : State {
        $changes = $corrected->changes;
        // The last correction is this one
        for ($i = count($changes) - 1; $i >= 0; --$i) {
            $entry = $changes[$i];
            if ($entry instanceof CorrectionEntry) {
                array_splice($changes, $i, 1, [$entry->choosing($laterRounds)]);

                break;
            }
        }

        return $corrected->with(changes: $changes);
    }

    private function refused(CorrectionRefusal $refusal, string $message, ?Throwable $cause = null) : InvalidCorrectionException {
        return new InvalidCorrectionException($message, $refusal, $this->game, $this->tie, $cause);
    }
}
