# D3-ON #1: turn on quest forks W11 and faction epilogues W12 (plan)
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/d3-on-branching-1128` · **Approved:** no

## Goal
The fork engine is built and tested, but three things are missing before the flag can go on:
- the choice screens show only button labels, not what each path means;
- one tap is final, with no preview → confirm (`.claude/rules/game-integrity.md`: irreversible confirmations carry a
  fingerprint of what the player saw);
- the demo fork could reach a player.

This spec fixes these three. It also adds a branch `min_level` check, a flag-gated `/guide` section and tip, honest
canon, and an announcement draft. The flag is then switched on through the admin panel: preprod first, Tier-3 in
both clients, then prod.

## Assumptions

**Prod data (SELECT, 2026-11-28)**
- `quests.branching_enabled` = 0.
- If the flag were on today, exactly 1 character would see a retro fork: `IslandFarmAbundance` → 2 × 6 000 gold,
  one choice. 0 characters completed `DemoScoutCrossroads`. No one can reach `island_fate` (3 × 20 000), because
  «Сердце острова» is off (`max_spawns` = 0, D3-ON #2).
- The W12 rewards (6 000 / 7 000 / 5 000 / 6 000, equal within each pair) live in `quests.reward`. These are
  admin-editable content rows, not new balance numbers, and this spec does not change them.

**Choice and confirmation**
- Preview → confirm in both clients:
  - Tapping a branch opens a preview with the branch `description`, a note that the choice is permanent, and which
    sibling(s) close.
  - The preview has two buttons: «✅ Выбрать навсегда» and «◀️ Назад».
  - The confirm callback carries a short fingerprint: a hash of the group, the sorted sibling ids and the chosen id.
  - `chooseBranch` recomputes the fingerprint under the existing `FOR UPDATE` lock. If it differs, the answer is
    «развилка изменилась»; if the choice is already made, the answer is «уже выбрано».
  - The fork list screens show each option's description under its label.
  - Telegram limits callback data to 64 bytes; the fingerprint is truncated to fit.
- `chooseBranch` and `pendingBranchesForCharacter` also respect the branch's `min_level` (the recon found it is not
  checked). A level-locked fork shows «🔒 … (нужно: N уровень)», following the UX-DISCOVERABILITY rule.

**Demo quests**
- They are removed by an idempotent delete migration on the three `title_en`. `quest_steps` goes with them via
  CASCADE. `quests` is KEEP, so WipeManifest does not change.

**Switching the flag**
- Preprod: switched by SQL on testbot. DB manipulation there is allowed (memory
  `feedback_testbot_db_manipulation_allowed`), and the parity script then shows preprod ≠ prod only for this key until
  prod is switched.
- Prod: switched through the admin panel `/admin/game-settings` (audit trail), on the owner's word after a green
  preprod Tier-3. Either the owner does it, or I do it with chrome-devtools under the owner's login.
- Order: deploy the code → Tier-3 on preprod with the flag on → prod tag → flip on prod → check on prod.

**Guide, tips, announcement**
- Guide: да. A new section `forks` (group `mid`, next to `quests`) with `flag => 'quests.branching_enabled'`; it
  explains forks, permanence and epilogues, with no gold amounts.
- Tips: да. A seed migration `*SeedQuestForksTip.php`, category `квесты`, in Robi's tone, listed in
  `TipService::FLAGGED_TIPS` so it is hidden while the flag is off.
- Announcement: да. A draft file in the spec that names how to reach a fork (`📜 Квесты` → «Доступные»). The owner
  approves it before it goes out through `/admin/send-message`; it is never sent by this work.
- Tier-3 preprod (both clients, test char 491; any temporary level or quest-step seeding is restored afterwards):
  - a fork screen with descriptions;
  - preview → Назад → preview → confirm;
  - a second confirm gives «уже выбрано»;
  - a changed fingerprint gives a refusal;
  - a level-locked fork;
  - the `/guide` section is visible with the flag on and hidden with it off.
- Goes live: the merge does nothing. Push → preprod; tag → prod; the flag flip on prod is a separate step. Each step
  happens on the owner's word.

## Stories
- [ ] S1 Fork choice shows what each path means and asks to confirm - asks: 1, 2
  - files: `app/Services/Quest/QuestChainService.php` (fingerprint, `min_level`), `app/Controllers/Telegram/Commands/Actions/Quest/QuestBranchChooseAction.php`
    (+ preview route in `app/Config/CallbackRoutes.php`), `app/TaskHandlers/Quests/QuestObjectiveHandler.php` (fork notification),
    `app/Controllers/Telegram/Commands/Actions/Quest/AvailableQuests.php`, `app/Services/Web/WebNativeScreenService.php`,
    `app/Views/site/_play/native_tasks.php`, tests in `tests/database/QuestChainServiceTest.php`, `tests/database/PlayViewControllerTest.php`,
    `tests/database/DeedsBotParityTest.php`; vault tech-writing notes for the touched classes
  - test first:
    - the choice with a stale or wrong fingerprint is refused and writes no row;
    - the choice with the right fingerprint writes one row; a repeat gives `already_chosen`;
    - a branch above the character's level cannot be chosen and is listed as locked;
    - fork screens contain each branch's description in both clients;
    - a retro player (prerequisite completed before the flag) sees the fork once and loses it after choosing.
    These fail today because there is no fingerprint, no `min_level` check and no description on the screens.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/QuestChainServiceTest.php tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php tests/database/QuestListServiceTest.php tests/unit/Services/Tasks/TasksSurfaceServiceTest.php` + phpstan
- [ ] S2 Demo fork quests removed - asks: 3
  - files: new migration `<date>_DeleteW11DemoBranchQuests.php` (idempotent, `down()` re-seeds the three rows as in
    `2026-06-04-120000_W11SeedDemoBranchQuests.php`), test
  - test first: after `up()` no `quests` row has `title_en` in the demo set and their `quest_steps` are gone; a second
    `up()` changes nothing. Fails today because the migration does not exist.
  - check: the new test + `php -l` of the migration
- [ ] S3 Guide section, tip, canon and announcement draft - asks: 4, 5, 7
  - files: `app/Services/Onboarding/GuideCatalog.php` (section `forks`, flag-gated), `app/Services/Player/TipService.php`
    (`FLAGGED_TIPS`), new migration `<date>_SeedQuestForksTip.php`, `GAME_DESCRIPTION.md:427-436,893` (live, not
    «готовится»), vault `lore/quests/Квесты-и-этапы.md:34-36`, `lore/index.md:61`, `apps/quests/index.md:41`,
    `docs/specs/d3-on-branching-1128/announcement.md` (draft), guide/tip tests (`tests/unit/**/GuideCatalog*Test.php`, tips test)
  - test first: the `forks` section is in `visibleSections()` only when the flag is on; the tip is in `hiddenTitles()`
    while the flag is off; the section and tip contain no digits of gold amounts and are markdown-safe. These fail today
    because neither exists.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Onboarding tests/database/TipServiceTest.php` + `php -l` + `php scripts/defects-bot-lexicon-check.php`

## Test command
`vendor/bin/phpunit --no-coverage --no-progress tests/database/QuestChainServiceTest.php tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php tests/database/QuestListServiceTest.php tests/unit/Services/Tasks/TasksSurfaceServiceTest.php tests/unit/Services/Onboarding tests/database/TipServiceTest.php`

## Descoped
(none)
