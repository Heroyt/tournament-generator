# HTML output

The library doesn't draw brackets or tables, and it doesn't ship HTML templates.

## Why this is out of scope

The library calculates: who plays whom, in which order, and who advances. How that looks depends on the application, its design, its template engine and its language. A built-in template would fit few of them, and every change to it would need a release of the library.

All the data for a page is available. A plain list takes a few lines:

```php
foreach ($tournament->getRounds() as $round) {
    echo '<h2>', htmlspecialchars($round->getName()), '</h2>';
    foreach ($round->getGames() as $game) {
        $names = array_map(fn ($team) => htmlspecialchars($team->getName()), $game->getTeams());
        echo '<p>', implode(' - ', $names), '</p>';
    }
}
```

For a drawn bracket, pass the same data to a JavaScript bracket library.

## Prior requests

- #5: "Tournament template (php + html)"
