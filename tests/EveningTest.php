<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\AddedDecidingGame;
use TournamentGenerator\AddedGame;
use TournamentGenerator\CancelledGame;
use TournamentGenerator\Change;
use TournamentGenerator\CorrectedResult;
use TournamentGenerator\Entrant;
use TournamentGenerator\Exception\CannotFinishRoundException;
use TournamentGenerator\Exception\FinishRefusal;
use TournamentGenerator\Game;
use TournamentGenerator\Group;
use TournamentGenerator\LateEntrant;
use TournamentGenerator\LaterRounds;
use TournamentGenerator\MovedGame;
use TournamentGenerator\OrderByHand;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Plan;
use TournamentGenerator\PlanChange;
use TournamentGenerator\PointsAdjustment;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\ReplacedEntrant;
use TournamentGenerator\Result;
use TournamentGenerator\Round;
use TournamentGenerator\SingleResult;
use TournamentGenerator\TableRow;
use TournamentGenerator\Tournament;
use TournamentGenerator\WithdrawnEntrant;

/**
 * One evening in a hall, on which something goes wrong at every step. The tournament is saved after every change and
 * everything goes on with what was loaded, as in an application that answers one request at a time.
 *
 * Seven teams, three in a game and the higher score wins. Everyone is to play three games, the best three play a final.
 *
 * @internal
 */
#[CoversNothing]
final class EveningTest extends TestCase
{
    public function testAnEveningOnWhichEverythingGoesWrong() : void {
        $evening = new Group('evening', ['Foxes', 'Bears', 'Owls', 'Wolves', 'Hawks', 'Lynxes', 'Otters'], new GamesPerEntrant(3, entrantsPerGame: 3));
        $final = new Group('final', [new Best(3, from: $evening)], new RoundRobin(entrantsPerGame: 3));
        $tonight = self::saved(Tournament::start(new Plan(new Round($evening), new Round($final)), seed: 2027));

        self::assertSame(['evening-1', 'evening-2', 'evening-3', 'evening-4', 'evening-5', 'evening-6', 'evening-7'], self::gameIds($tonight->playableGames()));

        // 18:00 The first game goes well
        $tonight = self::play($tonight, 'evening-1', ['Foxes' => 8, 'Bears' => 5, 'Otters' => 2]);

        // 18:10 Martens arrive late. They get three games, and nothing that was planned is lost
        $tonight = self::saved($tonight->addLateEntrant('evening', 'Martens'));
        self::assertSame(
            ['evening-1', 'evening-2', 'evening-3', 'evening-9', 'evening-4', 'evening-10', 'evening-5', 'evening-6', 'evening-8', 'evening-7'],
            self::gameIds($tonight->games('evening')),
        );

        // 18:15 The hall is booked for longer than thought: the final is played twice
        $tonight = self::saved($tonight->changePlan($tonight->plan->withGroup($tonight->plan->group('final')->with(pairing: new RoundRobin(2, entrantsPerGame: 3)))));
        self::assertSame(['final-1', 'final-2'], self::gameIds($tonight->games('final')));

        // 18:20 Otters say they're leaving, turn back at the door, and leave after all
        $tonight = self::saved($tonight->withdraw('Otters'));
        $tonight = self::saved($tonight->restoreEntrant('Otters'));
        $tonight = self::saved($tonight->withdraw('Otters'));
        self::assertSame(['Otters'], self::names($tonight->game('evening-5')->withdrawn));
        self::assertContains('evening-5', self::gameIds($tonight->playableGames()), 'The other two still play.');

        // 18:30 The sheet of the second game has the scores of the wrong teams
        $tonight = self::play($tonight, 'evening-2', ['Foxes' => 4, 'Owls' => 7, 'Wolves' => 6]);
        $tonight = self::play($tonight, 'evening-2', ['Foxes' => 7, 'Owls' => 4, 'Wolves' => 6]);
        self::assertSame(1, $tonight->result('evening-2')?->position('Foxes'));

        // 18:40 The power fails, and comes back
        $tonight = self::saved($tonight->cancelGame('evening-3', 'The power failed.'));
        self::assertNotContains('evening-3', self::gameIds($tonight->playableGames()));
        $tonight = self::saved($tonight->restoreGame('evening-3'));

        // 18:45 Hawks are seen playing with four, the referee takes a point
        $tonight = self::saved($tonight->adjustPoints('evening', 'Hawks', -1, 'Played with four.'));

        // 18:50 Lynxes have a train to catch, their game moves forward
        $tonight = self::saved($tonight->moveGame('evening-10', before: 'evening-3'));
        self::assertSame('evening-10', $tonight->playableGames()[0]->id);

        // 18:55 The Bears' only keeper is hurt, Badgers take over their place and their points
        $tonight = self::saved($tonight->replace('Bears', 'Badgers'));
        self::assertSame(['Foxes', 'Badgers', 'Otters'], self::names($tonight->game('evening-1')->entrants));

        $tonight = self::play($tonight, 'evening-10', ['Wolves' => 10, 'Lynxes' => 3, 'Martens' => 1]);
        $tonight = self::play($tonight, 'evening-3', ['Badgers' => 12, 'Owls' => 5, 'Lynxes' => 3]);
        $tonight = self::play($tonight, 'evening-9', ['Badgers' => 10, 'Martens' => 1]);
        $tonight = self::play($tonight, 'evening-4', ['Foxes' => 7, 'Hawks' => 6, 'Lynxes' => 3]);
        $tonight = self::play($tonight, 'evening-5', ['Hawks' => 6, 'Owls' => 5]);
        $tonight = self::play($tonight, 'evening-6', ['Wolves' => 4, 'Lynxes' => 3]);
        $tonight = self::play($tonight, 'evening-8', ['Foxes' => 7, 'Hawks' => 8, 'Martens' => 1]);

        // 20:00 Hawks show the fourth one was a substitute waiting: the point is given back
        [$penalty] = array_values(array_filter($tonight->changes(), static fn (Change $change) : bool => $change instanceof PointsAdjustment));
        self::assertInstanceOf(PointsAdjustment::class, $penalty);
        $tonight = self::saved($tonight->removeAdjustment($penalty));
        self::assertSame(
            ['Foxes' => 11, 'Badgers' => 8, 'Wolves' => 8, 'Hawks' => 8, 'Owls' => 4, 'Lynxes' => 4, 'Martens' => 2, 'Otters' => 0],
            self::points($tonight, 'evening'),
        );

        // 20:05 One game is left and there's no time for it. Stopping the round is refused, as two teams are level for
        // the last place in the final
        self::assertRefusedToFinish($tonight, null, FinishRefusal::OpenGames);
        $refused = self::assertRefusedToFinish($tonight, 'The hall closes.', FinishRefusal::Tie);
        self::assertSame(['Wolves', 'Hawks'], self::names($refused->tie->entrants ?? []));

        // 20:10 One more short game decides it, and the round is stopped
        $tonight = self::saved($tonight->addDecidingGame('evening', ['Wolves', 'Hawks']));
        $tonight = self::play($tonight, 'evening-11', ['Wolves' => 3, 'Hawks' => 1]);
        $tonight = self::saved($tonight->finishRound(cancelOpenGames: 'The hall closes.'));
        self::assertSame(['Foxes', 'Badgers', 'Wolves'], self::names($tonight->game('final-1')->entrants));

        // 20:12 Too early: the last game is still being played on the small court
        $tonight = self::saved($tonight->reopenRound());
        self::assertSame(['evening-7'], self::gameIds($tonight->playableGames()));
        // 20:15 It isn't after all, and the round is stopped again
        $tonight = self::saved($tonight->finishRound(cancelOpenGames: 'The hall closes.'));

        // 20:25 The final is drawn and on the wall, then the sheet of the last game turns up: it was played
        $sheet = new Result(new SingleResult('Badgers', score: 5), new SingleResult('Wolves', score: 2), new SingleResult('Hawks', score: 9));
        $preview = $tonight->correction('evening-7', $sheet);
        self::assertTrue($preview->needsChoice());
        self::assertSame(
            ['Badgers to Hawks', 'Wolves to Badgers'],
            array_map(static fn ($spot) : string => "{$spot->out?->id()} to {$spot->in?->id()}", $preview->spotChanges),
        );
        // The organiser reads it and clicks, and the next request applies what was shown
        $again = $tonight->correction('evening-7', $sheet);
        self::assertSame($preview->fingerprint(), $again->fingerprint());
        $tonight = self::saved($tonight->correct($again, LaterRounds::MoveEntrants));
        self::assertSame(['Foxes', 'Hawks', 'Badgers'], self::names($tonight->game('final-1')->entrants));
        self::assertSame(['final-1', 'final-2'], self::gameIds($tonight->playableGames()));

        // 20:35 The first final is written down in the wrong order, and erased
        $tonight = self::play($tonight, 'final-1', ['Foxes' => 2, 'Hawks' => 5, 'Badgers' => 3]);
        $tonight = self::saved($tonight->removeResult('final-1'));
        self::assertSame([], $tonight->playedGames('final'));
        $tonight = self::play($tonight, 'final-1', ['Foxes' => 5, 'Hawks' => 2, 'Badgers' => 3]);

        // 20:45 The lights go out for good, the second final isn't played and the first one counts
        $tonight = self::saved($tonight->cancelGame('final-2', 'The lights went out.'));
        $tonight = self::saved($tonight->finishRound());

        self::assertTrue($tonight->isOver());
        self::assertSame(['Foxes', 'Badgers', 'Hawks'], self::names(array_column($tonight->table('final')->rows, 'entrant')));
        self::assertSame(
            ['Foxes', 'Badgers', 'Hawks', 'Wolves', 'Owls', 'Lynxes', 'Martens', 'Otters'],
            self::names(array_column($tonight->tableOver()->rows, 'entrant')),
        );
        self::assertSame(
            [
                'Martens came late',
                'plan changed: final',
                'Otters left',
                'evening-10 moved forward',
                'Badgers play for Bears',
                'evening-11 decided between level teams',
                'evening-7 corrected',
                'final-2 cancelled: The lights went out.',
            ],
            array_map(self::story(...), $tonight->changes()),
        );
    }

    /**
     * The tournament as the next request gets it. Saving it again gives the same.
     */
    private static function saved(Tournament $tournament) : Tournament {
        $json = json_encode($tournament->toState(), JSON_THROW_ON_ERROR);
        $loaded = Tournament::fromState(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($json, json_encode($loaded->toState(), JSON_THROW_ON_ERROR));

        return $loaded;
    }

    /**
     * @param array<string,int> $scores
     */
    private static function play(Tournament $tournament, string $game, array $scores) : Tournament {
        $results = [];
        foreach ($scores as $team => $score) {
            $results[] = new SingleResult($team, score: $score);
        }

        return self::saved($tournament->record($game, new Result(...$results)));
    }

    private static function assertRefusedToFinish(Tournament $tournament, ?string $cancelOpenGames, FinishRefusal $refusal) : CannotFinishRoundException {
        try {
            $finished = $tournament->finishRound(cancelOpenGames: $cancelOpenGames);
        } catch (CannotFinishRoundException $e) {
            self::assertSame($refusal, $e->refusal);

            return $e;
        }
        self::fail('The round was finished: ' . implode(', ', self::gameIds($finished->games())));
    }

    private static function story(Change $change) : string {
        return match (true) {
            $change instanceof LateEntrant       => "{$change->entrant->id()} came late",
            $change instanceof PlanChange        => 'plan changed: ' . implode(', ', $change->changedGroups),
            $change instanceof WithdrawnEntrant  => "{$change->entrant->id()} left",
            $change instanceof MovedGame         => "{$change->game->id} moved forward",
            $change instanceof ReplacedEntrant   => "{$change->by->id()} play for {$change->entrant->id()}",
            $change instanceof AddedDecidingGame => "{$change->game->id} decided between level teams",
            $change instanceof CorrectedResult   => "{$change->game->id} corrected",
            $change instanceof CancelledGame     => "{$change->game->id} cancelled: {$change->reason}",
            $change instanceof AddedGame         => "{$change->game->id} added",
            $change instanceof OrderByHand       => "order by hand: {$change->reason}",
            $change instanceof PointsAdjustment  => "points: {$change->reason}",
        };
    }

    /**
     * @return array<string,int> the points of each team in the table of the group, best first
     */
    private static function points(Tournament $tournament, string $group) : array {
        return array_combine(
            array_map(static fn (TableRow $row) : string => (string) $row->entrant->id(), $tournament->table($group)->rows),
            array_map(static fn (TableRow $row) : int => $row->points, $tournament->table($group)->rows),
        );
    }

    /**
     * @param array<Entrant|object> $entrants
     *
     * @return list<string>
     */
    private static function names(array $entrants) : array {
        $names = [];
        foreach ($entrants as $entrant) {
            self::assertInstanceOf(Entrant::class, $entrant);
            $names[] = (string) $entrant->id();
        }

        return $names;
    }

    /**
     * @param list<Game> $games
     *
     * @return list<string>
     */
    private static function gameIds(array $games) : array {
        return array_column($games, 'id');
    }
}
