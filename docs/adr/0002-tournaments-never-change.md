# Tournaments are objects that never change

Recording or correcting a result returns a new tournament and leaves the old one as it is. In 0.x, points, wins and placeholders were changed in place, so a simulation left traces in the real tournament, and a corrected result counted twice. Now only decisions and results are stored, and tables are calculated from them.

## Consequences

Forgetting to use the returned object loses the change. The methods are marked `#[\NoDiscard]`, so PHP 8.5 and newer warn about that. PHP 8.4, the minimum, stays silent.
