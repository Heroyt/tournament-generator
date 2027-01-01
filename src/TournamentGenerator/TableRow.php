<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Ranking\RankingRule;

/**
 * @template-covariant TEntrant of Entrant = Entrant the class of the entrant
 */
final readonly class TableRow
{
    /**
     * Each game is counted once, so wins, seconds, thirds, draws and losses add up to games: a shared position is a
     * draw, a position held alone is a win if it's first, a loss if it's last or below third, and otherwise a second
     * or third.
     *
     * @param TEntrant                                   $entrant
     * @param int                                        $rank        level entrants share it, the ranks they fill after
     *                                                                that are left out
     * @param int                                        $games       how many games the entrant has played, without the
     *                                                                deciding ones
     * @param int                                        $score       sum of the scores, games without scores add nothing
     * @param null|DecidingGames|OrderByHand|RankingRule $separatedBy what put this row below the one above: a ranking
     *                                                                rule, deciding games or an order by hand; null for
     *                                                                the first row and for one that's level with the
     *                                                                row above
     */
    public function __construct(
        public Entrant $entrant,
        public int $rank,
        public int $games,
        public int $wins,
        public int $seconds,
        public int $thirds,
        public int $draws,
        public int $losses,
        public int $points,
        public int $score,
        public DecidingGames|OrderByHand|RankingRule|null $separatedBy = null,
    ) {}

    /**
     * @internal
     *
     * @return self<TEntrant> the same counts at this place of a table
     */
    public function ranked(int $rank, DecidingGames|OrderByHand|RankingRule|null $separatedBy) : self {
        return new self(
            $this->entrant,
            $rank,
            $this->games,
            $this->wins,
            $this->seconds,
            $this->thirds,
            $this->draws,
            $this->losses,
            $this->points,
            $this->score,
            $separatedBy,
        );
    }
}
