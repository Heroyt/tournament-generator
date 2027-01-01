<?php

declare(strict_types=1);

namespace TournamentGenerator\Ranking;

use TournamentGenerator\Absence;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Result;
use TournamentGenerator\TableRow;

/**
 * Entrants whom the ranking rules before left level, and what a rule can separate them by.
 */
final readonly class LevelEntrants
{
    public int $seed;

    /**
     * Whether the lowest score wins. It's null in a table over groups of which only some say so: their scores can't be
     * compared, so a rule that looks at scores has to separate nobody.
     */
    public ?bool $lowestScoreWins;

    /**
     * Whether the table is over several groups, or compares entrants of different groups. Groups can differ in size, so
     * only numbers per game are fair then.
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
        $this->lowestScoreWins = $ranker->lowestScoreWins;
        $this->acrossGroups = $ranker->acrossGroups;
    }

    /**
     * The games among them: the played ones in which nobody else plays. A game of three or more counts only if all who
     * play in it are level; whoever didn't play it, as they had left, doesn't matter. A game that was decided without
     * being played is none.
     *
     * @return list<Game<Entrant>> in the order of the games
     */
    public function games() : array {
        /** @var list<Game<Entrant>> $games they've been played, so nothing in them is open */
        $games = array_map(static fn (Game $game) : Game => $game->withoutEmptySpots(), $this->among());

        return $games;
    }

    /**
     * @return list<Game> the same, with the places that stayed empty, which the points depend on
     */
    private function among() : array {
        $level = [];
        foreach ($this->rows as $row) {
            $level[spl_object_id($row->entrant)] = true;
        }

        return array_values(
            array_filter(
                $this->ranker->games,
                static fn (Game $game) : bool => Absence::DecidedWithoutPlay !== $game->absence && array_all(
                    $game->entrants,
                    static fn (Entrant|OpenSpot $entrant) : bool => !$entrant instanceof Entrant
                        || in_array($entrant, $game->withdrawn, true)
                        || isset($level[spl_object_id($entrant)]),
                ),
            )
        );
    }

    /**
     * @param Game $game one of games()
     */
    public function result(Game $game) : Result {
        return $this->ranker->results[$game->id]
            ?? throw new UnknownGameException(sprintf('Game %s has no result in this table.', Id::shown($game->id)), $game->id);
    }

    /**
     * The same rows as $rows, but counted only from the games among them: a small table of their own.
     *
     * @return list<TableRow> in the order of $rows
     */
    public function rowsAmong() : array {
        $counted = [];
        foreach ($this->ranker->count($this->among()) as $row) {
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

    /**
     * How far each of them got, in a table over several groups: the higher the number, the further, and equal numbers
     * are equally far, see GotFurther. Elsewhere it's 0 for all, as who gets further follows from those tables.
     *
     * @return list<int> in the order of $rows
     */
    public function progress() : array {
        return $this->ranker->progress($this->rows);
    }
}
