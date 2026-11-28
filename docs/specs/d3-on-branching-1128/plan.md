# D3-ON #1: turn on quest forks W11 and faction epilogues W12 (plan)
**Shipped:** 2026-11-28, 9d6e019a
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/d3-on-branching-1128` · **Approved:** «Approve (Recommended)», 2026-11-28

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
- They are removed by an idempotent delete migration on the three `title_en`. The only foreign keys to `quests` on
  prod are `quest_steps.quest_id` and `quest_requirements.quest_id`, both `ON DELETE CASCADE` (information_schema,
  2026-11-28); prod has 0 demo `quest_steps`. `quests` is KEEP, so WipeManifest does not change.

**Who sees an epilogue**
- One flag gates W11 and W12 (`branchingEnabled()` is the only reader). Epilogue rows have no `faction_id`; the
  «right players» are those who completed the fork point (the faction chain's final). S1 tests that a character
  without that completion does not see the fork.

**Web-only players**
- The fork notification resolves the chat by `telegram_users.telegram_id` and returns 0 for a web-only character
  (`QuestObjectiveHandler.php:437-448`), so `/play` players would miss it. S2 switches it to `TelegramChatResolver`
  (already used by robots), which handles `VirtualChat` (ADR-189, `.claude/rules/game-integrity.md`).

**Switching the flag**
- Preprod: switched by SQL on testbot, to exactly the value prod will get (true), then `php spark cache:clear`
  (60 s `GameSettings` cache). DB manipulation there is allowed (memory `feedback_testbot_db_manipulation_allowed`);
  the parity script shows preprod ≠ prod only for this key until prod is switched. The key already carries its
  rationale/above/below texts in admin (seeded with W11); S3 checks they no longer say «готовится».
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
- [x] S1 Fork engine: fingerprint, level gate, who sees a fork - asks: 1, 2
  - files: `app/Services/Quest/QuestChainService.php`, `tests/database/QuestChainServiceTest.php`; vault
    `tech-writing/services/QuestChainService.md`
  - test first:
    - a choice with a stale or wrong fingerprint is refused and writes no row;
    - a choice with the right fingerprint writes one row; a repeat gives `already_chosen`;
    - a branch above the character's level cannot be chosen and is reported as locked with its level;
    - a retro player (fork point completed before the flag) gets the fork once and loses it after choosing;
    - a character without the fork point completion does not get the fork.
    These fail today because there is no fingerprint and no `min_level` check.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/QuestChainServiceTest.php` + phpstan
- [x] S2 Fork screens: descriptions, preview → confirm, web players notified - asks: 1, 2
  - outside: `app/Services/Quest/QuestListService.php` — `branchPreview()` and the fork texts live in the core so
    the bot and `/play` share one preview model and one wording (ADR-190); `app/Services/Quest/QuestChainService.php`
    + `tests/database/QuestChainServiceTest.php` — `chooseBranch()` fingerprint made required (S1 hand-off), old
    test calls pass one; `app/Controllers/Play.php` — reads `fp` from the confirm form and passes it to
    `questBranch()`; `tests/unit/Views/PlayViewsTest.php` — its tasks-view test asserted the old one-tap
    `quest_branch` forms on the list, now asserts preview links and the confirm form with `fp`.
  - recon correction: the old `resolveChatId()` already returned the virtual chat id for web-only characters (they
    always have a virtual `telegram_users` row, ADR-189), so web players were already notified; the switch to
    `TelegramChatResolver` is consistency, and its test is a regression guard (it failed only on the missing
    descriptions).
  - files: `app/Controllers/Telegram/Commands/Actions/Quest/QuestBranchChooseAction.php` (+ preview route in
    `app/Config/CallbackRoutes.php`), `app/TaskHandlers/Quests/QuestObjectiveHandler.php` (descriptions in the fork
    notification; chat via `TelegramChatResolver`), `app/Controllers/Telegram/Commands/Actions/Quest/AvailableQuests.php`,
    `app/Services/Web/WebNativeScreenService.php`, `app/Views/site/_play/native_tasks.php`, tests in
    `tests/database/PlayViewControllerTest.php`, `tests/database/DeedsBotParityTest.php`; vault tech-writing notes
  - test first:
    - fork screens in both clients show each branch's description and a locked branch as «🔒 … (нужно: …)»;
    - the first tap opens a preview, not a choice; «◀️ Назад» returns; «✅ Выбрать навсегда» chooses;
    - bot and `/play` show the same options and buttons (parity test);
    - a web-only character gets the fork notification.
    These fail today: one tap chooses, no descriptions, and the chat resolver returns 0 for web-only characters.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php tests/database/QuestListServiceTest.php tests/unit/Services/Tasks/TasksSurfaceServiceTest.php` + phpstan
- [x] S3 Demo fork quests removed - asks: 3
  - files: new migration `<date>_DeleteW11DemoBranchQuests.php` (idempotent, `down()` re-seeds the three rows as in
    `2026-06-04-120000_W11SeedDemoBranchQuests.php`), test
  - test first: after `up()` no `quests` row has `title_en` in the demo set and their `quest_steps` are gone; a second
    `up()` changes nothing. Fails today because the migration does not exist.
  - check: the new test + `php -l` of the migration
- [x] S4 Guide section, tip, canon and announcement draft - asks: 4, 5, 7
  - outside: `tests/unit/Services/Onboarding/QuestForksGuideTipTest.php` — the guide/tip test as its own file, not
    under the `GuideCatalog*Test.php` name (same folder, in the story check); vault `tech-writing/services/GuideCatalog.md`
    and `tech-writing/services/TipService.md` — tech-writing contract for the two touched services;
    `GAME_DESCRIPTION.md` row 10 of the mismatch table and its closing line — record of this canon change next to
    the H6.2 row; the tip migration also rewrites the four `quests.branching_enabled` admin texts (dispatch: «fix
    them in the same text migration»; W11 wrote «Ship dormant … активация в конце ROADMAP» and a one-tap choice).
  - files: `app/Services/Onboarding/GuideCatalog.php` (section `forks`, flag-gated), `app/Services/Player/TipService.php`
    (`FLAGGED_TIPS`), new migration `<date>_SeedQuestForksTip.php`, `GAME_DESCRIPTION.md:427-436,893` (live, not
    «готовится»), vault `lore/quests/Квесты-и-этапы.md:34-36`, `lore/index.md:61`, `apps/quests/index.md:41`,
    `docs/specs/d3-on-branching-1128/announcement.md` (draft), guide/tip tests (`tests/unit/**/GuideCatalog*Test.php`, tips test)
  - test first: the `forks` section is in `visibleSections()` only when the flag is on; the tip is in `hiddenTitles()`
    while the flag is off; the section and tip contain no digits of gold amounts and are markdown-safe. These fail today
    because neither exists.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Onboarding tests/database/TipServiceTest.php` + `php -l` + `php scripts/defects-bot-lexicon-check.php`

## Test command
`vendor/bin/phpunit --no-coverage --no-progress tests/database/QuestChainServiceTest.php tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php tests/database/QuestListServiceTest.php tests/unit/Services/Tasks/TasksSurfaceServiceTest.php tests/unit/Services/Onboarding tests/database/TipServiceTest.php tests/database/DeleteW11DemoBranchQuestsMigrationTest.php tests/unit/Views/PlayViewsTest.php`

Cross-check (Sonnet, 2026-11-28): asked for FK check on demo delete, «right players» test, web-only notification,
explicit preprod value + cache, and splitting S1; all applied.

## Descoped
(none)
