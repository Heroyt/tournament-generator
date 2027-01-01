<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use function PHPStan\Testing\assertType;

use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\AddedGame;
use TournamentGenerator\CancelledGame;
use TournamentGenerator\Change;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\MovedGame;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;
use TournamentGenerator\WithdrawnEntrant;

/**
 * What PHPStan knows about the entrants of a tournament. Nothing runs this file, "composer phpstan" checks it.
 *
 * The methods from openGamesScreen() on are a screen of an application for the day of the event, as it would write them:
 * the tournament is loaded from its state at every request, and everything done to it has to keep its type.
 *
 * @phpstan-import-type AnyChange from Change
 */
final class EntrantTypes
{
    /**
     * @param list<Team> $teams
     */
    public static function anOwnClass(array $teams, Result $result) : void {
        $group = new Group('A', $teams, new RoundRobin());
        $tournament = Tournament::start(new Plan(new Round($group)));
        assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $tournament);
        assertType('list<TournamentGenerator\Tests\Team>', $tournament->playingFewer($group));

        $tournament = $tournament->record('A-1', $result)->removeResult('A-1');
        $tournament = $tournament->orderByHand($group, $teams, 'drawn')->addDecidingGame($group, $teams);
        $tournament = $tournament->removeDecidingGame('A-4')->finishRound();
        assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $tournament);
    }

    public static function plainIds() : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', ['ann', 'bob'], new RoundRobin()))));
        assertType('TournamentGenerator\Tournament<TournamentGenerator\SimpleEntrant>', $tournament);
        assertType('TournamentGenerator\SimpleEntrant', $tournament->table('A')->rows[0]->entrant);

        $numbered = Tournament::start(new Plan(new Round(new Group('A', range(1, 7), new RoundRobin()))));
        assertType('TournamentGenerator\Tournament<TournamentGenerator\SimpleEntrant>', $numbered);
    }

    /**
     * @param list<list<Team>> $pools
     */
    public static function aFinalFedByRules(array $pools) : void {
        $groups = [];
        foreach ($pools as $number => $teams) {
            $groups[] = new Group($number, $teams, new RoundRobin());
        }
        $final = new Group('final', [new Best(1, from: $groups[0])], new RoundRobin());
        $plan = new Plan(new Round(...$groups), new Round($final));
        assertType('TournamentGenerator\Plan<TournamentGenerator\Tests\Team>', $plan);
        assertType(
            'TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>',
            Tournament::start($plan->withRankingRules(new TotalPoints())),
        );
    }

    /**
     * Nothing is claimed that the plan doesn't say: a plan without a type can hold objects of any class.
     */
    public static function aPlanWithoutAType(Plan $plan) : void {
        assertType('TournamentGenerator\Tournament<TournamentGenerator\Entrant>', Tournament::start($plan));
    }

    /**
     * @param list<Team> $teams
     */
    public static function afterLoading(string $json, array $teams) : void {
        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        assertType(
            'TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>',
            Tournament::fromState($state, entrants: $teams),
        );
        assertType('TournamentGenerator\Tournament<TournamentGenerator\SimpleEntrant>', Tournament::fromState($state));
    }

    /**
     * @param list<Team> $teams
     */
    public static function tables(array $teams) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        assertType('list<TournamentGenerator\TableRow<TournamentGenerator\Tests\Team>>', $tournament->table('A')->rows);
        assertType('list<TournamentGenerator\TableRow<TournamentGenerator\Tests\Team>>', $tournament->tableOver()->rows);
        assertType('list<list<TournamentGenerator\Tests\Team>>', $tournament->table('A')->ties());
    }

    /**
     * A late entrant keeps the type if it's one of the application's objects, an id comes back as a SimpleEntrant.
     *
     * @param list<Team> $teams
     */
    public static function lateEntrants(array $teams, Team $late) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $tournament->addLateEntrant('A', $late));
        assertType(
            'TournamentGenerator\Tournament<TournamentGenerator\SimpleEntrant|TournamentGenerator\Tests\Team>',
            $tournament->addLateEntrant('A', 'late'),
        );
        assertType('list<TournamentGenerator\Tests\Team>', $tournament->playingMore('A'));
        assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $tournament->removeLateEntrant('A', $late));
    }

    /**
     * A changed plan keeps the type of the tournament's entrants, new ones of another class are added to it.
     *
     * @param list<Team> $teams
     */
    public static function changedPlan(array $teams, Team $newcomer) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        $changed = $tournament->changePlan($tournament->plan->withGroup(new Group('A', [...$teams, $newcomer], new RoundRobin())));

        assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $changed);
        assertType(
            'TournamentGenerator\Tournament<TournamentGenerator\SimpleEntrant|TournamentGenerator\Tests\Team>',
            $tournament->changePlan($tournament->plan->withGroup(new Group('A', ['x', 'y'], new RoundRobin()))),
        );
        assertType('TournamentGenerator\Plan<TournamentGenerator\Tests\Team>', $changed->plan);
    }

    /**
     * Only the games that may be in a later round can have open spots.
     *
     * @param list<Team> $teams
     */
    public static function games(array $teams) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        $known = 'list<TournamentGenerator\Game<TournamentGenerator\Tests\Team>>';
        assertType($known, $tournament->playableGames());
        assertType($known, $tournament->playedGames());
        assertType($known, $tournament->decidingGamesNotCounting());

        $open = 'list<TournamentGenerator\Game<TournamentGenerator\OpenSpot|TournamentGenerator\Tests\Team>>';
        assertType($open, $tournament->games());
        assertType($open, $tournament->openGames());

        foreach ($tournament->games() as $game) {
            if ($game->allEntrantsKnown()) {
                assertType('list<TournamentGenerator\Tests\Team>', $game->entrants);
            }
        }
        foreach ($tournament->playableGames() as $game) {
            [$home, $away] = $game->entrants;
            $tournament = $tournament->record($game, new Result(new SingleResult($home), new SingleResult($away)));
            assertType('TournamentGenerator\Tests\Team', $home);
        }

        try {
            assertType('TournamentGenerator\Tournament<TournamentGenerator\Tests\Team>', $tournament->finishRound());
        } catch (CannotFinishRoundException $e) {
            assertType('list<TournamentGenerator\Game<TournamentGenerator\Entrant>>', $e->openGames);
        }
    }

    /**
     * What's read back keeps the type, and instanceof tells the changes apart.
     *
     * @param list<Team> $teams
     */
    public static function readingBack(array $teams) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        assertType('list<TournamentGenerator\OrderByHand<TournamentGenerator\Tests\Team>>', $tournament->ordersByHand());
        assertType('list<TournamentGenerator\Tie<TournamentGenerator\Tests\Team>>', $tournament->tiesDecidedBySeeding());

        foreach ($tournament->changes() as $change) {
            if ($change instanceof WithdrawnEntrant) {
                assertType('TournamentGenerator\Tests\Team', $change->entrant);
            }
            if ($change instanceof PointsAdjustment) {
                assertType('TournamentGenerator\Tests\Team', $change->entrant);
            }
        }
        foreach ($tournament->finishedRounds() as $round) {
            foreach ($round->spots as $spot) {
                assertType('TournamentGenerator\Tests\Team|null', $spot->entrant);
            }
        }
    }

    /**
     * The games of a timeline can have open spots, the entrants it says something about are known.
     *
     * @param list<Team> $teams
     */
    public static function timelines(array $teams) : void {
        $tournament = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))));
        $timeline = $tournament->timeline(perGame: 10);
        assertType('TournamentGenerator\Timeline<TournamentGenerator\Tests\Team>', $timeline);
        assertType('TournamentGenerator\TimelineEntrant<TournamentGenerator\Tests\Team>|null', $timeline->entrant($teams[0]));
        foreach ($timeline->entrants as $one) {
            assertType('TournamentGenerator\Tests\Team', $one->entrant);
        }
        foreach ($timeline->games as $timed) {
            assertType('TournamentGenerator\Game<TournamentGenerator\OpenSpot|TournamentGenerator\Tests\Team>', $timed->game);
        }
    }

    /**
     * @param array<int,Team> $teams
     *
     * @return Tournament<Team>
     */
    public static function loadScreen(string $json, array $teams) : Tournament {
        return Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR), entrants: $teams);
    }

    /**
     * @param Tournament<Team> $tournament
     *
     * @return list<string>
     */
    public static function openGamesScreen(Tournament $tournament) : array {
        $lines = [];
        foreach ($tournament->openGames() as $game) {
            $names = array_map(
                static fn (Team|OpenSpot $one) : string => $one instanceof Team ? $one->name : ($one->rank ?? '?') . '. of '
                    . implode('/', array_map(static fn (Group $group) : string => (string) $group->id, $one->from)),
                $game->entrants,
            );
            $lines[] = $game->id . ': ' . implode(' - ', $names);
        }
        $one = $tournament->game('A-1');
        assertType('TournamentGenerator\Game<TournamentGenerator\OpenSpot|TournamentGenerator\Tests\Team>', $one);

        return $lines;
    }

    /**
     * A late entrant and a withdrawal.
     *
     * @param Tournament<Team> $tournament
     *
     * @return Tournament<Team>
     */
    public static function lineupScreen(Tournament $tournament, Team $late, int $goes, Withdrawal $how) : Tournament {
        return $tournament->addLateEntrant('A', $late)->withdraw($goes, $how);
    }

    /**
     * The first request of a correction: what it would do, on one page.
     *
     * @param Tournament<Team> $tournament
     *
     * @return array{string,list<string>,bool}
     */
    public static function previewScreen(Tournament $tournament, string $game, Result $result) : array {
        $correction = $tournament->correction($game, $result);
        $lines = [];
        if (null !== $correction->tie) {
            assertType('list<TournamentGenerator\Tests\Team>', $correction->tie->entrants);
            $lines[] = 'tie: ' . implode(', ', array_map(static fn (Team $team) : string => $team->name, $correction->tie->entrants));
        }
        foreach ($correction->spotChanges as $spot) {
            $lines[] = ($spot->in->name ?? 'nobody') . ' instead of ' . ($spot->out->name ?? 'nobody') . " in {$spot->group}";
        }
        foreach ($correction->lateEntrants as $late) {
            $lines[] = 'loses ' . $late->entrant->name;
        }
        foreach ($correction->orders as $order) {
            $lines[] = implode(', ', array_map(static fn (Team $team) : string => $team->name, $order->entrants));
        }
        foreach ($correction->adjustments as $adjustment) {
            $lines[] = $adjustment->entrant->name;
        }
        foreach ([...$correction->lostResults, ...$correction->cancelledGames, ...$correction->decidingGames, ...$correction->addedGames] as $lost) {
            $lines[] = 'loses game ' . $lost->id . ' of ' . implode(', ', array_map(static fn (Team $team) : string => $team->name, $lost->entrants));
        }
        foreach ($correction->unfinishedRounds as $round) {
            foreach ($round->groups as $group) {
                assertType('list<TournamentGenerator\Progression\ProgressionRule|TournamentGenerator\Tests\Team>', $group->entrants);
            }
        }

        return [$correction->fingerprint(), $lines, $correction->needsChoice()];
    }

    /**
     * The second request, after the click.
     *
     * @param Tournament<Team> $tournament
     *
     * @return null|Tournament<Team> null if the tournament has changed since the preview
     */
    public static function applyScreen(Tournament $tournament, string $fingerprint, string $game, Result $result, ?LaterRounds $choice) : ?Tournament {
        $correction = $tournament->correction($game, $result);

        return hash_equals($fingerprint, $correction->fingerprint()) ? $tournament->correct($correction, $choice) : null;
    }

    /**
     * The log of changes, inline and with a method of its own for one line of it.
     *
     * @param Tournament<Team> $tournament
     *
     * @return list<string>
     */
    public static function logScreen(Tournament $tournament) : array {
        $lines = [];
        foreach ($tournament->changes() as $change) {
            $lines[] = match (true) {
                $change instanceof CancelledGame     => "{$change->game->id} cancelled: {$change->game->cancelReason}",
                $change instanceof AddedGame         => "{$change->game->id} added",
                $change instanceof MovedGame         => "{$change->game->id} moved",
                $change instanceof AddedDecidingGame => "{$change->game->id} decides",
                $change instanceof OrderByHand       => 'order ' . implode(', ', array_map(static fn (Team $team) : string => $team->name, $change->entrants)),
                $change instanceof PointsAdjustment  => "{$change->points} for {$change->entrant->name}",
                $change instanceof LateEntrant       => "{$change->entrant->name} late in {$change->group}",
                $change instanceof WithdrawnEntrant  => "{$change->entrant->name} withdrew",
                $change instanceof ReplacedEntrant   => "{$change->by->name} for {$change->entrant->name}",
                $change instanceof CorrectedResult   => "{$change->game->id} corrected",
                $change instanceof PlanChange        => 'plan of ' . implode(', ', $change->changedGroups),
            };
        }

        return [...$lines, ...array_map(self::logLine(...), $tournament->changes())];
    }

    /**
     * @param AnyChange<Team> $change
     */
    public static function logLine(Change $change) : string {
        return match (true) {
            $change instanceof CancelledGame, $change instanceof AddedGame, $change instanceof MovedGame,
            $change instanceof AddedDecidingGame, $change instanceof CorrectedResult => 'game ' . $change->game->id,
            $change instanceof OrderByHand     => 'order ' . implode(', ', array_map(static fn (Team $team) : string => $team->name, $change->entrants)),
            $change instanceof PointsAdjustment, $change instanceof LateEntrant, $change instanceof WithdrawnEntrant => $change->entrant->name,
            $change instanceof ReplacedEntrant => $change->by->name,
            $change instanceof PlanChange      => 'plan',
        };
    }

    /**
     * Every documented way to change the plan of a running tournament keeps the class of the entrants.
     *
     * @param Tournament<Team> $tournament
     *
     * @return list<Tournament<Team>>
     */
    public static function planScreen(Tournament $tournament, Team $newcomer) : array {
        $final = $tournament->plan->group('final');
        assertType('TournamentGenerator\Group<TournamentGenerator\Progression\ProgressionRule|TournamentGenerator\Tests\Team>', $final);
        $a = $tournament->plan->group('A');
        assertType('list<TournamentGenerator\Progression\ProgressionRule|TournamentGenerator\Tests\Team>', $a->entrants);
        $rules = $final->with(entrants: [new Best(2, from: $a)]);
        $consolation = new Group('consolation', [new Rest($a)], new RoundRobin());

        return [
            $tournament->changePlan($tournament->plan->withGroup($final->with(pairing: new RoundRobin(2)))),
            $tournament->changePlan($tournament->plan->withGroup($rules)),
            $tournament->changePlan($tournament->plan->withGroup(new Group('final', [new Best(2, from: $a)], new RoundRobin(2)))),
            $tournament->changePlan($tournament->plan->withGroup(new Group('final', $final->entrants, new RoundRobin(2)))),
            $tournament->changePlan($tournament->plan->withGroup($a->with(entrants: [...$a->entrants, $newcomer]))),
            $tournament->changePlan($tournament->plan->withRounds(...[...$tournament->plan->rounds, new Round($consolation)])),
            $tournament->changePlan($tournament->plan->withRounds($tournament->plan->rounds[0])),
            $tournament->changePlan($tournament->plan->withoutParallelCategories()),
        ];
    }

    /**
     * @param Tournament<Team> $tournament
     *
     * @return Tournament<Team>
     */
    public static function adjustmentScreen(Tournament $tournament, int $team) : Tournament {
        $tournament = $tournament->adjustPoints('A', $team, -1, 'late');
        foreach ($tournament->changes() as $change) {
            if ($change instanceof PointsAdjustment && $change->entrant->id === $team) {
                return $tournament->removeAdjustment($change);
            }
        }

        return $tournament;
    }

    /**
     * @param Tournament<Team> $tournament
     *
     * @return array{null|Tournament<Team>,string}
     */
    public static function finishScreen(Tournament $tournament) : array {
        try {
            return [$tournament->finishRound(), ''];
        } catch (CannotFinishRoundException $e) {
            $tied = null === $e->tie ? [] : $e->tie->entrants;

            return [null, implode(' = ', array_map(static fn (Entrant $one) : string => $one instanceof Team ? $one->name : '?', $tied))];
        }
    }
}
