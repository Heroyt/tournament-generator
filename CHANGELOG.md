# Changelog

## 1.0.0-alpha.2 (unreleased)

### What it can do

- A group can be set to give everybody the points of a shared position, with `new Points(sharedPosition: SharedPosition::Best)`: 3, 2, 2 instead of 3, 1, 1 if two of three share the last one. The average, rounded up, stays the default, and a draw of two still earns the draw value.
- A game of the current round that won't be played can be cancelled with `cancelGame($game, reason: 'The power failed.')`. It takes no result and counts for nobody, keeps its id and place, and `restoreGame($game)` brings it back until the round is finished. `cancelledGames()` lists them, `Game::$cancelReason` says why.
- A round can be stopped early: `finishRound(cancelOpenGames: 'The hall closes.')` cancels its open games and finishes it in one step. A tie that decides who moves on is refused as before, also if only the cancelled games left it, and a deciding game that's still needed is never skipped this way.
- The organiser can add a game between entrants of a group of a current round, `addGame('A', ['red', 'blue'])`. It counts in the table like every other game, unlike a deciding game, gets a new id and is played last. It can have another number of entrants than the other games if the group's points allow it. `removeGame()` takes an added game without a result back out. Who plays in a game can't be changed: cancel it and add another one.
- A game that hasn't been played can be moved before another one or to the end with `moveGame($game, before: $other)`, also in a later round, but never in front of a game its round waits for. Where the tournament orders games anew, after finishing or reopening a round, the moves are repeated. No rest between games is kept for moved games. `movedGamesNotCounting()` lists the games whose move can't be repeated anymore. An `InvalidGameChangeException` says why a game can't be added, removed or moved, its `$refusal` is a `GameChangeRefusal`.
- A round that was finished too early can be reopened with `reopenRound()`, as long as nothing after it has a result: results, cancelled games, orders by hand and open spots are as before, and finishing it again with the same results gives the same games with the same ids. One round after another goes back to the first, also when the tournament is over. With categories in parallel, name the category: `reopenRound('young')`. What was done by hand in a later round is never dropped silently: reopening is refused and names it, and `reopenRound(dropChanges: true)` drops it. A `CannotReopenRoundException` says what's in the way.
- An entrant who arrives late can join a group of a current round with `addEntrant('A', $team)`, as its weakest seed. With everyone against everyone it gets a game against every other, as often as the others meet; with everyone plays N games it gets N games, and the others in them play one more if nobody played one fewer. Games that exist keep their ids, results and order, and the new ones are spread over the rest of the round. Later groups that take a rest get one more too. `removeLateEntrant()` undoes it as long as the newcomer has no result. An `InvalidLineupChangeException` says why somebody can't join or leave, its `$refusal` is a `LineupRefusal`.
- `playingMore()` lists who has more games in a group than due: those who got one more because of a late entrant, and those given games with `addGame()`.
- An entrant who goes home withdraws with `withdraw($team)`: from the whole tournament, so from every current round and every later one it has a fixed spot in. By default its open games are lost, the opponents win without a score, and in games of three or more the others still play and it's last. `Withdrawal::AllGamesDeleted` deletes all its games, the played ones too, also for the others in games of three or more; `Withdrawal::OpenGamesUnplayed` leaves the open ones out. Games in finished rounds stay. It can't move on, the next in the table does, and where nobody is left for a place, the place stays empty. `restoreEntrant($team)` undoes it until a round with it is finished or a game was played without it.
- Another entrant takes over with `replace($old, $new)`: every spot in current and later rounds, with the results, ids and order of games as they were. With `Replacement::StartsAtZero` the games already played stay with the old one, which stays in the table with them, and the new one gets the open ones. Finished tables still show the old one, but the spot that moved on is the new one's. An `InvalidLineupChangeException` says why somebody can't withdraw, come back or be replaced, its `$group` is null for what concerns the whole tournament.
- Tables say who has withdrawn (`TableRow::$withdrawn`) and who came in for whom (`$replaces`, `$replacedBy`), and games whether they're played: `Game::$absence` and `Game::$withdrawn`.
- A result of a finished round can be corrected. `correction($game, $result)` first says what that would do, without changing anything: who would move into which spot instead of whom, which played games would lose their results, what was done by hand in later rounds that would be dropped, and which rounds wouldn't be finished anymore, through all later rounds and categories. `correct($correction, LaterRounds::MoveEntrants)` moves the entrants, games between the same entrants keep their results. `LaterRounds::Keep` leaves the later rounds as they were played and corrects only the table; `differencesFromTables()` then lists the later groups whose entrants differ from the tables. Where nothing changes for later rounds, `correct($correction)` is enough. With `null` as the result and a reason, a game that wasn't played after all is cancelled, and a cancelled game can get a result. A tie that decides who moves on is settled with `$correction->settle()` first; for a deciding game, reopen the round instead. To show the effect on one page and apply it after a click, calculate it again and compare `$correction->fingerprint()`. An `InvalidCorrectionException` says why something can't be corrected, its `$refusal` is a `CorrectionRefusal`.
- What hasn't started can be changed with `changePlan($plan)`: groups, rules, entrants and settings can be changed, added and removed, and whole rounds and categories, also another round when the tournament is over. Make the new plan from `$tournament->plan` with `withGroup($group)`, which replaces the group with the same id, and `withRounds(...)`, which keeps the settings: `$tournament->changePlan($tournament->plan->withGroup(new Group('C', $entrants, new RoundRobin(2))))`. Every started group has to stay as it is. Groups are recognised by their ids, and a rule finds the group it takes from by id, so rules of groups that don't change need no rebuilding. New rules take from finished rounds at once. The order of games can always change, parallel categories as long as every started round stays started, and the ranking rules of the plan until a round is finished. Of the games of later rounds, those between the same spots keep their ids, and ids of removed games are never used again. Moves of games that go are named and only dropped with `changePlan($plan, dropChanges: true)`. Nobody who has withdrawn or been replaced gets a new spot. Reopening a round afterwards keeps the changed plan. An `InvalidPlanChangeException` says why a plan is refused, its `$refusal` is a `PlanChangeRefusal`.
- Points can be added to an entrant in a group of a current round, or taken with a number below zero: `adjustPoints('A', $team, -3, reason: 'Late.')`, and taken back with `removeAdjustment()`. Tables count them in `TableRow::$points` and show them in `$adjustment`, also in tables over several groups, for progression rules and in ties. They're no game: points per game divides them by the games like all points. Whoever takes over the results of an entrant gets them too. In a finished round, reopen it first; `reopenRound()` drops those of later rounds only with `dropChanges: true`. An `InvalidPointsAdjustmentException` says why they can't be added, its `$refusal` is a `PointsRefusal`.
- `changes()` lists the changes of the plan (`PlanChange`) and the points added or taken (`PointsAdjustment`) in the order of time.

### What your application may notice

- The saved state has version 2. States of alpha 1 load and are saved as version 2 from then on, which alpha 1 can't load. A state of a newer version than the library knows is refused with a message that says to update the library.
- In the saved state, the list `ordersByHand` is now `changes`: everything that was done by hand, in the order of time, each entry with its kind in `change` (`orderByHand`, `decidingGame`, `cancellation`). Alpha 1 didn't keep the order between deciding games and orders by hand, so converted states list the deciding games first. This matters only if your application reads the state itself.
- In the saved state, a finished round also has `cancelled`, `removed` and `order`, what reopening it needs. The change of a deciding game that finishing removed as not needed stays in `changes`. A round finished with alpha 1 can be reopened too, but a deciding game that finishing removed doesn't come back, and the games can get another order than they had before it was finished.
- `Game::$added` says whether a game was added with `addGame()`. Added games can make the numbers of games in a group differ: the default ranking counts points per game, but with `TotalPoints` those with more games are ahead. `playingFewer()` compares with the games the pairing gives, so adding a game doesn't make the others play fewer, and an added one makes up for a missing one.
- In the saved state, `changes` also has `addedGame` and `movedGame` entries. A `CannotReopenRoundException` has `$addedGames` and `$movedGames` too.
- The refusals of `record()`, `removeResult()`, `cancelGame()` and `restoreGame()` in a finished round, and of `reopenRound()` while later games have results, now end with how to correct a result with `correction()`.
- After a correction that kept the later rounds, a table over several rounds still ranks by how far entrants really got.
- In the saved state, `changes` also has `correction` entries.
- A pairing of your own has to implement `Pairing\JoinablePairing` so that somebody can join its groups late. Without it, joining is refused. A later group that gets one more entrant is simply paired again with its `games()`.
- In the saved state, `changes` also has `lateEntrant` entries, and `$tournament->plan` of a tournament with late entrants counts them: its groups' `entrants` are still those of the plan you started with. Load late entrants' objects with the others. A `CannotReopenRoundException` has `$lateEntrants` too.
- With `GamesPerEntrant`, `playingFewer()` never lists more than those with fewer than the games everyone was to play, also after late entrants gave others more.
- `games()` also gives cancelled games. `openGames()`, `playableGames()`, `totalMinutes()` and `playingFewer()` leave them out, so a game without a result isn't necessarily open: check `Game::$cancelReason`.
- A new tournament can order its games differently than with alpha 1, where somebody played three games in a row that could be avoided: everyone against everyone of three entrants in several passes, everyone plays N games with three entrants, and games of three or more entrants. Saved tournaments keep their order. Groups that are still open get their games in the new order.
- Loading with entrant objects takes all of them or none. If an entrant of the state isn't among the passed ones, loading is refused; `InvalidStateException::$missingEntrants` has the missing ids. Alpha 1 made them simple entrants.
- "Everyone plays 1 game" is refused if somebody would play no game at all, for example five entrants with three in one game. In a running tournament, finishing a round is refused if an open group comes out like that.
- Messages show text ids with quotes and whole-number ids without, game ids too: `Game 'A-1'`.
- A value in the entrant list of a group that is neither an entrant nor an id throws `InvalidPlanException`, not a `TypeError`.
- The refusals of a tie across groups and of entrants of several groups in one group say how to order them by hand.
- PHPStan knows the class of your entrants in tables and games, without any annotation: `Tournament<Team>`, `Table<Team>`, `Game<Team>`. Only the games of `games()` and `openGames()` can have open spots. A check like `instanceof Team`, `instanceof Entrant` or `allEntrantsKnown()` that you needed before may now be reported as always true, remove it.
- `Tournament::fromState()` takes what `json_decode()` gives. Something that isn't an array throws `InvalidStateException`, not a `TypeError`.
- A game that a withdrawal decided has a `result()` and is among `playedGames()`, although nobody played it: positions only, no scores. `openGames()`, `playableGames()` and `totalMinutes()` leave out decided and unplayed games, `games()` keeps them and drops deleted ones.
- A result the tournament gives can have scores for some only: whoever had withdrawn is in it, last and without one. Leave them out of the result you record. A game of three or more with an empty place is between those who are there.
- A tournament with a withdrawal can move fewer entrants than a rule takes, and a group of a later round can stay without games or have one entrant only. Progression rules, also your own, get the tables of their source groups without those who left, ranked as if those had never been there. An open group whose pairing doesn't fit the smaller number is refused when the round before is finished, as before.
- In a table, somebody who left comes after those it's level with, and `TableRow::$separatedBy` is a `Departure` then. `TableRow::$games` counts games decided without being played, `$withoutPlay` says how many of them the entrant didn't play. `ScorePerGame` leaves those out of the average, so nobody's is worse for an opponent who left, and `TotalScore` compares per game played as soon as one of the level entrants has such a game.
- In the saved state, `changes` also has `withdrawal` and `replacement` entries, and a result has `absent`, the places in the game of those who didn't play it, if there are any. Load the objects of those who came in with the others.
- In the saved state, `changes` also has `planChange` and `points` entries, and `gameNumbers` can have entries with `removed` for groups the plan doesn't have anymore. The saved plan is the changed one. Pass an object for every entrant of the state, also for those who have left and lost their spot with a change.
- A progression rule finds its source group in the plan by its id. A plan with a rule that holds another object of a group with the same id was refused before and is taken now.
- `CannotReopenRoundException` and `Correction` have `$adjustments` too.
- `$tournament->plan` is typed as `Plan` of your entrants.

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
