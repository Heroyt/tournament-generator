<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\LaterRounds;
use TournamentGenerator\Plan;
use TournamentGenerator\Result;
use TournamentGenerator\SingleResult;

/**
 * The result of a game was corrected after its round was finished. What the correction changed is in the results, games
 * and finished rounds; this keeps its place in time and what was decided, and the finished rounds named by these changes
 * can have later groups whose entrants differ from their tables, see Reselection.
 *
 * @internal
 */
final readonly class CorrectionEntry implements Entry
{
    use TimelessEntry;

    public const string KIND = 'correction';

    /**
     * @param null|Result      $before      what the game had, null if it was cancelled
     * @param null|Result      $after       what it got, null if the result was taken back
     * @param null|string      $reason      why it wasn't played, only if the result was taken back
     * @param null|LaterRounds $laterRounds what was chosen, null if the correction changed no later round
     */
    public function __construct(
        public string $game,
        public ?Result $before,
        public ?Result $after,
        public ?string $reason,
        public ?LaterRounds $laterRounds = null,
    ) {}

    public function choosing(LaterRounds $laterRounds) : self {
        return new self($this->game, $this->before, $this->after, $this->reason, $laterRounds);
    }

    /**
     * @return bool whether the plan has everybody whom the results name
     */
    public function isKnownTo(Plan $plan) : bool {
        return array_all(
            [...$this->before->results ?? [], ...$this->after->results ?? []],
            static fn (SingleResult $one) : bool => $plan->hasEntrant($one->id),
        );
    }

    /**
     * @param list<int|string> $ids
     *
     * @return bool whether a result here names one of them
     */
    public function names(array $ids) : bool {
        return array_any(
            [...$this->before->results ?? [], ...$this->after->results ?? []],
            static fn (SingleResult $one) : bool => in_array($one->id, $ids, true),
        );
    }

    public function toState() : array {
        return [
            'type'        => self::KIND,
            'game'        => $this->game,
            'before'      => self::saved($this->before),
            'after'       => self::saved($this->after),
            'reason'      => $this->reason,
            'laterRounds' => $this->laterRounds?->value,
        ];
    }

    public function isOfGame(string $game) : bool {
        return $this->game === $game;
    }

    /**
     * The same shape as a result in the saved results, which names its entrants too: who played the game is what was
     * decided then, and may be somebody else by now.
     *
     * @return null|array{entrants:list<int|string>,positions:list<null|int>,scores:null|list<null|int>}
     */
    private static function saved(?Result $result) : ?array {
        return null === $result
            ? null
            : [
                'entrants'  => array_map(static fn (SingleResult $one) : int|string => $one->id, $result->results),
                'positions' => array_column($result->results, 'position'),
                'scores'    => null === $result->results[0]->score ? null : array_column($result->results, 'score'),
            ];
    }
}
