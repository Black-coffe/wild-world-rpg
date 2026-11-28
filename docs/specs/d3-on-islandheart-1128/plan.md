# D3-ON #2: turn on «Сердце острова» (W13) (plan)
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/d3-on-islandheart-1128` · **Approved:** no

## Goal
«Сердце острова» is built but off (`max_spawns`=0). Before switching it on, this plan fixes four gaps:
- the L20 gate is not enforced on discovery;
- the object respawns every minute instead of after 48 h;
- concurrent searches could pay twice;
- the admin text promises «+500», which the code never pays.

It also halves the chain's gold to 22,500 (owner's decision), adds guide/tip/canon, and prepares one announcement for
both forks and the Heart. Switch-on: `max_spawns`=1, preprod first with Tier-3 in both clients, then prod via admin.

## Assumptions

**Discovery and the chain**
- Discovery → chain: `StrategicLootHandler::checkStrategicCaptureQuest` (`:300-342`) creates and completes the root step
  and pays `quests.reward`, then `advanceChain`. Later steps are `char_level` checks paid by `QuestObjectiveHandler`;
  the finale is the `island_fate` fork from D3-ON.1.
- Level gate:
  - A finder below the root quest's `min_level` (20) still gets the object's loot and stat bump, like any strategic
    object.
  - Their chain does not start, and the search result gets a line like «🔒 Цепочка «Сердце острова» откроется с 20
    уровня — найди Сердце снова, когда подрастёшь» (`.claude/rules/player-text.md`: refusal with reason and path).
  - The gate reads the quest row's `min_level`, not a constant.
  - `advanceChain` already assigns L25/L28 steps only after the level check, so the root is the only open door.
- Double pay: the root step insert happens first, inside a transaction, relying on `quest_steps` UNIQUE
  (`quest_id, character_id`). Gold is paid only if the insert actually wrote a row
  (memory «Сверь запись», `transComplete` trap).

**Respawn**
- Owner's choice: the generator honours `respawn_time` only for `IslandHeart`. A cleared Heart row stays until
  `updated_at + respawn_time` hours, and only then does the generator delete it and spawn a new one. The other objects
  are untouched.
- The 1-minute respawn of the other strategic objects is filed as a separate defect line in ROADMAP (not fixed here).

**Rewards and texts**
- A migration updates `quests.reward`: `StrategicCaptureIslandHeart` 2,500, `IslandHeartAwakening` 4,000,
  `IslandHeartRevelation` 6,000, `IslandFateBeacon` / `IslandFateSanctuary` / `IslandFateUnity` 10,000 each.
  These are admin-editable content rows, not new balance numbers. It is idempotent: it updates by `title_en` only
  where the old value still stands. `down()` restores the old values.
- The same migration rewrites the `world.strategic.islandheart.max_spawns` texts:
  - effect: discovery gives loot and a stat bump and starts the chain from L20; no faction score;
  - rationale/above/below: one Heart, a 48 h respawn;
  - plus the honest recommended range.
  The value stays 0; the flip is a separate step.

**Guide and tips**
- Guide: да. Extend the existing `forks` section, or add a section `heart` gated by the same mechanism, if the guide's
  `flag` can read an int > 0. The builder checks `visibleSections()`: if the flag must be a bool, gate on a new derived
  check, not a new GameSettings key. The text covers where to look (biome 8), the L20 start and the finale fork, with
  no gold numbers.
- Tip: да. `*SeedIslandHeartTip.php`, category `эндгейм`, hidden while `max_spawns`=0 (same `FLAGGED_TIPS` route if it
  supports int; otherwise the same derived check).
- Canon:
  - `GAME_DESCRIPTION.md:443-444,876-878,896` and vault `lore/quests/Квесты-и-этапы.md:42` say the Heart is live;
  - ADR-067 gets an amendment (gate, 48 h, 22,500);
  - `lore/endgame/Endgame-scenarios.md` is checked.
- Announcement: one draft for forks + Heart, `docs/specs/d3-on-islandheart-1128/announcement.md`. It reuses the
  D3-ON.1 draft, adds the path to the Heart, and contains no numbers.

**Switch-on and Tier-3**
- Preprod `max_spawns`=1 by SQL + `cache:clear`; prod through `/admin/game-settings` (the owner's login session, as in
  D3-ON.1).
- Tier-3 preprod:
  - put the test character next to the spawned Heart (SQL move on testbot, restored after);
  - search it in Telegram Web: loot, the chain started, 2,500 paid, a second Heart does not appear within minutes;
  - an under-level character gets loot plus the lock line and no chain;
  - the finale fork renders in both clients;
  - `/play` shows the search result through the bridge.
- Goes live: the merge does nothing; push → preprod; tag → prod; the flip on prod is a separate step, on the owner's
  word (the standing preprod-green → tag rule covers the tag).

## Stories
- [ ] S1 Discovery gate and single payout - asks: 2, 2b, 3
  - files: `app/TaskHandlers/Objects/StrategicLootHandler.php`, tests (a new `tests/database/IslandHeartChainTest.php`),
    vault tech-writing note for the handler
  - test first:
    - an L5 finder gets loot, no chain row, no gold, and the lock line in the result text;
    - an L20 finder gets the root step and the root reward once;
    - a second search by the same character (or a simulated concurrent insert) pays nothing more;
    - the full chain (L30 character): discovery → L25 → L28 steps paid → fork pending → choose → finale paid.
    These fail today because there is no gate and the payout comes before the insert check.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/IslandHeartChainTest.php tests/database/QuestChainServiceTest.php tests/database/StrategicLootHandlerEntityContractTest.php` + phpstan
- [ ] S2 Heart respawns after 48 h - asks: 2a
  - files: `app/TaskHandlers/Other/WorldObjectGeneratorHandler.php`, test
  - test first: with `max_spawns`=1, a cleared Heart younger than `respawn_time` is neither deleted nor replaced; after
    `respawn_time` it is replaced by one new Heart; a cleared Bunker is still replaced on the next run (unchanged).
    This fails today because cleared rows are deleted every run.
  - check: the new test + `tests/unit/Endgame/StrategicObjectWiringTest.php` + phpstan
- [ ] S3 Rewards 22,500 and honest admin texts - asks: 1, 4
  - files: new migration `<date>_IslandHeartRewardsAndTexts.php` (prefix later than 2027-01-07-100000), test
  - test first: after `up()` the six rewards equal the new values and the setting texts no longer contain «+500»;
    `up()` twice changes nothing; `down()` restores. This fails today because the migration does not exist.
  - check: the new test + `php -l`
- [ ] S4 Guide, tip, canon, announcement - asks: 4, 5, 6
  - files: `app/Services/Onboarding/GuideCatalog.php`, `app/Services/Player/TipService.php`, new tip migration,
    `GAME_DESCRIPTION.md`, vault lore + ADR-067 amendment, `docs/specs/d3-on-islandheart-1128/announcement.md`, guide/tip tests
  - test first: the Heart guide text and tip are visible only when `max_spawns` > 0, contain no gold digits, and are
    markdown-safe. This fails today because they do not exist.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Onboarding tests/database/TipServiceTest.php` + `php scripts/defects-bot-lexicon-check.php`

## Test command
`vendor/bin/phpunit --no-coverage --no-progress tests/database/QuestChainServiceTest.php tests/database/StrategicLootHandlerEntityContractTest.php tests/unit/Endgame tests/unit/Services/Onboarding tests/database/TipServiceTest.php tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php`

## Descoped
(none)
