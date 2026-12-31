<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Game;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Result;
use TournamentGenerator\TableRow;

/**
 * Entrants whom the ranking rules before left level, and what a rule can separate them by.
 */
final readonly class LevelEntrants
{
    public int $seed;

    /** Whether the lowest score wins in the group */
    public bool $lowestScoreWins;

    /**
     * Whether they're of different groups, and compared by what each has in the own group. Groups can differ in size,
     * so only numbers per game are fair then. They have no games among them.
     */
    public bool $acrossGroups;

    /**
     * @internal the ranking makes it
     *
     * @param list<TableRow> $rows their rows, counted from all games of the table, in the order of their seeding; the
     *                             rank is the one they share so far
     */
    public function __construct(public array $rows, private Ranker $ranker) {
        $this->seed = $ranker->seed;
        $this->lowestScoreWins = $ranker->group->lowestScoreWins;
        $this->acrossGroups = $ranker->acrossGroups;
    }

    /**
     * The games among them: the played ones in which nobody else plays. A game of three or more counts only if all who
     * play in it are level.
     *
     * @return list<Game> in the order of the games
     */
    public function games() : array {
        $level = [];
        foreach ($this->rows as $row) {
            $level[spl_object_id($row->entrant)] = true;
        }

        return array_values(
            array_filter(
                $this->ranker->games,
                static fn (Game $game) : bool => array_all(
                    $game->entrants,
                    static fn (Entrant|OpenSpot $entrant) : bool => isset($level[spl_object_id($entrant)]),
                ),
            )
        );
    }

    /**
     * @param Game $game one of games()
     */
    public function result(Game $game) : Result {
        return $this->ranker->results[$game->id]
            ?? throw new UnknownGameException(sprintf('Game %s has no result in this table.', var_export($game->id, true)));
    }

    /**
     * The same rows as $rows, but counted only from the games among them: a small table of their own.
     *
     * @return list<TableRow> in the order of $rows
     */
    public function rowsAmong() : array {
        $counted = [];
        foreach ($this->ranker->count($this->games()) as $row) {
            $counted[spl_object_id($row->entrant)] = $row;
        }

        return array_map(
            static fn (TableRow $row) : TableRow => $counted[spl_object_id($row->entrant)]->ranked($row->rank, null),
            $this->rows,
        );
    }

    /**
     * What each of them has drawn by lot, to be compared with strcmp(). It depends on the seed, their group and the
     * entrant alone: not on the results, on who else is level or on how often it's asked for.
     *
     * @return list<string> in the order of $rows
     */
    public function lots() : array {
        return array_map(fn (TableRow $row) : string => $this->ranker->lot($row->entrant), $this->rows);
    }
}
