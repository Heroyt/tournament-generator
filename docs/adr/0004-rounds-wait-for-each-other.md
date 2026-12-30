# A round waits for the whole round before it

A group starts only when every group of the round before is finished, even if its own entrants are known earlier. The application finishes a round with one explicit call, and only then do entrants move on. Until that call, results can be corrected without any effect on later rounds.

## Considered Options

A group could wait only for the groups its entrants come from. That saves time at an event, but the state is harder to follow, and a correction could reach games that have already started. Entrants who should move on early belong into a category of their own.
