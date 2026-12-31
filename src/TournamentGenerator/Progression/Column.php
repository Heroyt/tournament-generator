<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\TableRow;

/**
 * A number of a row of a table, which a condition can compare: Column::Wins->atLeast(2). See TableRow for what each
 * one counts.
 */
enum Column : string
{
    /** Level entrants share a rank, so a condition on it takes or leaves them together. */
    case Rank = 'rank';
    case Games = 'games';
    case Wins = 'wins';
    case Seconds = 'seconds';
    case Thirds = 'thirds';
    case Draws = 'draws';
    case Losses = 'losses';
    case Points = 'points';
    case Score = 'score';

    public function is(int $value) : Condition {
        return new Condition($this, Comparison::Is, $value);
    }

    public function atLeast(int $value) : Condition {
        return new Condition($this, Comparison::AtLeast, $value);
    }

    public function atMost(int $value) : Condition {
        return new Condition($this, Comparison::AtMost, $value);
    }

    public function of(TableRow $row) : int {
        return match ($this) {
            self::Rank    => $row->rank,
            self::Games   => $row->games,
            self::Wins    => $row->wins,
            self::Seconds => $row->seconds,
            self::Thirds  => $row->thirds,
            self::Draws   => $row->draws,
            self::Losses  => $row->losses,
            self::Points  => $row->points,
            self::Score   => $row->score,
        };
    }
}
