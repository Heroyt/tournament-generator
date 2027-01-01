<?php

declare(strict_types=1);

namespace TournamentGenerator;

use NoDiscard;
use Random\Randomizer;
use TournamentGenerator\Exception\AmbiguousRoundException;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CannotReopenRoundException;
use TournamentGenerator\Exception\InvalidCancellationException;
use TournamentGenerator\Exception\InvalidCorrectionException;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Exception\InvalidLineupChangeException;
use TournamentGenerator\Exception\InvalidPlanChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidPointsAdjustmentException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\InvalidTableException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Ranking\RankingRule;
use TournamentGenerator\Tournament\Additions;
use TournamentGenerator\Tournament\Adjustments;
use TournamentGenerator\Tournament\Cancellations;
use TournamentGenerator\Tournament\Corrections;
use TournamentGenerator\Tournament\History;
use TournamentGenerator\Tournament\LineupChanges;
use TournamentGenerator\Tournament\Moves;
use TournamentGenerator\Tournament\PlanChanges;
use TournamentGenerator\Tournament\Reselection;
use TournamentGenerator\Tournament\Results;
use TournamentGenerator\Tournament\RoundFinisher;
use TournamentGenerator\Tournament\RoundReopener;
use TournamentGenerator\Tournament\SavedTournament;
use TournamentGenerator\Tournament\Schedule;
use TournamentGenerator\Tournament\State;
use TournamentGenerator\Tournament\TableBuilder;
use TournamentGenerator\Tournament\Ties;
use TournamentGenerator\Tournament\Withdrawals;

/**
 * A plan that has started.
 *
 * Its rounds are played one after the other: only the current one takes results, and finishing it moves entrants on.
 * A round that was finished too early can be reopened. A wrong result of a finished round is corrected with correction()
 * and correct(), which say first what would change in later rounds.
 * Games of a current round can be added by hand and removed again, and games that haven't been played can be moved.
 * A tie that no ranking rule could break is settled by deciding games or by an order by hand. A game that won't be
 * played is cancelled, and a round can be stopped with games still open.
 * An entrant who arrives late joins a group of a current round and gets games there. One who goes home withdraws, and
 * another one can take over.
 * What hasn't started yet can be changed with changePlan(), and points can be added or taken with adjustPoints().
 *
 * Categories are played one after the other too, unless the plan runs them in parallel. Then every category has a
 * current round of its own, and each round is finished by itself. A round starts when the round before it in its
 * category and all rounds its groups take entrants from are finished; until then its category waits.
 *
 * A group whose number of entrants depends on results is open: it gets its games when its round starts.
 *
 * The template is the class of the entrants in its games and tables. Nobody has to write it: static analysis takes it
 * from the entrant lists of the plan, plain ids are SimpleEntrants there, or from the objects passed to fromState().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @phpstan-import-type AnyChange from Change
 */
final readonly class Tournament
{
    /** @var Plan<TEntrant> */
    public Plan $plan;

    public int $seed;

    private function __construct(private State $state) {
        /** @var Plan<TEntrant> $plan the state doesn't know the class of the entrants */
        $plan = $state->plan;
        $this->plan = $plan;
        $this->seed = $state->seed;
    }

    /**
     * @template TGiven of Entrant|int|string
     *
     * @param Plan<TGiven> $plan
     * @param null|int     $seed everything that's left to chance follows from it, one is picked if it isn't given
     *
     * @return self<(TGiven is int|string ? SimpleEntrant : TGiven)>
     *
     * @throws InvalidPlanException if a category takes entrants from one that's only played after it
     */
    public static function start(Plan $plan, ?int $seed = null) : self {
        $plan->refuseLaterSources();
        // 31 bits fit into any integer column and survive JSON in every language
        $seed ??= new Randomizer()->getInt(0, 0x7FFFFFFF);
        $lineups = $plan->progressions->lineups([]);

        return self::of(
            new State($plan, $seed, Schedule::start($plan, $seed, $lineups))
        );
    }

    /**
     * The tournament that was saved with toState(). Its games are taken from the state, not made again.
     *
     * @template TPassed of Entrant = SimpleEntrant
     *
     * @param mixed                     $state    what toState() gave, for example from json_decode() with associative: true
     * @param array<class-string<Rule>> $rules    the application's own rule classes
     * @param array<TPassed>            $entrants the application's objects, matched by their ids: none, or one for every
     *                                            entrant of the state. Others among them are ignored. Without any,
     *                                            every entrant comes back as a SimpleEntrant
     *
     * @return self<(TPassed is never ? SimpleEntrant : TPassed)>
     *
     * @throws InvalidStateException if the state is damaged, or of a version or with a rule that isn't known, if two of
     *                               the passed entrants have the same id, or if some are passed but not all of them
     */
    public static function fromState(mixed $state, array $rules = [], array $entrants = []) : self {
        return self::of(SavedTournament::read($state, $rules, $entrants));
    }

    /**
     * Makes a tournament without a claim about the class of its entrants: a state doesn't know it, so each public way
     * in says it in its return type.
     */
    private static function of(State $state) : self {
        return new self($state);
    }

    /**
     * Everything to save the tournament: plain data that JSON gives back unchanged. It holds what was decided and
     * what happened, so no tables.
     *
     * @return array<string,mixed>
     *
     * @throws InvalidStateException if an own rule saves something that wouldn't come back
     */
    public function toState() : array {
        return SavedTournament::write($this->state);
    }

    /**
     * The round that's being played, null when the tournament is over.
     *
     * @param null|Category|int|string $category the round of this category, null too while it waits for another one;
     *                                           it has to be named if several rounds are being played
     *
     * @return null|Round<ProgressionRule|TEntrant>
     *
     * @throws AmbiguousRoundException  if several rounds are being played and no category is given
     * @throws UnknownCategoryException
     */
    public function currentRound(Category|int|string|null $category = null) : ?Round {
        $round = $this->currentIndex($category);

        return null === $round ? null : $this->plan->rounds[$round];
    }

    /**
     * Which round of its category is being played, from 1; null where currentRound() is. FinishedRound numbers the
     * finished ones in the same way.
     *
     * @param null|Category|int|string $category the round of this category; it has to be named if several rounds are
     *                                           being played
     *
     * @throws AmbiguousRoundException  if several rounds are being played and no category is given
     * @throws UnknownCategoryException
     */
    public function currentRoundNumber(Category|int|string|null $category = null) : ?int {
        $round = $this->currentIndex($category);

        return null === $round ? null : $this->plan->roundNumber($round);
    }

    /**
     * @return null|int the index of the round that's meant by currentRound()
     */
    private function currentIndex(Category|int|string|null $category) : ?int {
        if (null !== $category) {
            $round = $this->state->currentOf($this->plan->category($category));
        } elseif (count($this->state->current) > 1) {
            throw new AmbiguousRoundException(
                sprintf('Several rounds are being played, name the category: %s.', $this->state->categoriesOf($this->state->current)),
                $this->state->categoryIds($this->state->current),
            );
        } else {
            $round = $this->state->current[0] ?? null;
        }

        return $round;
    }

    /**
     * Whether every round is finished.
     *
     * @param null|Category|int|string $category only the rounds of this category
     *
     * @throws UnknownCategoryException
     */
    public function isOver(Category|int|string|null $category = null) : bool {
        return $this->state->isOver($category);
    }

    /**
     * Closes a current round: its results can only be changed by correct() anymore, and entrants move on by the rules,
     * which don't see those who have withdrawn or been replaced. Deciding games that don't have to be played anymore are
     * removed. Open groups of the rounds that start now get their games. With
     * parallel categories, or if there are new games, what comes after the last played game is ordered anew by the
     * plan's order of games: the games of all current rounds together, then those of the rounds after them, deciding
     * and added games after the others of their rounds. The moves made with moveGame() are then repeated. A round
     * without games can be finished at once.
     *
     * @param null|Category|int|string $category        whose round to finish; it has to be named if several rounds are
     *                                                  being played
     * @param null|string              $cancelOpenGames stops the round early: why its open games are cancelled, in the
     *                                                  same step, as cancelGame() does it. Without a reason, open games
     *                                                  are refused. A deciding game that still decides between level
     *                                                  entrants is never cancelled like this, it has to be played or
     *                                                  cancelled by cancelGame() first.
     *
     * @return self<TEntrant> the tournament after the round; this one stays as it is
     *
     * @throws AmbiguousRoundException      if several rounds are being played and no category is named
     * @throws InvalidCancellationException if the reason for cancelling is empty or not valid UTF-8 text
     * @throws CannotFinishRoundException   while games of the round are open, if a tie decides who moves on or into which
     *                                      group, if a rule selects something impossible, if an entrant would be in a
     *                                      later round twice, if the points or the pairing of an open group don't fit the
     *                                      number of entrants it gets, if the tournament would get too many games, if the
     *                                      tournament or the category is over or if the category waits for another one.
     *                                      A deciding game has to be played as long as its entrants are level by the
     *                                      ranking rules alone, without the deciding games.
     * @throws UnknownCategoryException
     */
    #[NoDiscard]
    public function finishRound(Category|int|string|null $category = null, ?string $cancelOpenGames = null) : self {
        return self::of(new RoundFinisher($this->state)->finish($category, $cancelOpenGames));
    }

    /**
     * The step back after a round was finished too early: everything is as it was before finishRound(), the round is
     * current again, its results, cancelled games and orders by hand are there, the spots it filled are open and the
     * games of the open groups it filled are gone. Games that finishing cancelled are open again, those cancelled
     * before stay cancelled, and deciding games that finishing removed are back. Only rounds that couldn't start before
     * it was finished are touched. Finishing it again with the same results gives the same tournament.
     *
     * If another category finished a round since, or if a game was moved since, the games that weren't played are
     * ordered anew instead of getting their old order back, by the plan's order of games, and the moves by hand that
     * are left are repeated. A state of version 1 doesn't say what finishing changed besides who moved on: a deciding game it removed stays gone, and the games are ordered
     * anew if the categories run in parallel or open groups lose their games.
     *
     * Withdrawals and replacements stay: whoever left is still gone, and where that emptied spots, they're open again.
     * A changed plan stays too, see changePlan(): reopening doesn't go back to the plan from before.
     * Results of later rounds that a withdrawal has deleted since are only dropped with dropChanges. Reopening is
     * refused if a replacement made since would put somebody into the round twice.
     *
     * Ids: a game keeps its id. Games of open groups are numbered by their pairing again, so one that was only there
     * between finishing and reopening can come back under its id: it was never played, and with the same results it's
     * the same game. With other results an open group can have another number of games. The numbers of deciding and
     * added games and of the games of dropped late entrants are never used again for another game, but a number that a
     * game of the pairing leaves free can be given to a deciding or added game later.
     *
     * @param null|Category|int|string $category    whose last finished round to reopen. Without it, the round finished
     *                                              last; it has to be named if categories run in parallel and several
     *                                              have finished rounds
     * @param bool                     $dropChanges drops what was done by hand in the rounds that couldn't start before
     *                                              this one was finished: cancelled games, deciding games, added games,
     *                                              orders by hand, late entrants with their games, added or taken
     *                                              points, and moves of their games made since this one was finished.
     *                                              Without it, reopening is refused while there's any
     *
     * @return self<TEntrant> the tournament with the round reopened; this one stays as it is
     *
     * @throws AmbiguousRoundException    if several categories in parallel have finished rounds and none is named
     * @throws CannotReopenRoundException if no round is finished, if a game of a round that couldn't start before has a
     *                                    result, if such a round is finished, if something was done by hand in such a
     *                                    round and may not be dropped, or if the tournament would get too many games
     * @throws UnknownCategoryException
     */
    #[NoDiscard]
    public function reopenRound(Category|int|string|null $category = null, bool $dropChanges = false) : self {
        return self::of(new RoundReopener($this->state)->reopen($category, $dropChanges));
    }

    /**
     * Cancels an open game of a current round, for example because there's no time left for it. It won't be played and
     * counts for nobody: it takes no result, and finishing the round doesn't wait for it. It keeps its id and its place
     * among the games. Until the round is finished, restoreGame() brings it back.
     *
     * @param Game|string $game   the game or its id
     * @param string      $reason why, not empty
     *
     * @return self<TEntrant> the tournament with the game cancelled, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidCancellationException if the game has a result, is cancelled already, is in a finished round or in
     *                                      one that hasn't started, or if the reason is empty or not valid UTF-8 text
     */
    #[NoDiscard]
    public function cancelGame(Game|string $game, string $reason) : self {
        return self::of(new Cancellations($this->state)->cancel($game, $reason));
    }

    /**
     * Brings a cancelled game of a current round back, so that it's open again.
     *
     * @param Game|string $game the game or its id
     *
     * @return self<TEntrant> the tournament with the game open, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidCancellationException if the game isn't cancelled or its round is finished
     */
    #[NoDiscard]
    public function restoreGame(Game|string $game) : self {
        return self::of(new Cancellations($this->state)->restore($game));
    }

    /**
     * Adds a game between entrants of one group of a current round. It counts in the table like the games of the
     * pairing, and finishing the round waits for its result. It gets an id that no game had, with the highest number
     * of its group, and it's played after the games of the current rounds; moveGame() puts it elsewhere. As far as the
     * group's points allow it, it can have another number of entrants than the other games.
     *
     * Who plays in a game can't be changed. To change it, cancel the game and add another one:
     *
     *     $tournament = $tournament
     *         ->cancelGame('A-3', 'The blue team is stuck in traffic.')
     *         ->addGame('A', ['red', 'green']);
     *
     * @param array<Entrant|int|string> $entrants two or more different ones of the group
     *
     * @return self<TEntrant> the tournament with the game, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidGameChangeException if the group's round isn't being played, an entrant isn't in the group or is
     *                                    named twice, there are fewer than two, the group has no points for a game of so
     *                                    many, or there's no room for another game
     */
    #[NoDiscard]
    public function addGame(Group|int|string $group, array $entrants) : self {
        return self::of(new Additions($this->state)->add($group, $entrants));
    }

    /**
     * Removes a game that was added with addGame() and has no result, also a cancelled one, as if it had never been
     * there: for a game added by mistake. cancelGame() keeps it and says why it wasn't played. Its id isn't used again.
     *
     * @param Game|string $game the game or its id
     *
     * @return self<TEntrant> the tournament without the game, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidGameChangeException if the game wasn't added by hand, has a result or is in a finished round
     */
    #[NoDiscard]
    public function removeGame(Game|string $game) : self {
        return self::of(new Additions($this->state)->remove($game));
    }

    /**
     * A late entrant joins a group of a current round, as its weakest seed, and gets its games. With everyone against
     * everyone that's a game against every other, as often as the others meet; with GamesPerEntrant that many games,
     * see there. A pairing of the application has to implement JoinablePairing, or nobody can join its group.
     *
     * Games that exist keep their ids, results, cancellations and order, and nobody loses one. The new ones have new
     * ids and are spread over what's left of the round, so that nobody plays two or three games in a row where that
     * can be avoided. Played and cancelled games stay where they are.
     *
     * The plan is checked again with the larger group. Where later groups get more entrants then, as by a rest, they're
     * paired again: games between the same spots keep their ids, the others are replaced. Rules that take by rank move
     * as many as before.
     *
     * An entrant who didn't move on from an earlier round can join. One who plays in another group of the same round
     * can't, and neither can one who has a place in a later round that the joined group leads to.
     *
     * Until the round is finished and while the entrant has no result, removeLateEntrant() undoes it. Reopening a
     * round before the group's drops it like other changes by hand, see reopenRound().
     *
     * @template TJoining of Entrant|int|string
     *
     * @param TJoining $entrant the application's object, or the id
     *
     * @return self<TEntrant|(TJoining is int|string ? SimpleEntrant : TJoining)> the tournament with the entrant in the
     *                                                                            group, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidLineupChangeException if the group's round isn't being played, the entrant can't be in it, the
     *                                      pairing of the group or of a later one doesn't allow it, the plan doesn't
     *                                      work with one more or the tournament would get too many games
     */
    #[NoDiscard]
    public function addLateEntrant(Group|int|string $group, Entrant|int|string $entrant) : self {
        return self::of(new LineupChanges($this->state)->join($group, $entrant));
    }

    /**
     * Removes a late entrant from a group of a current round, as if it had never joined: its games are gone, and so are
     * cancellations and moves of them and orders by hand that name it. Their ids aren't used again. Later groups that
     * had got more entrants are paired again, as addLateEntrant() does.
     *
     * Only somebody who has no result can be removed, and of several late entrants of a group the one who joined last
     * first.
     *
     * @return self<TEntrant> the tournament without the entrant, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidLineupChangeException if the group's round isn't being played, the entrant didn't join it late or
     *                                      somebody joined after them, they have a result, a game was added for
     *                                      them by hand, or points were added or taken
     */
    #[NoDiscard]
    public function removeLateEntrant(Group|int|string $group, Entrant|int|string $entrant) : self {
        return self::of(new LineupChanges($this->state)->remove($group, $entrant));
    }

    /**
     * An entrant leaves the tournament for good: not one group, but every current round it plays in and every later one
     * it has a fixed spot in. Games in finished rounds stay as they are. The second argument says what happens to the
     * others:
     *
     * - OpenGamesLost, the default: an open game whose other entrants have all but one left is decided without being
     *   played, that one wins without a score. A game of three or more is still played by the others, without a result
     *   for whoever withdrew, who is last in it.
     * - AllGamesDeleted: every game of theirs is gone, the played ones too, also for the others in games of three or
     *   more. Their ids aren't used again.
     * - OpenGamesUnplayed: their open games won't be played and count for nobody.
     *
     * What's decided without being played says so in Game::$absence. The tables keep the entrant's row, ranked by its
     * results but behind those it's level with, and say that it has withdrawn. Progression rules don't see it: the next
     * in the table moves on. If there's nobody left for a place, the place stays empty, and its games aren't played.
     * A round is never blocked by that. restoreEntrant() undoes it.
     *
     * @return self<TEntrant> the tournament without the entrant, this one stays as it is
     *
     * @throws InvalidLineupChangeException if the tournament is over or doesn't have the entrant, or it has withdrawn or
     *                                      been replaced already
     */
    #[NoDiscard]
    public function withdraw(Entrant|int|string $entrant, Withdrawal $games = Withdrawal::OpenGamesLost) : self {
        return self::of(new Withdrawals($this->state)->withdraw($entrant, $games));
    }

    /**
     * Undoes a withdrawal: the entrant's games are open again, deleted ones are back with their results. It can be done
     * as long as no round with the entrant was finished since and no game was played without it. A game that another
     * withdrawal has deleted since, and that was played without this one, loses its result: it's open when it's back.
     *
     * A spot of a later round that the entrant lost while it was away, to a correction or a changed plan, isn't given
     * back by itself: another correction or a changed plan does that.
     *
     * @return self<TEntrant> the tournament with the entrant back, this one stays as it is
     *
     * @throws InvalidLineupChangeException if the entrant hasn't withdrawn, has been replaced, a round with it was
     *                                      finished since or games were played without it
     */
    #[NoDiscard]
    public function restoreEntrant(Entrant|int|string $entrant) : self {
        return self::of(new Withdrawals($this->state)->restore($entrant));
    }

    /**
     * Another entrant takes over every spot of one in current and later rounds, also of one who has withdrawn. Ids and
     * the order of games stay the same. Finished rounds keep the old one, but the spot that moved on from them is the
     * new one's in later rounds. The old one has left: it can't move on anymore, and tables say who came in for whom.
     *
     * With TakesOverResults, the default, the new one gets the results of current rounds. With StartsAtZero the games
     * already played stay with the old one, which stays in the table with them, and the new one gets the open ones.
     * Open games that a withdrawal decided or left unplayed are open again for the new one. Games that it deleted stay
     * deleted, and those played without the old one stay its own.
     *
     * Replacing the new one by the old one takes a replacement back. One with StartsAtZero that was made by mistake is
     * taken back once the games that stayed with the old one have no result: remove their results with removeResult(),
     * replace back, and record them again.
     *
     * The new one takes over only the spots the old one still has. One that the old one lost after withdrawing, to a
     * correction or a changed plan, stays lost: another correction or a changed plan gives it to somebody.
     *
     * @template TNew of Entrant|int|string
     *
     * @param TNew $new the application's object, or the id; somebody who plays in none of the rounds concerned
     *
     * @return self<TEntrant|(TNew is int|string ? SimpleEntrant : TNew)> the tournament with the new one, this one stays
     *                                                                    as it is
     *
     * @throws InvalidLineupChangeException if the tournament is over or doesn't have the old one, that one has been
     *                                      replaced already or has no spot left, or the new one has withdrawn or plays
     *                                      in one of the rounds already
     */
    #[NoDiscard]
    public function replace(
        Entrant|int|string $old,
        Entrant|int|string $new,
        Replacement $results = Replacement::TakesOverResults,
    ) : self {
        return self::of(new Withdrawals($this->state)->replace($old, $new, $results));
    }

    /**
     * Moves a game that hasn't been played and isn't cancelled before another one, or to the end. Only the order
     * changes, and no rest between games is kept. A game of a later round can be moved too, but a game is never played
     * before one of a round that its round waits for: moved to the end, it goes as far as that allows.
     *
     * Where the tournament orders games anew, when a round is finished with parallel categories or new games of open
     * groups, or when one is reopened, it repeats the moves in the order they were made. Adding a game doesn't order
     * anything anew. A move isn't repeated while the moved game is cancelled or behind a played one, and not at all once
     * the game it was put before is removed, played or in a finished round, see movedGamesNotCounting().
     *
     * @param Game|string      $game   the game or its id
     * @param null|Game|string $before the game it's played before, or its id; null to move it to the end
     *
     * @return self<TEntrant> the tournament with the game moved, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidGameChangeException if the game has a result or is cancelled, if the other one is over or is the
     *                                    game itself, or if the game would pass one whose round waits for its round or
     *                                    the other way round
     */
    #[NoDiscard]
    public function moveGame(Game|string $game, Game|string|null $before = null) : self {
        return self::of(new Moves($this->state)->move($game, $before));
    }

    /**
     * @return list<Game<OpenSpot|TEntrant>> the open games that were moved before a game that's removed, played or in a
     *                                       finished round by now: they stay where they are until the games are ordered
     *                                       anew, then they're placed by the plan's order or by an earlier move
     */
    public function movedGamesNotCounting() : array {
        return new Moves($this->state)->notCounting();
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game<TEntrant>> the cancelled games of all rounds with their reasons in cancelReason, in the order of
     *                              the games
     *
     * @throws UnknownGroupException    if the id is of no group and no category
     * @throws UnknownCategoryException
     */
    public function cancelledGames(Group|Category|int|string|null $of = null) : array {
        return array_values(
            array_filter($this->state->shownGames($of), static fn (Game $game) : bool => null !== $game->cancelReason)
        );
    }

    /**
     * The groups that are still open: they're in rounds that haven't started, and how many enter them depends on results.
     *
     * @return list<OpenGroup> in the order of the plan
     */
    public function openGroups() : array {
        return array_values(
            array_filter(
                $this->plan->openGroups(),
                fn (OpenGroup $open) : bool => !$this->state->hasStarted($this->plan->roundOf($open->group->id)),
            )
        );
    }

    /**
     * The finished rounds with who moved on from which group to which spot, and the ties that the seeding settled.
     *
     * @param null|Category|int|string $category only the rounds of this category
     *
     * @return list<FinishedRound<TEntrant>> in the order they were finished
     *
     * @throws UnknownCategoryException
     */
    public function finishedRounds(Category|int|string|null $category = null) : array {
        /** @var array<int,FinishedRound<TEntrant>> $rounds the state doesn't know the class of the entrants */
        $rounds = new History($this->state)->finishedRounds(null === $category ? null : $this->plan->category($category));

        return array_values($rounds);
    }

    /**
     * The ties of the finished rounds in which the seeding decided the order of those who moved on.
     *
     * @return list<Tie<TEntrant>> in the order they were decided
     */
    public function tiesDecidedBySeeding() : array {
        /** @var array<int,Tie<TEntrant>> $ties the state doesn't know the class of the entrants */
        $ties = new History($this->state)->tiesDecidedBySeeding();

        return array_values($ties);
    }

    /**
     * Takes another plan for what hasn't started: groups, rules, entrants and settings can be changed, added and
     * removed, and whole rounds and categories. Make the new plan from the one the tournament has, for example with one
     * group changed:
     *
     *     $final = $tournament->plan->group('final');
     *     $tournament = $tournament->changePlan($tournament->plan->withGroup($final->with(pairing: new RoundRobin(2))));
     *
     * Everything that has started has to be the same in it: every group of a round that's being played or finished, with
     * its entrants, rules and settings, at the same place. Groups are recognised by their ids, and rules find the groups
     * they take from by their ids too. The plan is checked like a new one. Late entrants, withdrawals and replacements
     * stay, and nobody who has left gets a new spot. A rule that's new takes from a finished round at once, by its
     * tables; one that stays keeps whom it moved.
     *
     * Of the games, those of started rounds stay as they are. A game of a later group stays, with its id, as long as the
     * group's pairing has one between the same spots: a spot is the same one if it's for the same entrant or the same
     * rank of the same group, and otherwise if it's at the same place. The others are removed, and their ids are never
     * used again, also if a group with the same id is removed and added again. The games of the later rounds are ordered
     * anew if games come or go, all unplayed ones if the order of games or the parallel categories change; moves by hand
     * are repeated, see moveGame(). A move of a removed game is a change by hand that's never dropped silently.
     *
     * Of the settings of the whole plan, the order of games can always change. Categories can start or stop running in
     * parallel as long as every started round stays started. The ranking rules can't change anymore once a round is
     * finished, as its tables and who moved on came from them.
     *
     * Entrants the tournament has keep their objects, also where the new plan names them by another one or by their
     * ids; new entrants come with the objects of the new plan. To give all of them other objects, load the tournament
     * with fromState().
     *
     * Reopening a round after that keeps the changed plan.
     *
     * A correction of a game whose result was removed after reopening its round isn't listed by changes() anymore if it
     * names somebody whom the new plan doesn't have.
     *
     * @template TNew of Entrant|int|string
     *
     * @param Plan<TNew> $plan
     * @param bool       $dropChanges drops the moves by hand of games that the new plan doesn't have
     *
     * @return self<TEntrant|(TNew is int|string ? SimpleEntrant : TNew)> the tournament with the plan, this one stays as
     *                                                                    it is
     *
     * @throws InvalidPlanChangeException if the plan changes what has started or doesn't work for this tournament, or if
     *                                    moves would be dropped
     */
    #[NoDiscard]
    public function changePlan(Plan $plan, bool $dropChanges = false) : self {
        return self::of(new PlanChanges($this->state)->change($plan, $dropChanges));
    }

    /**
     * Adds points to an entrant in a group of a current round, or takes them with a number below zero, for example as a
     * penalty. The table counts them in TableRow::$points and shows them in $adjustment; tables over several groups,
     * progression rules and ties go by the points with them. They're no game: points per game divides them by the games
     * like all points. A direct encounter and deciding games leave them out. Whoever takes over the results of an
     * entrant with replace() gets them too.
     *
     * In a finished round the table has decided who moved on, so reopen it first. Reopening a round before the group's
     * drops them like other changes by hand, see reopenRound().
     *
     * @param Entrant|int|string $entrant one in the table of the group
     * @param int                $points  not zero
     * @param string             $reason  why, not empty
     *
     * @return self<TEntrant> the tournament with the points, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidPointsAdjustmentException
     */
    #[NoDiscard]
    public function adjustPoints(Group|int|string $group, Entrant|int|string $entrant, int $points, string $reason) : self {
        return self::of(new Adjustments($this->state)->add($group, $entrant, $points, $reason));
    }

    /**
     * Takes back points added or taken with adjustPoints(), as if that had never happened.
     *
     * @param PointsAdjustment<Entrant> $adjustment one of changes()
     *
     * @return self<TEntrant> the tournament without it, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidPointsAdjustmentException if the group's round is finished or there's no such adjustment
     */
    #[NoDiscard]
    public function removeAdjustment(PointsAdjustment $adjustment) : self {
        return self::of(new Adjustments($this->state)->remove($adjustment));
    }

    /**
     * Everything the organiser has done by hand that still applies, in the order of time: one object of its kind for
     * each, see Change. An undone change isn't listed: a restored game or entrant, a removed game or adjustment, or a
     * change of a round that reopenRound() dropped. A correction stays, with what it set.
     *
     * @return list<Change<TEntrant>>
     *
     * @phpstan-return list<AnyChange<TEntrant>>
     */
    public function changes() : array {
        /** @var array<int,AnyChange<TEntrant>> $changes the state doesn't know the class of the entrants */
        $changes = new History($this->state)->changes();

        return array_values($changes);
    }

    /**
     * The games in the order they should be played, those of later rounds with open spots until the entrants are known.
     * Cancelled games are among them, at their place: they have a cancelReason. So are those that a withdrawal decided
     * or left unplayed, see Game::$absence; those it deleted are gone. A game of three or more from whose round somebody
     * is missing, as a place stayed empty, is between those who are there.
     *
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game<OpenSpot|TEntrant>>
     *
     * @throws UnknownGroupException    if the id is of no group and no category
     * @throws UnknownCategoryException
     */
    public function games(Group|Category|int|string|null $of = null) : array {
        return $this->state->shownGames($of);
    }

    /**
     * The game with this id, as games() gives it now.
     *
     * @param Game|string $game the game or its id
     *
     * @return Game<OpenSpot|TEntrant>
     *
     * @throws UnknownGameException if there's no such game, also if a withdrawal deleted it
     */
    public function game(Game|string $game) : Game {
        return $this->state->shown($this->state->game($game));
    }

    /**
     * Who has fewer games in a group than is due there: than the most its pairing gives somebody, for example because
     * the number of games didn't work out evenly or a game was cancelled. With GamesPerEntrant, that's never more than
     * the number of games everyone was to play, also if late entrants gave some of the others more; playingMore() says
     * who those are. Deciding games don't count. An added game makes up for a missing one, but an added game of others
     * never makes somebody fall behind.
     *
     * With a pairing of the application whose late entrants give only some of the others another game, those who got
     * none are listed here.
     *
     * Games that a withdrawal deleted or left unplayed don't count, those it decided do. Whoever has withdrawn or been
     * replaced isn't listed, and whoever came in at zero has only the games left to them.
     *
     * @return list<TEntrant> in the order of their seeding; those with an open spot are listed once they're known
     *
     * @throws UnknownGroupException
     */
    public function playingFewer(Group|int|string $group) : array {
        /** @var array<int,TEntrant> $fewer the schedule doesn't know their class, they are those of the plan */
        $fewer = new Schedule($this->state)->playingFewer($this->state->group($group));

        return array_values($fewer);
    }

    /**
     * Who has more games in a group than is due there, see playingFewer(): with GamesPerEntrant those who got one more
     * because of a late entrant, and with every pairing those who were given games with addGame().
     *
     * @return list<TEntrant> in the order of their seeding; those with an open spot are listed once they're known
     *
     * @throws UnknownGroupException
     */
    public function playingMore(Group|int|string $group) : array {
        /** @var array<int,TEntrant> $more the schedule doesn't know their class, they are those of the plan */
        $more = new Schedule($this->state)->playingMore($this->state->group($group));

        return array_values($more);
    }

    /**
     * Sets the order of entrants who are level: of a group of a current round in its table, after the deciding games,
     * or of different groups of a current round, among whom a progression rule compares them.
     *
     * The order counts whenever exactly these entrants are level, see OrderByHand. It replaces an earlier order of the
     * same entrants. A tie of exactly these entrants is looked for first, then a larger one that holds them.
     *
     * @param null|Category|Group|int|string $group    null for entrants of different groups, as Tie::$group is for them;
     *                                                 their category or its id instead, if the same ones are level in the
     *                                                 current rounds of several
     * @param array<Entrant|int|string>      $entrants all who are level with each other, best first
     * @param string                         $reason   why, not empty
     *
     * @return self<TEntrant> the tournament with the order, this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws UnknownCategoryException
     * @throws InvalidSettlementException if the entrants aren't level with each other, there are fewer than two, the round isn't
     *                                    being played or the reason is empty or not valid UTF-8 text
     */
    #[NoDiscard]
    public function orderByHand(Group|Category|int|string|null $group, array $entrants, string $reason) : self {
        return self::of(new Ties($this->state)->orderByHand($group, $entrants, $reason));
    }

    /**
     * The orders set by hand, with their group, entrants, reason and whether they count: they name who has taken over
     * results, and not those who have left. One of which fewer than two are left keeps its entrants and doesn't count.
     *
     * @return list<OrderByHand<TEntrant>> in the order they were set
     */
    public function ordersByHand() : array {
        /** @var array<int,OrderByHand<TEntrant>> $orders the state doesn't know the class of the entrants */
        $orders = new Ties($this->state)->orders();

        return array_values($orders);
    }

    /**
     * @return list<OrderByHand<TEntrant>> those that change nothing, as the results are now: their entrants aren't level
     *                                     anymore, or somebody else is level with them
     */
    public function ordersByHandNotCounting() : array {
        return array_values(array_filter($this->ordersByHand(), static fn (OrderByHand $order) : bool => !$order->counts));
    }

    /**
     * Adds a game between entrants of a group of a current round who are level in its table. It can be played at once,
     * and it only orders those who play in it: it counts for nothing else in the table.
     *
     * @param array<Entrant|int|string> $entrants two or more who are level with each other
     *
     * @return self<TEntrant> the tournament with the game, listed after the others of the round; this one stays as it is
     *
     * @throws UnknownGroupException
     * @throws InvalidSettlementException if the entrants aren't level, the group's round isn't being played, the group has no
     *                                    points for a game of so many or the tournament would have too many games
     */
    #[NoDiscard]
    public function addDecidingGame(Group|int|string $group, array $entrants) : self {
        return self::of(new Ties($this->state)->addDecidingGame($group, $entrants));
    }

    /**
     * Removes a deciding game that has no result. Its id isn't used again.
     *
     * @param Game|string $game the game or its id
     *
     * @return self<TEntrant> the tournament without the game, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidSettlementException if it isn't a deciding game, has a result or is in a finished round
     */
    #[NoDiscard]
    public function removeDecidingGame(Game|string $game) : self {
        return self::of(new Ties($this->state)->removeDecidingGame($game));
    }

    /**
     * @return list<Game<TEntrant>> the deciding games that change nothing, because the ranking rules alone, without the deciding
     *                              games, separate their entrants by now; they don't have to be played
     */
    public function decidingGamesNotCounting() : array {
        return new Ties($this->state)->decidingGamesNotCounting();
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game<OpenSpot|TEntrant>> the games without a result that still have to be played, of all rounds, in
     *                                       the order they should be played: not the cancelled ones, nor those that a
     *                                       withdrawal decided or left unplayed
     *
     * @throws UnknownGroupException    if the id is of no group and no category
     * @throws UnknownCategoryException
     */
    public function openGames(Group|Category|int|string|null $of = null) : array {
        return array_values(array_filter($this->games($of), $this->state->isOpen(...)));
    }

    /**
     * The games that can be played now: the open ones of the current rounds. All their entrants are known.
     *
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game<TEntrant>> in the order they should be played
     *
     * @throws UnknownGroupException    if the id is of no group and no category
     * @throws UnknownCategoryException
     */
    public function playableGames(Group|Category|int|string|null $of = null) : array {
        // From the state, not from openGames(): these have no open spots
        return array_values(
            array_filter(
                $this->state->shownGames($of),
                fn (Game $game) : bool => $this->state->isOpen($game)
                    && in_array($this->plan->roundOf($game->group), $this->state->current, true),
            )
        );
    }

    /**
     * @param null|Category|Group|int|string $of only the games of this group or category, or with this id
     *
     * @return list<Game<TEntrant>> the games with a result, in the order of the games, not in which they were played;
     *                              also those decided without being played, see Game::$absence
     *
     * @throws UnknownGroupException    if the id is of no group and no category
     * @throws UnknownCategoryException
     */
    public function playedGames(Group|Category|int|string|null $of = null) : array {
        return array_values(
            array_filter($this->state->shownGames($of), fn (Game $game) : bool => isset($this->state->counted[$game->id]))
        );
    }

    /**
     * @param Game|string $game the game or its id
     *
     * @return null|Result null as long as the game is open and if it's cancelled or not played; otherwise it has every
     *                     entrant of the game, in their order. Whoever didn't play, as they had withdrawn, is last and
     *                     has no score. In a game decided without being played, whoever is left is first, without one
     *
     * @throws UnknownGameException
     */
    public function result(Game|string $game) : ?Result {
        return $this->state->counted[$this->state->game($game)->id] ?? null;
    }

    /**
     * Records the result of a game of a current round. It replaces an earlier one completely.
     *
     * @param Game|string $game the game or its id
     *
     * @return self<TEntrant> the tournament with the result, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidResultException if the game takes no result, as a cancelled one, or if the result doesn't fit it
     */
    #[NoDiscard]
    public function record(Game|string $game, Result $result) : self {
        return self::of(new Results($this->state)->record($game, $result));
    }

    /**
     * Removes the result of a game, so that it's open again. Nothing changes if it has none, as a cancelled game. A
     * finished round keeps its results; see correction() with null as the result.
     *
     * @param Game|string $game the game or its id
     *
     * @return self<TEntrant> the tournament without the result, this one stays as it is
     *
     * @throws UnknownGameException
     * @throws InvalidResultException if the game is in a finished round or takes no result
     */
    #[NoDiscard]
    public function removeResult(Game|string $game) : self {
        return self::of(new Results($this->state)->remove($game));
    }

    /**
     * What correcting a result of a finished round would do: who would move instead of whom, which games that were
     * played would lose their results and which changes by hand would be dropped, through all later rounds and
     * categories. Nothing is changed; correct() applies it.
     *
     *     $result = new Result(new SingleResult('red', score: 1), new SingleResult('blue', score: 3));
     *     $correction = $tournament->correction('A-1', $result);
     *     $tournament = $correction->needsChoice()
     *         // Ask the organiser: LaterRounds::MoveEntrants or LaterRounds::Keep
     *         ? $tournament->correct($correction, $choice)
     *         : $tournament->correct($correction);
     *
     * A new result can be given to a game that has one, and to a cancelled game that was played after all. With null and
     * a reason, a game that wasn't played after all is cancelled.
     *
     * Moving the entrants decides the finished rounds after it again, one after the other. A game keeps its result while
     * the same entrants play it, also if only their places in the group changed. A round in which a game loses its result,
     * or gets a new one to play, isn't finished anymore, as after reopenRound(), and the rounds that couldn't start
     * before it are open again with all their results gone. Withdrawals and replacements stay.
     *
     * A correction never gives a spot to somebody who has left: the next in the table takes it. Who has moved on by a
     * rule before they left stays, as long as the table still says so. Somebody who has come in for another one and took
     * over their results takes their place. Giving a game the result it has changes nothing, unless a correction of its
     * round kept the later rounds: then it offers to move the entrants after all.
     *
     * @param Game|string $game   the game of a finished round, or its id
     * @param null|Result $result what it should have been, null if the game wasn't played
     * @param null|string $reason why the game wasn't played, only without a result
     *
     * @return Correction<TEntrant>
     *
     * @throws UnknownGameException
     * @throws InvalidCorrectionException if the round of the game isn't finished, there's nothing to correct or the
     *                                    reason is missing or given with a result
     * @throws InvalidResultException     if the result doesn't fit the game
     */
    public function correction(Game|string $game, ?Result $result, ?string $reason = null) : Correction {
        return new Corrections($this->state)->correction($game, $result, $reason);
    }

    /**
     * Applies a correction made by correction() of this tournament. Afterwards, with the entrants moved, later rounds are
     * as if the corrected result had been recorded from the start, as far as the same games were played. Except for who
     * has left since their round was finished: see correction(). With the later
     * rounds kept, only the table of the finished round is corrected, and differencesFromTables() says where entrants
     * differ from it. Rankings by how far entrants got still go by what was played.
     *
     * @param Correction<Entrant> $correction
     * @param null|LaterRounds    $laterRounds what happens to later rounds; only needed if they change, see
     *                                         Correction::needsChoice()
     *
     * @return self<TEntrant> the corrected tournament, this one stays as it is
     *
     * @throws InvalidCorrectionException if the correction was made from another tournament, also the one before any
     *                                    change, if a tie has to be settled first, if later rounds change and the choice
     *                                    is missing, or if the entrants are to move but can't
     */
    #[NoDiscard]
    public function correct(Correction $correction, ?LaterRounds $laterRounds = null) : self {
        return self::of($correction->applyTo($this->state, $laterRounds));
    }

    /**
     * The later groups whose entrants differ from what the tables say, after a correction that kept them as they were
     * played. It's empty again once a later correction makes them agree, or the round is reopened and finished again.
     *
     * @return list<TableDifference<TEntrant>> in the order of the plan
     */
    public function differencesFromTables() : array {
        return new Reselection($this->state)->differences();
    }

    /**
     * The table of a group, as the results so far make it, ordered by its ranking rules, then by its deciding games and
     * its orders by hand. A group with open spots has rows only for those who are known already, so it's empty as long
     * as nobody is.
     *
     * @return Table<TEntrant>
     *
     * @throws UnknownGroupException
     */
    public function table(Group|int|string $group) : Table {
        return new TableBuilder($this->state)->of($this->state->group($group));
    }

    /**
     * The table over several groups, calculated when it's asked for: one row for every entrant who is known in one of
     * them, with what they have from the games of all of them that they're in, counted by the points of each game's
     * group. Deciding games don't count. Entrants have played different numbers of games, so the rules compare per game.
     *
     * $tournament->tableOver() is the table over the whole tournament, $tournament->tableOver($plan->rounds[0]) the one
     * over a round, $tournament->tableOver($plan->category('beginners')) the one over a category and
     * $tournament->tableOver(['A', 'B', 'final']) the one over chosen groups.
     *
     * For GotFurther, a category that takes entrants from another one is further than it, unless each takes from the
     * other. Categories that don't depend on each other are compared round by round: the second round of one is as far
     * as the second round of the other. In the table over a category, only its own rounds and those of the categories
     * that take from it count for who got how far.
     *
     * The order in which the groups are named changes nothing: level entrants are in the order of the groups in the
     * plan and of their seeding there. Orders by hand only count within the tables of their groups, which GotFurther
     * takes over.
     *
     * @param null|array<Group|int|string>|Category|int|Round|string $over         the groups, all of a round or category, the id
     *                                                                             of a category or of one group, or null for the
     *                                                                             whole tournament
     * @param null|array<RankingRule>                                $rankingRules for this table, applied one after another; by
     *                                                                             default those of the plan, over a category or the
     *                                                                             whole tournament with GotFurther before them
     *                                                                             unless they place it themselves
     *
     * @return Table<TEntrant>
     *
     * @throws UnknownCategoryException
     * @throws UnknownGroupException
     * @throws InvalidTableException    if no group or no ranking rule is given, or a group twice
     */
    public function tableOver(Round|Category|array|int|string|null $over = null, ?array $rankingRules = null) : Table {
        return new TableBuilder($this->state)->over($over, $rankingRules);
    }

    /**
     * How long the tournament takes, one game after another, with the breaks in between. Between the last game of a
     * round and the first of the next, only the break between rounds counts. The order of games changes nothing.
     *
     * Rounds of parallel categories that the plan puts side by side share one list of games and count as one round
     * here: the games of all of them one after another with the break between games, and one break between rounds
     * before what comes after them. It stays like that when a category gets ahead of another one while they're played,
     * so that the time of the whole event doesn't change with what has been finished.
     *
     * Only the games that exist count: an open group adds its time once it has its games. Games that are cancelled or
     * not played because of a withdrawal take no time, and a round in which none is left needs no break.
     *
     * @param int $perGame       minutes one game takes
     * @param int $betweenGames  minutes of break between two games of a round
     * @param int $betweenRounds minutes of break between two rounds
     *
     * @return int in minutes
     *
     * @throws InvalidPlanException if minutes are negative or more than a tournament can have
     */
    public function totalMinutes(int $perGame, int $betweenGames = 0, int $betweenRounds = 0) : int {
        return new Schedule($this->state)->totalMinutes($perGame, $betweenGames, $betweenRounds);
    }

    /**
     * When every game is played, in minutes from the start, one game after another with the breaks of totalMinutes()
     * between them; and for every entrant when they first play, how long they wait and when they're done. It ends when
     * totalMinutes() says.
     *
     * It's the plan from the start, not a forecast: games with a result are in it at their place in the order. Games
     * that take no time are left out: cancelled ones, and those a withdrawal decided, left unplayed or deleted. Games
     * with open spots have their time, but only entrants who are known are listed, for the games that name them: those
     * who move on later also play later. The games of an open group aren't known before its round starts, so they're
     * not in it yet.
     *
     * The break between rounds comes before the first game of each later stage, where rounds played side by side are
     * one stage. With parallel categories, a game of an earlier stage that's played after that has only the break
     * between games.
     *
     * @return Timeline<TEntrant>
     *
     * @throws InvalidPlanException if minutes are negative or more than a tournament can have
     */
    public function timeline(int $perGame, int $betweenGames = 0, int $betweenRounds = 0) : Timeline {
        return new Schedule($this->state)->timeline($perGame, $betweenGames, $betweenRounds);
    }
}
