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
     * @param TEntrant                                             $entrant
     * @param int                                                  $rank        level entrants share it, the ranks they fill after
     *                                                                          that are left out
     * @param int                                                  $games       how many games count for the entrant, without the
     *                                                                          deciding ones: those played and those that a
     *                                                                          withdrawal decided
     * @param int                                                  $score       sum of the scores, games without scores add nothing
     * @param null|DecidingGames|Departure|OrderByHand|RankingRule $separatedBy what put this row below the one above: a
     *                                                                          ranking rule, that the entrant has left, deciding
     *                                                                          games or an order by hand; null for the first row
     *                                                                          and for one that's level with the row above
     * @param int                                                  $withoutPlay how many of the games the entrant didn't play: they
     *                                                                          were won because the opponent left, or lost because
     *                                                                          the entrant did. The score per game leaves them out
     * @param bool                                                 $withdrawn   whether the entrant has withdrawn
     * @param null|TEntrant                                        $replaces    for whom the entrant came in
     * @param null|TEntrant                                        $replacedBy  who came in for the entrant
     * @param int                                                  $adjustment  points added by hand with
     *                                                                          Tournament::adjustPoints(), taken ones
     *                                                                          below zero; they're part of $points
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
        public DecidingGames|Departure|OrderByHand|RankingRule|null $separatedBy = null,
        public int $withoutPlay = 0,
        public bool $withdrawn = false,
        public ?Entrant $replaces = null,
        public ?Entrant $replacedBy = null,
        public int $adjustment = 0,
    ) {}

    /**
     * Whether the entrant has withdrawn or been replaced, and so can't move on anymore.
     */
    public function hasLeft() : bool {
        return $this->withdrawn || null !== $this->replacedBy;
    }

    /**
     * @internal
     *
     * @return self<TEntrant> the same counts at this place of a table
     */
    public function ranked(int $rank, DecidingGames|Departure|OrderByHand|RankingRule|null $separatedBy) : self {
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
            $this->withoutPlay,
            $this->withdrawn,
            $this->replaces,
            $this->replacedBy,
            $this->adjustment,
        );
    }

    /**
     * @internal
     *
     * @return self<TEntrant> the same with points added by hand
     */
    public function adjusted(int $points) : self {
        return new self(
            $this->entrant,
            $this->rank,
            $this->games,
            $this->wins,
            $this->seconds,
            $this->thirds,
            $this->draws,
            $this->losses,
            $this->points + $points,
            $this->score,
            $this->separatedBy,
            $this->withoutPlay,
            $this->withdrawn,
            $this->replaces,
            $this->replacedBy,
            $this->adjustment + $points,
        );
    }
}
