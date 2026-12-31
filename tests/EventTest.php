<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Group;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Table;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;

/**
 * A whole event: seven teams play three games each, and the best two meet in a final. The application stores the
 * tournament as JSON after every step and goes on with what it has loaded.
 *
 * @internal
 */
#[CoversNothing]
final class EventTest extends TestCase
{
    /** The scores of the seven teams' games, in the order they're played */
    private const array GROUP_RESULTS = [
        'group-1'  => ['Bears' => 3, 'Otters' => 1],
        'group-2'  => ['Foxes' => 4, 'Lynx' => 0],
        'group-3'  => ['Lions' => 2, 'Hawks' => 1],
        'group-4'  => ['Wolves' => 1, 'Otters' => 0],
        'group-5'  => ['Bears' => 5, 'Lynx' => 2],
        'group-6'  => ['Hawks' => 1, 'Foxes' => 1],
        'group-7'  => ['Lions' => 3, 'Wolves' => 3],
        'group-8'  => ['Otters' => 2, 'Lynx' => 1],
        'group-9'  => ['Bears' => 2, 'Hawks' => 2],
        'group-10' => ['Wolves' => 0, 'Foxes' => 0],
    ];

    public function testAnEventFromTheStartToTheWinnerOfTheFinal() : void {
        $teams = [];
        foreach (['Lions', 'Bears', 'Wolves', 'Hawks', 'Foxes', 'Otters', 'Lynx'] as $i => $name) {
            $teams[$name] = new Team($i + 1, $name);
        }
        $group = new Group('group', array_values($teams), new GamesPerEntrant(3));
        $final = new Group('final', [new Best(2, from: $group)], new RoundRobin());

        $tournament = self::reload(Tournament::start(new Plan(new Round($group), new Round($final)), seed: 2027), $teams);

        // Seven times three is odd, so one team plays only two games
        self::assertSame([$teams['Lions']], $tournament->playingFewer('group'));
        self::assertCount(10, $tournament->games('group'));

        foreach (self::GROUP_RESULTS as $id => $scores) {
            $tournament = self::play($tournament, $teams, $id, $scores);
        }

        // Teams have played different numbers of games, so points and score count per game:
        // the Lions with 4 points from 2 games are above the Foxes with 5 from 3.
        // Foxes and Wolves have the same points, the score decides.
        $groupTable = [
            // team, rank, games, wins, draws, losses, points, score
            ['Bears', 1, 3, 2, 1, 0, 7, 10],
            ['Lions', 2, 2, 1, 1, 0, 4, 5],
            ['Foxes', 3, 3, 1, 2, 0, 5, 5],
            ['Wolves', 4, 3, 1, 2, 0, 5, 4],
            ['Otters', 5, 3, 1, 0, 2, 3, 3],
            ['Hawks', 6, 3, 0, 2, 1, 2, 4],
            ['Lynx', 7, 3, 0, 0, 3, 0, 3],
        ];
        self::assertSame($groupTable, self::rows($tournament->table('group')));

        $tournament = self::reload($tournament->finishRound(), $teams);
        self::assertSame($groupTable, self::rows($tournament->table('group')));

        $tournament = self::play($tournament, $teams, 'final-1', ['Bears' => 2, 'Lions' => 4]);
        $tournament = self::reload($tournament->finishRound(), $teams);

        self::assertTrue($tournament->isOver());
        self::assertSame([], $tournament->openGames());
        self::assertSame(
            [
                ['Lions', 1, 1, 1, 0, 0, 3, 4],
                ['Bears', 2, 1, 0, 0, 1, 0, 2],
            ],
            self::rows($tournament->table('final')),
        );
        self::assertSame($teams['Lions'], $tournament->table('final')->rows[0]->entrant);

        // The final ranking of the event: the finalists got further, then the rest as in their group
        self::assertSame(
            [
                ['Lions', 1, 3, 2, 1, 0, 7, 9],
                ['Bears', 2, 4, 2, 1, 1, 7, 12],
                ['Foxes', 3, 3, 1, 2, 0, 5, 5],
                ['Wolves', 4, 3, 1, 2, 0, 5, 4],
                ['Otters', 5, 3, 1, 0, 2, 3, 3],
                ['Hawks', 6, 3, 0, 2, 1, 2, 4],
                ['Lynx', 7, 3, 0, 0, 3, 0, 3],
            ],
            self::rows($tournament->tableOver()),
        );
    }

    /**
     * Records the result of the next game, which has to be the expected one.
     *
     * @param array<string,Team> $teams  by name
     * @param array<string,int>  $scores by the names of the teams of the game
     */
    private static function play(Tournament $tournament, array $teams, string $id, array $scores) : Tournament {
        $game = $tournament->playableGames()[0];
        self::assertSame($id, $game->id);
        self::assertSame(
            array_map(static fn (string $name) : Team => $teams[$name], array_keys($scores)),
            $game->entrants,
        );

        $results = [];
        foreach ($scores as $name => $score) {
            $results[] = new SingleResult($teams[$name], score: $score);
        }

        return self::reload($tournament->record($game, new Result(...$results)), $teams);
    }

    /**
     * The tournament as the application gets it back from its storage.
     *
     * @param array<string,Team> $teams
     */
    private static function reload(Tournament $tournament, array $teams) : Tournament {
        $state = $tournament->toState();
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $stored = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        $loaded = Tournament::fromState($stored, entrants: $teams);
        self::assertSame($state, $loaded->toState());

        return $loaded;
    }

    /**
     * @return list<array{string,int,int,int,int,int,int,int}>
     */
    private static function rows(Table $table) : array {
        return array_map(
            static function (TableRow $row) : array {
                self::assertInstanceOf(Team::class, $row->entrant);

                return [
                    $row->entrant->name,
                    $row->rank,
                    $row->games,
                    $row->wins,
                    $row->draws,
                    $row->losses,
                    $row->points,
                    $row->score,
                ];
            },
            $table->rows,
        );
    }
}
