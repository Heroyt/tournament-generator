<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * An entrant together with the id the library knows it by.
 *
 * The application's object can change, so its id is taken once. It's also how the library keeps the type of an id
 * when it puts an object in the place of a plain one: whoever is given this takes its id and its object.
 *
 * @internal
 */
final readonly class IdentifiedEntrant implements Entrant
{
    public function __construct(
        private int|string $id,
        public Entrant $entrant,
    ) {}

    /**
     * Whether this can be an entrant. PHP doesn't check what an application puts into a list of them.
     */
    public static function canBe(mixed $given) : bool {
        return $given instanceof Entrant || is_int($given) || is_string($given);
    }

    public static function of(Entrant|int|string $given) : self {
        return match (true) {
            $given instanceof self    => $given,
            $given instanceof Entrant => new self($given->id(), $given),
            default                   => new self($given, new SimpleEntrant($given)),
        };
    }

    public function id() : int|string {
        return $this->id;
    }
}
