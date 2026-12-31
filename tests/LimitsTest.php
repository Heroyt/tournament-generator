<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\InvalidPlanException;
use TournamentGenerator\Exception\InvalidResultException;
use TournamentGenerator\Exception\InvalidSettlementException;
use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\Limits;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\Points;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tournament;

/**
 * Numbers and texts that are too large or unreadable are refused with a message, on input and in a saved state.
 *
 * @internal
 */
#[CoversNothing]
final class LimitsTest extends TestCase
{
    /**
     * @param Closure():mixed                   $action
     * @param class-string<TournamentException> $class
     */
    #[DataProvider('tooLarge')]
    public function testRefusesWhatIsTooLarge(Closure $action, string $class, int $limit) : void {
        $this->expectException($class);
        $this->expectExceptionMessage((string) $limit);
        $action();
    }

    /**
     * @return iterable<string,array{Closure():mixed,class-string<TournamentException>,int}>
     */
    public static function tooLarge() : iterable {
        $score = InvalidResultException::class;
        $plan = InvalidPlanException::class;

        yield 'score' => [static fn () => new SingleResult(1, score: PHP_INT_MAX), $score, Limits::SCORE];

        yield 'score below' => [static fn () => new SingleResult(1, score: PHP_INT_MIN), $score, Limits::SCORE];

        yield 'win' => [static fn () => new Points(win: PHP_INT_MAX), $plan, Limits::POINTS];

        yield 'draw' => [static fn () => new Points(draw: PHP_INT_MIN), $plan, Limits::POINTS];

        yield 'loss' => [static fn () => new Points(loss: Limits::POINTS + 1), $plan, Limits::POINTS];

        yield 'second' => [static fn () => new Points(second: PHP_INT_MAX), $plan, Limits::POINTS];

        yield 'third' => [static fn () => new Points(third: PHP_INT_MAX), $plan, Limits::POINTS];

        yield 'larger games' => [static fn () => new Points(largerGames: [[PHP_INT_MAX, 3, 2, 1, 0]]), $plan, Limits::POINTS];

        yield 'minutes' => [static fn () => self::two()->totalMinutes(PHP_INT_MAX), $plan, Limits::MINUTES];

        yield 'minutes between games' => [static fn () => self::two()->totalMinutes(1, PHP_INT_MAX), $plan, Limits::MINUTES];

        yield 'minutes between rounds' => [static fn () => self::two()->totalMinutes(1, 1, PHP_INT_MAX), $plan, Limits::MINUTES];

        yield 'passes' => [static fn () => new RoundRobin(PHP_INT_MAX), $plan, Limits::PASSES];

        yield 'entrants per game' => [static fn () => new RoundRobin(1, PHP_INT_MAX), $plan, Limits::ENTRANTS_PER_GAME];

        yield 'games per entrant' => [static fn () => new GamesPerEntrant(PHP_INT_MAX), $plan, Limits::GAMES_PER_ENTRANT];

        yield 'entrants per game of N games' => [
            static fn () => new GamesPerEntrant(1, PHP_INT_MAX),
            $plan,
            Limits::ENTRANTS_PER_GAME,
        ];
        $a = new Group('A', ['a', 'b'], new RoundRobin());

        yield 'rank' => [static fn () => Best::rank(PHP_INT_MAX, $a), $plan, Limits::RANK];

        yield 'ranks' => [static fn () => Best::ranks(1, PHP_INT_MAX, $a), $plan, Limits::RANK];

        yield 'count' => [static fn () => new Best(PHP_INT_MAX, $a), $plan, Limits::RANK];

        yield 'rank across' => [static fn () => new BestAcross(1, PHP_INT_MAX, [$a]), $plan, Limits::RANK];

        yield 'games of a group' => [
            static fn () => Tournament::start(new Plan(new Round(new Group('A', range(1, 10), new RoundRobin(1000))))),
            $plan,
            Limits::GAMES_OF_GROUP,
        ];

        yield 'combinations' => [
            static fn () => Tournament::start(new Plan(new Round(new Group('A', range(1, 60), new RoundRobin(1, 30))))),
            $plan,
            Limits::GAMES_OF_GROUP,
        ];

        yield 'N games of a group' => [
            static fn () => Tournament::start(new Plan(new Round(new Group('A', range(1, 200), new GamesPerEntrant(1000))))),
            $plan,
            Limits::GAMES_OF_GROUP,
        ];

        yield 'entrants of a group with larger games' => [
            static fn () => Tournament::start(new Plan(new Round(new Group('A', range(1, 1001), new GamesPerEntrant(1, 3))))),
            $plan,
            Limits::ENTRANTS_OF_LARGER_GAMES,
        ];

        yield 'places in the games of a group' => [
            static fn () => Tournament::start(new Plan(new Round(new Group('A', range(1, 16), new RoundRobin(1, 8))))),
            $plan,
            Limits::PLACES_OF_GROUP,
        ];

        yield 'places in the games of a tournament' => [
            static function () : Tournament {
                // 60 games of all 1000 entrants in each group
                $points = new Points(largerGames: [range(999, 0)]);
                $groups = [];
                for ($g = 0; $g < 9; ++$g) {
                    $entrants = range($g * 1000 + 1, $g * 1000 + 1000);
                    $groups[] = new Group("g{$g}", $entrants, new GamesPerEntrant(60, 1000), $points);
                }

                return Tournament::start(new Plan(new Round(...$groups)));
            },
            $plan,
            Limits::PLACES,
        ];

        yield 'games of a tournament' => [
            static function () : Tournament {
                $groups = [];
                for ($g = 0; $g < 3; ++$g) {
                    $groups[] = new Group("g{$g}", range($g * 200 + 1, $g * 200 + 190), new RoundRobin());
                }

                return Tournament::start(new Plan(new Round(...$groups)));
            },
            $plan,
            Limits::GAMES,
        ];
    }

    public function testTheLargestScoresAndPointsAddUpExactly() : void {
        $points = new Points(win: Limits::POINTS, draw: 0, loss: -Limits::POINTS);
        $a = new Group('A', ['a', 'b'], new RoundRobin(Limits::PASSES), $points);
        $tournament = Tournament::start(new Plan(new Round($a)), 1);
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, new Result(
                new SingleResult('a', Limits::SCORE),
                new SingleResult('b', -Limits::SCORE),
            ));
        }

        $rows = [];
        foreach ([$tournament->table($a), $tournament->tableOver()] as $table) {
            foreach ($table->rows as $row) {
                $rows[] = [$row->entrant->id(), $row->points, $row->score];
            }
        }

        $best = ['a', Limits::PASSES * Limits::POINTS, Limits::PASSES * Limits::SCORE];
        $worst = ['b', -Limits::PASSES * Limits::POINTS, -Limits::PASSES * Limits::SCORE];
        self::assertSame([$best, $worst, $best, $worst], $rows);
    }

    public function testTooManyGamesOfAnOpenGroupRefuseToFinishTheRound() : void {
        $a = new Group('A', range(1, 200), new GamesPerEntrant(1));
        $plan = new Plan(
            new Round($a),
            new Round(new Group('B', [Matching::all($a, Column::Games->atLeast(0))], new GamesPerEntrant(Limits::GAMES_PER_ENTRANT))),
        );
        $tournament = Tournament::start($plan, 1);
        foreach ($tournament->playableGames() as $game) {
            $tournament = $tournament->record($game, self::firstWins($game));
        }

        $this->expectException(CannotFinishRoundException::class);
        $this->expectExceptionMessage((string) Limits::GAMES_OF_GROUP);
        self::assertNotSame($tournament, $tournament->finishRound());
    }

    /**
     * @param list<int|string> $path
     */
    #[DataProvider('savedTooLarge')]
    public function testASavedStateWithSomethingTooLargeDoesNotLoad(array $path, mixed $value, int $limit) : void {
        $tournament = self::two();
        $tournament = $tournament->record('A-1', new Result(new SingleResult(1, 1), new SingleResult(2, 0)));
        $state = $tournament->toState();
        self::set($state, $path, $value);

        $this->expectException(InvalidStateException::class);
        $this->expectExceptionMessage((string) $limit);
        Tournament::fromState($state);
    }

    /**
     * @return iterable<string,array{list<int|string>,mixed,int}>
     */
    public static function savedTooLarge() : iterable {
        yield 'score' => [['results', 0, 'scores', 0], PHP_INT_MAX, Limits::SCORE];

        yield 'points' => [['rounds', 0, 'groups', 0, 'points', 'win'], PHP_INT_MAX, Limits::POINTS];

        yield 'games per entrant' => [
            ['rounds', 0, 'groups', 0, 'pairing'],
            ['type' => 'games-per-entrant', 'games' => 1_000_000, 'entrantsPerGame' => 2, 'strict' => false],
            Limits::GAMES_PER_ENTRANT,
        ];

        yield 'passes' => [['rounds', 0, 'groups', 0, 'pairing', 'passes'], PHP_INT_MAX, Limits::PASSES];

        yield 'last number of a game' => [['gameNumbers'], [['group' => 'A', 'last' => 1_000_000_000]], Limits::GAME_NUMBER];
    }

    public function testADecidingGameGetsNoNumberThatCouldNotBeLoaded() : void {
        $drawn = self::two()->record('A-1', new Result(new SingleResult(1, 1), new SingleResult(2, 1)));
        $state = $drawn->toState();
        self::set($state, ['gameNumbers'], [['group' => 'A', 'last' => Limits::GAME_NUMBER - 1]]);
        $added = Tournament::fromState($state)->addDecidingGame('A', [1, 2]);

        $reloaded = Tournament::fromState($added->toState());

        self::assertSame('A-' . Limits::GAME_NUMBER, $reloaded->games()[1]->id);
        $this->expectException(InvalidSettlementException::class);
        $this->expectExceptionMessage((string) Limits::GAME_NUMBER);
        self::assertNotSame($reloaded, $reloaded->addDecidingGame('A', [1, 2]));
    }

    /**
     * @param Closure():mixed                   $action
     * @param class-string<TournamentException> $class
     */
    #[DataProvider('notUtf8')]
    public function testRefusesTextThatIsNotUtf8(Closure $action, string $class) : void {
        $this->expectException($class);
        $this->expectExceptionMessage('UTF-8');
        $action();
    }

    /**
     * @return iterable<string,array{Closure():mixed,class-string<TournamentException>}>
     */
    public static function notUtf8() : iterable {
        $bad = "Jos\xe9";
        $plan = InvalidPlanException::class;

        yield 'group' => [static fn () => new Group($bad, [1, 2], new RoundRobin()), $plan];

        yield 'entrant' => [static fn () => new Group('A', [$bad, 'b'], new RoundRobin()), $plan];

        yield 'entrant object' => [static fn () => new Group('A', [new Team($bad, 'José'), new Team('b', 'B')], new RoundRobin()), $plan];

        yield 'category' => [static fn () => new Category($bad, new Round(new Group('A', [1, 2], new RoundRobin()))), $plan];

        yield 'reason' => [
            static fn () => self::two()
                ->record('A-1', new Result(new SingleResult(1, 1), new SingleResult(2, 1)))
                ->orderByHand('A', [1, 2], "M\xfcnze"),
            InvalidSettlementException::class,
        ];

        yield 'saved reason' => [
            static function () : Tournament {
                $state = self::two()
                    ->record('A-1', new Result(new SingleResult(1, 1), new SingleResult(2, 1)))
                    ->orderByHand('A', [1, 2], 'Coin.')
                    ->toState()
                ;
                self::set($state, ['ordersByHand', 0, 'reason'], "M\xfcnze");

                return Tournament::fromState($state);
            },
            InvalidStateException::class,
        ];

        yield 'saved entrant' => [
            static function () use ($bad) : Tournament {
                $state = self::two()->toState();
                self::set($state, ['rounds', 0, 'groups', 0, 'entrants', 0], $bad);

                return Tournament::fromState($state);
            },
            InvalidStateException::class,
        ];
    }

    private static function two() : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', [1, 2], new RoundRobin()))), 1);
    }

    private static function firstWins(Game $game) : Result {
        $singles = [];
        foreach ($game->entrants as $i => $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $singles[] = new SingleResult($entrant, 0 === $i ? 1 : 0);
        }

        return new Result(...$singles);
    }

    /**
     * @param array<mixed>     $state
     * @param list<int|string> $path
     */
    private static function set(array &$state, array $path, mixed $value) : void {
        $at = &$state;
        foreach ($path as $key) {
            self::assertIsArray($at);
            $at = &$at[$key];
        }
        $at = $value;
    }
}
