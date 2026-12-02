# Robot-scout discovered cells do not show on the map (plan)
**Shipped:** 2026-12-02, 0527e086
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/scout-map-reveal-1202` · **Approved:** «Одобряю (Рекомендую)» + «Окно вокруг игрока (Рекомендую)», 2026-12-02

## Goal
The robot explorer's "random" launch walks a snake from the player east to the map edge and back, so N new cells
form a 1-cell line hundreds of cells away — invisible on the 12×12 map. The coordinates launch grows a circle but
counts already-explored cells, so it can print 720 while adding almost nothing (and its per-ring bounding-box
query grows without bound). Replace both with one routine: rings outward from a centre (player's cell or the
given point), skip explored cells, count only rows inserted, stop at N new cells or a GameSettings radius cap.
Report the real number and the centre. Rename the "random" button and fix its description. Guide + tip.

## Assumptions
- Root cause verified by reading `app/TaskHandlers/CompleteRobotExplorationHandler.php:181-421`; no DB check of the
  owner's character (local MySQL was down during recon). The map readers (`LiveMapService`, `ExploredMapService`)
  read the same `explored_cells` by `character_id`/`cell_number` and need no change.
- Cells already opened by past snake runs stay as they are (no data repair).
- New key `robots.exploration.max_radius` (int, default 60, soft 30..100, hard 10..300) seeded by an idempotent
  migration, read through `RobotService` with fallback. A 60-radius disk holds ~11k cells, well above the current
  max N; the bounding box is fetched once (≤121×121 rows) and processed in memory, explored set preloaded once.
- Cells within a ring are taken nearest-first (sorted by distance), so a partial ring is still compact.
- `game_settings` is already KEEP in `WipeManifest`; no new table/column → no WipeManifest change.
- The robot is Telegram-only (no `/play` launch path found by grep), so the button/text change is bot-only; the
  web map already reads the same table and benefits automatically.
- Guide verdict: yes — one sentence in the "🤖 Роботы и дроны" section (`GuideCatalog.php:712-717`): the explorer
  opens a patch around you or around chosen coordinates. No numbers.
- Tips verdict: yes — idempotent seed migration `*SeedRobotExplorerPatchTip.php`, category of the existing robot
  tips (builder checks the ENUM), Robi's tone, no balance numbers.
- Goes live: merge to `develop` locally only; push/deploy/tag only on the owner's word. Tier-3 smoke on preprod
  (launch robot, see the patch on the map) before the prod tag.

## Stories
- [x] S1 Ring reveal around a centre, honest count, radius cap - asks: 1, 2, 3, 4, 5, 6
  - outside: phpstan-baseline.neon — the handler's legacy ignore entries no longer matched after the snake/circle
    code was removed; baseline regenerated, the diff only drops this handler's 24 entries.
  - files: app/TaskHandlers/CompleteRobotExplorationHandler.php, app/Services/Player/RobotService.php,
    app/Database/Migrations/2026-12-02-100300_SeedRobotExplorationMaxRadius.php (review round 1: renamed from
    100000, a prefix FixDraftCartHonestMinusText already holds; default 70, soft 40..100, hard 10..150),
    tests/database/RobotExplorationPatchTest.php, mmorpg-vault/tech-writing/tasks/CompleteRobotExplorationHandler.md,
    mmorpg-vault/tech-writing/services/RobotService.md (if present)
  - test first: DB test with a small map; (a) no-coordinates launch: player at (50,50) with an explored 5×5 block
    around → inserted rows == number in the message, all new cells within the smallest radius that fits them,
    none on the far row (fails today: snake runs east along y=50); (b) coordinates launch over fully explored ground
    with a small cap → 0 rows, message says nearby is already explored (fails today: reports N); (c) the cap key
    bounds the radius.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/RobotExplorationPatchTest.php tests/database/WebOnlyCharacterWorkerTest.php tests/database/RobotServiceTest.php` and phpstan, `php -l` of the migration
- [x] S2 Button, robot screen text, guide line, tip - asks: 7, 8
  - outside: app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/StartRobotExplorationAction.php — the
    launch confirmation said «(рандомная точка)», the same random-point promise ask 7 removes; now «(разведка вокруг
    тебя)», plus two code comments. Its note `RobotExplorationStart.md` is the activator's note too.
  - files: app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/RobotExplorerActivator.php,
    app/Services/Onboarding/GuideCatalog.php, app/Database/Migrations/2026-12-02-100100_SeedRobotExplorerPatchTip.php,
    tests for the guide/tip if the project has a pattern for them, tech-writing note of the activator
  - test first: none: text-only change; existing guide/tip coverage tests must stay green.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/[!S]* tests/unit/S[!e]*` and phpstan, `php -l` of the migration

- [x] S3 Explored-map picture: fixed window around the player - asks: 9
  - files: app/Services/World/ExploredMapService.php, the action/caption that sends it (ExploredMapAction and the /play
    renderer if it uses the service), app/Services/Player/RobotService.php or a World settings reader,
    app/Database/Migrations/2026-12-02-100200_SeedExploredMapWindowSize.php, tests/database/ExploredMapWindowTest.php,
    tech-writing notes ExploredMapService.md, ExploredMapAction.md
  - test first: DB test — player at (100,100), a few cells around and a 1-cell line out to x=999; the rendered window
    is the configured square around the player (cells outside it not drawn), total count in caption = all rows
    (fails today: box spans to x=999). Window clamps at map edges. Key `explored_map.window_size` (int, default 200,
    soft 100..300, hard 30..1000), SQL range filter on x/y, not loading all rows.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/ExploredMapWindowTest.php tests/unit/World/ExploredMapTest.php` and phpstan, `php -l` of the migration

## Test command
`vendor/bin/phpunit --no-coverage --no-progress <file>`; full suite in the ten parts of `CLAUDE.md ## Команды`.

## Descoped
(none)
