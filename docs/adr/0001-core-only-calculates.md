# The core only calculates

The core gets plain data and returns plain data. It has no runtime dependencies and knows no database, clock, framework or screen, and it knows entrants only by their ids. Storage, real start times and output stay in the application. Framework support comes as separate packages, so that the needs of one framework never shape the core.
