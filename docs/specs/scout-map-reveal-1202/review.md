# Review

## Round 1 - 2026-12-02 - head d180992480fbb75d4ebf8c73c3f6df881fa6c1a9

VERDICT: PASS
TESTS: full suite in ten parts -> pass, 5474 tests, 0 failures, 0 errors (unit1 1993, unit2 1659, db1 305, db2 249, db3 251, db4 289, db5 158, db8 91, db6 282, db7 197; 10 skipped). The three new files alone -> pass, 13 tests, 2641 assertions. phpstan -> no errors (baseline only shrank). php -l on the three new migrations -> clean.

## Asks
1. delivered: rings around the centre, same key the 12×12 map reads, CompleteRobotExplorationHandler.php:212-285; reader LiveMapService.php:334.
2. delivered: the number in the text is the insertBatch row count, :285-286 and :318; asserted in RobotExplorationPatchTest.php.
3. delivered: one revealPatch for both modes, nearest first, :189-251.
4. delivered: explored cells filtered before counting (:234); honest «Рядом (почти) всё уже разведано…» (:320-325).
5. delivered: robots.exploration.max_radius seeded with full fields, 2026-12-02-100000_SeedRobotExplorationMaxRadius.php:29-45; read RobotService.php:87.
6. delivered: centre «X=…, Y=…» and «Новых клеток на карте: *N*», :312-318.
7. delivered: «🚀 Разведать вокруг», RobotExplorerActivator.php:22-34, :177; StartRobotExplorationAction.php:254.
8. delivered: guide line GuideCatalog.php:717-718; tip seed RobotExplorerPatch.
9. delivered: square window around the player, ExploredMapService.php:296-390; explored_map.window_size seeded; caption total from unwindowed summary, ExploredMapAction.php:126-128; /play gets caption only (PNG outside public/).

## Findings
- [minor] [ask 5] Default radius 60 (~11 300 cells) does not hold the longest run (level-10 workshop, T2 scout: 60 h × 140 × 1.6 = 13 440), though the rationale says «с запасом». Fix: raise default or correct rationale. Test: defaults + level-10 T2 run on unexplored ground → opened equals planned.
- [minor] [correctness] hard_max 300 → 601×601 square (361 201 rows) loaded into PHP; OOM after task completion = no cells, no message. Fix: lower hard_max.
- [minor] [ask 9] In /play and media-off the caption says «На картинке — район вокруг тебя» with no picture on screen, ExploredMapAction.php:127 (same as existing «на картинке отмечен красным»).
- [minor] [correctness] Migration prefix 2026-12-02-100000 duplicates FixDraftCartHonestMinusText.php on base. Fix: rename to a free prefix.

## Round 2 - 2026-12-02 - head ec6fb345eae576f196d042629883f668878e9e26

VERDICT: PASS
TESTS: 3 new test files -> pass, 15 tests, 2682 assertions; neighbouring tests -> pass, 381 tests, 3473 assertions; phpstan -> no errors; php -l 2026-12-0* migrations -> OK; full suite not run this round (builder ran all ten parts green at ec6fb345).

## Asks
1-9. delivered (see round 2 report: CompleteRobotExplorationHandler.php:127-324, RobotService.php:87, 2026-12-02-100300_SeedRobotExplorationMaxRadius.php:31-47, RobotExplorerActivator.php:22/:31/:177, GuideCatalog.php, 2026-12-02-100100_SeedRobotExplorerPatchTip.php, ExploredMapService.php:296-385, ExploredMapAction.php:127)

## Findings
(none)

## Past findings
F1: fixed - default and fallback 70; rationale states 13 440; test opens exactly 13 440 on clean ground.
F2: fixed - hard_max 150 (301x301 = 90 601 rows).
F3: fixed - «🗺 Показан район вокруг тебя».
F4: fixed - prefix 2026-12-02-100300, guarded by testSpecMigrationPrefixesAreUnique.
