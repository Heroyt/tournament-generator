# Entrants are objects of the application, identified by an id

An application passes its own objects as entrants, for example its teams. They implement a small interface with one method that gives their id, and games, tables and results give the same objects back. Two objects with the same id are the same entrant, because after loading a tournament, or in the next request, a team is a new object. The core only ever looks at the id, so names and other data stay in the application.

A plain id is accepted wherever an entrant is given and becomes a simple built-in entrant. A result is given as one object per entrant, not as an array with ids as keys: PHP turns the key "22" into 22, which made results fail in 0.x.

## Consequences

A saved tournament holds only ids. The application passes its objects when it loads one. Without any objects, all entrants come back as simple entrants with their ids. If objects are passed and one is missing, loading is refused and names the id: otherwise a deleted or renumbered team would only show up much later, as an object of the wrong class.
