<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Progression\ProgressionRule;

/**
 * A part of a tournament with its own rounds, for example beginners and advanced.
 *
 * @template-covariant TGiven of Entrant|int|string|ProgressionRule = Entrant|int|string|ProgressionRule what the
 *     entrant lists of its groups hold, see Group
 */
final readonly class Category
{
    /** @var list<Round<TGiven>> in the order they're played */
    public array $rounds;

    /**
     * @param Round<TGiven> ...$rounds
     */
    public function __construct(
        public int|string $id,
        Round ...$rounds,
    ) {
        if (is_string($id) && 1 !== preg_match('//u', $id)) {
            throw new InvalidPlanException(
                sprintf('The id of a category has to be valid UTF-8 text, not the bytes %s.', bin2hex($id))
            );
        }
        if ([] === $rounds) {
            throw new InvalidPlanException(
                sprintf('Category %s: a category needs at least one round.', Id::shown($id))
            );
        }
        $this->rounds = array_values($rounds);
    }

    /**
     * @internal
     *
     * @return array<string,mixed>
     */
    public function toState() : array {
        return ['id' => $this->id, 'rounds' => array_map(static fn (Round $round) : array => $round->toState(), $this->rounds)];
    }

    /**
     * @internal
     *
     * @param Closure(SavedState):Group $group gives the group that was saved
     */
    public static function fromState(SavedState $state, Closure $group) : self {
        $state->only('id', 'rounds');
        $id = $state->id('id');
        $rounds = array_map(static fn (SavedState $round) : Round => Round::fromState($round, $group), $state->maps('rounds'));

        try {
            return new self($id, ...$rounds);
        } catch (InvalidPlanException $e) {
            throw $state->invalid($e->getMessage(), 'rounds', $e);
        }
    }
}
