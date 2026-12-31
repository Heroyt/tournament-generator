<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use Closure;
use TournamentGenerator\Rule;
use TournamentGenerator\TableRow;

/**
 * What decides the order in a table. Several rules apply one after another, and each one only separates those whom the
 * rules before left level.
 *
 * A rule that separates some of those it gets is asked again about those who stay level, until it can't separate
 * anybody anymore. So a rule that looks at the games among them then only sees theirs.
 */
interface RankingRule extends Rule
{
    /**
     * How to compare the rows of the level entrants: below zero if the first one ranks above the second, above zero if
     * it's the other way round, and zero if this rule can't separate them. As for sorting, the order has to be
     * consistent. The same results have to give the same order, so the only chance is the lot.
     *
     * @return Closure(TableRow,TableRow):int it's only given rows of $level->rows
     */
    public function comparison(LevelEntrants $level) : Closure;
}
