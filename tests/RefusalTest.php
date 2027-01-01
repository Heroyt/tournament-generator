<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Category;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CancellationRefusal;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\CorrectionRefusal;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Exception\GameChangeRefusal;
use TournamentGenerator\Exception\LineupRefusal;
use TournamentGenerator\Exception\PlanChangeRefusal;
use TournamentGenerator\Exception\PointsRefusal;
use TournamentGenerator\Exception\ReopenRefusal;
use TournamentGenerator\Exception\ResultRefusal;
use TournamentGenerator\Exception\SettlementRefusal;
use TournamentGenerator\Exception\TournamentException;
use TournamentGenerator\Exception\UnknownCategoryException;
use TournamentGenerator\Exception\UnknownGameException;
use TournamentGenerator\Exception\UnknownGroupException;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\Limits;
use TournamentGenerator\OpenSpot;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Column;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\ProgressionRule;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\Wins;
use TournamentGenerator\Replacement;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SavedState;
use TournamentGenerator\SimpleEntrant;
use TournamentGenerator\SingleResult;
use TournamentGenerator\Tables;
use TournamentGenerator\Tie;
use TournamentGenerator\Tournament;
use TournamentGenerator\Withdrawal;
use UnitEnum;

/**
 * Everything that an organiser can be refused during an event says why without the message: the kind of refusal and the
 * ids that belong to it, and nothing else.
 *
 * @internal
 */
#[CoversNothing]
final class RefusalTest extends TestCase
{
    private const array ENUMS = [
        CancellationRefusal::class,
        CorrectionRefusal::class,
        FinishRefusal::class,
        GameChangeRefusal::class,
        LineupRefusal::class,
        PlanChangeRefusal::class,
        PointsRefusal::class,
        ReopenRefusal::class,
        ResultRefusal::class,
        SettlementRefusal::class,
    ];

    /**
     * @param Closure():array{Closure():mixed,array<string,mixed>} $case
     */
    #[DataProvider('refusals')]
    public function testARefusalSaysItsKindAndItsIds(UnitEnum $refusal, Closure $case) : void {
        [$action, $expected] = $case();

        try {
            $action();
            self::fail('Nothing was refused.');
        } catch (TournamentException $e) {
            $properties = get_object_vars($e);
            self::assertSame($refusal, $properties['refusal'] ?? null, $e->getMessage());
            unset($properties['refusal']);
            $filled = array_filter(
                array_map(self::plain(...), $properties),
                static fn (mixed $value) : bool => null !== $value && [] !== $value,
            );
            ksort($filled);
            ksort($expected);
            self::assertSame($expected, $filled, $e->getMessage());
        }
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure():array{Closure():mixed,array<string,mixed>}}>
     */
    public static function refusals() : iterable {
        yield from self::cancellations();

        yield from self::gameChanges();

        yield from self::lineupChanges();

        yield from self::planChanges();

        yield from self::adjustments();

        yield from self::corrections();

        yield from self::results();

        yield from self::settlements();

        yield from self::finishing();

        yield from self::reopening();
    }

    public function testEveryCaseOfEveryRefusalIsCovered() : void {
        $covered = [];
        foreach (self::refusals() as [$refusal]) {
            $covered[$refusal::class . '::' . $refusal->name] = true;
        }
        $all = [];
        foreach (self::ENUMS as $enum) {
            foreach ($enum::cases() as $case) {
                $all[] = $enum . '::' . $case->name;
            }
        }

        self::assertSame([], array_values(array_diff($all, array_keys($covered))));
    }

    public function testAnUnknownIdComesWithTheException() : void {
        $tournament = self::three();

        foreach ([
            UnknownGameException::class     => static fn () => $tournament->result('Z-1'),
            UnknownGroupException::class    => static fn () => $tournament->table('Z'),
            UnknownCategoryException::class => static fn () => $tournament->currentRound('Z'),
        ] as $class => $action) {
            try {
                $action();
                self::fail('Nothing was refused.');
            } catch (UnknownGameException|UnknownGroupException|UnknownCategoryException $e) {
                self::assertInstanceOf($class, $e);
                self::assertSame(UnknownGameException::class === $class ? 'Z-1' : 'Z', $e->id);
            }
        }
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function cancellations() : iterable {
        yield 'cancel a played game' => [CancellationRefusal::HasResult, static function () : array {
            $t = self::three()->record('A-1', self::between(self::three(), 'A-1'));

            return [static fn () => $t->cancelGame('A-1', 'Rain.'), ['game' => 'A-1']];
        }];

        yield 'cancel twice' => [CancellationRefusal::AlreadyCancelled, static function () : array {
            $t = self::three()->cancelGame('A-1', 'Rain.');

            return [static fn () => $t->cancelGame('A-1', 'Rain.'), ['game' => 'A-1']];
        }];

        yield 'restore a game that is on' => [CancellationRefusal::NotCancelled, static fn () : array => [
            static fn () => self::three()->restoreGame('A-1'), ['game' => 'A-1'],
        ]];

        yield 'cancel in a finished round' => [CancellationRefusal::RoundFinished, static fn () : array => [
            static fn () => self::over()->cancelGame('A-1', 'Rain.'), ['game' => 'A-1'],
        ]];

        yield 'cancel in a later round' => [CancellationRefusal::RoundNotStarted, static fn () : array => [
            static fn () => self::later()->cancelGame('L-1', 'Rain.'), ['game' => 'L-1'],
        ]];

        yield 'cancel without a reason' => [CancellationRefusal::InvalidReason, static fn () : array => [
            static fn () => self::three()->cancelGame('A-1', ' '), ['game' => 'A-1'],
        ]];

        yield 'cancel a lost game' => [CancellationRefusal::Withdrawn, static function () : array {
            $t = self::three()->withdraw('a');
            $game = self::gameOf($t, 'a');

            return [static fn () => $t->cancelGame($game, 'Rain.'), ['game' => $game]];
        }];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function gameChanges() : iterable {
        yield 'add to a finished round' => [GameChangeRefusal::RoundFinished, static fn () : array => [
            static fn () => self::over()->addGame('A', ['a', 'b']), ['group' => 'A'],
        ]];

        yield 'add to a later round' => [GameChangeRefusal::RoundNotStarted, static fn () : array => [
            static fn () => self::later()->addGame('L', ['x', 'y']), ['group' => 'L'],
        ]];

        yield 'add with a stranger' => [GameChangeRefusal::ForeignEntrant, static fn () : array => [
            static fn () => self::three()->addGame('A', ['a', 'z']), ['group' => 'A', 'entrants' => ['z']],
        ]];

        yield 'add with somebody twice' => [GameChangeRefusal::EntrantTwice, static fn () : array => [
            static fn () => self::three()->addGame('A', ['a', 'a']), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'add with one' => [GameChangeRefusal::TooFewEntrants, static fn () : array => [
            static fn () => self::three()->addGame('A', ['a']), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'add a game without points' => [GameChangeRefusal::GameSize, static fn () : array => [
            static fn () => self::five()->addGame('A', ['a', 'b', 'c', 'd', 'e']),
            ['group' => 'A', 'entrants' => ['a', 'b', 'c', 'd', 'e']],
        ]];

        yield 'add when the numbers are used up' => [GameChangeRefusal::TooManyGames, static fn () : array => [
            static fn () => self::numbersUsedUp(self::three())->addGame('A', ['a', 'b']), ['group' => 'A'],
        ]];

        yield 'remove a game of the pairing' => [GameChangeRefusal::NotAdded, static fn () : array => [
            static fn () => self::three()->removeGame('A-1'), ['game' => 'A-1'],
        ]];

        yield 'remove a played game' => [GameChangeRefusal::HasResult, static function () : array {
            $t = self::three()->addGame('A', ['a', 'b']);
            $t = $t->record('A-4', self::outcome(['a' => 1, 'b' => 0]));

            return [static fn () => $t->removeGame('A-4'), ['game' => 'A-4']];
        }];

        yield 'move a cancelled game' => [GameChangeRefusal::Cancelled, static function () : array {
            $t = self::three()->cancelGame('A-1', 'Rain.');

            return [static fn () => $t->moveGame('A-1'), ['game' => 'A-1']];
        }];

        yield 'move before a played game' => [GameChangeRefusal::TargetOver, static function () : array {
            $t = self::three();
            [$first, $second] = array_column($t->games(), 'id');
            $t = $t->record($first, self::between($t, $first));

            return [static fn () => $t->moveGame($second, $first), ['game' => $second, 'otherGame' => $first]];
        }];

        yield 'move before itself' => [GameChangeRefusal::BeforeItself, static fn () : array => [
            static fn () => self::three()->moveGame('A-1', 'A-1'), ['game' => 'A-1', 'otherGame' => 'A-1'],
        ]];

        yield 'move ahead of the round before' => [GameChangeRefusal::WaitsForRound, static function () : array {
            $t = self::later();

            return [static fn () => $t->moveGame('L-1', 'A-1'), ['game' => 'L-1', 'otherGame' => 'A-1']];
        }];

        yield 'move behind the round after' => [GameChangeRefusal::RoundWaitsForIt, static function () : array {
            $t = Tournament::start(new Plan(
                new Round(new Group('A', ['a', 'b'], new RoundRobin())),
                new Round(new Group('L', ['x', 'y', 'z'], new RoundRobin())),
            ), 1);
            $later = $t->games('L');

            return [
                static fn () => $t->moveGame('A-1', $later[1]->id),
                ['game' => 'A-1', 'otherGame' => $later[0]->id],
            ];
        }];

        yield 'add for who has left' => [GameChangeRefusal::Withdrawn, static fn () : array => [
            static fn () => self::three()->withdraw('a')->addGame('A', ['a', 'b']), ['group' => 'A', 'entrants' => ['a']],
        ]];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function lineupChanges() : iterable {
        yield 'join a finished round' => [LineupRefusal::RoundFinished, static fn () : array => [
            static fn () => self::over()->addLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z']],
        ]];

        yield 'join a later round' => [LineupRefusal::RoundNotStarted, static fn () : array => [
            static fn () => self::later()->addLateEntrant('L', 'z'), ['group' => 'L', 'entrants' => ['z']],
        ]];

        yield 'join with a broken id' => [LineupRefusal::InvalidEntrant, static fn () : array => [
            static fn () => self::three()->addLateEntrant('A', "\xFF"), ['group' => 'A', 'entrants' => ["\xFF"]],
        ]];

        yield 'join a second group' => [LineupRefusal::AlreadyInRound, static fn () : array => [
            static fn () => self::two()->addLateEntrant('A', 'c'), ['group' => 'A', 'entrants' => ['c'], 'otherGroup' => 'B'],
        ]];

        yield 'join who is further on' => [LineupRefusal::InLaterRound, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [Best::rank(1, $a), 'z'], new RoundRobin()))), 1);

            return [static fn () => $t->addLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z'], 'otherGroup' => 'L']];
        }];

        yield 'join an own pairing' => [LineupRefusal::NotJoinable, static function () : array {
            $t = Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new FixedPairing([[0, 1], [1, 2]])))), 1);

            return [static fn () => $t->addLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z']]];
        }];

        yield 'join before a pairing without room' => [LineupRefusal::Pairing, static function () : array {
            $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($a),
                new Round(new Group('L', [new Rest($a)], new GamesPerEntrant(1, entrantsPerGame: 3))),
            ), 1);

            return [static fn () => $t->addLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z'], 'otherGroup' => 'L']];
        }];

        yield 'join with an object that changed' => [LineupRefusal::Plan, static function () : array {
            $teams = [new Team(1, 'Red'), new Team(2, 'Blue')];
            $t = Tournament::start(new Plan(new Round(new Group('A', $teams, new RoundRobin()))), 1);
            $teams[0]->id = 3;

            return [static fn () => $t->addLateEntrant('A', $teams[0]), ['group' => 'A', 'entrants' => [3]]];
        }];

        yield 'join when the numbers are used up' => [LineupRefusal::TooManyGames, static fn () : array => [
            static fn () => self::numbersUsedUp(self::three())->addLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z']],
        ]];

        yield 'remove who was there from the start' => [LineupRefusal::NotLateEntrant, static fn () : array => [
            static fn () => self::three()->removeLateEntrant('A', 'a'), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'remove who another followed' => [LineupRefusal::JoinedSince, static function () : array {
            $t = self::three()->addLateEntrant('A', 'y')->addLateEntrant('A', 'z');

            return [static fn () => $t->removeLateEntrant('A', 'y'), ['group' => 'A', 'entrants' => ['z']]];
        }];

        yield 'remove who has played' => [LineupRefusal::HasResult, static function () : array {
            $t = self::three()->addLateEntrant('A', 'z');
            $game = self::gameOf($t, 'z');
            $t = $t->record($game, self::between($t, $game));

            return [static fn () => $t->removeLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z'], 'games' => [$game]]];
        }];

        yield 'remove who has an added game' => [LineupRefusal::ChangedByHand, static function () : array {
            $t = self::three()->addLateEntrant('A', 'z')->addGame('A', ['a', 'z']);
            $added = array_column(array_filter($t->games(), static fn (Game $game) : bool => $game->added), 'id');

            return [static fn () => $t->removeLateEntrant('A', 'z'), ['group' => 'A', 'entrants' => ['z'], 'games' => $added]];
        }];

        yield 'withdraw a stranger' => [LineupRefusal::UnknownEntrant, static fn () : array => [
            static fn () => self::three()->withdraw('z'), ['entrants' => ['z']],
        ]];

        yield 'withdraw twice' => [LineupRefusal::Withdrawn, static function () : array {
            $t = self::three()->withdraw('a');

            return [static fn () => $t->withdraw('a'), ['entrants' => ['a']]];
        }];

        yield 'withdraw who was replaced' => [LineupRefusal::Replaced, static function () : array {
            $t = self::three()->replace('a', 'z');

            return [static fn () => $t->withdraw('a'), ['entrants' => ['z']]];
        }];

        yield 'restore who is there' => [LineupRefusal::NotWithdrawn, static fn () : array => [
            static fn () => self::three()->restoreEntrant('a'), ['entrants' => ['a']],
        ]];

        yield 'replace who has no spot left' => [LineupRefusal::NoSpot, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [Best::rank(1, $a), 'x'], new RoundRobin()))), 1);
            $t = self::win($t, ['a', 'b'])->finishRound();

            return [static fn () => $t->replace('b', 'z'), ['entrants' => ['b']]];
        }];

        yield 'withdraw after the end' => [LineupRefusal::TournamentOver, static fn () : array => [
            static fn () => self::over()->withdraw('a'), ['entrants' => ['a']],
        ]];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function planChanges() : iterable {
        yield 'change a started group' => [PlanChangeRefusal::StartedRound, static function () : array {
            $t = self::three();

            return [
                static fn () => $t->changePlan($t->plan->withGroup(new Group('A', ['a', 'b'], new RoundRobin()))),
                ['groups' => ['A']],
            ];
        }];

        yield 'change the ranking rules' => [PlanChangeRefusal::RankingRules, static function () : array {
            $t = self::over();

            return [static fn () => $t->changePlan($t->plan->withRankingRules(new Wins())), []];
        }];

        yield 'give who left a spot' => [PlanChangeRefusal::EntrantLeft, static function () : array {
            $t = self::three()->withdraw('a');

            return [
                static fn () => $t->changePlan($t->plan->withRounds(
                    $t->plan->rounds[0],
                    new Round(new Group('L', ['a', 'x'], new RoundRobin())),
                )),
                ['groups' => ['L'], 'entrants' => ['a']],
            ];
        }];

        yield 'put somebody into a round twice' => [PlanChangeRefusal::EntrantTwice, static function () : array {
            $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
            $b = new Group('B', ['x', 'y'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round($b)), 1)->addLateEntrant('A', 'late');

            return [
                static fn () => $t->changePlan($t->plan->withGroup(new Group('B', [Best::rank(1, $a), 'late'], new RoundRobin()))),
                ['groups' => ['A', 'B'], 'entrants' => ['late']],
            ];
        }];

        yield 'take from a tie of a finished round' => [PlanChangeRefusal::FinishedRound, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a)), 1)->record('A-1', self::outcome(['a' => 1, 'b' => 1]))->finishRound();
            $plan = $t->plan->withRounds($t->plan->rounds[0], new Round(new Group('L', [Best::rank(1, $a), 'x'], new RoundRobin())));

            return [static fn () => $t->changePlan($plan), ['groups' => ['A'], 'entrants' => ['a', 'b']]];
        }];

        yield 'number a group that has no numbers left' => [PlanChangeRefusal::Pairing, static function () : array {
            $t = self::nearlyFull()->addGame('A', [1, 2]);

            // The whole tournament is full, no group is to blame
            return [
                static fn () => $t->changePlan($t->plan->withRounds(
                    $t->plan->rounds[0],
                    new Round(new Group('N', ['x', 'y'], new RoundRobin())),
                )),
                [],
            ];
        }];

        yield 'name a late entrant who is in the rest already' => [PlanChangeRefusal::Plan, static function () : array {
            $a = new Group('A', ['a', 'b', 'c'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a)), 1)->addLateEntrant('A', 'late');
            $plan = $t->plan->withRounds($t->plan->rounds[0], new Round(
                new Group('L', [new Rest($a)], new RoundRobin()),
                new Group('M', ['late', 'x'], new RoundRobin()),
            ));

            return [static fn () => $t->changePlan($plan), []];
        }];

        yield 'drop a moved game' => [PlanChangeRefusal::ChangedByHand, static function () : array {
            $t = self::later();
            $t = $t->moveGame('L-1');

            return [
                static fn () => $t->changePlan($t->plan->withRounds($t->plan->rounds[0])),
                ['groups' => ['L'], 'movedGames' => ['L-1']],
            ];
        }];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function adjustments() : iterable {
        $points = static fn (string $group, string $entrant) : array => ['group' => $group, 'entrant' => $entrant];

        yield 'points after the round' => [PointsRefusal::RoundFinished, static fn () : array => [
            static fn () => self::over()->adjustPoints('A', 'a', 1, 'Fair play.'), $points('A', 'a'),
        ]];

        yield 'points before the round' => [PointsRefusal::RoundNotStarted, static fn () : array => [
            static fn () => self::later()->adjustPoints('L', 'x', 1, 'Fair play.'), $points('L', 'x'),
        ]];

        yield 'points for a stranger' => [PointsRefusal::NotInGroup, static fn () : array => [
            static fn () => self::three()->adjustPoints('A', 'z', 1, 'Fair play.'), $points('A', 'z'),
        ]];

        yield 'no points' => [PointsRefusal::InvalidPoints, static fn () : array => [
            static fn () => self::three()->adjustPoints('A', 'a', 0, 'Fair play.'), $points('A', 'a'),
        ]];

        yield 'points without a reason' => [PointsRefusal::InvalidReason, static fn () : array => [
            static fn () => self::three()->adjustPoints('A', 'a', 1, ''), $points('A', 'a'),
        ]];

        yield 'take back what is not there' => [PointsRefusal::NoSuchAdjustment, static function () : array {
            $change = self::three()->adjustPoints('A', 'a', 1, 'Fair play.')->changes()[0];
            assert($change instanceof PointsAdjustment);

            return [static fn () => self::three()->removeAdjustment($change), ['group' => 'A', 'entrant' => 'a']];
        }];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function corrections() : iterable {
        yield 'correct a running round' => [CorrectionRefusal::RoundNotFinished, static fn () : array => [
            static fn () => self::three()->correction('A-1', self::outcome(['a' => 1, 'b' => 0])), ['game' => 'A-1'],
        ]];

        yield 'take back what was never there' => [CorrectionRefusal::NothingToCorrect, static function () : array {
            $t = self::three()->cancelGame('A-1', 'Rain.');
            $t = self::win($t, ['a', 'b', 'c'])->finishRound();

            return [static fn () => $t->correction('A-1', null, 'Rain.'), ['game' => 'A-1']];
        }];

        yield 'take back without a reason' => [CorrectionRefusal::InvalidReason, static fn () : array => [
            static fn () => self::over()->correction('A-1', null), ['game' => 'A-1'],
        ]];

        yield 'apply an old correction' => [CorrectionRefusal::Stale, static function () : array {
            $t = self::over();
            $correction = $t->correction('A-1', null, 'Rain.');
            $changed = $t->correct($correction);

            return [static fn () => $changed->correct($correction), ['game' => 'A-1']];
        }];

        yield 'correct without choosing' => [CorrectionRefusal::ChoiceNeeded, static function () : array {
            [$t, $game] = self::decided();
            $correction = $t->correction($game, self::outcome(['a' => 0, 'b' => 1]));

            return [static fn () => $t->correct($correction), ['game' => $game]];
        }];

        yield 'correct into a tie' => [CorrectionRefusal::Tie, static function () : array {
            [$t, $game] = self::decided();
            $correction = $t->correction($game, self::outcome(['a' => 1, 'b' => 1]));

            return [static fn () => $t->correct($correction), ['game' => $game, 'tie' => ['A', ['a', 'b']]]];
        }];

        yield 'move who cannot move' => [CorrectionRefusal::CannotMove, static function () : array {
            $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($a),
                new Round(new Group('L', [Matching::all($a, Column::Wins->atLeast(1))], new GamesPerEntrant(1, entrantsPerGame: 3))),
            ), 1);
            $t = self::win($t, ['a', 'b', 'c', 'd'])->finishRound();
            // A fourth one with a win, who doesn't fit the games of three
            $game = array_find($t->games('A'), static fn (Game $game) : bool => ['a', 'd'] === self::sorted(self::ids($game->entrants)));
            assert(null !== $game);
            $correction = $t->correction($game, self::outcome(['d' => 1, 'a' => 0]));
            self::assertSame(FinishRefusal::Pairing, $correction->cannotMove instanceof CannotFinishRoundException ? $correction->cannotMove->refusal : null);

            return [static fn () => $t->correct($correction, LaterRounds::MoveEntrants), ['game' => $game->id]];
        }];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function results() : iterable {
        $record = static fn (Result $result) : Closure => static fn () => self::three()->record('A-3', $result);

        yield 'record before the round' => [ResultRefusal::RoundNotStarted, static fn () : array => [
            static fn () => self::later()->record('L-3', self::outcome(['x' => 1, 'y' => 0])), ['game' => 'L-3'],
        ]];

        yield 'record after the round' => [ResultRefusal::RoundFinished, static fn () : array => [
            static fn () => self::over()->removeResult('A-3'), ['game' => 'A-3'],
        ]];

        yield 'record a cancelled game' => [ResultRefusal::Cancelled, static function () : array {
            $t = self::three()->cancelGame('A-3', 'Rain.');

            return [static fn () => $t->record('A-3', self::outcome(['a' => 1, 'b' => 0])), ['game' => 'A-3']];
        }];

        yield 'record an empty spot' => [ResultRefusal::NotPlayed, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', ['x', Best::ranks(1, 2, from: $a)], new RoundRobin()))), 1)
                ->withdraw('b')
            ;
            $t = $t->finishRound();
            $empty = array_find($t->games('L'), static fn (Game $game) : bool => !$game->isInPlay());
            assert(null !== $empty);

            return [static fn () => $t->record($empty, self::outcome(['x' => 1, 'a' => 0])), ['game' => $empty->id]];
        }];

        yield 'record who withdrew' => [ResultRefusal::Withdrawn, static function () : array {
            $t = self::three()->withdraw('a');
            $game = self::gameOf($t, 'a');

            return [static fn () => $t->record($game, self::between($t, $game)), ['game' => $game, 'entrants' => ['a']]];
        }];

        yield 'record a stranger' => [ResultRefusal::ForeignEntrant, static fn () : array => [
            $record(self::outcome(['a' => 1, 'z' => 0])), ['game' => 'A-3', 'entrants' => ['z']],
        ]];

        yield 'record somebody twice' => [ResultRefusal::EntrantTwice, static fn () : array => [
            $record(new Result(new SingleResult('a', 1), new SingleResult('a', 0))), ['game' => 'A-3', 'entrants' => ['a']],
        ]];

        yield 'neither score nor position' => [ResultRefusal::NoScoreOrPosition, static fn () : array => [
            static fn () => new SingleResult('a'), ['entrants' => ['a']],
        ]];

        yield 'a score too large' => [ResultRefusal::ScoreOutOfRange, static fn () : array => [
            static fn () => new SingleResult('a', Limits::SCORE + 1), ['entrants' => ['a']],
        ]];

        yield 'one score missing' => [ResultRefusal::MissingScore, static fn () : array => [
            $record(new Result(new SingleResult('a', 1, 1), new SingleResult('b', position: 2))),
            ['game' => 'A-3', 'entrants' => ['b']],
        ]];

        yield 'one position missing' => [ResultRefusal::MissingPosition, static fn () : array => [
            $record(new Result(new SingleResult('a', 1, 1), new SingleResult('b', 0))),
            ['game' => 'A-3', 'entrants' => ['b']],
        ]];

        yield 'two second places' => [ResultRefusal::ImpossiblePositions, static fn () : array => [
            $record(new Result(new SingleResult('a', position: 2), new SingleResult('b', position: 2))), ['game' => 'A-3'],
        ]];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function settlements() : iterable {
        yield 'order after the end' => [SettlementRefusal::TournamentOver, static fn () : array => [
            self::order(self::over(...), null, ['a', 'b']), [],
        ]];

        yield 'order in a finished round' => [SettlementRefusal::RoundFinished, static function () : array {
            $t = self::later();
            $t = self::win($t, ['a', 'b'])->finishRound();

            return [static fn () => $t->orderByHand('A', ['a', 'b'], 'Drawn.'), ['group' => 'A']];
        }];

        yield 'order in a later round' => [SettlementRefusal::RoundNotStarted, static fn () : array => [
            self::order(self::later(...), 'L', ['x', 'y']), ['group' => 'L'],
        ]];

        yield 'settle another round with a correction' => [SettlementRefusal::OtherRound, static function () : array {
            $t = self::later();
            $t = self::win($t, ['a', 'b'])->finishRound();
            $correction = $t->correction('A-1', self::outcome(['a' => 1, 'b' => 1]));

            return [static fn () => $correction->settle('L', ['x', 'y'], 'Drawn.'), ['group' => 'L']];
        }];

        yield 'order without a reason' => [SettlementRefusal::InvalidReason, static fn () : array => [
            static fn () => self::three()->orderByHand('A', ['a', 'b', 'c'], ''), ['group' => 'A'],
        ]];

        yield 'order a stranger' => [SettlementRefusal::ForeignEntrant, static fn () : array => [
            self::order(self::three(...), 'A', ['a', 'z']), ['group' => 'A', 'entrants' => ['z']],
        ]];

        yield 'order who is in another group' => [SettlementRefusal::ForeignEntrant, static fn () : array => [
            self::order(self::two(...), 'A', ['a', 'c']), ['group' => 'A', 'entrants' => ['c'], 'otherGroup' => 'B'],
        ]];

        yield 'order who left' => [SettlementRefusal::Withdrawn, static fn () : array => [
            self::order(static fn () => self::three()->withdraw('a'), 'A', ['a', 'b']), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'order somebody twice' => [SettlementRefusal::EntrantTwice, static fn () : array => [
            self::order(self::three(...), 'A', ['a', 'a']), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'order one' => [SettlementRefusal::TooFewEntrants, static fn () : array => [
            self::order(self::three(...), 'A', ['a']), ['group' => 'A', 'entrants' => ['a']],
        ]];

        yield 'order who is not level' => [SettlementRefusal::NotLevel, static fn () : array => [
            self::order(static fn () => self::win(self::three(), ['a', 'b', 'c']), 'A', ['a', 'b']),
            ['group' => 'A', 'entrants' => ['a', 'b']],
        ]];

        yield 'order some of a tie' => [SettlementRefusal::IncompleteTie, static fn () : array => [
            self::order(self::three(...), 'A', ['a', 'b']), ['group' => 'A', 'entrants' => ['c']],
        ]];

        yield 'order across a category that is over' => [SettlementRefusal::NoCurrentRound, static function () : array {
            $t = Tournament::start(new Plan(
                new Category('young', new Round(new Group('A', ['a', 'b'], new RoundRobin()))),
                new Category('old', new Round(new Group('B', ['c', 'd'], new RoundRobin()))),
            )->withParallelCategories(), 1);
            $t = self::win($t, ['a', 'b'], 'A')->finishRound('young');

            return [static fn () => $t->orderByHand('young', ['a', 'b'], 'Drawn.'), ['categories' => ['young']]];
        }];

        yield 'order across without saying the category' => [SettlementRefusal::AmbiguousRound, static function () : array {
            $parts = [];
            foreach (['young' => ['A', 'B'], 'old' => ['C', 'D']] as $category => [$first, $second]) {
                $one = new Group($first, ['a', 'b'], new RoundRobin());
                $other = new Group($second, ['c', 'd'], new RoundRobin());
                $parts[] = new Category(
                    $category,
                    new Round($one, $other),
                    new Round(new Group("L{$first}", [new BestAcross(1, 1, [$one, $other]), 'x'], new RoundRobin())),
                );
            }
            $t = Tournament::start(new Plan(...$parts)->withParallelCategories(), 1);
            // In both categories, a wins its group and c wins the other one by as much
            foreach ($t->playableGames() as $game) {
                $t = $t->record($game->id, self::outcome(['a' === $game->entrants[0]->id() || 'b' === $game->entrants[0]->id() ? 'a' : 'c' => 1, 'a' === $game->entrants[0]->id() || 'b' === $game->entrants[0]->id() ? 'b' : 'd' => 0]));
            }

            return [
                static fn () => $t->orderByHand(null, ['a', 'c'], 'Drawn.'),
                ['entrants' => ['a', 'c'], 'categories' => ['young', 'old']],
            ];
        }];

        yield 'remove a game that decides nothing' => [SettlementRefusal::NotDecidingGame, static fn () : array => [
            static fn () => self::three()->removeDecidingGame('A-1'), ['group' => 'A', 'game' => 'A-1'],
        ]];

        yield 'remove a played deciding game' => [SettlementRefusal::HasResult, static function () : array {
            $t = self::three()->addDecidingGame('A', ['a', 'b']);
            $t = $t->record('A-4', self::outcome(['a' => 1, 'b' => 0]));

            return [static fn () => $t->removeDecidingGame('A-4'), ['group' => 'A', 'game' => 'A-4']];
        }];

        yield 'a deciding game without points' => [SettlementRefusal::GameSize, static fn () : array => [
            static fn () => self::five()->addDecidingGame('A', ['a', 'b', 'c', 'd', 'e']),
            ['group' => 'A', 'entrants' => ['a', 'b', 'c', 'd', 'e']],
        ]];

        yield 'a deciding game without a number' => [SettlementRefusal::TooManyGames, static fn () : array => [
            static fn () => self::numbersUsedUp(self::three())->addDecidingGame('A', ['a', 'b']), ['group' => 'A'],
        ]];
    }

    /**
     * @param Closure():Tournament $tournament
     * @param list<string>         $entrants
     */
    private static function order(Closure $tournament, ?string $group, array $entrants) : Closure {
        return static fn () => $tournament()->orderByHand($group, $entrants, 'Drawn.');
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function finishing() : iterable {
        yield 'finish a tournament that is over' => [FinishRefusal::TournamentOver, static fn () : array => [
            static fn () => self::over()->finishRound(), [],
        ]];

        yield 'finish a category that is over' => [FinishRefusal::CategoryOver, static function () : array {
            $t = Tournament::start(new Plan(
                new Category('young', new Round(new Group('A', ['a', 'b'], new RoundRobin()))),
                new Category('old', new Round(new Group('B', ['c', 'd'], new RoundRobin()))),
            )->withParallelCategories(), 1);
            $t = self::win($t, ['a', 'b'], 'A')->finishRound('young');

            return [static fn () => $t->finishRound('young'), ['category' => 'young']];
        }];

        yield 'finish a category that waits' => [FinishRefusal::CategoryWaits, static function () : array {
            $t = Tournament::start(new Plan(
                new Category('young', new Round(new Group('A', ['a', 'b'], new RoundRobin()))),
                new Category('old', new Round(new Group('B', ['c', 'd'], new RoundRobin()))),
            ), 1);

            return [static fn () => $t->finishRound('old'), ['category' => 'old']];
        }];

        yield 'finish with open games' => [FinishRefusal::OpenGames, static fn () : array => [
            static fn () => self::three()->finishRound(), ['openGames' => array_column(self::three()->games(), 'id')],
        ]];

        yield 'stop before a deciding game' => [FinishRefusal::DecidingGameOpen, static function () : array {
            $t = self::draws(self::three());
            $t = $t->addDecidingGame('A', ['a', 'b']);

            return [
                static fn () => $t->finishRound(cancelOpenGames: 'Dark.'),
                ['openGames' => ['A-4'], 'tie' => ['A', ['a', 'b', 'c']]],
            ];
        }];

        yield 'finish with a tie' => [FinishRefusal::Tie, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [Best::rank(1, $a), 'x'], new RoundRobin()))), 1);
            $t = self::draws($t, 'A');

            return [static fn () => $t->finishRound(), ['tie' => ['A', ['a', 'b']]]];
        }];

        yield 'finish with somebody in two groups' => [FinishRefusal::EntrantTwice, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($a),
                new Round(
                    new Group('K', [Best::rank(1, $a), 'x'], new RoundRobin()),
                    new Group('L', [Matching::all($a, Column::Wins->atLeast(1)), 'y'], new RoundRobin()),
                ),
            ), 1);
            $t = self::win($t, ['a', 'b'], 'A');

            return [static fn () => $t->finishRound(), ['groups' => ['K', 'L'], 'entrants' => ['a']]];
        }];

        yield 'finish with a rule that picks a stranger' => [FinishRefusal::ImpossibleSelection, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [self::stranger($a), 'x'], new RoundRobin()))), 1);
            $t = self::win($t, ['a', 'b']);

            return [static fn () => $t->finishRound(), ['groups' => ['L'], 'entrants' => ['nobody']]];
        }];

        yield 'finish with a group that cannot be paired' => [FinishRefusal::Pairing, static function () : array {
            $a = new Group('A', ['a', 'b', 'c', 'd'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($a),
                new Round(new Group('L', [Matching::all($a, Column::Games->atLeast(0))], new GamesPerEntrant(1, entrantsPerGame: 3))),
            ), 1);
            $t = self::win($t, ['a', 'b', 'c', 'd']);

            return [static fn () => $t->finishRound(), ['groups' => ['L']]];
        }];

        yield 'finish into too many games' => [FinishRefusal::TooManyGames, static function () : array {
            $d = new Group('D', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($d),
                new Round(
                    new Group('O', [Matching::all($d, Column::Games->atLeast(0))], new RoundRobin(Limits::PASSES)),
                    ...self::large(),
                ),
            ), 1);
            $t = self::win($t, ['a', 'b'], 'D');

            return [static fn () => $t->finishRound(), []];
        }];
    }

    /**
     * @return iterable<string,array{UnitEnum,Closure}>
     */
    private static function reopening() : iterable {
        yield 'reopen what was never finished' => [ReopenRefusal::NothingFinished, static fn () : array => [
            static fn () => self::three()->reopenRound(), [],
        ]];

        yield 'reopen a category that finished nothing' => [ReopenRefusal::NothingFinished, static function () : array {
            $t = Tournament::start(new Plan(
                new Category('young', new Round(new Group('A', ['a', 'b'], new RoundRobin()))),
            ), 1);

            return [static fn () => $t->reopenRound('young'), ['category' => 'young']];
        }];

        yield 'reopen under results' => [ReopenRefusal::LaterResults, static function () : array {
            $t = self::later();
            $t = self::win($t, ['a', 'b'])->finishRound();
            $t = $t->record('L-3', self::between($t, 'L-3'));

            return [static fn () => $t->reopenRound(), ['playedGames' => ['L-3']]];
        }];

        yield 'reopen under a finished category' => [ReopenRefusal::LaterRoundFinished, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Category('young', new Round($a)),
                new Category('old', new Round(new Group('B', [Best::rank(1, $a), 'x'], new RoundRobin()))),
            ), 1);
            $t = self::win($t, ['a', 'b'], 'A')->finishRound('young')->finishRound('old', cancelOpenGames: 'Dark.');

            return [static fn () => $t->reopenRound('young'), ['reopenFirst' => 'old']];
        }];

        yield 'reopen under deleted results' => [ReopenRefusal::DeletedResults, static function () : array {
            $t = self::later();
            $t = self::win($t, ['a', 'b'])->finishRound();
            $t = $t->record('L-3', self::between($t, 'L-3'));
            $t = $t->withdraw('x', Withdrawal::AllGamesDeleted);

            return [static fn () => $t->reopenRound(), ['playedGames' => ['L-3']]];
        }];

        yield 'reopen under points' => [ReopenRefusal::ChangedByHand, static function () : array {
            $t = self::later();
            $t = self::win($t, ['a', 'b'])->finishRound()->adjustPoints('L', 'x', 1, 'Fair play.');

            return [static fn () => $t->reopenRound(), ['adjustments' => [['L', 'x', 1]]]];
        }];

        yield 'reopen under a replacement' => [ReopenRefusal::EntrantTwice, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [Best::rank(1, $a), 'x'], new RoundRobin()))), 1);
            $t = self::win($t, ['a', 'b'])->finishRound()->replace('a', 'b', Replacement::StartsAtZero);

            return [static fn () => $t->reopenRound(), ['groups' => ['A', 'A'], 'entrants' => ['b']]];
        }];

        yield 'reopen under a late entrant who cannot be taken out' => [ReopenRefusal::LateEntrants, static function () : array {
            $a = new Group('A', ['a', 'b'], new RoundRobin());
            $l = new Group('L', [Best::rank(1, $a), 'x', 'y'], new RoundRobin());
            $t = Tournament::start(new Plan(
                new Round($a),
                new Round($l),
                new Round(new Group('M', [new Rest($l)], new GamesPerEntrant(2))),
            ), 1);
            $t = self::win($t, ['a', 'b'])->finishRound()->addLateEntrant('L', 'z');
            // Without the late entrant, M is paired anew, and it has no numbers left for that
            $state = $t->toState();
            $state['gameNumbers'] = [['group' => 'M', 'last' => Limits::GAME_NUMBER]];
            $t = Tournament::fromState($state);

            return [static fn () => $t->reopenRound(dropChanges: true), []];
        }];

        yield 'reopen into too many games' => [ReopenRefusal::TooManyGames, static function () : array {
            $t = Tournament::start(new Plan(
                new Category('one', new Round(new Group('D', ['a', 'b'], new RoundRobin()))),
                new Category('two', new Round(...self::large(), ...[new Group('S', ['x', 'y'], new RoundRobin())])),
            )->withParallelCategories(), 1);
            // The deciding game makes room when finishing removes it, and it's taken
            $t = $t->addDecidingGame('D', ['a', 'b']);
            $t = self::win($t, ['a', 'b'], 'D-1')->finishRound('one')->addGame('S', ['x', 'y']);

            return [static fn () => $t->reopenRound('one'), []];
        }];
    }

    /**
     * An own rule that's wrong: it picks somebody who isn't in its source group.
     */
    private static function stranger(Group $from) : ProgressionRule {
        return new class ($from) implements ProgressionRule {
            public function __construct(private readonly Group $from) {}

            public static function type() : string {
                return 'stranger';
            }

            public function toState() : array {
                return ['from' => $this->from->id];
            }

            public static function fromState(SavedState $state) : static {
                return new self($state->group('from'));
            }

            public function sources() : array {
                return [$this->from];
            }

            public function count() : int {
                return 1;
            }

            public function openSpot(int $number) : OpenSpot {
                return new OpenSpot($this->from);
            }

            public function select(Tables $tables) : array {
                return [new SimpleEntrant('nobody')];
            }
        };
    }

    /**
     * Groups that bring a tournament three games short of the most it can have.
     *
     * @return list<Group<int>>
     */
    private static function large() : array {
        $groups = [];
        foreach ([182, 182, 182, 34, 7, 2, 2] as $number => $size) {
            $groups[] = new Group(0 === $number ? 'A' : "A{$number}", range(1000 * $number + 1, 1000 * $number + $size), new RoundRobin());
        }

        return $groups;
    }

    /**
     * @return Tournament<SimpleEntrant> one game short of the most
     */
    private static function nearlyFull() : Tournament {
        return Tournament::start(new Plan(new Round(
            ...self::large(),
            ...[new Group('S', ['x', 'y'], new RoundRobin()), new Group('T', ['v', 'w'], new RoundRobin())],
        )), 1);
    }

    private static function three() : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c'], new RoundRobin()))), 1);
    }

    private static function five() : Tournament {
        return Tournament::start(new Plan(new Round(new Group('A', ['a', 'b', 'c', 'd', 'e'], new RoundRobin()))), 1);
    }

    private static function two() : Tournament {
        return Tournament::start(new Plan(new Round(
            new Group('A', ['a', 'b'], new RoundRobin()),
            new Group('B', ['c', 'd'], new RoundRobin()),
        )), 1);
    }

    private static function over() : Tournament {
        return self::win(self::three(), ['a', 'b', 'c'])->finishRound();
    }

    /**
     * Two entrants in a first round, and three who wait in group L for the second one.
     */
    private static function later() : Tournament {
        $a = new Group('A', ['a', 'b'], new RoundRobin());

        return Tournament::start(new Plan(new Round($a), new Round(new Group('L', ['x', 'y', Best::rank(1, $a)], new RoundRobin()))), 1);
    }

    /**
     * Two groups of one round, where a correction of the only game of A changes who moves on.
     *
     * @return array{Tournament,string} after the first round, and the id of the game
     */
    private static function decided() : array {
        $a = new Group('A', ['a', 'b'], new RoundRobin());
        $t = Tournament::start(new Plan(new Round($a), new Round(new Group('L', [Best::rank(1, $a), 'x'], new RoundRobin()))), 1);

        return [self::win($t, ['a', 'b'])->finishRound(), 'A-1'];
    }

    private static function numbersUsedUp(Tournament $tournament) : Tournament {
        $state = $tournament->toState();
        $state['gameNumbers'] = [['group' => 'A', 'last' => Limits::GAME_NUMBER]];

        return Tournament::fromState($state);
    }

    private static function gameOf(Tournament $tournament, string $entrant) : string {
        $game = array_find($tournament->games(), static fn (Game $game) : bool => in_array($entrant, self::ids($game->entrants), true));
        assert(null !== $game);

        return $game->id;
    }

    /**
     * A result of the game in which its first entrant won.
     */
    private static function between(Tournament $tournament, string $id) : Result {
        $game = array_find($tournament->games(), static fn (Game $game) : bool => $game->id === $id);
        assert(null !== $game);
        $scores = [];
        foreach (self::ids($game->entrants) as $place => $entrant) {
            $scores[$entrant] = 0 === $place ? 1 : 0;
        }

        return self::outcome($scores);
    }

    /**
     * Records the open games, or those of the group or the game, won by whoever comes first in the list.
     *
     * @param list<string> $strongest
     */
    private static function win(Tournament $tournament, array $strongest, ?string $of = null) : Tournament {
        foreach ($tournament->playableGames() as $game) {
            if (null !== $of && $game->group !== $of && $game->id !== $of) {
                continue;
            }
            $scores = [];
            foreach (self::ids($game->entrants) as $entrant) {
                $place = array_search($entrant, $strongest, true);
                $scores[$entrant] = false === $place ? 0 : count($strongest) - $place;
            }
            $tournament = $tournament->record($game->id, self::outcome($scores));
        }

        return $tournament;
    }

    private static function draws(Tournament $tournament, ?string $group = null) : Tournament {
        foreach ($tournament->openGames($group) as $game) {
            $tournament = $tournament->record($game->id, self::outcome(array_fill_keys(self::ids($game->entrants), 1)));
        }

        return $tournament;
    }

    /**
     * @param list<int|string> $ids
     *
     * @return list<int|string>
     */
    private static function sorted(array $ids) : array {
        sort($ids);

        return $ids;
    }

    /**
     * @param array<int|string,int> $scores
     */
    private static function outcome(array $scores) : Result {
        $singles = [];
        foreach ($scores as $id => $score) {
            $singles[] = new SingleResult((string) $id, $score);
        }

        return new Result(...$singles);
    }

    /**
     * @param array<object> $entrants
     *
     * @return list<int|string>
     */
    private static function ids(array $entrants) : array {
        return array_values(array_map(static fn (object $one) : int|string => $one instanceof Entrant ? $one->id() : 'open', $entrants));
    }

    /**
     * A property of an exception as ids.
     */
    private static function plain(mixed $value) : mixed {
        return match (true) {
            is_array($value)                  => array_map(self::plain(...), $value),
            $value instanceof Game            => $value->id,
            $value instanceof Category        => $value->id,
            $value instanceof Entrant         => $value->id(),
            $value instanceof Tie             => [$value->group, self::ids($value->entrants)],
            $value instanceof OrderByHand     => [$value->group, self::ids($value->entrants)],
            $value instanceof LateEntrant     => [$value->group, $value->entrant->id()],
            $value instanceof PointsAdjustment => [$value->group, $value->entrant->id(), $value->points],
            default                           => $value,
        };
    }
}
