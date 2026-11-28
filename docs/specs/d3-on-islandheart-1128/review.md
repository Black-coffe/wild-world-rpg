# Review

## Round 1 - 2026-11-29 - head 35b80f11e09e75d09f5b55cd464f47e53eed047a

VERDICT: PASS
TESTS: <13 paths from dispatch> -> pass, 444 tests, 5701 assertions, 1 PHPUnit deprecation

## Asks
1. delivered: rewards 2,500 / 4,000 / 6,000 / 10,000 where the seed value still stands, 2027-01-08-100000_IslandHeartRewardsAndTexts.php:32-39, 75-88
2. delivered: Heart placed in biome 8 up to `max_spawns` (WorldObjectGeneratorHandler.php:213, 297-315); L20 gate from the root quest's `min_level` (StrategicObjectService.php:91-114); lock label (MoveService.php:443-453); refusal with reason, no loot (StrategicLootHandler.php:79-84, 408-437)
2a. delivered: cleared Heart kept and counted until `updated_at + respawn_time`; other objects deleted every run (WorldObjectGeneratorHandler.php:60, 93-108, 162-174)
2b. delivered: root gold paid in one transaction with the step claim (StrategicLootHandler.php:337-383); concurrency test IslandHeartChainTest.php:363-401
3. delivered: full chain test IslandHeartChainTest.php:405-440; client preview → confirm are the D3-ON.1 screens
4. delivered: «+500» gone; setting texts match the code (migration :51-58)
5. delivered: guide `heart` (GuideCatalog.php:823-852), tip seed (2027-01-09-100000_SeedIslandHeartTip.php), hidden while `max_spawns` = 0; canon GAME_DESCRIPTION.md:447-468; lore in vault 27908b7
6. delivered (code side only): `max_spawns` stays 0; flip, Tier-3 and announcement are post-merge steps

## Findings
- [minor] [correctness] A double tap, or two players in the same instant, still get the Heart's loot and stat bump twice, app/TaskHandlers/Objects/StrategicLootHandler.php:104-122. The awards run before an unconditional `updateStatus(..., 'cleared')`; gold stays single, and the same holds for every strategic object in untouched code. Smallest fix: transition `active` → `cleared` with `ConditionalWriteService::transitionIfCurrent` before awarding and return if it is not `Applied`. Test: two `handle()` calls on one active Heart row leave `character_resources` with one award.
- [minor] [ask 2] A character who already finished the root quest can loot every new Heart again (loot and stats, no gold) and send it away for another 48 h, app/TaskHandlers/Objects/StrategicLootHandler.php:79-122. With one Heart in the world, one repeat finder can keep others from starting the chain. Smallest fix: refuse the search with a reason when the character's root step is already completed. Test: a second search by a character with a completed `StrategicCaptureIslandHeart` step leaves the row `active`.

Owner: one more round - "Fix both, round 2 (Recommended)", 2026-11-29
