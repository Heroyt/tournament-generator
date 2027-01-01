<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\FinishedRound;
use TournamentGenerator\Game;
use TournamentGenerator\Id;
use TournamentGenerator\Limits;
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
                $results[] = $state->results[$game->id]->toState($game);
            }
        }
        foreach ($state->finished as $round => $done) {
            $finished[] = $done->toState($state->plan, $round);
        }
        $gameNumbers = [];
        foreach ($state->gameNumbers as $group => $last) {
            $gameNumbers[] = ['group' => $state->plan->groups[$group]->id, 'last' => $last];
        }

        return new Rules()->plain([
            'version' => self::VERSION,
            'seed'    => $state->seed,
            ...$state->plan->toState(),
            'games'          => $games,
            'gameNumbers'    => $gameNumbers,
            'results'        => $results,
            'changes'        => array_map(static fn (Change $change) : array => $change->toState(), $state->changes),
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
        if ([] !== $objects) {
            self::refuseMissing($plan, $objects);
        }

        $finished = [];
        foreach ($saved->maps('finishedRounds') as $entry) {
            $round = self::finishedRound($entry, $plan, $finished);
            $finished[$round] = FinishedRound::fromState($entry, $plan, $round, $finished);
        }
        $lineups = new Lineups($plan, $plan->progressions->lineups($finished));

        $games = self::games($saved, $plan, $lineups, $finished);
        $gameNumbers = self::gameNumbers($saved, $plan, $games, $finished);
        $results = self::results($saved, $plan, $lineups, $games, $finished);
        [$changes, $games] = SavedChanges::read($saved, $paths, $plan, $lineups->byGroup, $finished, $games, $results);
        self::refuseOpenInFinished($saved, $plan, $games, $results, $finished);

        return new State($plan, $seed, $lineups, array_values($games), $results, $finished, $changes, $gameNumbers);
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
     * @param array<Entrant> $objects the passed ones, by id
     */
    private static function refuseMissing(Plan $plan, array $objects) : void {
        $missing = [];
        foreach ($plan->groups as $group) {
            foreach ($group->entries as $id) {
                if (!$id instanceof ProgressionRule && !isset($objects[$id])) {
                    // The keys would turn the text "22" into a number
                    $missing[$id] = $id;
                }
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
     * @param array<int,FinishedRound> $finished those before it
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
     * @param array<int,FinishedRound> $finished
     *
     * @return array<Game> by id, in their order
     */
    private static function games(SavedState $saved, Plan $plan, Lineups $lineups, array $finished) : array {
        $games = [];
        foreach ($saved->maps('games') as $entry) {
            $game = Game::fromState($entry, $plan, $lineups->byGroup, $finished);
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
     * @param array<Game>              $games    the saved ones, by id
     * @param array<int,FinishedRound> $finished
     *
     * @return array<int> the highest number a game ever had, by the id of the group
     */
    private static function gameNumbers(SavedState $saved, Plan $plan, array $games, array $finished) : array {
        $highest = [];
        foreach ($games as $game) {
            $highest[$game->group] = max($highest[$game->group] ?? 1, $game->number());
        }
        $numbers = [];
        foreach ($saved->maps('gameNumbers') as $entry) {
            $entry->only('group', 'last');
            $group = $entry->startedGroup('group', $plan, $finished);
            if (isset($numbers[$group->id])) {
                throw $entry->invalid(
                    sprintf('the state already has a number of group %s.', Id::shown($group->id)),
                    'group',
                );
            }
            $least = $highest[$group->id] ?? 1;
            $last = $entry->int('last');
            if ($last < $least || $last > Limits::GAME_NUMBER) {
                throw $entry->invalid(
                    sprintf(
                        'the last number of a game of group %s is from %d to %d, not %d.',
                        Id::shown($group->id),
                        $least,
                        Limits::GAME_NUMBER,
                        $last,
                    ),
                    'last',
                );
            }
            $numbers[$group->id] = $last;
        }

        foreach ($games as $game) {
            if ($game->deciding && !isset($numbers[$game->group])) {
                throw $saved->invalid(
                    sprintf('game %s is a deciding one, but the number of its group is missing.', Id::shown($game->id)),
                    'gameNumbers',
                );
            }
        }

        return $numbers;
    }

    /**
     * The saved results.
     *
     * @param array<Game>              $games    the saved ones, by id
     * @param array<int,FinishedRound> $finished
     *
     * @return array<string,Result> by the id of the game
     */
    private static function results(SavedState $saved, Plan $plan, Lineups $lineups, array $games, array $finished) : array {
        $results = [];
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
            $results[$id] = Result::fromState(
                $entry,
                $game,
                $lineups->identified($game),
                $plan->groups[$game->group]->lowestScoreWins,
            );
        }

        return $results;
    }

    /**
     * Every game of a finished round has a result or is cancelled.
     *
     * @param array<Game>              $games    by id, with what the changes say about them
     * @param array<string,Result>     $results  by the id of the game
     * @param array<int,FinishedRound> $finished
     */
    private static function refuseOpenInFinished(
        SavedState $saved,
        Plan $plan,
        array $games,
        array $results,
        array $finished,
    ) : void {
        foreach ($games as $game) {
            $round = $plan->roundOf($game->group);
            if (isset($finished[$round]) && null === $game->cancelReason && !isset($results[$game->id])) {
                throw $saved->invalid(
                    sprintf('%s is finished, but game %s has no result.', $plan->roundName($round), Id::shown($game->id)),
                    'finishedRounds',
                );
            }
        }
    }
}
