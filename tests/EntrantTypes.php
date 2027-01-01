<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use function PHPStan\Testing\assertType;

use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;
use TournamentGenerator\WithdrawnEntrant;

/**
 * What PHPStan knows about the entrants of a tournament. Nothing runs this file, "composer phpstan" checks it.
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
        assertType('list<TournamentGenerator\Change<TournamentGenerator\Tests\Team>>', $tournament->changes());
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
}
