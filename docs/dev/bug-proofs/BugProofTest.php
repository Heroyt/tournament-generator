<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Constants;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Import\Importer;
use TournamentGenerator\Import\InvalidImportDataException;
use TournamentGenerator\Preset\DoubleElimination;
use TournamentGenerator\Preset\R2G;
use TournamentGenerator\Preset\SingleElimination;
use TournamentGenerator\Round;
use TournamentGenerator\Team;
use TournamentGenerator\TeamFilter;
use TournamentGenerator\Tournament;

/**
 * One test per finding of ../survey-2026-12.md. Each asserts the expected behaviour, so on v0.6.0-alpha each one fails.
 *
 * vendor/bin/phpunit --no-coverage --testdox docs/dev/bug-proofs/BugProofTest.php
 *
 * Group "consumer": reaches the consuming application today.
 * Group "expectation": the documentation is silent or unclear, the test states what a user would expect.
 *
 * @internal
 *
 * @coversNothing
 */
final class BugProofTest extends TestCase
{
    protected function setUp() : void {
        // The library shuffles with the global generator
        mt_srand(1);
    }

    #[TestDox('H1 a corrected result replaces the old one')]
    public function testH1() : void {
        [, $a, $b, $game] = $this->twoTeams();
        $game->setResults([1 => 5, 2 => 3]);
        $game->setResults([1 => 3, 2 => 5]);

        self::assertSame(
            ['A' => [0, 3, 0], 'B' => [3, 5, 1]],
            ['A' => $this->pointsScoreWins($a), 'B' => $this->pointsScoreWins($b)],
            'points, score, wins'
        );
    }

    #[TestDox('H2 teams with ids like "22" can get results')]
    public function testH2() : void {
        $group = new Group('g', 1);
        $game = $group->game([$group->team('A', '22'), $group->team('B', '56')]);

        $game->setResults(['22' => 418, '56' => 465]);

        self::assertTrue($game->isPlayed());
    }

    #[TestDox('H3 a simulated tournament can be played for real')]
    public function testH3() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final, 0, 2);
        $tournament->genGamesSimulate();

        // The team with the lower id wins every game
        $this->play($group->getGames());
        $group->progress();

        self::assertSame(['T1', 'T2'], $this->names($final->getTeams()));
    }

    #[TestDox('H4 double elimination plays the second final when the unbeaten finalist loses')]
    public function testH4() : void {
        $tournament = new DoubleElimination('t');
        $this->addTeams($tournament, 4);
        $tournament->generate();

        $losses = array_fill(1, 4, 0);
        $rounds = $tournament->getRounds();
        foreach ($rounds as $round) {
            // The same steps as Simulator::simulateRoundsReal(), with chosen winners
            foreach ($round->genGames() as $game) {
                $ids = $game->getTeamsIds();
                sort($ids);
                if ($round === end($rounds) && $losses[$ids[0]] < $losses[$ids[1]]) {
                    $ids = array_reverse($ids);
                }
                $game->setResults([$ids[0] => 2, $ids[1] => 1]);
                ++$losses[$ids[1]];
            }
            $round->progress();
        }

        self::assertCount(1, array_filter($losses, static fn (int $count) : bool => $count < 2), 'teams with fewer than two losses');
    }

    #[TestDox('H5a a multi-progression can be exported')]
    public function testH5MultiProgression() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $final->multiProgression([$group], 0, 1);

        self::assertCount(1, (array) $this->export($tournament)['progressions']);
    }

    #[TestDox('H5b tournament iterations survive export and import')]
    public function testH5Iterations() : void {
        [$tournament] = $this->groupWithFinal(4);
        $tournament->setIterationCount(3);

        self::assertSame(3, $this->roundTrip($tournament)->getIterationCount());
    }

    #[TestDox('H5c progression points survive export and import')]
    public function testH5ProgressionPoints() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final, 0, 1)->setPoints(7);

        self::assertSame(7, $this->groupById($this->roundTrip($tournament), 1)->getProgressions()[0]->getPoints());
    }

    #[TestDox('H5d seeds survive export and import')]
    public function testH5Seeds() : void {
        [$tournament, $group] = $this->groupWithFinal(4);
        $group->getTeams()[0]->seed(9);

        self::assertSame(9, max(array_map(static fn (Team $team) : int => $team->getSeed(), $this->roundTrip($tournament)->getTeams())));
    }

    #[TestDox('H5e a filter for one team survives export and import')]
    public function testH5TeamFilter() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final)->addFilter(new TeamFilter('team', '=', $group->getTeams()[0]));

        $filter = $this->groupById($this->roundTrip($tournament), 1)->getProgressions()[0]->getFilters()[0];

        self::assertInstanceOf(Team::class, $filter->getVal());
    }

    #[TestDox('H5f game ids survive export and import')]
    public function testH5GameIds() : void {
        [$tournament, $group] = $this->groupWithFinal(3);
        $group->genGames();
        foreach ([10, 20, 30] as $key => $id) {
            $group->getGames()[$key]->setId($id);
        }

        self::assertSame([10, 20, 30], $this->gameIds($this->roundTrip($tournament)->getGames()));
    }

    #[TestDox('H5g progressed teams survive export and import')]
    public function testH5Progressed() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final, 0, 1);
        $group->genGames();
        $this->play($group->getGames());
        $group->progress();
        self::assertTrue($group->isProgressed($group->getTeams()[0]), 'before the export');

        $imported = $this->groupById($this->roundTrip($tournament), 1);

        self::assertTrue($imported->isProgressed($imported->getTeams()[0]), 'after the import');
    }

    #[TestDox('H5h bonus points for progressing survive export and import')]
    public function testH5BonusPoints() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final, 0, 1);
        $group->genGames();
        $this->play($group->getGames());
        $group->progress();
        $before = $group->getTeams()[0]->getSumPoints();

        self::assertSame($before, $this->groupById($this->roundTrip($tournament), 1)->getTeams()[0]->getSumPoints());
    }

    #[TestDox('H5i a filter whose group is missing is kept or clearly refused')]
    public function testH5FilterGroup() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(4);
        $group->progression($final)->addFilter(new TeamFilter('points', '>', 0, [new Group('elsewhere', 77)]));

        try {
            $imported = $this->roundTrip($tournament);
        } catch (InvalidImportDataException) {
            $this->expectNotToPerformAssertions();

            return;
        }

        self::assertSame([77], $this->groupById($imported, 1)->getProgressions()[0]->getFilters()[0]->getGroups());
    }

    #[TestDox('H6 ordering the games of two groups keeps game ids unique')]
    public function testH6() : void {
        [$tournament, $round] = $this->roundOfGroups(4, 4);
        $round->genGames();
        foreach ($round->getGroups() as $group) {
            $group->orderGames();
        }

        $ids = $this->gameIds($tournament->getGames());

        self::assertSame(count($ids), count(array_unique($ids)), implode(', ', $ids));
    }

    #[TestDox('H7a the import refuses scores in the wrong shape')]
    public function testH7Scores() : void {
        $this->expectException(InvalidImportDataException::class);

        Importer::import([
            'tournament' => ['type' => 'general', 'name' => 't'],
            'rounds'     => [['id' => 1, 'name' => 'r', 'groups' => [1]]],
            'groups'     => [['id' => 1, 'name' => 'g', 'teams' => [1, 2], 'games' => [1]]],
            'teams'      => [['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']],
            'games'      => [['id' => 1, 'teams' => [1, 2], 'scores' => ['1' => 100, '2' => 50]]],
        ]);
    }

    #[TestDox('H7b the import never creates an object of a foreign class')]
    public function testH7Type() : void {
        ForeignClass::$created = false;

        try {
            Importer::import(['tournament' => ['type' => ForeignClass::class, 'name' => 't']]);
        } catch (Throwable) {
            // Refusing is fine, creating the object first isn't
        }

        self::assertFalse(ForeignClass::$created);
    }

    #[TestDox('H8 the first readme example generates games')]
    public function testH8() : void {
        $readme = (string) file_get_contents(dirname(__DIR__, 3) . '/readme.md');
        self::assertSame(1, preg_match('~## Basic Usage\s+```php\s+require \'vendor/autoload\.php\';(.+?)```~s', $readme, $match));

        $tournament = (static function (string $code) : Tournament {
            eval($code);

            // @phpstan-ignore variable.undefined
            return $tournament;
        })($match[1]);

        self::assertNotCount(0, $tournament->getGames());
    }

    #[TestDox('H9 adding a team to its group again keeps its results')]
    #[TestGroup('consumer')]
    public function testH9() : void {
        [$group, $a, $b, $game] = $this->twoTeams();
        $game->setResults([1 => 5, 2 => 3]);

        $group->addTeam($a, $b);

        self::assertSame([3, 5, 1], $this->pointsScoreWins($a), 'points, score, wins');
    }

    #[TestDox('M1 splitTeams() leaves the final empty')]
    #[TestGroup('expectation')]
    public function testM1() : void {
        [$tournament, $group, $final] = $this->groupWithFinal(0);
        $group->progression($final, 0, 2);
        $this->addTeams($tournament, 6);

        $tournament->splitTeams();

        self::assertCount(0, $final->getTeams());
    }

    #[TestDox('M2 nobody reaches the final of a single elimination without a game')]
    #[TestGroup('expectation')]
    public function testM2() : void {
        $tournament = new SingleElimination('t');
        $this->addTeams($tournament, 5);
        $tournament->generate();
        foreach ($tournament->getRounds() as $round) {
            $round->genGames();
            $this->play($round->getGames());
            $round->progress();
        }
        $rounds = $tournament->getRounds();
        $games = array_map(
            static fn (Team $team) : int => array_sum(array_map(count(...), $team->getGames())),
            end($rounds)->getGames()[0]->getTeams()
        );

        self::assertGreaterThan(1, min($games), 'games of each finalist, the final included: ' . implode(', ', $games));
    }

    #[TestDox('M3a the best seed gets the free round')]
    #[TestGroup('expectation')]
    public function testM3SingleElimination() : void {
        $first = $this->seededFirstRound(new SingleElimination('t'), 5);

        self::assertContains(['S1'], $first, (string) json_encode($first));
    }

    #[TestDox('M3b the two best seeds don\'t meet in the first round of a double elimination')]
    #[TestGroup('expectation')]
    public function testM3DoubleElimination() : void {
        $first = $this->seededFirstRound(new DoubleElimination('t'), 5);

        self::assertNotContains(['S1', 'S2'], $first, (string) json_encode($first));
    }

    #[TestDox('M4 progressed teams rank above others, as the comment on progressPoints says')]
    public function testM4() : void {
        [$tournament, $round] = $this->roundOfGroups(2, 2);
        [$first, $second] = $round->getGroups();
        $final = $tournament->round('final')->group('final', 9);
        $first->setProgressPoints(1000)->progression($final, 0, 1);
        $first->game($first->getTeams())->setResults([1 => 2, 2 => 1]);
        $second->game($second->getTeams())->setResults([3 => 500, 4 => 1]);
        $first->progress();

        self::assertSame('T1', $tournament->getTeams(true)[0]->getName());
    }

    #[TestDox('M5 generating twice doesn\'t double the games')]
    #[TestGroup('expectation')]
    public function testM5() : void {
        [, $group] = $this->groupWithFinal(4);
        $group->genGames();
        $group->genGames();

        self::assertCount(6, $group->getGames());
    }

    #[TestDox('M6 a reset game has no winner')]
    public function testM6() : void {
        [, , , $game] = $this->twoTeams();
        $game->setResults([1 => 5, 2 => 3]);
        $game->resetResults();

        self::assertNull($game->getWin());
    }

    #[TestDox('M7 three teams with the same score get the same points')]
    #[TestGroup('expectation')]
    public function testM7() : void {
        $group = new Group('g', 1);
        $group->setInGame(3);
        $game = $group->game([$group->team('A', 1), $group->team('B', 2), $group->team('C', 3)]);
        $game->setResults([1 => 5, 2 => 5, 3 => 5]);

        self::assertCount(1, array_unique(array_column($game->getResults(), 'points')), (string) json_encode($game->getResults()));
    }

    #[TestDox('M8 a round with a free team is played when all its games are')]
    public function testM8() : void {
        $tournament = new SingleElimination('t');
        $this->addTeams($tournament, 3);
        $tournament->generate();
        $round = $tournament->getRounds()[0];
        $round->genGames();
        $this->play($round->getGames());

        self::assertTrue($round->isPlayed());
    }

    #[TestDox('M9 a multi-progression waits until all its groups are played')]
    #[TestGroup('consumer')]
    #[TestGroup('expectation')]
    public function testM9() : void {
        [$tournament, $round] = $this->roundOfGroups(3, 3);
        [$first, $second] = $round->getGroups();
        $final = $tournament->round('final')->group('final', 9);
        $final->multiProgression([$first, $second], 0, 1);
        $round->genGames();
        $this->play($first->getGames());

        $first->progress();

        self::assertCount(0, $final->getTeams(), 'progressed: ' . implode(', ', $this->names($final->getTeams())));
    }

    #[TestDox('M10 a large group can be split into chunks')]
    public function testM10() : void {
        $group = new Group('g', 1);
        $group->setType(Constants::ROUND_SPLIT);
        $this->addTeams($group, 13);

        self::assertNotCount(0, $group->genGames());
    }

    #[TestDox('M12 the filter not-progressed looks at every group of the round')]
    public function testM12() : void {
        [, $round] = $this->roundOfGroups(2, 2);
        $second = $round->getGroups()[1];
        $second->progression(new Group('final', 9), 0, 1);
        $second->game($second->getTeams())->setResults([3 => 2, 4 => 1]);
        $second->progress();

        $teams = $round->getTeams(false, null, [new TeamFilter('not-progressed')]);

        self::assertNotContains('T3', $this->names($teams));
    }

    #[TestDox('M13 a subclass of Round is found')]
    #[TestGroup('expectation')]
    public function testM13() : void {
        $tournament = new Tournament('t');
        $tournament->addRound(new class ('r') extends Round {});

        self::assertCount(1, $tournament->getRounds());
    }

    #[TestDox('M14 iterations reach the rounds of a category')]
    public function testM14() : void {
        $tournament = new Tournament('t');
        $tournament->setIterationCount(2);

        self::assertSame(2, $tournament->category('c')->round('r')->getIterationCount());
    }

    #[TestDox('M15 a category wait doesn\'t shorten a tournament without categories')]
    public function testM15() : void {
        [$tournament, $group] = $this->groupWithFinal(3);
        $tournament->setPlay(10)->setCategoryWait(100);
        $group->genGames();

        self::assertSame(30, $tournament->getTournamentTime());
    }

    #[TestDox('M16 a reset takes back exactly the points that were given')]
    public function testM16() : void {
        [$group, $a, , $game] = $this->twoTeams();
        $game->setResults([1 => 5, 2 => 3]);
        $group->setWinPoints(2);
        $game->resetResults();

        self::assertSame(0, $a->getSumPoints());
    }

    #[TestDox('M17 groups of a round alternate their games, as the class comment says')]
    public function testM17() : void {
        [, $round] = $this->roundOfGroups(3, 3);

        self::assertSame(
            [1, 2, 1, 2, 1, 2],
            array_map(static fn (Game $game) : int|string => $game->getGroup()->getId(), $round->genGames())
        );
    }

    #[TestDox('M18a R2G can be played to the end with 20 teams')]
    public function testM18R2G() : void {
        $tournament = new R2G('t');
        $this->addTeams($tournament, 20);
        $tournament->generate();
        foreach ($tournament->getRounds() as $round) {
            $round->genGames();
            $this->play($round->getGames());
            $round->progress();
        }

        self::assertTrue($tournament->getRounds()[2]->isPlayed());
    }

    #[TestDox('M18b a single elimination with one team gives a clear error, not a division by zero')]
    #[TestGroup('expectation')]
    public function testM18OneTeam() : void {
        $tournament = new SingleElimination('t');
        $this->addTeams($tournament, 1);

        try {
            $tournament->generate();
        } catch (DivisionByZeroError $error) {
            self::fail($error->getMessage() . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
        } catch (Exception) {
            // A clear refusal would be fine
        }
        self::assertCount(0, $tournament->getGames());
    }

    #[TestDox('L1 a score given as a numeric string is accepted, as its check promises')]
    public function testL1() : void {
        [, , , $game] = $this->twoTeams();

        // @phpstan-ignore argument.type
        $game->setResults([1 => '5', 2 => '3']);

        self::assertTrue($game->isPlayed());
    }

    #[TestDox('L2 a result for one of two teams doesn\'t finish the game')]
    #[TestGroup('expectation')]
    public function testL2() : void {
        [, , , $game] = $this->twoTeams();

        try {
            $game->setResults([1 => 5]);
        } catch (Exception) {
            // Refusing would be fine too
        }

        self::assertFalse($game->isPlayed());
    }

    #[TestDox('L3 a filter by average works for a team without games')]
    public function testL3() : void {
        $group = new Group('g', 1);
        $team = $group->team('A', 1);

        self::assertFalse(new TeamFilter('points', '>', 0)->validate($team, [1], 'avg'));
    }

    #[TestDox('L4 a container can be iterated inside its own iteration')]
    public function testL4() : void {
        [, $group] = $this->groupWithFinal(3);
        $pairs = 0;
        foreach ($group->getTeamContainer() as $_) {
            foreach ($group->getTeamContainer() as $__) {
                ++$pairs;
            }
        }

        self::assertSame(9, $pairs);
    }

    /**
     * @return array{Group, Team, Team, Game}
     */
    private function twoTeams() : array {
        $group = new Group('g', 1);
        $a = $group->team('A', 1);
        $b = $group->team('B', 2);

        return [$group, $a, $b, $group->game([$a, $b])];
    }

    /**
     * @return array{Tournament, Group, Group}
     */
    private function groupWithFinal(int $teams) : array {
        $tournament = new Tournament('t');
        $group = $tournament->round('first', 1)->group('group', 1);
        $final = $tournament->round('final', 2)->group('final', 2);
        $this->addTeams($group, $teams);

        return [$tournament, $group, $final];
    }

    /**
     * @return array{Tournament, Round}
     */
    private function roundOfGroups(int ...$sizes) : array {
        $tournament = new Tournament('t');
        $round = $tournament->round('first', 1);
        $id = 0;
        foreach ($sizes as $key => $size) {
            $group = $round->group('group ' . $key, $key + 1);
            for ($i = 0; $i < $size; ++$i) {
                ++$id;
                $group->team('T' . $id, $id);
            }
        }

        return [$tournament, $round];
    }

    private function addTeams(Group|Tournament $to, int $count) : void {
        for ($id = 1; $id <= $count; ++$id) {
            $to->team('T' . $id, $id);
        }
    }

    /**
     * The team with the lower id wins.
     *
     * @param Game[] $games
     */
    private function play(array $games) : void {
        foreach ($games as $game) {
            $results = [];
            foreach ($game->getTeamsIds() as $id) {
                $results[$id] = 100 - (int) $id;
            }
            $game->setResults($results);
        }
    }

    /**
     * @return array{int, int, int}
     */
    private function pointsScoreWins(Team $team) : array {
        $info = $team->getGamesInfo(1);

        return [$info['points'], $info['score'], $info['wins']];
    }

    /**
     * @param Team[] $teams
     *
     * @return string[]
     */
    private function names(array $teams) : array {
        $names = array_map(static fn (Team $team) : string => $team->getName(), $teams);
        sort($names);

        return $names;
    }

    /**
     * @param Game[] $games
     *
     * @return array<int|string>
     */
    private function gameIds(array $games) : array {
        return array_map(static fn (Game $game) : int|string => $game->getId(), $games);
    }

    /**
     * Seed 1 is the best team, the library sorts higher seed values first.
     *
     * @return string[][]
     */
    private function seededFirstRound(DoubleElimination|SingleElimination $tournament, int $count) : array {
        for ($seed = 1; $seed <= $count; ++$seed) {
            $tournament->team('S' . $seed, $seed)->seed($count + 1 - $seed);
        }

        return array_map(
            fn (Group $group) : array => $this->names($group->getTeams()),
            $tournament->generate()->getRounds()[0]->getGroups()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function export(Tournament $tournament) : array {
        return json_decode(
            json_encode($tournament->export()->withSetup()->withScores()->get(), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    private function roundTrip(Tournament $tournament) : Tournament {
        $imported = Importer::import($this->export($tournament));
        self::assertInstanceOf(Tournament::class, $imported);

        return $imported;
    }

    private function groupById(Tournament $tournament, int $id) : Group {
        $group = $tournament->queryGroups()->whereId($id)->getFirst();
        self::assertInstanceOf(Group::class, $group);

        return $group;
    }
}

final class ForeignClass
{
    public static bool $created = false;

    public function __construct() {
        self::$created = true;
    }
}
