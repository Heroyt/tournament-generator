<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use RuntimeException;
use Throwable;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Game;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\PointsAdjustment;

/**
 * A round can't be reopened. The properties say why, those that don't apply are empty.
 */
final class CannotReopenRoundException extends RuntimeException implements TournamentException
{
    /**
     * @param list<Game<Entrant>>             $playedGames    the games with a result of rounds that couldn't start before
     *                                                        the round was finished: remove these results first
     * @param null|Category                   $reopenFirst    the category whose last finished round has to be reopened
     *                                                        first, because it couldn't start before this one was
     *                                                        finished and is finished itself
     * @param list<Game<Entrant|OpenSpot>>    $cancelledGames the games of those rounds that were cancelled by hand
     * @param list<Game<Entrant>>             $decidingGames  the deciding games that were added to those rounds
     * @param list<OrderByHand>               $orders         the orders by hand of those rounds
     * @param list<Game<Entrant>>             $addedGames     the games that were added to those rounds
     * @param list<Game<Entrant|OpenSpot>>    $movedGames     the games whose moves by hand, made since the round was
     *                                                        finished, would be dropped
     * @param list<LateEntrant>               $lateEntrants   who joined groups of those rounds late
     * @param list<PointsAdjustment<Entrant>> $adjustments    points added or taken in groups of those rounds
     * @param null|int|string                 $category       the id of the category whose round was to be reopened, if
     *                                                        it has no finished one
     * @param list<int|string>                $groups         ids of the groups that are in the way
     * @param list<int|string>                $entrants       ids of the entrants the refusal is about
     */
    public function __construct(
        string $message,
        public readonly ReopenRefusal $refusal,
        public readonly array $playedGames = [],
        public readonly ?Category $reopenFirst = null,
        public readonly array $cancelledGames = [],
        public readonly array $decidingGames = [],
        public readonly array $orders = [],
        public readonly array $addedGames = [],
        public readonly array $movedGames = [],
        public readonly array $lateEntrants = [],
        public readonly array $adjustments = [],
        public readonly int|string|null $category = null,
        public readonly array $groups = [],
        public readonly array $entrants = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
