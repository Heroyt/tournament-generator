<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * When the games of a tournament are played, in minutes from its start, and what that means for every entrant, see
 * Tournament::timeline().
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of its entrants
 */
final readonly class Timeline
{
    /**
     * @internal a tournament gives its timeline
     *
     * @param list<TimelineGame<OpenSpot|TEntrant>> $games    those that take time, in the order of the games
     * @param list<TimelineEntrant<TEntrant>>       $entrants those who play in one of them, in the order of their first
     *                                                        game
     * @param int                                   $minutes  when the last game ends, 0 without games: the same as
     *                                                        Tournament::totalMinutes()
     */
    public function __construct(public array $games, public array $entrants, public int $minutes) {}

    /**
     * @return null|TimelineEntrant<TEntrant> null for who plays in none of the games
     */
    public function entrant(Entrant|int|string $entrant) : ?TimelineEntrant {
        // As in the whole library, 7 and "7" are the same id
        $id = (string) ($entrant instanceof Entrant ? $entrant->id() : $entrant);

        return array_find($this->entrants, static fn (TimelineEntrant $one) : bool => (string) $one->entrant->id() === $id);
    }
}
