<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * An entrant that is nothing but its id. A plain id given to the library becomes one.
 */
final readonly class SimpleEntrant implements Entrant
{
    public function __construct(private int|string $id) {}

    public function id() : int|string {
        return $this->id;
    }
}
