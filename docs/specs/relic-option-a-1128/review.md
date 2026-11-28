# Review

## Round 1 - 2026-11-28 - head 5682473806dc23273130eb8babd9b26de3f5b862

VERDICT: PASS
TESTS: vendor/bin/phpunit --no-coverage --no-progress <8 files from dispatch> -> pass, 65 tests, 20648 assertions, 1 skipped, 1 PHPUnit deprecation

## Asks
1. delivered: key `gather.relic_yield_multiplier` is seeded in category `resources` as float 1.0, recommended 0.1–1.0, hard 0.0–2.0, with all four texts; bounds and reset are tested on the real schema. app/Database/Migrations/2027-01-04-100000_SeedRelicYieldMultiplier.php:26, tests/database/GatherRelicYieldTest.php:86
2. delivered: at 1.0 or with no key the path is plain `round(amount * 1.0)` with no RNG draw; character and robot runs with the same seed are identical with and without the key. app/Services/Player/Gather/GatherFormulaService.php:64
3. delivered: below 1.0, relics 69/70/71 are scaled before a stochastic round on both paths, and non-relics skip the settings read. Interrupted gather reuses the same `rollLoot`. app/TaskHandlers/GatherTaskHandler.php:600, app/TaskHandlers/CompleteRobotGatheringHandler.php:253
4. delivered: collection description and theme, title `treasure_hunter`, both site posts and their canon files, `GAME_DESCRIPTION.md` and vault lore are rewritten. The S10 check is recorded in vault lore. app/Database/Migrations/2027-01-05-100000_RelicHonestTexts.php:37, GAME_DESCRIPTION.md:559
5. delivered: the texts live in DB rows (`collections`, `titles`, `site_posts`) that are edited in place; no hardcoded copy of the old phrases remains in `app/` outside old seed migrations. `/play` rendering was not opened live.
6. partly: the ADR-198 amendment and tech-writing notes are in the vault (38843c8, f075c37). Guide and tips verdicts were not found in the code, commit subjects or vault.
7. delivered: neither migration touches `character_resources` or any stock.

## Findings
- [minor] [ask 6] Guide and tips verdicts are not stated anywhere this review may read. Smallest fix: two lines in the ADR-198 amendment. Test: none (document check).
- [minor] [ask 4] The cave page intro still says «добывают руду, кристаллы, драгоценные камни и редчайшие реликвии», app/Data/site_canon/syre-biom-peshhery-i-podzemelja-vot-spisok-syrja-kotoroe-mozhet-byt-najdeno-i-ispolzovano.html:1. Smallest fix: one more pair in the cave-post replace map and the canon file («редчайшие реликвии» → «трофеи ветеранов»). Test: `assertStringNotContainsString('редчайшие реликвии', $post)` in `RelicHonestTextsMigrationTest`.

Owner: one more round - "Fix both, round 2 (Recommended)", 2026-11-28

## Round 2 - 2026-11-28 - head a436852044e4e49b2d153d8ba108ab0c8f603774

VERDICT: PASS
TESTS: vendor/bin/phpunit --no-coverage --no-progress <8 dispatched files> -> pass, 65 tests, 20652 assertions, 1 skipped (BiomeGatherProfileServiceTest::testAllSignatureScarceResourcesAreAvailableInBiome: empty local resources table, untouched by this branch), 1 PHPUnit deprecation

## Asks
1. delivered: one key `gather.relic_yield_multiplier`, default 1.0, soft 0.1–1.0, hard 0.0–2.0, all four texts, category `resources`, app/Database/Migrations/2027-01-04-100000_SeedRelicYieldMultiplier.php:26
2. delivered: at 1.0 the last step is the previous `round()`, app/Services/Player/Gather/GatherFormulaService.php:57; covered by GatherRelicYieldTest and RobotGatheringRelativeAwardTest
3. delivered: multiplier applies only to ids 69/70/71 on both paths, GatherFormulaService.php:45, GatherTaskHandler.php:599, CompleteRobotGatheringHandler.php:252
4. delivered: collection, title and both site posts rewritten; the cave intro no longer says «редчайшие реликвии», RelicHonestTexts.php:72; no «редчайш» left in either canon file
5. delivered: texts are changed in the shared DB rows that both clients read; unchanged since round 1
6. delivered: guide and tips verdicts are now in the ADR-198 amendment, both «нет — потому что…», ADR-198…:75
7. delivered: no write to player stock

## Findings
(none)

## Past findings (round 2 and later)
F1: fixed - ADR-198 amendment carries the guide and tips verdicts (vault 2e6d1ed)
F2: fixed - pair «редчайшие реликвии» → «трофеи ветеранов» in the cave-post map and canon file; assertion at tests/database/RelicHonestTextsMigrationTest.php:124 passes
