# Changelog

## 1.0.0-alpha.2 (unreleased)

The day of an event: somebody comes late or goes home, a game can't be played, a result was written down wrong, the plan has to change. The organiser changes the running tournament and it stays correct. The readme shows how in [The day of the event](readme.md#the-day-of-the-event).

### What breaks for code written for alpha 1

Check these if your application was written for alpha 1.

**Saved states**

- States of alpha 1 load, and are saved in a new format from then on, which alpha 1 can't load.
- Loading with entrant objects takes all of them or none. If an entrant of the state isn't among the passed ones, loading is refused, `InvalidStateException::$missingEntrants` has the missing ids. Alpha 1 made them simple entrants.
- `Tournament::fromState()` takes whatever `json_decode()` gives: something that isn't an array throws `InvalidStateException`, not a `TypeError`.

**Games, results and tables**

- `games()` can have cancelled games, and games that a withdrawal decided or left unplayed. `openGames()`, `playableGames()` and `totalMinutes()` leave them out, so a game without a result isn't necessarily open: see `Game::$cancelReason` and `Game::$absence`.
- A game that a withdrawal decided has a result and is among `playedGames()`, although nobody played it: positions only, no scores. A result can have scores for some only: whoever had withdrawn is in it, last and without one. Leave them out of a result you record.
- `TableRow::$separatedBy` can be a `Departure`, and `TableRow` has more properties and constructor arguments. `TableRow::$games` counts games decided without being played.
- A new tournament can order its games differently, where somebody played three games in a row that could be avoided: everyone against everyone of three entrants in several passes, everyone plays N games with three entrants, and games of three or more entrants. Saved tournaments keep their order.

**Refusals**

- "Everyone plays 1 game" is refused if somebody would play no game at all, for example five entrants with three in one game. Finishing a round is refused if an open group comes out like that.
- A value in the entrant list of a group that is neither an entrant nor an id throws `InvalidPlanException`, not a `TypeError`.
- `addDecidingGame()` for a game of more entrants than the group has points for throws `InvalidSettlementException`, not `InvalidPlanException`.
- The exceptions of the library take more constructor arguments. This matters only if your application creates them.
- Messages show text ids with quotes and whole-number ids without, game ids too: `Game 'A-1'`. Don't rely on the texts, match on `$refusal`.

**Static analysis**

- PHPStan now knows the class of your entrants in the plan, tables, games, changes and corrections, also after `changePlan()`: `Tournament<Team>`, `Table<Team>`, `Game<Team>`, without any annotation. A check like `instanceof Team` or `allEntrantsKnown()` that you needed before may be reported as always true, remove it.

### What's new

**A game can't be played, or another one is wanted**

- `cancelGame($game, reason: …)` cancels a game of a current round: it takes no result and counts for nobody, and `restoreGame()` brings it back until the round is finished. `cancelledGames()` lists them.
- `finishRound(cancelOpenGames: …)` stops a round early: its open games are cancelled and the round is finished in one step. A tie that decides who moves on is never skipped.
- `addGame('A', ['red', 'blue'])` adds a game that counts in the table, also with another number of entrants if the group's points allow it. `removeGame()` takes it back while it has no result. Games added by hand, deciding ones too, stay with their entrants when a correction changes places, and are otherwise dropped and listed with what the correction does.
- `moveGame($game, before: $other)` moves a game that hasn't been played, and the move is kept when games are ordered anew. `movedGamesNotCounting()` lists those that can't be kept.
- `adjustPoints('A', $team, -3, reason: …)` adds or takes points in a group, `removeAdjustment()` takes that back. Tables count them and show them in `TableRow::$adjustment`.
- `playingFewer()` and `playingMore()` say who has fewer or more games than everyone was to play.

**Somebody comes late, leaves or is replaced**

- `addLateEntrant('A', $team)` lets an entrant join a group of a current round: it gets its games, and those that exist keep their ids, results and order. `removeLateEntrant()` undoes it while it has no result. A pairing of your own has to implement `Pairing\JoinablePairing` for this.
- `withdraw($team)` takes an entrant out of the whole tournament. Open games are lost, unplayed or all of its games deleted, as you choose with `Withdrawal`. It can't move on, the next in the table does. `restoreEntrant()` undoes it as long as no game was played without it. In tables it comes after those it's level with. Progression rules, also your own, get the tables without those who left, so a group of a later round can have fewer entrants or no games.
- `replace($old, $new)` lets another one take over every spot, with the results or starting at zero (`Replacement`). Replacing the new one by the old one takes it back. One that starts at zero and was made by mistake is taken back after removing, with `removeResult()`, the results of the games that stayed with the old one, and recording them again.
- Tables say who has withdrawn and who came in for whom, games who doesn't play them (`Game::$absence`, `Game::$withdrawn`).

**A result or a round was wrong**

- `reopenRound()` steps back to a round that was finished too early, as long as nothing after it has a result. What was done by hand in a later round is only dropped if you say so.
- `correction($game, $result)` says what another result of a finished round would change in all later rounds and categories, without changing anything, and `correct()` applies it: moving the entrants, or keeping the later rounds as they were played (`LaterRounds`). `differencesFromTables()` then says where they differ from the tables. `Correction::fingerprint()` lets you show the effect on one page and apply it after a click.

**What's ahead changes**

- `changePlan($plan)` changes groups, rules, entrants, settings and whole rounds and categories that haven't started. Make the new plan from `$tournament->plan`.
- `Plan::group($id)` and `Group::with(…)` change one setting of a group, `Plan::withoutParallelCategories()` runs categories one after another again.

**Planning and points**

- `new Points(sharedPosition: SharedPosition::Best)` gives everybody the points of a shared position, 3, 2, 2 instead of 3, 1, 1. The average, rounded up, stays the default.
- `timeline(perGame: 15, …)` says when every game starts and ends, and for every entrant when they first play, when they're done, their longest wait and most games in a row.
- `GamesPerEntrant::mostThatFit(60, entrants: 7, perGame: 15)` says how many games everyone can play in the time there is.

**Reading it back, and refusals in your own language**

- `changes()` lists everything that was done by hand and still applies, in the order of time, one class for each kind, all of them a `Change`. A `match` over them is complete for PHPStan; a method of your own takes `AnyChange<Team>`.
- `finishedRounds()` says for every finished round who moved on from where to where, `ordersByHand()` the orders set by hand, `currentRoundNumber()` which round is being played.
- `game($id)` gives one game.
- Every refusal an organiser can cause has a `$refusal` to match on and the ids that belong to it, so you can show it in your own words.

### Saved states

From this version on, every 1.x version loads the states of all earlier ones, also of the alphas. An older version can't load a newer state, and editing the array by hand isn't supported. See [Saved states](readme.md#saved-states).

### What's still missing

- Presets: single and double elimination, "2 rounds to groups" and Swiss system.
- Conditions for groups, so no skipped groups.
- Simulation.
- The guide and the upgrade guide from 0.x.

### Known limits

- If several rules of one round take from the same groups and many entrants are level, settling the ties can take several orders by hand. In rare plans of this kind, the refusal keeps naming ties without reaching an end. `DrawingByLot` as the last ranking rule avoids it.
- `changePlan()` only changes what hasn't started. Categories that run in parallel can run one after another again only while that leaves every started round started, so usually not before all but the last of them are over.
- Who plays in a game can't be changed: cancel it and add another one.
- A late entrant joins a current round. For a later round, change the plan.
- A deciding game can't be played in a finished round: reopen the round instead of settling a correction with one.
- A round finished with alpha 1 can be reopened, but a deciding game that finishing removed doesn't come back, and the games can be ordered otherwise than before.
- For PHPStan, a `match` over the kinds of a change is only complete with the type `AnyChange<Team>`, not with `Change<Team>`.
- A timeline knows no courts: one game after another.

## 1.0.0-alpha.1 (2027-01-01)

The first alpha of a new core. **Code written for 0.x doesn't run on it**, and it doesn't read exports of 0.x. Names can still change before 1.0.0.

Needs PHP 8.4 or newer and nothing else.

### What it can do

- A plan of rounds and groups, optionally in categories that run one after another or in parallel and can take entrants from each other.
- Entrants are objects of your application with an id, or plain ids. The order in a group is the seeding; helpers split it over several groups or shuffle it.
- Pairings: everyone against everyone, also several times, and everyone plays N games. Games have two or more entrants.
- One order of all games, in which groups take turns and entrants get rest, and how long it takes.
- Results with scores, positions or both, also with the lowest score winning. Points can be set for each group.
- Tables of a group and over any chosen groups, with ranking rules to choose from.
- Progression rules: by rank, the best across several groups, by condition and the rest. Games of later rounds have open spots until the entrants are known.
- Finishing a round. A tie that decides who moves on is settled by deciding games or by an order by hand.
- Saving and loading as plain data.
- Your own pairings, progression rules, ranking rules and orders of games.

### What's still missing

- Presets: single and double elimination, "2 rounds to groups" and Swiss system.
- Conditions for groups, so no skipped groups.
- Withdrawals and replacements.
- Changes to a running tournament, apart from results, deciding games and orders by hand in the current round.
- Corrections in finished rounds.
- Simulation.
- The guide and the upgrade guide from 0.x.

### Known limits

- If several rules of one round take from the same groups and many entrants are level, settling the ties can take several orders by hand. In rare plans of this kind, the refusal keeps naming ties without reaching an end. `DrawingByLot` as the last ranking rule avoids it.
