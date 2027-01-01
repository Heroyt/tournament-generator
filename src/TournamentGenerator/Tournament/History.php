<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\AddedGame;
use TournamentGenerator\CancelledGame;
use TournamentGenerator\Category;
use TournamentGenerator\Change;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\MovedGame;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\ProgressionSpot;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Round;
use TournamentGenerator\Table;
use TournamentGenerator\Tie;
use TournamentGenerator\WithdrawnEntrant;

/**
 * What was decided so far, as a tournament gives it out: the changes by hand and the finished rounds.
 *
 * @internal
 */
final readonly class History
{
    public function __construct(private State $state) {}

    /**
     * @return list<Change> see Tournament::changes()
     */
    public function changes() : array {
        $plan = $this->state->plan;
        $games = array_column($this->state->games, null, 'id');
        $stopped = $removed = [];
        foreach ($this->state->finished as $done) {
            $stopped += array_fill_keys($done->cancelled, true);
            foreach ($done->removed as [$game]) {
                $games[$game->id] = $game;
                $removed[$game->id] = true;
            }
        }
        $game = fn (string $id) : Game => $this->state->shown($games[$id]);
        $orders = new Ties($this->state)->orders();

        $changes = [];
        foreach ($this->state->changes as $place => $entry) {
            $changes[] = match (true) {
                $entry instanceof OrderByHandEntry       => $orders[$place],
                $entry instanceof PointsAdjustmentEntry  => $entry->adjustment,
                $entry instanceof LateEntrantEntry       => $entry->late,
                $entry instanceof PlanChangeEntry        => $entry->change,
                $entry instanceof CancellationEntry      => new CancelledGame($game($entry->game), $entry->reason, isset($stopped[$entry->game])),
                $entry instanceof AddedGameEntry         => new AddedGame($game($entry->game)),
                $entry instanceof MovedGameEntry         => new MovedGame($game($entry->game), $entry->before),
                $entry instanceof AddedDecidingGameEntry => new AddedDecidingGame($game($entry->game), isset($removed[$entry->game])),
                $entry instanceof WithdrawalEntry        => new WithdrawnEntrant($plan->entrant($entry->entrant), $entry->games),
                $entry instanceof ReplacementEntry       => new ReplacedEntrant($plan->entrant($entry->entrant), $plan->entrant($entry->by), $entry->results),
                $entry instanceof CorrectionEntry        => new CorrectedResult($game($entry->game), $entry->before, $entry->after, $entry->reason, $entry->laterRounds),
            };
        }

        return $changes;
    }

    /**
     * @return list<FinishedRound> see Tournament::finishedRounds()
     */
    public function finishedRounds(?Category $category) : array {
        $plan = $this->state->plan;
        $builder = new TableBuilder($this->state);

        /** @var array<Table> $tables by the id of the group */
        $tables = [];
        $rounds = [];
        foreach ($this->state->finished as $round => $done) {
            $own = $plan->categoryOfRound($round);
            if (null !== $category && $own !== $category) {
                continue;
            }
            $spots = [];
            foreach ($plan->progressions->spotsAfter($round, $this->state->finished) as [$group, $spot, $rule, $id, $open]) {
                if (null === $id) {
                    $from = null !== $open && 1 === count($open->from) ? $open->from[0]->id : null;
                    $spots[] = new ProgressionSpot($group->id, $spot, null, $from, $open?->rank, $rule);

                    continue;
                }
                $entrant = $plan->entrant($id);
                $source = array_find($rule->sources(), fn (Group $source) : bool => in_array($id, $this->state->members($source->id), true));
                $rank = null;
                if (null !== $source) {
                    $tables[$source->id] ??= $builder->of($this->state->group($source->id));
                    $rank = array_find($tables[$source->id]->rows, static fn ($row) : bool => $row->entrant === $entrant)?->rank;
                }
                $spots[] = new ProgressionSpot($group->id, $spot, $entrant, $source?->id, $rank, $rule);
            }

            /** @var Round<Entrant|ProgressionRule> $played ids are SimpleEntrants in the plan of a tournament */
            $played = $plan->rounds[$round];
            $rounds[] = new FinishedRound($own?->id, $plan->roundNumber($round), $played, $spots, $this->ties($done));
        }

        return $rounds;
    }

    /**
     * @return list<Tie> see Tournament::tiesDecidedBySeeding()
     */
    public function tiesDecidedBySeeding() : array {
        return array_merge([], ...array_map($this->ties(...), array_values($this->state->finished)));
    }

    /**
     * @return list<Tie> those of the finished round in which the seeding decided
     */
    private function ties(Finishing $done) : array {
        return array_map(
            fn (array $tie) : Tie => new Tie($tie[0], array_map($this->state->plan->entrant(...), $tie[1])),
            $done->ties,
        );
    }
}
