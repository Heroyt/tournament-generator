<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * What those earn who share a position in a game of three or more entrants. Two entrants who share a position earn the
 * draw value of Points, whatever this says.
 */
enum SharedPosition : string
{
    /** The average of the points of the positions they fill, rounded up: 3, 1, 1 if two of three share the last one. */
    case Average = 'average';

    /** Each the points of the best of the positions they fill: 3, 2, 2 if two of three share the last one. */
    case Best = 'best';
}
