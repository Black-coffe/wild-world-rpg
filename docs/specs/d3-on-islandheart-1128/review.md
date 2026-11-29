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

## Round 2 - 2026-11-29 - head 34085aee183b1c4eadf6d759e6a24ec46eab0ac0

VERDICT: PASS
TESTS: <13 paths from dispatch> -> pass, 448 tests, 5740 assertions, 0 failures (1 PHPUnit deprecation). Also: phpstan on the three changed app files -> no errors; tests/unit/Defects -> pass, 26 tests.

## Asks
1. delivered: rewards 2,500 / 4,000 / 6,000 / 10,000 (migration :33-38)
2. delivered: generator spawn, lock button below the gate, refusal with reason (StrategicObjectService.php:100, StrategicLootHandler.php:88)
2a. delivered: cleared Heart holds its slot until `respawn_time` (WorldObjectGeneratorHandler.php:91-108)
2b. delivered: gold paid only when this call's step write lands, same transaction (StrategicLootHandler.php:380-426)
3. delivered: whole chain and finale pay once each (IslandHeartChainTest.php:489); both-client suites pass
4. delivered: no «+500»; 22,500 and 48 h stated (migration :53)
5. delivered: guide, tip, canon live incl. "already opened" (GuideCatalog.php:842-848, GAME_DESCRIPTION.md:460-466)
6. delivered: nothing flips `max_spawns`; flip and announcement are owner steps after merge

## Findings
- [minor] [correctness] A repeat finder still gets the radio signal to a Heart they can no longer search, app/Services/World/ObjectSignalService.php:113-127. Since the F2 fix the Heart stays `active` for players who already found it, and `nearestActiveStrategic()` does not know about `alreadyFoundBy`, so the signal repeats every cooldown and leads to a refusal; it can also hide a farther object the player could search. Smallest fix: skip instances for which `StrategicObjectService::alreadyFoundBy()` is true for the mover. Test: `signalNearbyObjects()` returns 0 for a character with a completed `StrategicCaptureIslandHeart` step standing within range of an active Heart.

## Past findings (round 2 and later)
F1: fixed - row claimed with `transitionIfCurrent` (`active` → `cleared`) before stats and loot; loser gets "уже обыскали" (StrategicLootHandler.php:113-116, 152-177); IslandHeartChainTest.php:418
F2: fixed - completed root step → refused before loot, row stays `active`, button "✅ Сердце острова (ты уже открыл)" (StrategicLootHandler.php:79-85, StrategicObjectService.php:132-152, 161-166); IslandHeartChainTest.php:441, 459

Owner: one more round - "One more round (Recommended)", 2026-11-29

## Round 3 - 2026-11-29 - head 6c5977de81eadac4b0393038bcdeb08b339431e0

VERDICT: PASS
TESTS: <14 dispatched paths> -> pass, 460 tests, 5772 assertions, 0 failures (1 PHPUnit deprecation notice)

## Asks
1. delivered: 22,500 total; rows change only if they hold the seed amount (migration :32-39, 79-91)
2. delivered: spawn when `max_spawns` > 0; L20 gate from the root quest's `min_level`, refused before loot (StrategicObjectService.php:100-123, StrategicLootHandler.php:87-92); lock button from the same helper (MoveService.php:443-453)
2a. delivered: cleared Heart keeps its slot until `respawn_time` (WorldObjectGeneratorHandler.php:91-108, 163-174)
2b. delivered: conditional `active` → `cleared` claim before loot; gold only when the step write lands, one transaction (StrategicLootHandler.php:152-177, 380-424)
3. delivered: chain pays each step once and the finale once (IslandHeartChainTest.php:489)
4. delivered: no «+500»; texts state what the code pays; guide and tip without numbers; canon matches (GAME_DESCRIPTION.md:447-472)
5. delivered: guide `heart` and tip `IslandHeart` hidden while `max_spawns` = 0
6. partly: code side holds; preprod Tier-3, prod flip and the announcement are post-merge steps

## Findings
(none)

## Past findings (round 2 and later)
F1: fixed - `nearestActiveStrategic()` skips objects `alreadyFoundBy()` the mover (ObjectSignalService.php:161-172); ObjectSignalServiceTest.php:222-251
