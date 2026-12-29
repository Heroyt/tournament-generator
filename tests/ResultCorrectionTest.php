<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use TournamentGenerator\Group;
use TournamentGenerator\Team;

/**
 * @internal
 *
 * @coversNothing
 */
class ResultCorrectionTest extends TestCase
{
    public function testCorrectedResultReplacesTheOldOne() : void {
        $group = new Group('Group', 'g1');
        $winner = $group->team('Winner', 1);
        $loser = $group->team('Loser', 2);
        $game = $group->game([$winner, $loser]);

        $game->setResults([1 => 5, 2 => 3]);
        $game->setResults([1 => 2, 2 => 6]);

        self::assertSame([0, 2, 0, 1], $this->stats($winner));
        self::assertSame([3, 6, 1, 0], $this->stats($loser));
        self::assertSame(2, $game->getWin());
    }

    public function testCorrectionBetweenDrawAndWin() : void {
        $group = new Group('Group', 'g1');
        $first = $group->team('First', 1);
        $second = $group->team('Second', 2);
        $game = $group->game([$first, $second]);

        $game->setResults([1 => 4, 2 => 4]);
        $game->setResults([1 => 4, 2 => 1]);
        self::assertSame([], $game->getDraw());
        self::assertSame([3, 4, 1, 0], $this->stats($first));

        $game->setResults([1 => 4, 2 => 4]);
        self::assertNull($game->getWin());
        self::assertNull($game->getLoss());
        self::assertSame([1, 4, 0, 0], $this->stats($first));
        self::assertSame([1, 4, 0, 0], $this->stats($second));
    }

    public function testResetGameHasNoOutcome() : void {
        $group = new Group('Group', 'g1');
        $group->setInGame(4);
        $teams = [];
        foreach ([1, 2, 3, 4] as $id) {
            $teams[] = $group->team('Team ' . $id, $id);
        }
        $game = $group->game($teams);

        $game->setResults([1 => 4, 2 => 3, 3 => 2, 4 => 1]);
        $game->resetResults();

        self::assertFalse($game->isPlayed());
        self::assertNull($game->getWin());
        self::assertNull($game->getSecond());
        self::assertNull($game->getThird());
        self::assertNull($game->getLoss());
        foreach ($teams as $team) {
            self::assertSame([0, 0, 0, 0], $this->stats($team));
        }
    }

    public function testNumericStringIdsGetResults() : void {
        $group = new Group('Group', 'g1');
        $winner = $group->team('Winner', '22');
        $loser = $group->team('Loser', '7');
        $game = $group->game([$winner, $loser]);

        $game->setResults(['22' => 5, '7' => 3]);
        $game->setResults(['22' => 6, '7' => 3]);

        self::assertSame([3, 6, 1, 0], $this->stats($winner));
        self::assertSame([0, 3, 0, 1], $this->stats($loser));
    }

    public function testAddingTeamAgainKeepsItsResults() : void {
        $group = new Group('Group', 'g1');
        $winner = $group->team('Winner', 1);
        $loser = $group->team('Loser', 2);
        $group->game([$winner, $loser])->setResults([1 => 5, 2 => 3]);

        $group->addTeam($winner, $loser);

        self::assertSame([3, 5, 1, 0], $this->stats($winner));
        self::assertSame([0, 3, 0, 1], $this->stats($loser));
    }

    public function testOtherGroupWithTheSameIdStartsEmpty() : void {
        $group = new Group('Group', 'g1');
        $winner = $group->team('Winner', 1);
        $loser = $group->team('Loser', 2);
        $group->game([$winner, $loser])->setResults([1 => 5, 2 => 3]);

        $other = new Group('Other', 'g1');
        $other->addTeam($winner);

        self::assertSame($other, $winner->groupResults['g1']['group']);
        self::assertSame(0, $winner->groupResults['g1']['points']);
    }

    /**
     * @return array{int, int, int, int} Points, score, wins and losses, after checking that the totals agree
     */
    private function stats(Team $team) : array {
        $results = $team->groupResults['g1'];
        self::assertSame($results['points'], $team->getSumPoints());
        self::assertSame($results['score'], $team->getSumScore());

        return [$results['points'], $results['score'], $results['wins'], $results['losses']];
    }
}
