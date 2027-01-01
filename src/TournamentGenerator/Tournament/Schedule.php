<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Order\GameOrder;
use TournamentGenerator\Order\Resting;
use TournamentGenerator\Order\Spread;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\JoinablePairing;
use TournamentGenerator\Plan;
use TournamentGenerator\Timeline;
use TournamentGenerator\TimelineEntrant;
use TournamentGenerator\TimelineGame;

/**
 * The games of a tournament and the order they should be played in: which there are, where new ones go, how far one
 * can be moved and what follows from their number. Ordering anew never moves a played game, nor what's before it.
 *
 * @internal
 */
final readonly class Schedule
{
    public function __construct(private State $state) {}

    /**
     * @param array<list<int|OpenSpot|string>> $lineups who has each spot, by the id of the group
     *
     * @return list<Game> the games a tournament starts with: those of all groups that aren't open
     */
    public static function start(Plan $plan, int $seed, array $lineups) : array {
        $blocks = [];
        $count = $places = 0;
        // Stage by stage, so that no order of games can mix them
        foreach ($plan->stages() as $rounds) {
            $sides = [];
            foreach ($rounds as $round) {
                foreach ($plan->rounds[$round]->groups as $group) {
                    $sides[] = $games = $plan->progressions->isOpen($group->id)
                        ? []
                        : self::gamesOf($plan, $group, $lineups[$group->id], $seed);
                    // Refused at once, so that many groups of the largest size can't use up all memory
                    foreach ($games as $game) {
                        $places += count($game->spots);
                    }
                    Limits::refuseTotals($count += count($games), $places);
                }
            }
            $blocks[] = [$sides, []];
        }

        return self::arranged($plan, $blocks, null);
    }

    /**
     * The games after a round was finished, with those of the open groups of the rounds that start now. What comes
     * after the last played game is ordered again: first the games of all current rounds together, then those of the
     * rounds after them.
     *
     * @param int                              $finished the index of the round that was finished
     * @param array<int,Finishing>             $done     all finished rounds by now
     * @param array<list<int|OpenSpot|string>> $lineups  who has each spot by now
     * @param list<Game>                       $games    those that are left, with who plays in them by now
     *
     * @return list<Game>
     *
     * @throws CannotFinishRoundException if the games of the open groups don't fit
     */
    public function afterRound(int $finished, array $done, array $lineups, array $games) : array {
        $plan = $this->state->plan;
        $created = [];
        foreach (array_diff($plan->currentRounds($done), $this->state->current) as $round) {
            foreach ($plan->rounds[$round]->groups as $group) {
                if ($plan->progressions->isOpen($group->id)) {
                    $created[$group->id] = $this->openGamesOf($group, $lineups[$group->id], $finished);
                }
            }
        }
        // One after the other, what comes later stays as it is while nothing is new
        if (!$plan->parallelCategories && [] === array_filter($created)) {
            return $games;
        }

        try {
            return $this->arrangedAnew($done, $created, $games, $this->state->moves);
        } catch (InvalidPlanException $e) {
            throw new CannotFinishRoundException(
                sprintf("%s can't be finished. %s", ucfirst($plan->roundName($finished)), $e->getMessage()),
                FinishRefusal::TooManyGames,
                previous: $e,
            );
        }
    }

    /**
     * The games after a round was reopened, in the order they had before it was finished: those of them that are still
     * behind the last played game. The deciding games that finishing removed come back after the game they were behind.
     *
     * @param null|list<string>             $order   ids in the order they had, null if it isn't known: then they're
     *                                               ordered anew if finishing the round could have moved any
     * @param list<array{Game,null|string}> $removed the removed deciding games, see Finishing
     * @param array<int,Finishing>          $done    the rounds that are still finished
     * @param list<Game>                    $games   those that are left, with who plays in them by now
     * @param bool                          $dropped whether games of open groups or moves by hand are gone
     * @param list<MovedGameEntry>          $moves   the moves by hand that are left, as they were made
     *
     * @return list<Game>
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function afterReopening(
        ?array $order,
        array $removed,
        array $done,
        array $games,
        bool $dropped,
        array $moves,
    ) : array {
        if (null === $order) {
            array_push($games, ...array_column($removed, 0));
            if ($this->state->plan->parallelCategories || $dropped) {
                return $this->arrangedAnew($done, [], $games, $moves);
            }
        } else {
            $games = $this->inOrder($order, $games);
            foreach ($removed as [$game, $after]) {
                $previous = null === $after
                    ? -1
                    : array_find_key($games, static fn (Game $other) : bool => $other->id === $after);
                // The game before it can be a deciding one that was removed by hand since
                $games = $this->putIn($game, null === $previous ? $this->placeToAdd($done, $games) : $previous + 1, $done, $games);
            }
            if ([] !== $order) {
                $games = $this->behindAwaited($order, $done, $games);
            }
        }
        Limits::refuseTooMany($games);

        return $games;
    }

    /**
     * @param list<string> $order ids of games
     * @param list<Game>   $games
     *
     * @return list<Game> the games, those behind the last played one that the order names swapped among themselves to
     *                    be in it
     */
    private function inOrder(array $order, array $games) : array {
        $rank = array_flip($order);
        $places = $named = [];
        for ($place = $this->afterLastPlayed($games); $place < count($games); ++$place) {
            if (isset($rank[$games[$place]->id])) {
                $places[] = $place;
                $named[$rank[$games[$place]->id]] = $games[$place];
            }
        }
        ksort($named);

        return array_values(array_replace($games, array_combine($places, $named)));
    }

    /**
     * @param array<int,Finishing> $done    all finished rounds
     * @param array<list<Game>>    $created the games that are new, by the id of their group
     * @param list<Game>           $games   those there are already
     * @param list<MovedGameEntry> $moves   the moves by hand, as they were made
     *
     * @return list<Game> all of them, what comes after the last played game ordered again: first the games of all current
     *                    rounds together, then those of the rounds after them. Deciding and added games come after the
     *                    others of their rounds, and the moves by hand are repeated.
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function arrangedAnew(array $done, array $created, array $games, array $moves) : array {
        $plan = $this->state->plan;
        $from = $this->afterLastPlayed($games);
        $depths = $plan->depths($done);
        $own = $byHand = $sides = $cancelled = [];
        for ($place = $from; $place < count($games); ++$place) {
            $game = $games[$place];
            // Those that aren't played keep their place, like cancelled ones
            if (!$game->isInPlay()) {
                $cancelled[$place] = $game;
            } elseif ($game->deciding || $game->added) {
                $byHand[$depths[$plan->roundOf($game->group)]][] = $game;
            } else {
                $own[$game->group][] = $game;
            }
        }
        foreach ($plan->rounds as $number => $round) {
            if (!isset($depths[$number])) {
                continue;
            }
            foreach ($round->groups as $group) {
                $side = $created[$group->id] ?? $own[$group->id] ?? [];
                // In the order of the pairing again, which the order of games starts from
                usort($side, static fn (Game $a, Game $b) : int => $a->number() <=> $b->number());
                $sides[$depths[$number]][] = $this->spreadLate($group, $side);
            }
        }
        ksort($sides);
        $blocks = [];
        foreach ($sides as $depth => $groups) {
            $blocks[] = [$groups, $byHand[$depth] ?? []];
        }
        $ordered = array_slice($games, 0, $from);
        $idle = array_values($cancelled);
        foreach (self::arranged($plan, $blocks, 0 === $from ? null : $games[$from - 1]) as $game) {
            // Cancelled games keep their place, the others are ordered around them
            while (isset($cancelled[$place = count($ordered)])) {
                $ordered[] = $cancelled[$place];
                unset($cancelled[$place]);
            }
            $ordered[] = $game;
        }
        array_push($ordered, ...array_values($cancelled));
        Limits::refuseTooMany($ordered);

        return $this->repeated($moves, $done, $this->withinRounds($done, $idle, $from, $ordered));
    }

    /**
     * Games that aren't played keep their place while the others are ordered around them, which can leave one behind a
     * game of a later round or in front of one of an earlier round. Those go to the nearest place of their own round.
     *
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $idle  those that aren't played
     * @param int                  $from  the place that nothing goes in front of
     * @param list<Game>           $games
     *
     * @return list<Game>
     */
    private function withinRounds(array $done, array $idle, int $from, array $games) : array {
        $depths = $this->state->plan->depths($done);
        // Earlier rounds first, so that the later ones find them in place
        usort(
            $idle,
            fn (Game $a, Game $b) : int => ($depths[$this->state->plan->roundOf($a->group)] ?? -1)
                <=> ($depths[$this->state->plan->roundOf($b->group)] ?? -1),
        );
        // Also those of finished rounds, which reopening can bring back
        foreach ($idle as $game) {
            $place = (int) self::placeOf($game->id, $games);
            array_splice($games, $place, 1);
            [$first, $last] = $this->window($game, $done, $games);
            array_splice($games, max($from, $first, min($place, $last)), 0, [$game]);
        }

        return $games;
    }

    /**
     * The games after the plan ahead was changed: those of the other groups keep their order, and the games of the
     * groups that haven't started are ordered anew after them, by the plan's order. Then the moves by hand are repeated.
     *
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games those of started rounds, in their order
     * @param array<list<Game>>    $ahead those of the other groups, by the id of their group
     * @param list<MovedGameEntry> $moves the moves by hand, as they were made
     *
     * @return list<Game>
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function arrangedAhead(array $done, array $games, array $ahead, array $moves) : array {
        $plan = $this->state->plan;
        $depths = $plan->depths($done);
        $sides = [];
        foreach ($plan->rounds as $number => $round) {
            foreach ($round->groups as $group) {
                if (isset($ahead[$group->id])) {
                    $side = $ahead[$group->id];
                    usort($side, static fn (Game $a, Game $b) : int => $a->number() <=> $b->number());
                    $sides[$depths[$number]][] = $side;
                }
            }
        }
        ksort($sides);
        $blocks = array_values(array_map(static fn (array $groups) : array => [$groups, []], $sides));
        array_push($games, ...self::arranged($plan, $blocks, [] === $games ? null : $games[count($games) - 1]));
        Limits::refuseTooMany($games);

        return $this->repeated($moves, $done, $games);
    }

    /**
     * The moves by hand made again, one after the other. One is left out if the moved game is played, cancelled or
     * behind a played one by now, or if the game it was put before is gone or over. A game never goes before the last
     * played one, which ordering anew keeps as it was, nor further than window() allows.
     *
     * @param list<MovedGameEntry> $moves as they were made
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games
     *
     * @return list<Game>
     */
    private function repeated(array $moves, array $done, array $games) : array {
        $from = $this->afterLastPlayed($games);
        foreach ($moves as $move) {
            $place = self::placeOf($move->game, $games);
            if (null === $place || $place < $from || !$this->state->isOpen($games[$place])) {
                continue;
            }
            $before = null === $move->before ? null : self::placeOf($move->before, $games);
            if (null !== $move->before && (null === $before || $this->isOver($games[$before], $done))) {
                continue;
            }
            [$game] = array_splice($games, $place, 1);
            [$first, $last] = $this->window($game, $done, $games);
            $target = null === $before ? $last : ($before > $place ? $before - 1 : $before);
            array_splice($games, max($first, $from, min($target, $last)), 0, [$game]);
        }

        return $games;
    }

    /**
     * Whether nothing can be played before the game anymore: it has a result or its round is finished.
     *
     * @param array<int,Finishing> $done the finished rounds
     */
    public function isOver(Game $game, array $done) : bool {
        return isset($this->state->results[$game->id]) || isset($done[$this->state->plan->roundOf($game->group)]);
    }

    /**
     * Where a game can be played: after all games of the rounds its round waits for, and before all games of the rounds
     * that wait for its round. Games of finished rounds are over and don't matter.
     *
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games without the game itself
     *
     * @return array{int,int} the first and the last place among the others that the game can be put at
     */
    public function window(Game $game, array $done, array $games) : array {
        $plan = $this->state->plan;
        $round = $plan->roundOf($game->group);
        $waiting = $plan->dependentRounds($round);
        $awaited = array_filter(
            array_keys($plan->rounds),
            static fn (int $other) : bool => isset($plan->dependentRounds($other)[$round]),
        );
        $awaited = array_flip($awaited);

        $first = 0;
        foreach ($games as $place => $other) {
            $otherRound = $plan->roundOf($other->group);
            if (isset($done[$otherRound])) {
                continue;
            }
            if (isset($waiting[$otherRound])) {
                return [$first, $place];
            }
            if (isset($awaited[$otherRound])) {
                $first = $place + 1;
            }
        }

        return [$first, count($games)];
    }

    /**
     * @param list<Game> $games
     */
    private static function placeOf(string $id, array $games) : ?int {
        return array_find_key($games, static fn (Game $game) : bool => $game->id === $id);
    }

    /**
     * @return list<Game> the games with one more: after those of the current rounds, but not before a played one, and
     *                    after the others of its own round, also where they were moved
     *
     * @throws InvalidPlanException if a tournament can't have so many games
     */
    public function adding(Game $game) : array {
        $plan = $this->state->plan;
        $games = $this->state->games;
        $round = $plan->roundOf($game->group);
        $place = $this->placeToAdd($this->state->finished, $games);
        foreach ($games as $i => $other) {
            if ($plan->roundOf($other->group) === $round) {
                $place = max($place, $i + 1);
            }
        }
        $games = $this->putIn($game, $place, $this->state->finished, $games);
        Limits::refuseTooMany($games);

        return $games;
    }

    /**
     * A game added since a round was finished isn't in the old order, which can have put games of later rounds in front
     * of it.
     *
     * @param list<string>         $order ids of the games in the old order
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games
     *
     * @return list<Game>
     */
    private function behindAwaited(array $order, array $done, array $games) : array {
        $named = array_flip($order);
        foreach ($games as $game) {
            // Only an open one: a played or cancelled one can be behind a later round for other reasons, and stays
            if (
                ($game->deciding || $game->added || $this->isOfSpotsSinceStart($game))
                && !isset($named[$game->id])
                && $this->state->isOpen($game)
            ) {
                $place = (int) self::placeOf($game->id, $games);
                array_splice($games, $place, 1);
                $games = $this->putIn($game, $place, $done, $games);
            }
        }

        return $games;
    }

    /**
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games
     *
     * @return list<Game> the games with one more at the place, or as near to it as window() allows: a game moved by
     *                    hand can have games of later rounds in front of the usual places
     */
    private function putIn(Game $game, int $place, array $done, array $games) : array {
        [$first, $last] = $this->window($game, $done, $games);
        array_splice($games, max($first, min($place, $last)), 0, [$game]);

        return $games;
    }

    /**
     * @param array<int,Finishing> $done  the finished rounds
     * @param list<Game>           $games
     *
     * @return int where another game of a current round goes: after those, but not before a played one
     */
    private function placeToAdd(array $done, array $games) : int {
        $plan = $this->state->plan;
        $played = $this->afterLastPlayed($games);

        return array_find_key(
            $games,
            static fn (Game $other, int $i) : bool => $i >= $played && !$plan->hasStarted($plan->roundOf($other->group), $done),
        ) ?? count($games);
    }

    /**
     * @return array<int,Entrant> who has fewer games in the group than due, see playingOtherThanDue()
     */
    public function playingFewer(Group $group) : array {
        return $this->playingOtherThanDue($group, -1);
    }

    /**
     * @return array<int,Entrant> who has more games in the group than due, see playingOtherThanDue()
     */
    public function playingMore(Group $group) : array {
        return $this->playingOtherThanDue($group, 1);
    }

    /**
     * What's due is the most games its pairing gives somebody there, and no more than the pairing promises everyone.
     * So an added game makes up for a missing one, but nobody falls behind because others got one. Deciding and
     * cancelled games don't count.
     *
     * @param int<-1,1> $side -1 for those with fewer games, 1 for those with more
     *
     * @return array<int,Entrant> by their spot, which is the order of their seeding; without open spots
     */
    private function playingOtherThanDue(Group $group, int $side) : array {
        $lineup = $this->state->lineups->byGroup[$group->id];
        $paired = array_fill(0, count($lineup), 0);
        // By the object of the entrant: a spot can have had somebody before
        $games = [];
        foreach ($this->state->games($group) as $game) {
            if ($game->deciding || !$game->counts()) {
                continue;
            }
            foreach ($game->spots as $seat => $spot) {
                $paired[$spot] += $game->added ? 0 : 1;
                $entrant = $game->entrants[$seat];
                if ($entrant instanceof Entrant && !in_array($entrant, $game->withdrawn, true)) {
                    $games[spl_object_id($entrant)] = ($games[spl_object_id($entrant)] ?? 0) + 1;
                }
            }
        }

        $due = max([0, ...$paired]);
        // A late entrant can give some more than everyone was to play
        if ($group->pairing instanceof GamesPerEntrant) {
            $due = min($due, $group->pairing->games);
        }
        $other = [];
        foreach ($lineup as $spot => $id) {
            if ($id instanceof OpenSpot || $this->state->lineups->departures->hasLeft($id)) {
                continue;
            }
            $entrant = $this->state->plan->entrant($id);
            if ((($games[spl_object_id($entrant)] ?? 0) <=> $due) === $side) {
                $other[$spot] = $entrant;
            }
        }

        return $other;
    }

    /**
     * The games one more brings to a group that's being played, as its pairing says.
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group by now
     * @param list<int>                 $added  the spots that are new
     * @param list<Game>                $games  those the group has, with the new spots counted
     * @param int                       $number of the first new game
     *
     * @return list<Game>
     *
     * @throws InvalidPlanException if the pairing or the points don't allow it
     */
    public function joining(Group $group, array $lineup, array $added, array $games, int $number) : array {
        $pairing = $group->pairing;
        assert($pairing instanceof JoinablePairing);
        $count = count($lineup);
        // The pairing only sees the spots that somebody is in, as the others stay empty
        $there = array_keys(array_filter($lineup, static fn (int|OpenSpot|string $id) : bool => !$id instanceof OpenSpot));
        $seen = array_flip($there);
        // Too few for a game still
        if (count($there) < max(2, $pairing->fewestEntrants())) {
            return [];
        }
        $counted = [];
        foreach ($games as $game) {
            if (!$game->deciding && null === $game->cancelReason && [] === array_diff($game->spots, $there)) {
                $counted[] = array_map(static fn (int $spot) : int => $seen[$spot], $game->spots);
            }
        }
        $new = [];
        foreach ($added as $spot) {
            $randomizer = new Randomizer(
                new Xoshiro256StarStar(hash('sha256', "{$this->state->seed} {$group->id} {$count} {$spot}", binary: true))
            );
            foreach ($pairing->join(count($there), $seen[$spot], $counted, $randomizer) as $met) {
                // The pairing can be the application's own: a spot it makes up stays one that isn't there
                $spots = array_map(static fn (int $one) : int => $there[$one] ?? $count, $met);
                $game = Game::at($this->state->plan, $group, $lineup, "{$group->id}-{$number}", $spots);
                // The pairing can be the application's own
                if (null === $game || !in_array($spot, $game->spots, true)) {
                    throw new InvalidPlanException(
                        sprintf(
                            'its pairing made a game of the spots [%s], but a new game needs two or more different '
                            . 'spots from 0 to %d, that of the one who joins among them.',
                            implode(', ', $met),
                            count($there) - 1,
                        )
                    );
                }
                $counted[] = $met;
                $new[] = $game;
                ++$number;
            }
        }

        if (count($games) + count($new) > Limits::GAMES_OF_GROUP) {
            throw new InvalidPlanException(sprintf('A group has at most %d games.', Limits::GAMES_OF_GROUP));
        }

        return $new;
    }

    /**
     * The games of a group of a later round that has another number of entrants now: those its pairing gives so many.
     * Of the games it had, those between the same spots are kept as they are.
     *
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group by now
     * @param list<Game>                $games  those it had, with their spots as they're numbered now
     * @param int                       $number of the first new game
     *
     * @return array{list<Game>,list<Game>} those it had that aren't needed, and the new ones
     *
     * @throws InvalidPlanException if the pairing or the points don't fit so many entrants
     */
    public function pairedAgain(Group $group, array $lineup, array $games, int $number) : array {
        $had = [];
        foreach ($games as $game) {
            $had[self::between($game)][] = $game;
        }
        $new = [];
        foreach (self::gamesOf($this->state->plan, $group, $lineup, $this->state->seed) as $game) {
            $key = self::between($game);
            if (isset($had[$key]) && [] !== $had[$key]) {
                array_shift($had[$key]);

                continue;
            }
            $new[] = new Game("{$group->id}-{$number}", $group->id, $game->entrants, $game->spots);
            ++$number;
        }

        return [array_merge([], ...array_values($had)), $new];
    }

    /**
     * Puts new games of one round among what's left of it: evenly spread, and so that nobody plays several in a row
     * if that can be avoided. The games there are keep their order, and cancelled ones their place.
     *
     * @param list<Game> $games those of the tournament without the new ones
     * @param list<Game> $new
     * @param int        $round the index of their round
     *
     * @return list<Game>
     */
    public function spreading(array $games, array $new, int $round) : array {
        $plan = $this->state->plan;
        $done = $this->state->finished;
        $started = $this->state->hasStarted($round);
        [$first, $last] = $this->window($new[0], $done, $games);
        // What's left of the round, or of all current rounds, which are played together
        $rounds = array_flip($started ? $this->state->current : [$round]);
        $from = max($first, $this->afterLastPlayed($games));
        $own = array_keys(
            array_filter($games, static fn (Game $game) : bool => isset($rounds[$plan->roundOf($game->group)]))
        );
        $own = array_filter($own, static fn (int $place) : bool => $place >= $from && $place < $last);
        if ([] === $own) {
            // Nothing left of it: after what's played, or for a later round after all it waits for
            $from = $to = $started ? $from : max($from, $last);
        } else {
            // A round that hasn't started stays in its stretch, what's before it can be of another one
            $from = $started ? $from : min($own);
            $to = max($own) + 1;
        }

        $left = $cancelled = [];
        for ($place = $from; $place < $to; ++$place) {
            if ($games[$place]->isInPlay()) {
                $left[] = $games[$place];
            } else {
                $cancelled[$place] = $games[$place];
            }
        }
        $played = static fn (Game $game) : bool => $game->isInPlay();
        $merged = Spread::into(
            $left,
            $new,
            array_values(array_filter(array_slice($games, 0, $from), $played)),
            array_values(array_filter(array_slice($games, $to), $played)),
        );
        $ordered = array_slice($games, 0, $from);
        foreach ($merged as $game) {
            while (isset($cancelled[$place = count($ordered)])) {
                $ordered[] = $cancelled[$place];
                unset($cancelled[$place]);
            }
            $ordered[] = $game;
        }
        array_push($ordered, ...array_values($cancelled), ...array_slice($games, $to));

        return $ordered;
    }

    /**
     * @param list<Game> $games of one group, in the order of their numbers
     *
     * @return list<Game> the same, with those of late entrants and of spots that came with them spread over the others
     */
    private function spreadLate(Group $group, array $games) : array {
        $spots = $this->spotsSinceStart($group->id);
        if ([] === $spots) {
            return $games;
        }
        $late = array_filter($games, static fn (Game $game) : bool => [] !== array_intersect($game->spots, $spots));

        return Spread::into(array_values(array_diff_key($games, $late)), array_values($late));
    }

    /**
     * Whether somebody plays in it whose spot came with a late entrant.
     */
    private function isOfSpotsSinceStart(Game $game) : bool {
        return [] !== array_intersect($game->spots, $this->spotsSinceStart($game->group));
    }

    /**
     * @return list<int> the spots of the group that came with late entrants
     */
    private function spotsSinceStart(int|string $group) : array {
        return $this->state->plan->spotsSinceStart(
            $this->state->plan->groups[$group],
            count($this->state->lineups->byGroup[$group]),
        );
    }

    /**
     * @return string the same for all games between the same spots
     */
    private static function between(Game $game) : string {
        $spots = $game->spots;
        sort($spots);

        return implode(' ', $spots);
    }

    /**
     * When every game is played and what that means for every entrant, see Tournament::timeline().
     */
    public function timeline(int $perGame, int $betweenGames, int $betweenRounds) : Timeline {
        self::refuseMinutes($perGame, $betweenGames, $betweenRounds);

        $plan = $this->state->plan;
        $games = $stages = $entrants = $places = [];
        $end = 0;
        foreach ($this->state->games as $game) {
            if (!$game->isInPlay()) {
                continue;
            }
            // The first game of every stage but the first waits for the longer break, as totalMinutes() counts them
            $stage = $plan->stage($plan->roundOf($game->group));
            $start = [] === $games ? 0 : $end + (isset($stages[$stage]) ? $betweenGames : $betweenRounds);
            $stages[$stage] = true;
            $end = $start + $perGame;
            $game = $this->state->shown($game);
            foreach ($game->entrants as $entrant) {
                if ($entrant instanceof Entrant && !in_array($entrant, $game->withdrawn, true)) {
                    $entrants[$entrant->id()] ??= $entrant;
                    $places[$entrant->id()][] = count($games);
                }
            }
            $games[] = new TimelineGame($game, $start, $end);
        }

        $timed = [];
        foreach ($entrants as $id => $entrant) {
            $timed[] = self::timed($entrant, $places[$id], $games);
        }

        return new Timeline($games, $timed, $end);
    }

    /**
     * @param non-empty-list<int> $places the places of the entrant's games among the timed ones
     * @param list<TimelineGame>  $games
     */
    private static function timed(Entrant $entrant, array $places, array $games) : TimelineEntrant {
        $wait = $gamesBetween = 0;
        $run = $longestRun = 1;
        $previous = $places[0];
        foreach (array_slice($places, 1) as $place) {
            $wait = max($wait, $games[$place]->start - $games[$previous]->end);
            $between = $place - $previous - 1;
            $gamesBetween = max($gamesBetween, $between);
            $run = 0 === $between ? $run + 1 : 1;
            $longestRun = max($longestRun, $run);
            $previous = $place;
        }

        return new TimelineEntrant(
            $entrant,
            $games[$places[0]]->start,
            $games[$previous]->end,
            $wait,
            $gamesBetween,
            $longestRun,
        );
    }

    private static function refuseMinutes(int $perGame, int $betweenGames, int $betweenRounds) : void {
        Limits::refuseMinutes([
            'per game' => $perGame,
            'between games' => $betweenGames,
            'between rounds' => $betweenRounds,
        ]);
    }

    /**
     * How long the games take, see Tournament::totalMinutes().
     */
    public function totalMinutes(int $perGame, int $betweenGames, int $betweenRounds) : int {
        self::refuseMinutes($perGame, $betweenGames, $betweenRounds);

        // A round without games, as a pairing of the application or cancelling can leave it, needs no break either
        $count = 0;
        $stages = [];
        foreach ($this->state->games as $game) {
            if ($game->isInPlay()) {
                ++$count;
                $stages[$this->state->plan->stage($this->state->plan->roundOf($game->group))] = true;
            }
        }
        if (0 === $count) {
            return 0;
        }
        $rounds = count($stages);

        return $count * $perGame + ($count - $rounds) * $betweenGames + ($rounds - 1) * $betweenRounds;
    }

    /**
     * @param list<Game> $games
     *
     * @return int<0,max> where the games start that can still be moved
     */
    private function afterLastPlayed(array $games) : int {
        for ($i = count($games) - 1; $i >= 0; --$i) {
            if (isset($this->state->results[$games[$i]->id])) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * @param list<int|OpenSpot|string> $lineup who is in the group
     *
     * @return list<Game> none if the group has fewer entrants than a game needs
     *
     * @throws CannotFinishRoundException if the pairing or the points don't fit so many entrants
     */
    public function openGamesOf(Group $group, array $lineup, int $finished) : array {
        if (count($lineup) < max(2, $group->pairing->fewestEntrants())) {
            return [];
        }

        try {
            $taken = $this->state->taken[$group->id] ?? [];

            return self::gamesOf($this->state->plan, $group, $lineup, $this->state->seed, $taken);
        } catch (InvalidPlanException $e) {
            throw new CannotFinishRoundException(
                sprintf(
                    "%s can't be finished, %d entrants don't fit. %s Correct the results of this round if they're "
                    . "wrong. If they're right, change the pairing, the points or the rules of that group with "
                    . 'changePlan(), so that every number that can come out fits, and finish the round again.%s%s',
                    ucfirst($this->state->plan->roundName($finished)),
                    count($lineup),
                    $e->getMessage(),
                    $this->state->hasStarted($this->state->plan->roundOf($group->id))
                        ? ' A round that has started is first reopened with reopenRound().'
                        : '',
                    [] === $this->state->lineups->departures->withdrawals
                        ? ''
                        : ' If an entrant who has withdrawn is what makes the number not fit, undo the withdrawal with '
                        . 'restoreEntrant(), finish the round and withdraw them again.',
                ),
                FinishRefusal::Pairing,
                groups: [$group->id],
                previous: $e,
            );
        }
    }

    /**
     * @param list<int|OpenSpot|string> $lineup who has each spot of the group
     * @param list<int>                 $taken  numbers that no game gets
     *
     * @return list<Game>
     */
    private static function gamesOf(Plan $plan, Group $group, array $lineup, int $seed, array $taken = []) : array {
        $count = count($lineup);
        // Every group has chance of its own, so another group in the plan changes nothing here
        $randomizer = new Randomizer(new Xoshiro256StarStar(hash('sha256', "{$seed} {$group->id}", binary: true)));

        try {
            $meetings = $group->pairing->games($count, $randomizer);
            // The pairing can be the application's own
            if (count($meetings) > Limits::GAMES_OF_GROUP) {
                throw new InvalidPlanException(sprintf('A group has at most %d games.', Limits::GAMES_OF_GROUP));
            }
        } catch (InvalidPlanException $e) {
            throw new InvalidPlanException(sprintf('Group %s: %s', Id::shown($group->id), $e->getMessage()), previous: $e);
        }

        $games = [];
        $number = 0;
        foreach ($meetings as $spots) {
            do {
                ++$number;
            } while (in_array($number, $taken, true));
            // The pairing can be the application's own
            $games[] = Game::at($plan, $group, $lineup, "{$group->id}-{$number}", $spots) ?? throw new InvalidPlanException(
                sprintf(
                    'Group %s: its pairing made a game of the spots [%s], but a game needs two or more different spots from 0 to %d.',
                    Id::shown($group->id),
                    implode(', ', $spots),
                    $count - 1,
                )
            );
        }

        return $games;
    }

    /**
     * @param list<array{list<list<Game>>,list<Game>}> $blocks   those that come after each other: the games of each group
     *                                                           that's played side by side in it, and its deciding games
     * @param null|Game                                $previous the game before them
     *
     * @return list<Game> all of them in the order of the plan, by the built-in one with nobody twice in a row if possible,
     *                    also from one block to the next one
     *
     * @throws InvalidPlanException if the order doesn't give back every game exactly once
     */
    private static function arranged(Plan $plan, array $blocks, ?Game $previous) : array {
        $ordered = array_map(static fn (array $block) : array => self::ordered($plan->gameOrder, $block[0]), $blocks);
        // An order of the application is taken as it is
        if ($plan->gameOrder instanceof TakingTurns) {
            // One after the other, nobody of the game before is in the next round's groups twice, so only in parallel
            $ordered = $plan->parallelCategories
                ? Resting::apply($ordered, $previous)
                : array_map(static fn (array $block) : array => Resting::apply([$block], null)[0], $ordered);
        }
        $games = [];
        foreach ($ordered as $i => $block) {
            array_push($games, ...$block, ...$blocks[$i][1]);
        }

        return $games;
    }

    /**
     * @param list<list<Game>> $groups the games of each group that are played side by side
     *
     * @return list<Game> all of them in the order of the plan
     *
     * @throws InvalidPlanException if the order doesn't give back every game exactly once
     */
    private static function ordered(GameOrder $order, array $groups) : array {
        $left = [];
        foreach ($groups as $games) {
            foreach ($games as $game) {
                $left[$game->id] = $game;
            }
        }

        $ordered = [];
        // The order can be the application's own
        foreach ($order->order($groups) as $game) {
            if (($left[$game->id] ?? null) !== $game) {
                throw new InvalidPlanException(
                    sprintf(
                        in_array($game, $ordered, true)
                            ? 'The order of games repeats game %s.'
                            : "The order of games added game %s, which it wasn't given.",
                        Id::shown($game->id),
                    )
                );
            }
            unset($left[$game->id]);
            $ordered[] = $game;
        }
        foreach ($left as $game) {
            throw new InvalidPlanException(sprintf('The order of games lost game %s.', Id::shown($game->id)));
        }

        return $ordered;
    }
}
