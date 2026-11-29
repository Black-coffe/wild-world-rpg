# D3-ON #2: turn on «Сердце острова» (W13) (plan)
**Shipped:** 2026-11-29, 7014d246
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/d3-on-islandheart-1128` · **Approved:** «Approve (Recommended)», 2026-11-28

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
- Level gate: a character below the root quest's `min_level` (20) cannot search the Heart at all. The search answers
  «🔒 Сердце острова откроется тебе с 20 уровня (сейчас N). Поднимай уровень — объект останется на месте для тех, кто
  дорос» (`.claude/rules/player-text.md`: refusal with reason and path), and the object is NOT looted or cleared, so
  one low-level player cannot burn the only Heart for 48 h. This applies to the «🔍 Обыскать» button and to the march
  auto-loot path (`ObjectDiscoveryService`). The gate reads the quest row's `min_level`, not a constant.
  `advanceChain` already assigns the L25/L28 steps after their level checks, so the root is the only open door.
- Double pay: `quest_steps` has UNIQUE (`quest_id`, `character_id`) (`2026-12-25-100010_S1QuestStepsUnique.php:45`). The root step insert happens first, inside a transaction, relying on `quest_steps` UNIQUE
  (`quest_id, character_id`). Gold is paid only if the insert actually wrote a row
  (memory «Сверь запись», `transComplete` trap).

**Respawn**
- Owner's choice: the generator honours `respawn_time` only for `IslandHeart`. A cleared Heart row stays until
  `updated_at + respawn_time` hours, and only then does the generator delete it and spawn a new one. The other objects
  are untouched.
- S2 checks that `updated_at` is set at the moment of clearing (`StrategicLootHandler.php:107-114`); if not, it sets
  an explicit clear time in the same write.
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
- Gold check (brief: «сверка с краном золота»): 16 active (14 d) characters at L≥20 × 22,500 ≈ 360k, all 49 at
  L≥20 ≈ 1.1M, against 270M world gold and ≈1.16M per 12 h relic gather at L100 (prod SELECT 2026-11-28).
- Announcement: one draft for forks + Heart, `docs/specs/d3-on-islandheart-1128/announcement.md`. It reuses the
  D3-ON.1 draft, adds the path to the Heart, and contains no numbers.

**Switch-on and Tier-3**
- Preprod `max_spawns`=1 by SQL + `cache:clear`; prod through `/admin/game-settings` (the owner's login session, as in
  D3-ON.1).
- Before the preprod smoke: `bash scripts/preprod-parity.sh` (expect drift only on `max_spawns` until prod is switched).
- Tier-3 preprod:
  - put the test character next to the spawned Heart (SQL move on testbot, restored after);
  - search it in Telegram Web: loot, the chain started, 2,500 paid, a second Heart does not appear within minutes;
  - an under-level character gets the lock line, no loot, no chain, and the Heart stays — in Telegram and on `/play`;
  - the finale fork renders in both clients;
  - `/play` shows the search result through the bridge.
- Goes live: the merge does nothing; push → preprod; tag → prod; the flip on prod is a separate step, on the owner's
  word (the standing preprod-green → tag rule covers the tag).

## Stories
- [x] S1 Discovery gate and single payout - asks: 2, 2b, 3
  - files: `app/TaskHandlers/Objects/StrategicLootHandler.php`, tests (a new `tests/database/IslandHeartChainTest.php`),
    `app/Services/**/ObjectDiscoveryService.php` (march path), vault tech-writing notes for the handler and the service
  - test first:
    - an L5 character's search is refused with the lock line; no loot, no chain row, no gold, the object is not cleared
      (both the button path and the march auto-loot path);
    - an L20 finder gets the root step and the root reward once;
    - a second search by the same character (or a simulated concurrent insert) pays nothing more;
    - the full chain (L30 character): discovery → L25 → L28 steps paid → fork pending → choose → finale paid;
    - confirming the finale twice with the same fingerprint pays the finale once.
    These fail today because there is no gate and the payout comes before the insert check.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/database/IslandHeartChainTest.php tests/database/QuestChainServiceTest.php tests/database/StrategicLootHandlerEntityContractTest.php` + phpstan
- [x] S2 Heart respawns after 48 h - asks: 2a
  - files: `app/TaskHandlers/Other/WorldObjectGeneratorHandler.php`, test, vault tech-writing note for the generator,
    a ROADMAP defect line for the other objects' 1-minute respawn
  - test first: with `max_spawns`=1, a cleared Heart younger than `respawn_time` is neither deleted nor replaced; after
    `respawn_time` it is replaced by one new Heart; a cleared Bunker is still replaced on the next run (unchanged).
    This fails today because cleared rows are deleted every run.
  - check: the new test + `tests/unit/Endgame/StrategicObjectWiringTest.php` + phpstan
  - added by dispatch (ask 2 «a lower player sees a lock with the reason», `.claude/rules/player-text.md` «Порог виден
    на экране до действия»): the move-screen button «🔍 Обыскать: Сердце острова» shows «🔒 Сердце острова (нужно: 20
    уровень)» below the root quest's `min_level`, same callback (the tap answers the lock line). One source: S1's gate
    moved to `StrategicObjectService::levelLock()`, read by `StrategicLootHandler` and the button. Tested in
    `IslandHeartChainTest` (lock / open / threshold from the quest row), plus a check that the search stamps
    `updated_at`. Files outside the S2 list: `app/Services/World/StrategicObjectService.php`,
    `app/Services/World/MoveService.php` (`strategicEvent()`), `app/TaskHandlers/Objects/StrategicLootHandler.php`
    (delegates to the shared helper), `tests/database/IslandHeartChainTest.php`; vault notes for those three.
    New test file for the generator: `tests/database/IslandHeartRespawnTest.php`.
- [x] S3 Rewards 22,500 and honest admin texts - asks: 1, 4
  - files: new migration `<date>_IslandHeartRewardsAndTexts.php` (prefix later than 2027-01-07-100000), test; grep of
    `app/`, quest descriptions in seeds, `GAME_DESCRIPTION.md`, vault lore for the old amounts (5 000 / 8 000 / 12 000 /
    20 000 / 45 000) and «+500» near the Heart — each hit fixed in the same migration or doc
  - test first: after `up()` the six rewards equal the new values and the setting texts no longer contain «+500»;
    `up()` twice changes nothing; `down()` restores. This fails today because the migration does not exist.
  - check: the new test + `php -l`
  - built: `2027-01-08-100000_IslandHeartRewardsAndTexts.php`, test `tests/database/IslandHeartRewardsAndTextsMigrationTest.php`.
    Grep hits: the two W13 seed docblocks got a pointer to the new migration (seed values unchanged, so the new
    migration matches them on a fresh DB); vault `tech-writing/handlers/StrategicLootHandler.md` got the 22,500 and
    the «no faction +500» line. `GAME_DESCRIPTION.md` and `lore/quests` hold no old amounts. ADR-067:187-202 still
    says 5k/8k/12k/20k — left to S4's ADR-067 amendment.
- [x] S4 Guide, tip, canon, announcement - asks: 4, 5, 6
  - files: `app/Services/Onboarding/GuideCatalog.php`, `app/Services/Player/TipService.php`, new tip migration,
    `GAME_DESCRIPTION.md`, vault lore + ADR-067 amendment, `docs/specs/d3-on-islandheart-1128/announcement.md`, guide/tip tests
  - test first: the Heart guide text and tip are visible only when `max_spawns` > 0, contain no gold digits, and are
    markdown-safe. This fails today because they do not exist.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Onboarding tests/database/TipServiceTest.php` + `php scripts/defects-bot-lexicon-check.php`
  - built: guide section `heart` (group `end`, after `endgame`) and tip `IslandHeart` (`2027-01-09-100000_SeedIslandHeartTip.php`),
    both behind `world.strategic.islandheart.max_spawns`. The flag readers in `GuideCatalog` and `TipService` were
    `(int) $raw === 1`; they now accept `>= 1`, so `max_spawns`=2 does not hide them (bool flags unchanged).
    Path checked in code: the legend with the biome compass exists only in Telegram (`MapLegendAction`; `/play`
    has no legend), so guide, tip and announcement name it «в Telegram». Test `tests/unit/Services/Onboarding/IslandHeartGuideTipTest.php`
    + two cases in `TipServiceTest`. Outside the list: vault `tech-writing/services/GuideCatalog.md` and
    `TipService.md` (tech-writing rule: both services changed).

## Test command
`vendor/bin/phpunit --no-coverage --no-progress tests/database/IslandHeartChainTest.php tests/database/IslandHeartRespawnTest.php tests/database/IslandHeartRewardsAndTextsMigrationTest.php tests/database/StrategicObjectSpawnTest.php tests/database/MoveServiceTest.php tests/database/MarchServiceTest.php tests/database/QuestChainServiceTest.php tests/database/StrategicLootHandlerEntityContractTest.php tests/unit/Endgame tests/unit/Services/Onboarding tests/database/TipServiceTest.php tests/database/PlayViewControllerTest.php tests/database/DeedsBotParityTest.php tests/database/ObjectSignalServiceTest.php`

Review round 2 fix: the radio signal skips a Heart the mover already found (`ObjectSignalService` reads
`StrategicObjectService::alreadyFoundBy()`), so it points to the next searchable object; `ObjectSignalServiceTest`
added to the command above.

Cross-check (Sonnet, 2026-11-28): under-level looting would burn the only Heart for 48 h → search blocked below L20;
finale double-confirm test; grep old amounts; tech-writing for S2/S3; parity before smoke; under-level case on
`/play`; gold estimate. All applied.

## Descoped
(none)
