<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

/**
 * How a condition compares a number of a table with its own.
 */
enum Comparison : string
{
    case Is = 'is';
    case AtLeast = 'at-least';
    case AtMost = 'at-most';
}
