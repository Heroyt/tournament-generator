<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Progression\ProgressionRule;

/**
 * A round that's finished: who moved on from where to where, and what the seeding settled, see
 * Tournament::finishedRounds().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 */
final readonly class FinishedRound
{
    /**
     * @internal a tournament gives it
     *
     * @param null|int|string                 $category the id of its category, null for a plan without categories
     * @param int                             $number   among the rounds of its category, from 1
     * @param Round<ProgressionRule|TEntrant> $round    as the plan has it
     * @param list<ProgressionSpot<TEntrant>> $spots    the spots of later groups that progression rules filled when it
     *                                                  was finished, in the order of the plan and of the spots
     * @param list<Tie<TEntrant>>             $ties     those in which the seeding decided the order of who moved on
     */
    public function __construct(
        public int|string|null $category,
        public int $number,
        public Round $round,
        public array $spots,
        public array $ties,
    ) {}
}
