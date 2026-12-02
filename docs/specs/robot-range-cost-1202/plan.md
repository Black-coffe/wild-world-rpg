# Robot explorer: distance cost for a far coordinates launch (plan)
**Shipped:** 2026-12-02, df87778c
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/robot-range-cost-1202` · **Approved:** «Одобряю (Рекомендую)», 2026-12-02

## Goal
Today `/startrobotexplorer x=..,y=..` (StartrobotexplorerCommand) launches at once from base or comm-tower coverage
with no distance cost. Add a pure range calculator in RobotService (d, share, allowed), make the command show a preview
with «✅ Запустить» / «✖️ Отмена» buttons instead of launching, move the launch into a confirm callback action that
re-validates and stores d/share in task_settings, apply share in CompleteRobotExplorationHandler, add four GameSettings.

## Assumptions
- Chebyshev distance, matching CommunicationTowerCoverageService. Reference = player's cell at the command/confirm time
  (confirm recomputes from the current cell).
- Confirm callback carries robot id and target in callback_data (≤64 bytes), e.g. `robotRangeGo_<robotId>_<x>_<y>`;
  registered in Config\CallbackRoutes. Cancel just edits the message.
- The robot is bot-only (no /play launch). No new table/column → no WipeManifest change; game_settings is KEEP.
- Hours 6×level stay as they are (hardcoded hours are a separate defect, not this work).
- Guide: yes — one sentence in «Роботы и дроны» (far coordinates open fewer cells, beyond a limit no launch). Tip: yes —
  new idempotent seed tip about distance, no numbers.
- Goes live: local merge → push develop (owner's word) → preprod parity → Tier-3 webhook smoke near/far/beyond → prod tag.

## Stories
- [x] S1 Range calculator, settings, share applied on completion - asks: 1, 4, 5, 6
  - files: app/Services/Player/RobotService.php, app/TaskHandlers/CompleteRobotExplorationHandler.php,
    app/Database/Migrations/2026-12-02-120000_SeedRobotExplorationRangeSettings.php, tests/unit or tests/database for RobotService range,
    tests/database/RobotExplorationPatchTest.php, vault tech-writing notes
  - test first: share(d) at 0, 10, 11, 80, 150 → 1, 1, ~0.994, ~0.55, 0.10; allowed(151)=false; enabled=false → share 1 and allowed;
    task with stored share 0.5 and N=100 on clean ground opens 50 and the message says the road ate 50%; task without share opens N.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/RobotExplorationPatchTest.php` + the new RobotService test, phpstan, php -l
- [x] S2 Preview + confirm flow for the coordinates launch; road/on-site hours; min 1 cell; launch_cell test; neutral wording - asks: 2, 3, 7, 10
  - files: app/Controllers/Telegram/Commands/StartrobotexplorerCommand.php, new confirm action under
    app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/, app/Config/CallbackRoutes.php,
    StartRobotExplorationAction.php (launchSettings builder + neutral null wording),
    app/TaskHandlers/CompleteRobotExplorationHandler.php (result: «в пути X ч, на месте Y ч», at least 1 cell), tests, vault notes
  - S1 contract: task_settings keys RobotService::TASK_RANGE_SHARE / TASK_RANGE_DISTANCE; calculator launchDistance(), rangeShare(), rangeAllowed(), rangeEnabled().
  - test first: preview text for d=80 names distance, X%, ≈M из N and has both buttons; d=200 → refusal text, no task row,
    durability unchanged; confirm callback creates the task with d/share in task_settings; confirm re-checks range;
    launchSettings() writes launch_cell; confirmation without launch_cell has no «точки запуска».
  - check: the new test files + `tests/unit/Config` callback-route tests, phpstan
  - outside: app/Services/Player/RobotService.php — explorationPlannedCells / rangeCells (min 1) / rangeHours /
    formatHours: one helper for the preview's «≈M из N», «в пути / на месте» and the completion, so the screen and
    the result cannot drift.
  - outside: app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/SetCoordinatesRobotExplorerAction.php —
    its prompt promised «как только отправишь команду, робот будет запущен»; now the command shows a preview first.
  - outside: phpstan-baseline.neon — the command's launch code moved out, its baseline entries no longer match (shrunk).
- [x] S3 Guide line and tip - asks: 8
  - files: app/Services/Onboarding/GuideCatalog.php, app/Database/Migrations/2026-12-02-120100_SeedRobotRangeTip.php, guide/tip test
  - test first: guide section mentions the distance rule; tip seed idempotent.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Onboarding/RobotExplorerPatchGuideTipTest.php`
  - outside: tests/database/RobotExplorationPatchTest.php — the tip seed's idempotency needs game_tips; this file already
    builds it from migrations and holds the spec's prefix-uniqueness check (SeedRobotRangeTip added there).
  - outside: mmorpg-vault/tech-writing/services/GuideCatalog.md — tech-writing note for the GuideCatalog change (ADR-009).

## Test command
`vendor/bin/phpunit --no-coverage --no-progress <file>`; full suite in the ten parts of `CLAUDE.md ## Команды`.

## Descoped
(none)

## Follow-up (review round 1 minors, owner merged as is 2026-12-02)
- Tier-3 checklist: besides near / far / beyond, tap «🚀 Разведать вокруг» and check `character_tasks.task_settings`
  has `launch_cell` = the character's `cell_number` (the test covers only the builder, not the tap).
- Confirm fingerprint is distance + robot id only: a workshop level or range setting change between preview and tap
  launches with other hours / «≈M» than shown. Fix: put hours and `open` in callback data and compare; test: preview
  at L1, set L2, tap old button → no task, fresh preview.
- Tier-3 2026-12-02: «264 клеток» fixed in 6a951b0c (RobotService::cellsWord, Fable PASS). Same class left:
  CompleteRobotExplorationHandler «только N из M запланированных» (M = 21 → «запланированной»), and «N клеток» in
  RecceDroneAction.php:156, DroneScoutCraftedListAction.php:110, VehicleScreenRenderer.php:98.
