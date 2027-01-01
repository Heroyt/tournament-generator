<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\Exception\FinishRefusal;

/**
 * Why the rules can't fill a round.
 *
 * @internal
 */
final readonly class Problem
{
    /**
     * @param string           $message  the end of the message about the round
     * @param list<int|string> $groups   ids of the receiving groups
     * @param list<int|string> $entrants ids of the entrants it's about
     */
    public function __construct(
        public string $message,
        public FinishRefusal $refusal,
        public array $groups,
        public array $entrants,
    ) {}
}
