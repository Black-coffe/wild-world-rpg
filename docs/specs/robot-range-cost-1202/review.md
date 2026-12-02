# Review - robot-range-cost-1202

## Round 1 - 2026-12-02 - head 756ad7a5e53516e0801a10fd5142332a58d0f79a

```
VERDICT: PASS
TESTS: vendor/bin/phpunit --no-coverage --no-progress, full suite in the ten parts of CLAUDE.md -> pass, 5508 tests (unit1 1998, unit2 1659, db1 305, db2 249, db3 251, db4 289, db5 158, db8 91, db6 311, db7 197). First unit2 run had 2 errors in CancelQueuedCraftConditionalDeleteTest ("Table 'wildworld_tests.telegram_users' doesn't exist"), a file and area the branch does not touch; the file alone and a full unit2 rerun both pass. The four branch test files alone: 42 tests, pass. phpstan: no errors. php -l on both new migrations: clean.

## Asks
1. delivered: Chebyshev distance from the player's current cell, linear share with floor, floor(N × share) — app/Services/Player/RobotService.php:133, :143, :185; applied at app/TaskHandlers/CompleteRobotExplorationHandler.php:122
2. delivered: beyond range_max the command and the confirm both refuse with reason, distance and allowed range, before any task or durability write — app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/RobotRangeLaunchAction.php:244, :320
3. delivered: the command only shows the preview (distance, X%, «≈M из N», two buttons); the confirm re-runs the same plan() under a per-character lock — RobotRangeLaunchAction.php:77, :151, :290; app/Controllers/Telegram/Commands/StartrobotexplorerCommand.php:107
4. delivered: range_distance and range_share are written at launch, completion reads the stored share and falls back to 1.0; the «around» launch is a pure refactor — RobotRangeLaunchAction.php:109; CompleteRobotExplorationHandler.php:403
5. delivered: the result names the distance, the % eaten and «план — M вместо N» when share < 1 — CompleteRobotExplorationHandler.php:366
6. delivered: four settings with rationale/effect/above/below and soft/hard bounds; range_enabled=false gives share 1 and no cap — app/Database/Migrations/2026-12-02-120000_SeedRobotExplorationRangeSettings.php:24; RobotService.php:102, :163
7. partly: neutral wording is done (app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/StartRobotExplorationAction.php:296); the launch_cell test covers only the extracted builder, not the launch — tests/unit/Services/Onboarding/RobotExplorerPatchGuideTipTest.php:116
8. delivered: both verdicts are «да» and ship here — guide line at app/Services/Onboarding/GuideCatalog.php:720, tip in app/Database/Migrations/2026-12-02-120100_SeedRobotRangeTip.php:24; paired `*`, no balance numbers, preview ≤1024 asserted
9. partly: near, far and beyond-cap are covered by automated tests (tests/database/RobotRangeLaunchFlowTest.php:237, :259, :268); the preprod Tier-3 run is a pre-tag release step that nothing at head can evidence and is still owed
10. delivered: «в пути X ч, на месте Y ч» in the preview, the launched text and the result; term and durability stay full; at least 1 cell when the plan is ≥ 1 — RobotService.php:185, :203; RobotRangeLaunchAction.php:295; CompleteRobotExplorationHandler.php:371

## Findings
- [minor] [ask 7] The «around» launch test calls only the static `StartRobotExplorationAction::launchSettings()`, tests/unit/Services/Onboarding/RobotExplorerPatchGuideTipTest.php:116. It stays green if `handle()` stops deriving the cell from the character or stops writing the settings into the task row (StartRobotExplorationAction.php:192-210). Smallest fix: a flow test in the style of RobotRangeLaunchFlowTest that taps `startRobotExplorer_<id>`. Test: after the tap, the `character_tasks.task_settings` row has `launch_cell` equal to the character's `cell_number` and `launch_x`/`launch_y` equal to that cell's map coordinates.
- [minor] [correctness] The confirm fingerprint is only distance and robot id, RobotRangeLaunchAction.php:92. If the workshop level or a range setting changes between preview and tap, the robot launches with different hours, durability and «≈M» than the preview showed, with no fresh preview (the launched message does show the real numbers). Smallest fix: add hours and the `open` count to the callback data and to the comparison. Test: preview at workshop L1, set level 2, tap the old button — no task is created and a new preview is shown.

## Past findings (round 2 and later)
(round 1)
```

Ask 10 was added after `plan(robot-range-cost-1202): approved`, together with a matching owner answer under `## Answers`, so it is not a finding.
