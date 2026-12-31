<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A team or a single player taking part. An application implements it in its own class.
 *
 * Only the id counts: two objects with the same one are the same entrant.
 */
interface Entrant
{
    public function id() : int|string;
}
