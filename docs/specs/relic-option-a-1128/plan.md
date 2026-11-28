# Relics option A: honest texts + yield lever (plan)
**Shipped:** 2026-11-28, ba8065da
**Brief:** [brief.md](brief.md) · **Branch:** `vulyk/relic-option-a-1128` · **Approved:** «Approve (Recommended)», 2026-11-28

## Goal
Relics 69/70/71 are gathered in caves behind levels 55/75/100. Yet the collection, a title and two site posts call
them a once-in-a-lifetime or event-only find. This plan does three things:
- Add one admin lever, `gather.relic_yield_multiplier` (default 1.0). It applies to character gather and robot
  gathering at the last float step before rounding, so at 1.0 the result is byte-identical to today.
- Rewrite the false texts in place with an idempotent migration.
- Record option A in ADR-198, ADR-119 and the vault lore.

## Assumptions

**Code**
- Relics are identified by a fixed id list `[69, 70, 71]` in `Config\*`. It is an identifier, not balance. The keyword
  is not used because it is admin-editable and is also the event's lookup key. The ids are stable
  (`H6RenameRelicsAndBracketWeapons.php:12-13`).
- One helper (e.g. on `GatherFormulaService`) reads `GameSettingsService` (60 s cache). Both gathering paths call it
  at these points:
  - character gather: on `$amt`, right before `(int) round($amt)` (`GatherTaskHandler.php:599`). The interrupted gather
    goes through the same `rollLoot` (`GatherFloorInterrupt.php:213`).
  - robots: inside `$val *= $ratio * $yieldMult` (`CompleteRobotGatheringHandler.php:247`).
- Tutorial gather (`GatherTips.php:162-200`) bypasses this point, but it cannot yield relics (they need level 55+).
  It is not touched.
- Rounding below 1.0: plain `round()` would always drop a short gather's 0.4 relic to 0 (systematic under-yield).
  When the multiplier is below 1.0, the relic amount is rounded stochastically (floor + chance of the fraction), so
  the expected yield is exactly proportional. At 1.0 (and above) the existing `round()` runs unchanged.
- Other paths: recon did not trace `MarchingTaskHandler`, `CompleteRobotExplorationHandler`, `StrategicLootHandler`,
  `ToolkitHandler`. S1 greps every path that credits `character_resources` and states, per path, whether it can
  credit 69/70/71 as gather; a gather-like path that can gets the same helper. The event drop and boss loot are not
  gather and stay outside the lever (option A: «relic gather yield»).
- Cross-check (Sonnet, 2026-11-28) asked for these two points and for plainer texts; applied.

**The key**
- Category `resources`, float. Default 1.0; recommended 0.1–1.0; hard limits 0.0–2.0.
- Rationale, effect, above and below texts are written in Russian.
- 0.0 means relics no longer come from gather; the event and boss 703 still give them.
- Seed pattern: `2026-12-26-100000_SeedPassiveFloorSettings.php`. `game_settings` is KEEP, so WipeManifest does not
  change.

**Prod texts (SELECT, 2026-11-28)**
- The live rows equal the seeds, so `str_replace` will match:
  - collection `deep_treasures`: description «То, что находят раз в жизни — и обычно теряют. Здесь они останутся
    навсегда.», theme «Легендарные находки»;
  - title `treasure_hunter`: «… — редчайшие находки пустоши.»;
  - site post `syre-biom-peshhery-…-ispolzovano`: «самая престижная и труднодоступная находка на острове» and
    «— редчайшая находка для эндгейма»;
  - post `opisanie-sobytija-otkrytie-skrytyh-podzemelij`: «высокоредкий ресурс для крафта, какого в обычные дни в
    подземельях не сыскать». This is false twice: relics have no craft use, and they are gathered on normal days.
- No other site post names the relics.

**Proposed wording**
- Collection and title texts carry no balance numbers. The cave page already shows «с 55/75/100 уровня».
  - collection: «Трофеи самых глубоких пещер: за ними спускаются только закалённые выжившие. Здесь они останутся навсегда.»; theme «Трофеи ветеранов»;
  - title: «Собрал коллекцию «Сокровища глубин» — трофеи самых глубоких пещер.»;
  - cave page: «самый дорогой трофей пещер — его добывают выжившие с сотого уровня»; «— добыча глубоких залов для выживших с 75 уровня»;
  - event post: «трофеи глубоких залов — те же, что ветераны добывают в пещерах»; its closing «то, что недоступно другим» → «то, что обычно достаётся только ветеранам».
- The builder may polish the style; the facts stay as written here.
- The canon HTML files in `app/Data/site_canon/` are edited in the same commit.

**Kept as true**
- The relic descriptions after H6 (`H6…:49,55,61`).
- The S10 electronics line «Кустарной замены не существует». It says there is no handmade substitute, which is true
  (no recipe makes it); it does not say the resource is event-only.
- The `events` descriptions, which say gatherers «also find» the resource.
- The `rare_event.*` rationale texts are admin-only, not player-facing, so they stay.

**Process and rollout**
- Editing two live site posts in place is not a new publication (memory «Живая ≠ новая»), so there is no
  /redkollegiya pass.
- Guide: нет. Relics and collections have no guide section, and this adds no mechanic.
- Tips: нет. There is no new player action, and the false texts are fixed where players read them.
- Tier-3 on preprod after the push:
  - the «Сокровища глубин» collection screen in the bot (webhook POST) and on `/play`;
  - the two site pages, by `curl` and a grep for the new phrases.
- Goes live: the merge itself does nothing. A push to `develop` deploys to preprod and runs the migrations; a tag
  deploys to prod. Each step happens only on the owner's word.

## Stories
- [x] S1 Relic yield lever for character and robot gathering - asks: 1, 2, 3, 7
  - paths audit: the lever sits in character gather (`calculateFoundResources`, also the interrupted gather via
    `rollLoot`) and robot gathering. `MarchingTaskHandler` and `CompleteRobotExplorationHandler` credit no resources;
    `StrategicLootHandler` and `ToolkitHandler` credit by `resources.name_en`, which is NULL for 69/70/71, and are not
    gather; `CancelGatherAction` credits nothing. The event and boss loot stay outside. Full list in the vault note
    `tech-writing/services/GatherFormulaService.md`.
  - outside: vault `tech-writing/services/index.md` (the index line of `GatherFormulaService` now links its new note).
  - files: `app/Config/` (relic id list), `app/Services/Player/Gather/GatherFormulaService.php` (helper),
    `app/TaskHandlers/GatherTaskHandler.php`, `app/TaskHandlers/CompleteRobotGatheringHandler.php`, new seed migration
    `app/Database/Migrations/<date>_SeedRelicYieldMultiplier.php`, tests `tests/unit/Services/Player/Gather/GatherFormulaServiceTest.php`,
    `tests/database/RobotGatheringRelativeAwardTest.php` (+ a `game_settings` table as in `RobotServiceTest.php:33`), a
    test for the character-gather point (subclass or DB test), vault tech-writing notes for the three classes
  - test first:
    - the helper returns the key's value for 69/70/71 and 1.0 for any other resource;
    - a robot run with the key at 0.25 brings ≈¼ of the relics and the same non-relic amounts as at 1.0;
    - with the key absent or at 1.0, the result is identical to today;
    - a character gather with the key at 0.5 halves the relic amount before rounding; other resources are unchanged;
    - stochastic rounding: amount 0.4 over many seeded runs averages ≈0.4 (not 0); at 1.0 no randomness is added.
    These fail today because there is no helper and no key.
  - check: `vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Player/Gather/GatherFormulaServiceTest.php tests/database/RobotGatheringRelativeAwardTest.php tests/database/GatherFloorInterruptTest.php tests/database/BiomeGatherProfileServiceTest.php tests/database/GatherCreditUpsertTest.php` + phpstan + `php -l` of the migration
- [x] S2 Honest relic texts in game and on the site - asks: 4, 5
  - outside: `tests/database/H6RenameRelicsMigrationTest.php` compares the post after H6 with the canon file of the
    same slug; that file now carries S2's phrases, so the test reverts them through `RelicHonestTexts::EDITS` first.
  - also fixed in the event post: «берегите их для серьёзного крафта» (relics have no craft use, the same false fact
    as above) → «их скупает банк, а три разных закрывают коллекцию «Сокровища глубин»».
  - migration `2027-01-05-100000_RelicHonestTexts.php` uses `tableExists($t, false)`: the cached table list leaked
    into the H6 test in the same process.
  - files:
    - new migration `<date>_RelicHonestTexts.php` for `collections`, `titles` and `site_posts` (two slugs). It follows
      the H6 pattern: public const old→new maps, `str_replace`, idempotent, `down()` via `array_flip`, `tableExists`
      guards;
    - `app/Data/site_canon/syre-biom-peshhery-…-ispolzovano.html` and
      `app/Data/site_canon/opisanie-sobytija-otkrytie-skrytyh-podzemelij.html`;
    - a test like `tests/database/H6RenameRelicsMigrationTest.php`.
  - test first: after `up()`, each old phrase is gone and the new one is present; a second `up()` changes nothing;
    `down()` restores the old texts. These fail today because the migration does not exist.
  - check: the new migration test + `php -l` of the migration
- [x] S3 Canon and decisions - asks: 4, 6
  - files:
    - `GAME_DESCRIPTION.md` (~556-557): add «добываются в глубоких пещерах с 55/75/100 уровня, рычаг добычи в админке»;
    - `C:/Projects/mmorpg-vault/lore/craft/Редкие-ресурсы.md`: relics and the S10 four are gatherable; the event only adds extra;
    - `C:/Projects/mmorpg-vault/decisions/ADR-198-*.md`: amendment recording option A, the key and default 1.0; status accepted;
    - `ADR-119-*.md`: amendment line saying relics are veteran cave loot, not event-only;
    - `docs/specs/relic-option-a-1128/verdicts.md`: guide and tips verdicts.
  - test first: none: documentation only
  - check: `git -C C:/Projects/mmorpg-vault diff --stat` and `git diff --stat -- GAME_DESCRIPTION.md`

## Test command
`vendor/bin/phpunit --no-coverage --no-progress tests/unit/Services/Player/Gather/GatherFormulaServiceTest.php tests/database/RobotGatheringRelativeAwardTest.php tests/database/GatherFloorInterruptTest.php tests/database/BiomeGatherProfileServiceTest.php tests/database/GatherCreditUpsertTest.php tests/database/H6RenameRelicsMigrationTest.php tests/database/GatherRelicYieldTest.php tests/database/RelicHonestTextsMigrationTest.php`

## Descoped
(none)
