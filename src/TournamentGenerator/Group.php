<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Pairing\Pairing;

final readonly class Group
{
    /** @var list<Entrant> in the order of their seeding, strongest first */
    public array $entrants;

    /**
     * The ids of the entrants as they were when the group was made, in the same order.
     *
     * @internal
     *
     * @var list<int|string>
     */
    public array $ids;

    /**
     * @param array<Entrant|int|string> $entrants        in the order of their seeding, strongest first
     * @param bool                      $lowestScoreWins for races and the like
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
        $seen = $objects = $ids = [];
        foreach ($entrants as $given) {
            $identified = IdentifiedEntrant::of($given);
            $entrantId = $identified->id();
            if (isset($seen[$entrantId])) {
                throw $seen[$entrantId] === $entrantId
                    ? new InvalidPlanException(
                        sprintf('Group %s has the entrant %s twice.', var_export($id, true), var_export($entrantId, true))
                    )
                    : InvalidPlanException::mixedUp($id, $entrantId, $seen[$entrantId]);
            }
            $seen[$entrantId] = $ids[] = $entrantId;
            $objects[] = $identified->entrant;
        }
        $this->entrants = $objects;
        $this->ids = $ids;
    }

    /**
     * @internal
     *
     * @param list<int> $spots
     *
     * @return list<int|string> the ids of the entrants who have the spots
     */
    public function idsAt(array $spots) : array {
        return array_map(fn (int $spot) : int|string => $this->ids[$spot], $spots);
    }

    /**
     * @internal
     *
     * @return array<string,mixed> the pairing is still an object, Rules turns it into plain data
     */
    public function toState() : array {
        return [
            'id'              => $this->id,
            'entrants'        => $this->ids,
            'pairing'         => $this->pairing,
            'points'          => $this->points->toState(),
            'lowestScoreWins' => $this->lowestScoreWins,
        ];
    }

    /**
     * @internal
     *
     * @param array<Entrant> $objects the application's objects, by id
     */
    public static function fromState(SavedState $state, array $objects) : self {
        $state->only('id', 'entrants', 'pairing', 'points', 'lowestScoreWins');
        $id = $state->id('id');
        // An object takes the place of the saved id and keeps its type, so that saving again changes nothing
        $entrants = array_map(
            static fn (int|string $entrant) : Entrant|int|string => isset($objects[$entrant])
                ? new IdentifiedEntrant($entrant, $objects[$entrant])
                : $entrant,
            $state->ids('entrants'),
        );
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
