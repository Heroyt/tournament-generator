<?php

declare(strict_types=1);

namespace TournamentGenerator\Progression;

use TournamentGenerator\TableRow;

/**
 * A comparison that a row of a table meets or not, for example at least five points.
 */
final readonly class Condition
{
    public function __construct(
        public Column $column,
        public Comparison $comparison,
        public int $value,
    ) {}

    public function isMet(TableRow $row) : bool {
        $number = $this->column->of($row);

        return match ($this->comparison) {
            Comparison::Is      => $number === $this->value,
            Comparison::AtLeast => $number >= $this->value,
            Comparison::AtMost  => $number <= $this->value,
        };
    }
}
