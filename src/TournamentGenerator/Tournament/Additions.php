<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\GameChangeRefusal;
use TournamentGenerator\Exception\InvalidGameChangeException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;

/**
 * Adding games to groups of the current rounds by hand and removing them again.
 *
 * @internal
 */
final readonly class Additions
{
    public function __construct(private State $state) {}

    /**
     * See Tournament::addGame().
     *
     * @param array<Entrant|int|string> $entrants
     */
    public function add(Group|int|string $group, array $entrants) : State {
        $group = $this->state->group($group);
        $this->refuseOtherThanCurrent($group);
        $ids = $this->membersOf($group, $entrants);
        $subject = sprintf('Group %s', Id::shown($group->id));

        $number = $this->state->nextNumber($group);
        if ($number > Limits::GAME_NUMBER) {
            throw new InvalidGameChangeException(
                sprintf('%s: the numbers of its games are used up, %d is the highest one.', $subject, Limits::GAME_NUMBER),
                GameChangeRefusal::TooManyGames,
                group: $group->id,
            );
        }

        $lineup = $this->state->lineups->byGroup[$group->id];
        $spots = array_map(static fn (int|string $id) : int => (int) array_search($id, $lineup, true), $ids);

        try {
            $game = Game::at($this->state->plan, $group, $lineup, "{$group->id}-{$number}", $spots);
        } catch (InvalidPlanException $e) {
            throw new InvalidGameChangeException(
                $e->getMessage() . ' Add a game of fewer entrants instead.',
                GameChangeRefusal::GameSize,
                group: $group->id,
                entrants: $ids,
                previous: $e,
            );
        }
        assert(null !== $game);
        $game = $game->asAdded();

        try {
            $games = new Schedule($this->state)->adding($game);
        } catch (InvalidPlanException $e) {
            throw new InvalidGameChangeException(
                "{$subject}: {$e->getMessage()}",
                GameChangeRefusal::TooManyGames,
                group: $group->id,
                previous: $e,
            );
        }

        $gameNumbers = $this->state->gameNumbers;
        $gameNumbers[$group->id] = $number;

        return $this->state->with(
            games: $games,
            changes: [...$this->state->changes, new AddedGameEntry($game->id)],
            gameNumbers: $gameNumbers,
        );
    }

    /**
     * See Tournament::removeGame().
     */
    public function remove(Game|string $game) : State {
        $game = $this->state->game($game);
        $name = Id::shown($game->id);
        $round = $this->state->plan->roundOf($game->group);
        $refused = static fn (string $message, GameChangeRefusal $why) : InvalidGameChangeException => new InvalidGameChangeException($message, $why, $game);

        if (isset($this->state->finished[$round])) {
            throw $refused(
                sprintf(
                    "Game %s is in %s, which is finished: it can't be removed anymore.",
                    $name,
                    $this->state->plan->roundName($round),
                ),
                GameChangeRefusal::RoundFinished,
            );
        }
        if (!$game->added) {
            throw $refused(
                $game->deciding
                    ? "Game {$name} is a deciding game, removeDecidingGame() removes it."
                    : "Game {$name} wasn't added by hand, only those can be removed. If it won't be played, cancel it "
                    . 'with cancelGame().',
                GameChangeRefusal::NotAdded,
            );
        }
        if (isset($this->state->results[$game->id])) {
            throw $refused(
                "Game {$name} has a result. To remove the game, remove the result with removeResult() first.",
                GameChangeRefusal::HasResult,
            );
        }

        return $this->state->with(
            games: array_values(array_filter($this->state->games, static fn (Game $other) : bool => $other !== $game)),
            changes: $this->state->changesWithout($game),
        );
    }

    private function refuseOtherThanCurrent(Group $group) : void {
        $round = $this->state->plan->roundOf($group->id);
        if (in_array($round, $this->state->current, true)) {
            return;
        }
        $name = Id::shown($group->id);
        if (isset($this->state->finished[$round])) {
            throw new InvalidGameChangeException(
                sprintf(
                    'Group %s is in %s, which is finished: no games can be added to it anymore.',
                    $name,
                    $this->state->plan->roundName($round),
                ),
                GameChangeRefusal::RoundFinished,
                group: $group->id,
            );
        }

        throw new InvalidGameChangeException(
            "Group {$name} is in {$this->state->notStarted($round)}",
            GameChangeRefusal::RoundNotStarted,
            group: $group->id,
        );
    }

    /**
     * @param array<Entrant|int|string> $entrants two or more different ones of the group, whose round is being played
     *
     * @return non-empty-list<int|string> their ids as they were when the tournament started
     */
    private function membersOf(Group $group, array $entrants) : array {
        $known = $this->state->lineups->known($group->id);
        $subject = sprintf('Group %s', Id::shown($group->id));
        $ids = [];
        foreach ($entrants as $entrant) {
            $given = $entrant instanceof Entrant ? $entrant->id() : $entrant;
            // As in the whole library, 7 and "7" are the same id
            $id = array_find($known, static fn (int|string $id) : bool => (string) $id === (string) $given)
                ?? throw $this->foreign($group, $given);
            if ($this->state->lineups->departures->hasLeft($id)) {
                throw new InvalidGameChangeException(
                    sprintf('%s: the entrant %s has left the tournament and gets no games.', $subject, Id::shown($id)),
                    GameChangeRefusal::Withdrawn,
                    group: $group->id,
                    entrants: [$id],
                );
            }
            if (in_array($id, $ids, true)) {
                throw new InvalidGameChangeException(
                    sprintf('%s: the entrant %s is named twice, a game needs different ones.', $subject, Id::shown($id)),
                    GameChangeRefusal::EntrantTwice,
                    group: $group->id,
                    entrants: [$id],
                );
            }
            $ids[] = $id;
        }
        if (count($ids) < 2) {
            throw new InvalidGameChangeException(
                sprintf('%s: a game takes two or more of its entrants, not %d.', $subject, count($ids)),
                GameChangeRefusal::TooFewEntrants,
                group: $group->id,
                entrants: $ids,
            );
        }

        return $ids;
    }

    /**
     * @param int|string $entrant who isn't in the group
     */
    private function foreign(Group $group, int|string $entrant) : InvalidGameChangeException {
        $round = $this->state->plan->roundOf($group->id);
        $other = array_find(
            $this->state->plan->rounds[$round]->groups,
            fn (Group $other) : bool => array_any(
                $this->state->lineups->known($other->id),
                static fn (int|string $id) : bool => (string) $id === (string) $entrant,
            ),
        );

        return new InvalidGameChangeException(
            sprintf(
                'Group %s has no entrant %s%s. A game is between entrants of one group.',
                Id::shown($group->id),
                Id::shown($entrant),
                null === $other ? '' : ', who is in group ' . Id::shown($other->id),
            ),
            GameChangeRefusal::ForeignEntrant,
            group: $group->id,
            entrants: [$entrant],
        );
    }
}
