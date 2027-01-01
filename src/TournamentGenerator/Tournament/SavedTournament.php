<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\IdentifiedEntrant;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Result;
use TournamentGenerator\Rule;
use TournamentGenerator\Rules;
use TournamentGenerator\SavedState;

/**
 * The saved state of a tournament: what it looks like and what makes it damaged.
 *
 * @internal
 */
final readonly class SavedTournament
{
    /** The version of the saved state; Version1 converts the one before */
    private const int VERSION = 2;

    /**
     * @return array<string,mixed> see Tournament::toState()
     */
    public static function write(State $state) : array {
        $games = $results = $finished = [];
        foreach ($state->games as $game) {
            $games[] = $game->toState();
            if (isset($state->results[$game->id])) {
                $results[] = [
                    ...$state->results[$game->id]->toState($game),
                    ...(isset($state->absent[$game->id]) ? ['absentSeats' => $state->absent[$game->id]] : []),
                ];
            }
        }
        foreach ($state->finished as $round => $done) {
            $finished[] = $done->toState($state->plan, $round);
        }
        $gameNumbers = [];
        foreach ($state->gameNumbers as $group => $last) {
            $gameNumbers[] = [
                'group' => $state->removedGroups[$group] ?? $state->plan->groups[$group]->id,
                'last'  => $last,
                ...(isset($state->taken[$group]) ? ['skippedNumbers' => $state->taken[$group]] : []),
                // The plan doesn't have it anymore
                ...(isset($state->removedGroups[$group]) ? ['groupRemoved' => true] : []),
            ];
        }

        return new Rules()->plain([
            'version' => self::VERSION,
            'seed'    => $state->seed,
            ...$state->plan->toState(),
            'games'          => $games,
            'gameNumbers'    => $gameNumbers,
            'results'        => $results,
            'changes'        => array_map(static fn (Entry $change) : array => $change->toState(), $state->changes),
            'finishedRounds' => $finished,
        ]);
    }

    /**
     * See Tournament::fromState().
     *
     * @param array<class-string<Rule>> $rules
     * @param array<Entrant>            $entrants
     */
    public static function read(mixed $data, array $rules, array $entrants) : State {
        if (!is_array($data)) {
            throw new InvalidStateException(
                sprintf(
                    'A saved state is an array, as json_decode() gives it with associative: true, not %s.',
                    get_debug_type($data),
                )
            );
        }
        $objects = [];
        foreach ($entrants as $entrant) {
            $id = $entrant->id();
            if (isset($objects[$id])) {
                throw new InvalidStateException(
                    sprintf('Two of the passed entrants have the id %s.', Id::shown($id))
                );
            }
            $objects[$id] = $entrant;
        }

        $paths = [];
        if (1 === ($data['version'] ?? null)) {
            [$data, $paths] = Version1::toVersion2($data);
        }
        $saved = new SavedState($data, new Rules($rules));
        self::refuseOtherVersions($saved);
        $saved->only(
            'version',
            'seed',
            'gameOrder',
            'rankingRules',
            ...($saved->has('categories') ? ['parallelCategories', 'categories'] : ['rounds']),
            ...['games',
                'gameNumbers',
                'results',
                'changes',
                'finishedRounds'],
        );
        $seed = $saved->int('seed');
        $plan = Plan::fromState($saved, $objects);
        // Late entrants, withdrawals, replacements and what a changed plan names change who has which spot, which
        // everything else is checked against
        [$plan, $lineupChanges, $gone] = SavedChanges::lineups($saved, $plan, $objects);
        if ([] !== $objects) {
            $substitutes = $gone;
            foreach ($lineupChanges as $change) {
                if ($change instanceof ReplacementEntry) {
                    $substitutes[] = $change->by;
                }
            }
            self::refuseMissing($plan, $objects, $substitutes);
        }

        $finished = $entries = [];
        foreach ($saved->maps('finishedRounds') as $entry) {
            $round = self::finishedRound($entry, $plan, $finished);
            $finished[$round] = Finishing::fromState($entry, $plan, $round, $finished, $lineupChanges);
            $entries[$round] = $entry;
        }
        $lineups = new Lineups($plan, $finished, $lineupChanges);
        SavedChanges::checkDepartures($saved, $plan, $lineups, $lineupChanges, $finished);

        $games = self::games($saved, $plan, $lineups, $finished, SavedChanges::decidingGames($saved));
        $removed = self::removedGames($entries, $finished, $games);
        [$results, $absent] = self::results($saved, $plan, $lineups, $games, $finished);
        [$changes, $games] = SavedChanges::read($saved, $paths, $plan, $lineups, $finished, $games, $removed, $results, $lineupChanges);
        // Only now the games say whether they were added, which the numbers depend on
        [$gameNumbers, $taken, $removedGroups] = self::gameNumbers(
            $saved,
            $plan,
            [...array_values($games), ...array_values($removed)],
            $finished,
        );
        self::refuseWrongRecords($saved, $entries, $finished, $plan, $games, $removed, $gameNumbers, $changes);
        $state = new State(
            $plan,
            $seed,
            array_values($games),
            $results,
            $finished,
            $changes,
            $gameNumbers,
            $taken,
            $absent,
            $removedGroups,
        );
        self::refuseOpenInFinished($saved, $state);

        return $state;
    }

    /**
     * @param array<int,SavedState> $entries  by the index of each finished round
     * @param array<int,Finishing>  $finished
     * @param array<Game>           $games    the saved ones, by id
     *
     * @return array<Game> the deciding games that finishing a round removed, by id
     */
    private static function removedGames(array $entries, array $finished, array $games) : array {
        $removed = [];
        foreach ($finished as $round => $done) {
            foreach ($done->removed as $n => [$game]) {
                if (isset($games[$game->id]) || isset($removed[$game->id])) {
                    throw $entries[$round]->invalid(
                        sprintf('the state already has a game %s.', Id::shown($game->id)),
                        "removedDecidingGames.{$n}.id",
                    );
                }
                $removed[$game->id] = $game;
            }
        }

        return $removed;
    }

    /**
     * What finished rounds and moves by hand remember has to fit the games.
     *
     * @param array<int,SavedState> $entries     by the index of each finished round
     * @param array<int,Finishing>  $finished
     * @param array<Game>           $games       by id, with what the changes say about them
     * @param array<Game>           $removed     by id
     * @param array<int>            $gameNumbers
     * @param list<Entry>           $changes
     */
    private static function refuseWrongRecords(
        SavedState $saved,
        array $entries,
        array $finished,
        Plan $plan,
        array $games,
        array $removed,
        array $gameNumbers,
        array $changes,
    ) : void {
        // A game that's remembered can have been one added by hand that was removed since
        $wasThere = static function (string $id) use ($games, $removed, $gameNumbers) : bool {
            if (isset($games[$id]) || isset($removed[$id])) {
                return true;
            }
            $dash = (int) strrpos($id, '-');
            $group = substr($id, 0, $dash);
            $number = substr($id, $dash + 1);

            // The plan can have lost the group since, its number is kept then
            return isset($gameNumbers[$group])
                && $number === (string) (int) $number
                && (int) $number > 0
                && (int) $number <= $gameNumbers[$group];
        };
        foreach ($changes as $place => $change) {
            $named = match (true) {
                $change instanceof MovedGameEntry => null === $change->before ? [] : ['beforeGame' => $change->before],
                $change instanceof ReplacementEntry  => array_combine(
                    array_map(static fn (int $i) : string => "keptGames.{$i}", array_keys($change->kept)),
                    $change->kept,
                ),
                default => [],
            };
            foreach ($named as $key => $id) {
                if ($wasThere($id)) {
                    continue;
                }
                // The games of an open group can be gone after a round was reopened
                $group = substr($id, 0, (int) strrpos($id, '-'));
                if (!isset($plan->groups[$group]) || !$plan->progressions->isOpen($group)) {
                    throw $saved->invalid(
                        sprintf('the state has no game %s.', Id::shown($id)),
                        "changes.{$place}.{$key}",
                    );
                }
            }
        }
        foreach ($finished as $round => $done) {
            foreach ($done->cancelled as $i => $id) {
                $game = $games[$id] ?? null;
                if (
                    null === $game
                    || null === $game->cancelReason
                    || $plan->roundOf($game->group) !== $round
                    || array_search($id, $done->cancelled, true) !== $i
                ) {
                    throw $entries[$round]->invalid(
                        sprintf(
                            '%s has to be a different cancelled game of %s.',
                            Id::shown($id),
                            $plan->roundName($round),
                        ),
                        "stoppedGames.{$i}",
                    );
                }
            }
            foreach ($done->removed as $n => [, $after]) {
                if (null !== $after && !$wasThere($after)) {
                    throw $entries[$round]->invalid(
                        sprintf('the state has no game %s.', Id::shown($after)),
                        "removedDecidingGames.{$n}.afterGame",
                    );
                }
            }
            foreach ($done->order ?? [] as $i => $id) {
                if (!$wasThere($id)) {
                    throw $entries[$round]->invalid(
                        sprintf('the state has no game %s.', Id::shown($id)),
                        "previousOrder.{$i}",
                    );
                }
            }
        }
    }

    private static function refuseOtherVersions(SavedState $state) : void {
        $version = $state->value('version');
        if (self::VERSION === $version) {
            return;
        }

        throw $state->invalid(
            is_int($version) && $version > self::VERSION
                ? sprintf(
                    'the state has version %d, which is newer than this library knows: it reads versions up to %d. '
                    . 'Update the library to load it.',
                    $version,
                    self::VERSION,
                )
                : sprintf(
                    'the state has version %s, but this library only reads versions 1 to %d.',
                    is_scalar($version) ? var_export($version, true) : get_debug_type($version),
                    self::VERSION,
                ),
            'version',
        );
    }

    /**
     * Objects are passed for every entrant or for none: otherwise a deleted or renumbered one would only show up much
     * later, as an object of the wrong class.
     *
     * @param array<Entrant>   $objects     the passed ones, by id
     * @param list<int|string> $substitutes the ids of those who came in for others
     */
    private static function refuseMissing(Plan $plan, array $objects, array $substitutes) : void {
        $missing = [];
        foreach ($plan->groups as $group) {
            $late = array_map(static fn (IdentifiedEntrant $entrant) : int|string => $entrant->id(), $plan->lateEntrants($group->id));
            foreach ([...$group->entries, ...$late] as $id) {
                if (!$id instanceof ProgressionRule && !isset($objects[$id])) {
                    // The keys would turn the text "22" into a number
                    $missing[$id] = $id;
                }
            }
        }
        foreach ($substitutes as $id) {
            if (!isset($objects[$id])) {
                $missing[$id] = $id;
            }
        }
        if ([] !== $missing) {
            throw new InvalidStateException(
                sprintf(
                    'The passed entrants miss these ids of the state: %s. Pass an object for every entrant of the '
                    . 'state, or none at all.',
                    Id::listed($missing, ', '),
                ),
                array_values($missing),
            );
        }
    }

    /**
     * The round that the next saved one of the finished rounds belongs to.
     *
     * @param array<int,Finishing> $finished those before it
     */
    private static function finishedRound(SavedState $state, Plan $plan, array $finished) : int {
        if ([] === $plan->categories) {
            return count($finished) < count($plan->rounds)
                ? count($finished)
                : throw $state->invalid(sprintf('the plan has only %d rounds.', count($finished)));
        }
        $id = $state->id('category');
        $category = array_find($plan->categories, static fn (Category $category) : bool => $category->id === $id)
            ?? throw $state->invalid(sprintf('the plan has no category %s.', Id::shown($id)), 'category');
        $rounds = $plan->roundsOf($category);
        $round = array_find($rounds, static fn (int $round) : bool => !isset($finished[$round]))
            ?? throw $state->invalid(
                sprintf('category %s has only %d rounds.', Id::shown($id), count($rounds)),
                'category',
            );
        if (!$plan->hasStarted($round, $finished)) {
            throw $state->invalid(
                sprintf(
                    "%s can't be finished before %s.",
                    $plan->roundName($round),
                    $plan->roundName($plan->blockingRound($round, $finished)),
                ),
                'category',
            );
        }

        return $round;
    }

    /**
     * @param array<int,Finishing> $finished
     * @param array<string,mixed>  $deciding the ids of the deciding games, as keys
     *
     * @return array<Game> by id, in their order
     */
    private static function games(SavedState $saved, Plan $plan, Lineups $lineups, array $finished, array $deciding) : array {
        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $plan, $lineups->byGroup, $finished, $deciding);
            if (isset($games[$game->id])) {
                throw $entry->invalid(sprintf('the state already has a game %s.', Id::shown($game->id)), 'id');
            }
            if ($game->deciding) {
                $entry->startedGroup('group', $plan, $finished);
            }
            $games[$game->id] = $game;
        }

        try {
            Limits::refuseTooMany(array_values($games));
        } catch (InvalidPlanException $e) {
            throw $saved->invalid($e->getMessage(), 'games', $e);
        }

        return $games;
    }

    /**
     * @param list<Game>           $games    the saved ones and those finishing removed
     * @param array<int,Finishing> $finished
     *
     * @return array{array<int>,array<list<int>>,array<int|string>} State::$gameNumbers, State::$taken and
     *                                                              State::$removedGroups
     */
    private static function gameNumbers(SavedState $saved, Plan $plan, array $games, array $finished) : array {
        $highest = $byHand = [];
        foreach ($games as $game) {
            $highest[$game->group] = max($highest[$game->group] ?? 1, $game->number());
            if ($game->deciding || $game->added) {
                $byHand[$game->group] = max($byHand[$game->group] ?? 1, $game->number());
            }
        }
        $numbers = $taken = $removed = [];
        foreach ($saved->maps('gameNumbers') as $entry) {
            $id = $entry->id('group');
            if (isset($numbers[$id])) {
                throw $entry->invalid(
                    sprintf('the state already has a number of group %s.', Id::shown($id)),
                    'group',
                );
            }
            if ($entry->has('groupRemoved')) {
                $entry->only('group', 'last', 'groupRemoved');
                if (!$entry->bool('groupRemoved') || isset($plan->groups[$id])) {
                    throw $entry->invalid(sprintf('the plan has the group %s.', Id::shown($id)), 'groupRemoved');
                }
                if (is_string($id) && 1 !== preg_match('//u', $id)) {
                    throw $entry->invalid('an id has to be valid UTF-8 text.', 'group');
                }
                $last = $entry->int('last');
                if ($last < 1 || $last > Limits::GAME_NUMBER) {
                    throw $entry->invalid(
                        sprintf('the last number of a game is from 1 to %d, not %d.', Limits::GAME_NUMBER, $last),
                        'last',
                    );
                }
                $numbers[$id] = $last;
                $removed[$id] = $id;

                continue;
            }
            $group = $plan->groups[$id] ?? null;
            // Not the text "7" for the group 7, or the id would come back with another type
            if ($group?->id !== $id) {
                throw $entry->invalid(sprintf('the plan has no group %s.', Id::shown($id)), 'group');
            }
            // A group of a round that hasn't started has a number once a round before it was reopened
            $started = $plan->hasStarted($plan->roundOf($id), $finished);
            $skips = $plan->progressions->isOpen($id) && (!$started || $entry->has('skippedNumbers'));
            $entry->only('group', 'last', ...($skips ? ['skippedNumbers'] : []));

            // Games of the pairing of an open group can have larger numbers, as they skip the taken ones
            $least = match (true) {
                $skips => $byHand[$id] ?? 1,
                // Also without a result yet: a later group that was paired again, as late entrants changed its size,
                // keeps the number of the last game that's gone
                default => $highest[$id] ?? 1,
            };
            $last = $entry->int('last');
            if ($last < $least || $last > Limits::GAME_NUMBER) {
                throw $entry->invalid(
                    sprintf(
                        'the last number of a game of group %s is from %d to %d, not %d.',
                        Id::shown($id),
                        $least,
                        Limits::GAME_NUMBER,
                        $last,
                    ),
                    'last',
                );
            }
            $numbers[$id] = $last;
            if ($skips) {
                $taken[$id] = self::taken($entry, $games, $id, $started, $last);
            }
        }

        foreach ($games as $game) {
            if (($game->deciding || $game->added) && !isset($numbers[$game->group])) {
                throw $saved->invalid(
                    sprintf(
                        'game %s is %s, but the number of its group is missing.',
                        Id::shown($game->id),
                        $game->deciding ? 'a deciding one' : 'an added one',
                    ),
                    'gameNumbers',
                );
            }
        }

        return [$numbers, $taken, $removed];
    }

    /**
     * @param list<Game> $games
     *
     * @return list<int> the numbers that no game of the pairing of the open group gets
     */
    private static function taken(SavedState $entry, array $games, int|string $group, bool $started, int $last) : array {
        $taken = $entry->ints('skippedNumbers');
        $previous = 0;
        foreach ($taken as $i => $number) {
            if ($number <= $previous || $number > $last) {
                throw $entry->invalid(
                    sprintf('numbers from 1 to %d, each one larger than the one before.', $last),
                    "skippedNumbers.{$i}",
                );
            }
            $previous = $number;
        }
        // While the group has no games, the last number is one of those that are taken
        if ([] === $taken || (!$started && $previous !== $last)) {
            throw $entry->invalid(sprintf('the numbers have to end with the last one, %d.', $last), 'skippedNumbers');
        }
        foreach ($games as $game) {
            if (!$game->deciding && !$game->added && $game->group === $group && in_array($game->number(), $taken, true)) {
                throw $entry->invalid(sprintf('game %s has one of these numbers.', Id::shown($game->id)), 'skippedNumbers');
            }
        }

        return $taken;
    }

    /**
     * The saved results.
     *
     * @param array<Game>          $games    the saved ones, by id
     * @param array<int,Finishing> $finished
     *
     * @return array{array<string,Result>,array<string,list<int>>} by the id of the game: what was recorded, and the
     *                                                             places of those who didn't play it
     */
    private static function results(SavedState $saved, Plan $plan, Lineups $lineups, array $games, array $finished) : array {
        $results = $absent = [];
        foreach ($saved->maps('results') as $entry) {
            $id = $entry->string('game');
            $game = $games[$id]
                ?? throw $entry->invalid(sprintf('the state has no game %s.', Id::shown($id)), 'game');
            if (isset($results[$id])) {
                throw $entry->invalid(
                    sprintf('the state already has a result of game %s.', Id::shown($id)),
                    'game',
                );
            }
            $round = $plan->roundOf($game->group);
            if (!$plan->hasStarted($round, $finished)) {
                throw $entry->invalid(
                    sprintf("game %s is in %s, which hasn't started.", Id::shown($id), $plan->roundName($round)),
                    'game',
                );
            }
            $seats = self::absent($entry, $plan, $lineups, $game, isset($finished[$round]) ? $round : null);
            if ([] !== $seats) {
                $absent[$id] = $seats;
            }
            $results[$id] = Result::fromState(
                $entry,
                $game,
                $lineups->identified($game, true, $seats),
                $plan->groups[$game->group]->lowestScoreWins,
            );
        }

        return [$results, $absent];
    }

    /**
     * Who didn't play a game with a result: everybody in an empty spot, and those who had withdrawn.
     *
     * @return list<int> their places in the game
     */
    private static function absent(SavedState $entry, Plan $plan, Lineups $lineups, Game $game, ?int $finished) : array {
        $seats = $entry->has('absentSeats') ? $entry->ints('absentSeats') : [];
        $players = $lineups->players($game, true);
        $previous = -1;
        foreach ($seats as $i => $seat) {
            if ($seat <= $previous || $seat >= count($players)) {
                throw $entry->invalid(
                    sprintf('places in game %s, each one after the one before.', Id::shown($game->id)),
                    "absentSeats.{$i}",
                );
            }
            $previous = $seat;
            $id = $players[$seat];
            if (!$id instanceof OpenSpot && null === $lineups->departures->withdrawalOf($id)) {
                throw $entry->invalid(sprintf("the entrant %s hasn't withdrawn.", Id::shown($id)), "absentSeats.{$i}");
            }
        }
        foreach ($players as $seat => $id) {
            if ($id instanceof OpenSpot && !in_array($seat, $seats, true)) {
                throw $entry->invalid(
                    sprintf('nobody can have played from an empty spot of game %s.', Id::shown($game->id)),
                    'absentSeats',
                );
            }
        }
        if ([] !== $seats && count($players) - count($seats) < 2) {
            throw $entry->invalid(
                sprintf('game %s takes two or more to be played.', Id::shown($game->id)),
                'absentSeats',
            );
        }

        return $seats;
    }

    /**
     * Every game of a finished round has a result or didn't need one.
     */
    private static function refuseOpenInFinished(SavedState $saved, State $state) : void {
        foreach ($state->games as $game) {
            $round = $state->plan->roundOf($game->group);
            if (isset($state->finished[$round]) && $state->isOpen($game)) {
                throw $saved->invalid(
                    sprintf('%s is finished, but game %s has no result.', $state->plan->roundName($round), Id::shown($game->id)),
                    'finishedRounds',
                );
            }
        }
    }
}
