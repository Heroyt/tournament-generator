<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Pairing\Pairing;

final readonly class Group
{
    /** @var list<int|string> in the order of their seeding, strongest first */
    public array $entrants;

    /**
     * @param array<int|string> $entrants        ids in the order of their seeding, strongest first
     * @param bool              $lowestScoreWins for races and the like
     */
    public function __construct(
        public int|string $id,
        array $entrants,
        public Pairing $pairing,
        public Points $points = new Points(),
        public bool $lowestScoreWins = false,
    ) {
        $count = count($entrants);
        if ($count < 2) {
            throw new InvalidPlanException(
                sprintf('Group %s needs at least two entrants, it has %d.', var_export($id, true), $count)
            );
        }

        // The keys only find an id again, they can't tell 22 from "22"
        $seen = [];
        foreach ($entrants as $entrant) {
            if (isset($seen[$entrant])) {
                throw $seen[$entrant] === $entrant
                    ? new InvalidPlanException(
                        sprintf('Group %s has the entrant %s twice.', var_export($id, true), var_export($entrant, true))
                    )
                    : InvalidPlanException::mixedUp($id, $entrant, $seen[$entrant]);
            }
            $seen[$entrant] = $entrant;
        }
        $this->entrants = array_values($entrants);
    }

    /**
     * @internal
     *
     * @return array<string,mixed> the pairing is still an object, Rules turns it into plain data
     */
    public function toState() : array {
        return [
            'id'              => $this->id,
            'entrants'        => $this->entrants,
            'pairing'         => $this->pairing,
            'points'          => $this->points->toState(),
            'lowestScoreWins' => $this->lowestScoreWins,
        ];
    }

    /**
     * @internal
     */
    public static function fromState(SavedState $state) : self {
        $state->only('id', 'entrants', 'pairing', 'points', 'lowestScoreWins');
        $id = $state->id('id');
        $entrants = $state->ids('entrants');
        $pairing = $state->rule('pairing', Pairing::class);
        $points = Points::fromState($state->map('points'));
        $lowestScoreWins = $state->bool('lowestScoreWins');

        try {
            return new self($id, $entrants, $pairing, $points, $lowestScoreWins);
        } catch (InvalidPlanException $e) {
            // Only the entrants can be refused here, the types of the rest are checked above
            throw $state->invalid($e->getMessage(), 'entrants', $e);
        }
    }
}
