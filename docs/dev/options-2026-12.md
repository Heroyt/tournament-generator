# Options for the major release

Goes with `survey-2026-12.md`. **Questions 1 to 8 were decided on 29 December 2026, all as recommended.** The fix of question 2 is released as 0.5.6 and 0.6.1. Questions 9 to 12 were decided on 30 December in `design-1.0.md`, which counts wherever the two differ. The new code samples are sketches: they show how the library would feel to use, none of it exists, and every name can change.

| | Question | Recommendation |
|---|---|---|
| 1 | Repair the core or redesign it? | Redesign with unchangeable objects |
| 2 | A small fix for today's users first? | Yes, for 0.5 and 0.6 |
| 3 | Version and packages? | 1.0.0 with the core only, adapters as separate packages |
| 4 | Where do the docs live? | Built and published by GitHub Actions |
| 5 | Can the findings be public? | Yes, after the import fix is released |
| 6 | Which of the two generators stays? | This library |
| 7 | May code from the other library be used here? | Yes, if you release those parts under MIT |
| 8 | Minimum PHP version? | 8.4, tested on 8.4, 8.5 and 8.6 |

Questions 1 and 6 decide the most, so they come first in the design session. Questions 9 to 12 at the end belong into that session too.

## 1. Repair the core or redesign it?

**A. Repair.** Same classes, bugs fixed one by one.

```php
$tournament = new Tournament('Cup');
$group = $tournament->round('Groups')->group('A');
$red = $group->team('Red', 'red');
$blue = $group->team('Blue', 'blue');
$group->genGames();

$group->getGames()[0]->setResults(['red' => 5, 'blue' => 3]);
$group->getGames()[0]->setResults(['red' => 3, 'blue' => 5]); // fixed: replaces the first result

$table = $group->getTeams(true);
```

Existing users change little. The parallel statistics, the side effects and the placeholders with borrowed ids remain, and so does the risk of new bugs of the same kind.

**B. New core, objects that change.** Results are stored once, tables are calculated from them.

```php
$tournament = Tournament::start($plan, seed: 2027);

$tournament->record('A-1', Result::scores(['red' => 5, 'blue' => 3]));
$tournament->record('A-1', Result::scores(['red' => 3, 'blue' => 5])); // replaces the first result

$table = $tournament->standings('A');
```

This feels familiar in PHP. A simulation must copy the tournament first, or it leaves traces in the real one, as it does today.

**C. New core, objects that never change.** The same, but every change returns a new tournament.

```php
$tournament = Tournament::start($plan, seed: 2027);

$tournament = $tournament->record('A-1', Result::scores(['red' => 5, 'blue' => 3]));
$corrected = $tournament->record('A-1', Result::scores(['red' => 3, 'blue' => 5]));

$preview = new Simulation(seed: 7)->playRest($tournament); // $tournament is untouched
```

A simulation, a preview or an undo can't damage the real tournament. The catch: forgetting `$tournament =` loses the change. PHP 8.5 and later warn about that when the method is marked `#[\NoDiscard]`; 8.4 accepts the mark and stays silent.

**Recommendation: C.** It removes the cause of H1, H3, H6 and H9 instead of the single bugs. The proven algorithms move over: round robin, ordering, brackets.

## 2. A small fix for today's users first?

The worst bugs are also in v0.5.5, the version most people install: 264 installs in the last month, against 136 for v0.6.0-alpha.

**A. No fix.** Everybody waits for the major version. No extra work, but issues #3 and #8 stay open.

**B. A small fix.** The fix changes a few lines in three files and nothing in the public methods. It makes the proofs for H1, H2, H7b, H9 and M6 pass, and all 511 existing tests still pass. The core of it:

```php
public function setResults(array $results = []) : Game {
    if (0 !== count($this->results)) { // was: 0 ===
        $this->resetResults();
    }
    // …
}

public function getTeam(int|string $id) : ?Team {
    // "22" and 22 are the same team
    return array_find($this->teams, static fn (Team $team) : bool => (string) $team->getId() === (string) $id);
}
```

**C. A larger fix** that also covers the second final, export and import, and splitting. These need more changes and new decisions, in code that a redesign replaces.

**Recommendation: B**, released as 0.5.6 and 0.6.1. The 0.5 version supports PHP 8.0, so it needs a loop instead of `array_find()`.

One effect to mention in the release notes: anyone who corrected results by hand to work around H1 gets different numbers.

## 3. Version and packages?

**A. 1.0.0 with the core only.** Adapters follow in their own repositories.

```json
{ "require": { "heroyt/tournament-generator": "^1.0" } }
```

```json
{ "require": { "heroyt/tournament-generator-laravel": "^1.0" } }
```

**B. One repository, several packages.** Core and adapters are developed together and split automatically for Packagist. Changes across packages are easy, but releases need more tooling.

**C. One package with everything.** The adapters are in it and wake up when the framework is installed.

```json
{
    "require": { "php": ">=8.4" },
    "suggest": { "illuminate/support": "Needed for the Laravel adapter" }
}
```

Easy to install, but every framework release concerns the core, and its tests need all frameworks.

**Recommendation: A.** With one maintainer and no adapter yet, it's the least work. Moving to B later stays possible. Pre-releases (`1.0.0-alpha.1`) let a consuming application start early.

## 4. Where do the docs live?

Today GitHub Pages publishes the whole `docs/` folder of `master`, and Read the Docs builds the wiki.

**A. GitHub Actions builds one site**: the handwritten guide, with the API reference under `/api`. Nothing generated is tracked, and `docs/` is free for decisions and notes that aren't published.

```yaml
jobs:
  docs:
    runs-on: ubuntu-latest
    permissions: { contents: read, pages: write, id-token: write }
    environment: github-pages
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.4', tools: phpDocumentor }
      - run: pip install mkdocs && mkdocs build --site-dir site
      - run: phpDocumentor run -d src -t site/api
      - uses: actions/upload-pages-artifact@v5
        with: { path: site }
      - uses: actions/deploy-pages@v5
```

**B. A `gh-pages` branch** with the generated files. It needs no change in how Pages works, but the generated files stay in the repository.

**C. Keep Read the Docs for the guide** and use Pages only for the API. Existing links stay valid, but there are still two sites to look after.

**Recommendation: A.** You'd switch the Pages source to "GitHub Actions" in the repository settings. Doxygen and its config can go. The workflow above is a sketch and hasn't been run. The old Read the Docs address needs a pointer to the new site.

## 5. Can the findings be public?

The one sensitive point is H7. An import file can name any class, and the library creates an object of it:

```php
Importer::import(['tournament' => ['type' => 'Any\Class\Without\Arguments']]);
```

The danger is small: the constructor gets no input from the file, and the import fails right afterwards. It still shouldn't be published before there is a fix.

**A. Fix first, then publish** everything, together with 0.5.6 and 0.6.1.

**B. Publish now without H7**, and add it later.

**C. Never publish the findings**, only the issues and the changelog.

**Recommendation: A.** The findings explain to users why the major version breaks so much.

## 6. Which of the two generators stays?

Your other library has a newer version of this generator: with seeds, without global state, and with fairer free rounds in single elimination. No application uses it yet.

**A. This library.** It takes over the improvements, and the other library uses it.

```php
// in the other library
final readonly class GeneratedSchedule implements Schedule
{
    public static function for(Competition $competition) : self {
        return new self(Tournament::start($competition->toPlan(), $competition->seed)->games());
    }
}
```

**B. The other library.** This one becomes a thin layer over it, or is retired. Its public users would then depend on a library made for something else, under the GPL.

**C. Both stay**, checked against the same recorded examples. Every fix is needed twice.

**Recommendation: A.** The other library's extra rules (its own aggregates, origin of a competition) stay there, and only the calculation comes here.

## 7. May code from the other library be used here?

This library is MIT, the other one GPL-3.0-or-later. GPL code can't simply be moved into an MIT library without the copyright holder's permission.

**A. You release those parts under MIT.** As the author you can, if nobody else holds rights in them, for example an employer or client. A line in the commit is enough to document it:

```text
Bracket and ordering code taken over from my own library,
released here under the MIT licence by its author.
```

**B. Write it anew** from the public descriptions of the algorithms, without looking at the GPL code. Clean, but slower.

**C. Change this library to the GPL.** Existing versions stay MIT, but many users couldn't take the new one.

**Recommendation: A.** Until you say yes, no code is copied.

## 8. Minimum PHP version?

PHP 8.4 gets security fixes until the end of 2028, but its active support ends on 31 December 2026. For 8.5 the dates are one year later.

**A. PHP 8.4**, tested on 8.4, 8.5 and 8.6. A changed copy is written by hand:

```php
public function withSeed(int $seed) : self {
    return new self($this->groups, $seed);
}
```

**B. PHP 8.5.** Copies are shorter, and the warning about lost return values always works:

```php
#[\NoDiscard]
public function withSeed(int $seed) : self {
    return clone($this, ['seed' => $seed]);
}
```

**Recommendation: A.** The gain of 8.5 is convenience inside the library, and the warning works for users on 8.5 anyway. Someone who needs PHP 8.5 can use the library either way. If 1.0 takes until late 2027, B becomes the better choice.

## For the design session

These follow from the needs of the consuming application.

### 9. How are open places described?

"Winner of group A" is a team with a borrowed id today.

**A. A place as its own object:**

```php
$plan = new Plan()
    ->group('A', ['red', 'blue', 'green'], new RoundRobin())
    ->group('B', ['gold', 'gray', 'pink'], new RoundRobin())
    ->group('final', [Place::in('A', 1), Place::in('B', 1)], new RoundRobin());
```

**B. Short text:** `'A:1'` instead of `Place::in('A', 1)`. Shorter, but it can clash with a team id, and typos show up late.

**C. Separate rules**, as today: `$groupA->progression($final, 0, 1)`. Familiar, but the final itself doesn't show who plays in it.

**Recommendation: A.** The place keeps its identity after the team is known, so a stored schedule never needs matching by order.

### 10. What if N games per team don't work out evenly?

5 teams with 3 games each need 15 places, and pairs always fill an even number.

**A. Someone plays one game fewer, and the result says who:**

```php
$schedule = new GamesPerTeam(3)->schedule(['a', 'b', 'c', 'd', 'e'], seed: 2027);

count($schedule->games);    // 7
$schedule->fewerGames;      // ['e'], drawn with the seed
```

**B. Someone plays one game more:** 8 games, one team with 4.

**C. Refuse**, and name the numbers that work: 2 or 4 games each.

**Recommendation: A** as the default, as the consuming application asks for. C could be an option for strict competitions.

### 11. How do teams with different numbers of games compare?

Example with 3 points for a win and 1 for a draw:

| Team | Games | Points | Points per game |
|---|---:|---:|---:|
| a | 3 | 7 | 2.33 |
| b | 3 | 6 | 2.00 |
| e | 2 | 6 | 3.00 |

**A. Points per game:** e, a, b. Fair on average, but e wins with less proof.

**B. Total points:** a, then b and e level. Simple, but e never had the chance for more.

**C. A chosen order of rules**, with points per game as the default first rule when the numbers differ:

```php
$ranking = new Ranking(Rule::pointsPerGame(), Rule::scorePerGame(), Rule::headToHead(), Rule::draw(seed: 2027));

$tournament->standings('A', $ranking);
```

**Recommendation: C.** The same ranking is used for the table and for who advances. A tie that no rule breaks is reported as a tie, never decided silently.

### 12. What happens to later games when an early result is corrected?

**A. The library reports the effect, the application decides:**

```php
$correction = $tournament->correct('A-3', Result::scores(['red' => 1, 'blue' => 4]));

$correction->changedPlaces; // [Place::in('A', 1)]: red → blue
$correction->playedGames;   // ['final-1'], already played with red

$tournament = $correction->apply(keepPlayed: true);
```

**B. Later places change by themselves**, and games already played with the wrong team lose their result.

**C. Refuse** a correction once a later game was played.

**Recommendation: A.** Only people at the event can decide whether a final is played again.
