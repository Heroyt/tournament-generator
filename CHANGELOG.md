# Changelog

## 1.0.0-alpha.1 (unreleased)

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
