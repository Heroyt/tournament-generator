<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\SettlementRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tables;

/**
 * Settling the ties of a tournament that no ranking rule could break: who is level, orders by hand and deciding games.
 *
 * @internal
 */
final readonly class Ties
{
    private TableBuilder $tables;

    public function __construct(private State $state) {
        $this->tables = new TableBuilder($state);
    }

    /**
     * See Tournament::orderByHand().
     *
     * @param array<Entrant|int|string> $entrants
     */
    public function orderByHand(Group|Category|int|string|null $group, array $entrants, string $reason) : State {
        $category = null;
        $plan = $this->state->plan;
        if (null === $group || $group instanceof Category || (!$group instanceof Group && $plan->hasCategory($group))) {
            if ($this->state->isOver()) {
                throw new InvalidSettlementException(
                    "The tournament is over, its ties can't be settled anymore.",
                    SettlementRefusal::TournamentOver,
                );
            }
            $category = null === $group ? null : $this->state->plan->category($group);
            $group = null;
            $subject = 'Across groups';
        } else {
            $group = $this->state->group($group);
            $this->refuseSettling($group);
            $subject = sprintf('Group %s', Id::shown($group->id));
        }
        $this->refuseReason($subject, $reason, $group);
        $round = null === $group ? $this->roundAcross($category, $entrants) : $this->state->plan->roundOf($group->id);

        return $this->ordered($group, $round, $entrants, $reason);
    }

    /**
     * An order by hand of entrants who are level after a finished round, as its results are now: part of a correction,
     * see Correction::settle().
     *
     * @param array<Entrant|int|string> $entrants
     */
    public function orderInFinished(int $round, Group|int|string|null $group, array $entrants, string $reason) : State {
        $subject = 'Across groups';
        if (null !== $group) {
            $group = $this->state->group($group);
            $subject = sprintf('Group %s', Id::shown($group->id));
            if ($this->state->plan->roundOf($group->id) !== $round) {
                throw new InvalidSettlementException(
                    sprintf(
                        "%s isn't in %s, whose result is corrected: only its ties can be settled with the correction.",
                        $subject,
                        $this->state->plan->roundName($round),
                    ),
                    SettlementRefusal::OtherRound,
                    $group->id,
                );
            }
        }
        $this->refuseReason($subject, $reason, $group);

        return $this->ordered($group, $round, $entrants, $reason);
    }

    private function refuseReason(string $subject, string $reason, ?Group $group) : void {
        $problem = Reason::problem($reason, 'an order by hand');
        if (null !== $problem) {
            throw new InvalidSettlementException("{$subject}: {$problem}", SettlementRefusal::InvalidReason, $group?->id);
        }
    }

    /**
     * @param null|Group                $group    null for entrants of different groups of the round
     * @param array<Entrant|int|string> $entrants
     */
    private function ordered(?Group $group, int $round, array $entrants, string $reason) : State {
        $subject = null === $group ? 'Across groups' : sprintf('Group %s', Id::shown($group->id));
        $ids = null === $group ? $this->membersOfRound($round, $entrants) : $this->membersOf($group, $entrants);
        $chosen = array_map($this->state->plan->entrant(...), $ids);
        $tie = null === $group ? $this->tieAcrossToSettle($round, $chosen) : $this->tieToSettle($group, $chosen);
        $missing = array_values(
            array_filter($tie, static fn (Entrant $entrant) : bool => !in_array($entrant, $chosen, true))
        );
        if ([] !== $missing) {
            throw new InvalidSettlementException(
                sprintf(
                    '%s: an order by hand needs all who are level, also %s, not only %s.',
                    $subject,
                    self::named($missing),
                    self::named($chosen),
                ),
                SettlementRefusal::IncompleteTie,
                $group?->id,
                array_map(static fn (Entrant $entrant) : int|string => $entrant->id(), $missing),
            );
        }

        $order = null === $group
            ? new OrderByHand(null, $chosen, $reason, $ids, $round, array_map(fn (int|string $id) : int|string => $this->groupIn($round, $id), $ids))
            : new OrderByHand($group->id, $chosen, $reason, $ids, null, [$group->id]);
        $changes = array_values(
            array_filter(
                $this->state->changes,
                function (Entry $other) use ($order) : bool {
                    $standing = $other instanceof OrderByHand ? $this->state->standingOrder($other) : null;

                    return null === $standing || !$order->isOfSameEntrants($standing);
                },
            )
        );

        return $this->state->with(changes: [...$changes, $order]);
    }

    /**
     * @return list<OrderByHand> the orders across the groups of the round that count, as the results are now: those of
     *                           fewer entrants first, so that each comes before a larger one that holds them, and of
     *                           equally many the latest first
     */
    public function ordersAcross(int $round) : array {
        $ties = $this->tiesAcross($round);
        $orders = array_values(
            array_filter(
                array_reverse($this->state->orders),
                static fn (OrderByHand $order) : bool => null === $order->group
                    && $order->round === $round
                    && array_any($ties, $order->isFor(...)),
            )
        );
        usort($orders, static fn (OrderByHand $a, OrderByHand $b) : int => count($a->entrants) <=> count($b->entrants));

        return $orders;
    }

    /**
     * Every order by hand as it applies by now, saying whether it counts: naming who has taken over results, without
     * those who have left, as it was set if fewer than two are left of it.
     *
     * @return array<int,OrderByHand> by their place among the changes, in the order of time
     */
    public function orders() : array {
        $orders = $later = [];
        foreach (array_reverse($this->state->changes, true) as $place => $change) {
            if (!$change instanceof OrderByHand) {
                continue;
            }
            $standing = $this->state->standingOrder($change);
            // Where those who left made two alike, the later one counts
            $orders[$place] = ($standing ?? $change)->counting(
                null !== $standing && !array_any($later, $standing->isOfSameEntrants(...)) && $this->isCounting($standing)
            );
            if (null !== $standing) {
                $later[] = $standing;
            }
        }

        return array_reverse($orders, true);
    }

    /**
     * @return OrderByHand the order as given, saying whether it counts
     */
    public function marked(OrderByHand $order) : OrderByHand {
        $standing = $this->state->standingOrder($order);

        return $order->counting(null !== $standing && $this->isCounting($standing));
    }

    /**
     * Whether exactly the entrants of the order are level, as the results are now.
     */
    private function isCounting(OrderByHand $order) : bool {
        $ties = null === $order->group
            ? $this->tiesAcross((int) $order->round)
            : $this->tiesOf($this->state->group($order->group));

        return array_any($ties, $order->isFor(...));
    }

    /**
     * See Tournament::addDecidingGame().
     *
     * @param array<Entrant|int|string> $entrants
     */
    public function addDecidingGame(Group|int|string $group, array $entrants) : State {
        $group = $this->state->group($group);
        $this->refuseSettling($group);
        $ids = $this->membersOf($group, $entrants);
        $this->tieToSettle($group, array_map($this->state->plan->entrant(...), $ids));

        $lineup = $this->state->lineups->byGroup[$group->id];
        $number = $this->state->nextNumber($group);
        if ($number > Limits::GAME_NUMBER) {
            throw new InvalidSettlementException(
                sprintf(
                    'Group %s: the numbers of its games are used up, %d is the highest one.',
                    Id::shown($group->id),
                    Limits::GAME_NUMBER,
                ),
                SettlementRefusal::TooManyGames,
                $group->id,
            );
        }
        $spots = array_map(static fn (int|string $id) : int => (int) array_search($id, $lineup, true), $ids);

        try {
            $game = Game::at($this->state->plan, $group, $lineup, "{$group->id}-{$number}", $spots, deciding: true);
        } catch (InvalidPlanException $e) {
            throw new InvalidSettlementException(
                $e->getMessage() . ' Settle the tie with fewer entrants a game, or with orderByHand().',
                SettlementRefusal::GameSize,
                $group->id,
                $ids,
                previous: $e,
            );
        }
        assert(null !== $game);

        try {
            $games = new Schedule($this->state)->adding($game);
        } catch (InvalidPlanException $e) {
            throw new InvalidSettlementException(
                sprintf('Group %s: %s', Id::shown($group->id), $e->getMessage()),
                SettlementRefusal::TooManyGames,
                $group->id,
                previous: $e,
            );
        }

        $gameNumbers = $this->state->gameNumbers;
        $gameNumbers[$group->id] = $number;

        return $this->state->with(
            games: $games,
            changes: [...$this->state->changes, new AddedDecidingGameEntry($game->id)],
            gameNumbers: $gameNumbers,
        );
    }

    /**
     * See Tournament::removeDecidingGame().
     */
    public function removeDecidingGame(Game|string $game) : State {
        $game = $this->state->game($game);
        if (!$game->deciding) {
            throw new InvalidSettlementException(
                sprintf(
                    $game->added
                        ? "Game %s isn't a deciding game, removeGame() removes it."
                        : "Game %s isn't a deciding game, only those can be removed.",
                    Id::shown($game->id),
                ),
                SettlementRefusal::NotDecidingGame,
                $game->group,
                game: $this->state->shown($game),
            );
        }
        $this->refuseSettling($this->state->group($game->group), $game);
        if (isset($this->state->results[$game->id])) {
            throw new InvalidSettlementException(
                sprintf('Game %s has a result, which has to be removed first.', Id::shown($game->id)),
                SettlementRefusal::HasResult,
                $game->group,
                game: $this->state->shown($game),
            );
        }

        return $this->state->with(
            games: array_values(array_filter($this->state->games, static fn (Game $other) : bool => $other !== $game)),
            changes: $this->state->changesWithout($game),
        );
    }

    /**
     * @return list<Game> the deciding games that change nothing, without the cancelled ones
     */
    public function decidingGamesNotCounting() : array {
        return array_values(
            array_filter(
                $this->state->games,
                fn (Game $game) : bool => $game->deciding && $game->isInPlay() && null === $this->levelIn($game),
            )
        );
    }

    /**
     * Who is level with those who play in a deciding game, by the ranking rules alone, without any deciding game. Only
     * if they're level it decides between them, and has to be played.
     *
     * @return null|list<Entrant> null if they aren't level
     */
    public function levelIn(Game $game) : ?array {
        // Those who have left don't have to be separated from anybody
        $playing = array_values(
            array_filter(
                $game->entrants,
                static fn (Entrant|OpenSpot $entrant) : bool => $entrant instanceof Entrant
                    && !in_array($entrant, $game->withdrawn, true),
            )
        );

        return count($playing) < 2
            ? null
            : self::tieOf($this->tiesOf($this->state->group($game->group), deciding: false), $playing);
    }

    /**
     * @return list<list<Entrant>> who is level in the group when it comes to settling, so without the orders by hand
     */
    private function tiesOf(Group $group, bool $deciding = true) : array {
        return $this->tables->ofGroups([$group], byHand: false, deciding: $deciding)[$group->id]->ties();
    }

    /**
     * Who is level across groups when it comes to settling, so without the orders by hand for them.
     *
     * @return list<list<Entrant>> the ties of everything the rules after the round compare across its groups
     */
    private function tiesAcross(int $round) : array {
        $ties = [];
        // In a finished round, those who left since were there when it was decided
        $gone = $this->state->leftDuring($round);
        foreach ($this->state->plan->progressions->rulesAfter($round) as [, , $rule]) {
            if (!$rule instanceof BestAcross) {
                continue;
            }
            $rows = $rule->compared(
                new Tables(
                    array_map(static fn (Table $table) : Table => $table->standing($gone), $this->tables->ofGroups($rule->from)),
                    fn (TableRow ...$rows) : array => $this->tables->across($round, array_values($rows), []),
                ),
            );
            array_push($ties, ...new Table($rows)->ties());
        }

        return $ties;
    }

    /**
     * @param list<list<Entrant>>     $ties
     * @param array<Entrant|OpenSpot> $entrants
     *
     * @return null|list<Entrant> the tie of exactly these entrants, otherwise a larger one that they're all in; null if
     *                            they aren't level
     */
    private static function tieOf(array $ties, array $entrants) : ?array {
        $holding = array_filter(
            $ties,
            static fn (array $tie) : bool => array_all(
                $entrants,
                static fn (Entrant|OpenSpot $entrant) : bool => in_array($entrant, $tie, true),
            ),
        );

        return array_find($holding, static fn (array $tie) : bool => count($tie) === count($entrants))
            ?? array_values($holding)[0]
            ?? null;
    }

    /**
     * @param non-empty-list<Entrant> $entrants of the group
     *
     * @return list<Entrant> everyone who is level with them
     */
    private function tieToSettle(Group $group, array $entrants) : array {
        return self::tieOf($this->tiesOf($group), $entrants) ?? throw new InvalidSettlementException(
            sprintf("Group %s: %s aren't level.", Id::shown($group->id), self::named($entrants)),
            SettlementRefusal::NotLevel,
            $group->id,
            self::idsOf($entrants),
        );
    }

    /**
     * @param non-empty-list<Entrant> $entrants of different groups of the round
     *
     * @return list<Entrant> everyone who is level with them
     */
    private function tieAcrossToSettle(int $round, array $entrants) : array {
        return self::tieOf($this->tiesAcross($round), $entrants) ?? throw new InvalidSettlementException(
            sprintf("Across groups: %s aren't level.", self::named($entrants)),
            SettlementRefusal::NotLevel,
            entrants: self::idsOf($entrants),
        );
    }

    /**
     * @param array<Entrant|int|string> $entrants two or more of the group, whose round has started
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private function membersOf(Group $group, array $entrants) : array {
        $known = $this->state->lineups->known($group->id);
        foreach ($entrants as $entrant) {
            if (null === self::idAmong($known, $entrant)) {
                $this->refuseOfAnotherGroup($group, $entrant);
            }
        }

        $round = $this->state->plan->roundOf($group->id);

        return self::members($known, $this->left($known, $round), $entrants, sprintf('Group %s', Id::shown($group->id)), $group->id);
    }

    /**
     * Somebody who is in another group of the round is most likely meant for a tie across them.
     *
     * @param Entrant|int|string $entrant who isn't in the group
     */
    private function refuseOfAnotherGroup(Group $group, Entrant|int|string $entrant) : void {
        $round = $this->state->plan->roundOf($group->id);
        foreach ($this->state->plan->rounds[$round]->groups as $other) {
            $id = self::idAmong($this->state->lineups->known($other->id), $entrant);
            if (null !== $id) {
                throw new InvalidSettlementException(
                    sprintf(
                        'Group %s has no entrant %s, who is in group %s. Entrants of different groups are only settled '
                        . 'by an order by hand, %s.',
                        Id::shown($group->id),
                        Id::shown($id),
                        Id::shown($other->id),
                        isset($this->state->finished[$round])
                            ? 'with null in place of the group: settle(null, ...)'
                            : OrderByHand::howToOrderAcross($this->state->plan, $round),
                    ),
                    SettlementRefusal::ForeignEntrant,
                    $group->id,
                    [$id],
                    $other->id,
                );
            }
        }
    }

    /**
     * @return int|string the id of the group of the round that has the entrant
     */
    private function groupIn(int $round, int|string $entrant) : int|string {
        $group = array_find(
            $this->state->plan->rounds[$round]->groups,
            fn (Group $group) : bool => in_array($entrant, $this->state->lineups->known($group->id), true),
        );
        assert(null !== $group);

        return $group->id;
    }

    /**
     * @param array<Entrant|int|string> $entrants two or more of different groups of the round
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private function membersOfRound(int $round, array $entrants) : array {
        $known = $this->knownInRound($round);

        return self::members($known, $this->left($known, $round), $entrants, ucfirst($this->state->plan->roundName($round)), null);
    }

    /**
     * @return list<int|string> the ids of those who are known in the groups of the round
     */
    private function knownInRound(int $round) : array {
        $known = [];
        foreach ($this->state->plan->rounds[$round]->groups as $group) {
            array_push($known, ...$this->state->lineups->known($group->id));
        }

        return $known;
    }

    /**
     * The current round that an order across groups is for: the one of the category, the only one there is, or the one
     * in which these entrants are level across groups.
     *
     * @param array<Entrant|int|string> $entrants
     */
    private function roundAcross(?Category $category, array $entrants) : int {
        if (null !== $category) {
            return $this->state->currentOf($category) ?? throw new InvalidSettlementException(
                sprintf("Across groups: category %s has no round that's being played.", Id::shown($category->id)),
                SettlementRefusal::NoCurrentRound,
                categories: [$category->id],
            );
        }
        if (1 === count($this->state->current)) {
            return $this->state->current[0];
        }
        $level = array_values(
            array_filter($this->state->current, fn (int $round) : bool => $this->isLevelAcross($round, $entrants))
        );
        if (1 === count($level)) {
            return $level[0];
        }
        $names = self::named($entrants);

        if ([] === $level) {
            throw new InvalidSettlementException(
                "Across groups: {$names} aren't level in any round that's being played.",
                SettlementRefusal::NotLevel,
                entrants: self::idsOf($entrants),
            );
        }

        throw new InvalidSettlementException(
            sprintf(
                'Across groups: %s are level in several categories, name one of them in place of the group: %s.',
                $names,
                $this->state->categoriesOf($level),
            ),
            SettlementRefusal::AmbiguousRound,
            entrants: self::idsOf($entrants),
            categories: $this->state->categoryIds($level),
        );
    }

    /**
     * @param array<Entrant|int|string> $entrants
     */
    private function isLevelAcross(int $round, array $entrants) : bool {
        $known = $this->knownInRound($round);
        $chosen = [];
        foreach ($entrants as $entrant) {
            $id = self::idAmong($known, $entrant);
            if (null === $id) {
                return false;
            }
            $chosen[] = $this->state->plan->entrant($id);
        }

        return null !== self::tieOf($this->tiesAcross($round), $chosen);
    }

    /**
     * @param list<int|string> $known
     *
     * @return null|int|string the id among the known ones of the given entrant, null if it isn't there
     */
    private static function idAmong(array $known, Entrant|int|string $entrant) : int|string|null {
        // As in the whole library, 7 and "7" are the same id
        $given = (string) ($entrant instanceof Entrant ? $entrant->id() : $entrant);

        return array_find($known, static fn (int|string $id) : bool => (string) $id === $given);
    }

    /**
     * @param list<int|string> $known
     *
     * @return list<int|string> those among them who left the tournament while the round wasn't finished
     */
    private function left(array $known, int $round) : array {
        $departures = $this->state->lineups->departures;

        return array_values(
            array_filter($known, static fn (int|string $id) : bool => $departures->hasLeftDuring($id, $round))
        );
    }

    /**
     * @param list<int|string>          $known    those who can be named
     * @param list<int|string>          $left     those among them who have left
     * @param array<Entrant|int|string> $entrants two or more of them
     * @param string                    $where    what has them, for the messages
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private static function members(array $known, array $left, array $entrants, string $where, int|string|null $group) : array {
        $ids = [];
        foreach ($entrants as $entrant) {
            $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
            $id = self::idAmong($known, $entrant) ?? throw new InvalidSettlementException(
                sprintf('%s has no entrant %s.', $where, Id::shown($given)),
                SettlementRefusal::ForeignEntrant,
                $group,
                [$given],
            );
            if (in_array($id, $left, true)) {
                throw new InvalidSettlementException(
                    sprintf('%s: the entrant %s has left the tournament, there is nothing to settle.', $where, Id::shown($id)),
                    SettlementRefusal::Withdrawn,
                    $group,
                    [$id],
                );
            }
            if (in_array($id, $ids, true)) {
                throw new InvalidSettlementException(
                    sprintf('%s: the entrant %s is named twice.', $where, Id::shown($id)),
                    SettlementRefusal::EntrantTwice,
                    $group,
                    [$id],
                );
            }
            $ids[] = $id;
        }
        if (count($ids) < 2) {
            throw new InvalidSettlementException(
                sprintf('%s: it takes two or more entrants, not %d.', $where, count($ids)),
                SettlementRefusal::TooFewEntrants,
                $group,
                $ids,
            );
        }

        return $ids;
    }

    /**
     * @param array<Entrant|int|string> $entrants
     *
     * @return list<int|string>
     */
    private static function idsOf(array $entrants) : array {
        return array_values(array_map(
            static fn (Entrant|int|string $entrant) : int|string => $entrant instanceof Entrant ? $entrant->id() : $entrant,
            $entrants,
        ));
    }

    /**
     * @param array<Entrant|int|string> $entrants
     */
    private static function named(array $entrants) : string {
        return Id::listed(self::idsOf($entrants));
    }

    private function refuseSettling(Group $group, ?Game $game = null) : void {
        $round = $this->state->plan->roundOf($group->id);
        if (in_array($round, $this->state->current, true)) {
            return;
        }
        $name = Id::shown($group->id);

        $finished = isset($this->state->finished[$round]);

        throw new InvalidSettlementException(
            $finished
                ? sprintf(
                    "Group %s is in %s, which is finished: its ties can't be settled anymore.",
                    $name,
                    $this->state->plan->roundName($round),
                )
                : "Group {$name} is in {$this->state->notStarted($round)}",
            $finished ? SettlementRefusal::RoundFinished : SettlementRefusal::RoundNotStarted,
            $group->id,
            game: null === $game ? null : $this->state->shown($game),
        );
    }
}
