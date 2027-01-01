# Tournament Generator

The language for describing, scheduling and scoring a tournament of almost any shape.

## Structure

**Entrant**:
A team or a single player taking part. It can be an object of the application, and the library only looks at its id.
_Avoid_: Team, player, participant

**Group**:
A set of entrants who play one or more games among themselves and share one table.
_Avoid_: Stage, pool, bracket

**Round**:
Groups that are played in the same part of a category, in parallel or taking turns. A round starts only when the round before it is finished.
_Avoid_: Stage, phase

**Category**:
A part of a tournament with its own rounds, for example beginners and advanced. Its entrants can move on to another category.
_Avoid_: Division, league

**Plan**:
The description of what will be played: categories, rounds, groups and their rules, without games or results.
_Avoid_: Setup, template

**Tournament**:
A plan that has started, with its games and results. It covers all categories of one event, for example one day of play.
_Avoid_: Competition, event

**Preset**:
A ready-made arrangement of ordinary rounds, groups and progressions, for example single elimination.
_Avoid_: Template, format

## Play

**Pairing**:
What decides who plays whom in a group, for example everyone against everyone.
_Avoid_: Format, group type

**Seeding**:
The order of the entrants in a group, strongest first.
_Avoid_: Ranking

**Game**:
A single match between two or more entrants of a group.
_Avoid_: Match

**Timeline**:
When the games are played, in minutes from the start and one game after another. It knows no clock and no courts.
_Avoid_: Schedule, timetable

**Bye**:
A round in which an entrant has no opponent. It is not a game.
_Avoid_: Skip, free win

**Position**:
Where an entrant finished in one game. Entrants who share a position drew.
_Avoid_: Place, rank

**Score**:
What an entrant achieved in one game, as a whole number. Positions can be worked out from scores, but a game can also have positions without scores.
_Avoid_: Points

**Points**:
What an entrant earns in a table for the position in a game, as a whole number.
_Avoid_: Score

**Shared position**:
A position that several entrants of one game have, and the points it earns each of them.

**Result**:
How a game ended: a position for every entrant, with or without their scores. A game with a result is played, one without is open.

## Tables

**Table**:
The ranking of entrants over one group, or over any chosen groups.
_Avoid_: Standings, leaderboard

**Ranking rule**:
What decides the order in a table, for example points or the direct encounter. Several rules apply one after another.
_Avoid_: Tie-break, sorter

**Rank**:
Where an entrant stands in a table. In a single game it is the position.
_Avoid_: Place

**Tie**:
Entrants whom no ranking rule could separate.
_Avoid_: Draw

## Moving on

**Progression**:
The move of entrants from one or more groups into a group of a later round, in the same or another category.
_Avoid_: Advancement, promotion

**Progression rule**:
What decides which entrants a progression moves, for example the first two or everyone with two wins.
_Avoid_: Filter

**Open spot**:
A spot in a group whose entrant isn't known yet, because it depends on another group.
_Avoid_: Placeholder, blank team

**Finishing a round**:
The explicit step that closes a round and moves its entrants on.

**Reopening a round**:
The step back that undoes finishing the last round, as long as nothing later has been played.

**Stopping a round**:
Finishing a round while games are still open: they're cancelled in the same step.
_Avoid_: Aborting, closing early

**Skipped group**:
A group with a condition that wasn't met, so its games are never played. The second final of double elimination is one when the first final decides everything.

## Changes

**Correction**:
A new result for a game that already had one.

**Withdrawal**:
An entrant leaves the tournament for good and can't move on anymore.
_Avoid_: Dropout, forfeit

**Replacement**:
Another entrant takes over a spot.
_Avoid_: Substitution

**Late entrant**:
An entrant who joins a group of a round that has already started.

**Cancelled game**:
A game that won't be played. It counts for nobody.
_Avoid_: Deleted game, skipped game

**Playing fewer**, **playing more**:
Who has fewer or more games in a group than is due there, for example because a game was cancelled or added.

**Decided without being played**:
A game that a withdrawal decided: the one who's left wins, without a score.
_Avoid_: Forfeit, walkover

**Added game**:
A game the organiser adds to a group by hand. It counts in the table like every other game.
_Avoid_: Extra game

**Adjustment**:
Points the organiser adds to an entrant in a group or takes away, with a reason, for example as a penalty.
_Avoid_: Penalty, bonus

**Change**:
Something the organiser did by hand to a running tournament. The log of changes lists those that still apply, in the order of time.
_Avoid_: Event, action, history

**Difference from the tables**:
A group whose entrants aren't those the tables say, after a correction that kept the later rounds.

**Refusal**:
Why something can't be done, with a case to match on and the ids it's about, so that an application can say it in its own words.
_Avoid_: Error code
