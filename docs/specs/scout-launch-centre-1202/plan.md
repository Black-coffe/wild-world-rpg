# Robot explorer: patch centred on the launch point (plan)
**Shipped:** 2026-12-02, fbccfc35
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/scout-launch-centre-1202` · **Approved:** «Одобряю (Рекомендую)», 2026-12-02

## Goal
`StartRobotExplorationAction` writes `task_settings = {crafted_item_id}`; `CompleteRobotExplorationHandler` takes the
player's cell at completion when no `coordinates` are set. Save the launch cell (`launch_cell` = map cell_number, plus
x/y) in `task_settings` at launch; the handler uses it as the centre when present, falls back to the current cell
otherwise. Reword the surfaces to «вокруг точки запуска» and name the point in the launch confirmation.

## Assumptions
- Coordinates launch (`StartrobotexplorerCommand`) is unchanged: it already stores its centre.
- The saved cell is a `map.cell_number`; if it no longer resolves to a map row, fall back to the current cell.
- Tip verdict: yes — update the existing «RobotExplorerPatch» tip body by migration (prod already has it). Guide verdict: yes — reword line `GuideCatalog.php:717-718`.
- Goes live: local merge; push/tag only on the owner's word (standing permission: green preprod smoke = prod tag).

## Stories
- [x] S1 Save launch cell, centre the patch on it, reword texts, update tip - asks: 1, 2, 3, 4, 5
  - files: app/Controllers/Telegram/Commands/Actions/Camp/Buildings/Robots/StartRobotExplorationAction.php,
    app/TaskHandlers/CompleteRobotExplorationHandler.php, RobotExplorerActivator.php, app/Services/Onboarding/GuideCatalog.php,
    app/Database/Migrations/2026-12-02-110000_UpdateRobotExplorerPatchTipLaunchPoint.php (free prefix),
    tests/database/RobotExplorationPatchTest.php, tests/unit/Services/Onboarding/RobotExplorerPatchGuideTipTest.php,
    vault tech-writing notes of the touched handler/action
  - test first: task with `launch_cell` at (50,50) while the character now stands at (200,200) → all new cells within the
    radius of (50,50), none near (200,200) (fails today: centre = current cell); task without `launch_cell` → centre = current
    cell; tip-update migration run twice → one row with the new body.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/RobotExplorationPatchTest.php tests/unit/Services/Onboarding/RobotExplorerPatchGuideTipTest.php` and phpstan, `php -l` of the migration

## Test command
`vendor/bin/phpunit --no-coverage --no-progress <file>`; full suite in the ten parts of `CLAUDE.md ## Команды`.

## Descoped
(none)
