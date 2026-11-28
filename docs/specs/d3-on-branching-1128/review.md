# Review

## Round 1 - 2026-11-28 - head 22675735b164365b5baa42c876e98d1f25468c1d

VERDICT: PASS
TESTS: vendor/bin/phpunit --no-coverage --no-progress <9 paths from dispatch> -> pass, 440 tests, 5401 assertions, 1 PHPUnit deprecation
(also run: phpstan -> no errors; php -l on both new migrations -> clean)

## Asks
1. delivered: both clients list the fork with each path's description and the "permanent" warning, a tap opens a preview, and only "✅ Выбрать навсегда" writes the chosen branch's step. app/Services/Quest/QuestChainService.php:374, app/Controllers/Telegram/Commands/Actions/Quest/QuestBranchChooseAction.php:113, app/Views/site/_play/native_tasks.php:227
2. delivered: an epilogue fork is shown only to a character who completed its faction finale; a retro player gets it once, a second choice returns `already_chosen` under the row lock. QuestChainService.php:306, :424
3. delivered: the three demo quests and their steps/requirements are deleted by title, idempotently. app/Database/Migrations/2027-01-06-100000_DeleteW11DemoBranchQuests.php:25
4. delivered: `/guide` section `forks` and tip `QuestForks`, without digits, hidden while the flag is off. GuideCatalog.php:559, 2027-01-07-100000_SeedQuestForksTip.php:32, TipService.php:42
5. delivered: canon and vault lore describe forks and epilogues as live. GAME_DESCRIPTION.md:427, vault lore (6d94245)
6. partly: code side only. Nothing in the diff turns the flag on; the preprod switch, Tier-3 and the prod switch are owner steps after merge.
7. delivered, content not reviewed: the draft exists at docs/specs/d3-on-branching-1128/announcement.md; no code sends it.

## Findings
- [minor] [correctness] On `/play`, a refused branch choice lands on the wrong list, app/Controllers/Play.php:380. After `fork_changed` or `level_locked` the screen goes to «🚀 Активные», while the alert says to reopen the fork from «Доступных квестов». Smallest fix: go to `section=active` only on success and to `section=available` on refusal. Test: POST `op=quest_branch` with `fp=deadbeef` and assert the returned html contains «🔀 Развилка после».
- [minor] [correctness] The fork fingerprint covers only the group, the sibling ids and the chosen id, app/Services/Quest/QuestChainService.php:472. An admin edit of a branch's label, description or `min_level` between preview and confirm is not detected as "fork changed". Smallest fix: add the chosen branch's label, description and `min_level` to the hash input. Test: change the branch description after taking the fingerprint and assert `chooseBranch` returns `fork_changed`.

Owner: one more round - "Fix both, round 2 (Recommended)", 2026-11-28

## Round 2 - 2026-11-28 - head d1f1beaa274a8cb48636729141046a072bae6f73

VERDICT: PASS
TESTS: <9 paths from dispatch> -> pass, 443 tests, 5411 assertions, 1 PHPUnit deprecation

## Asks
1. delivered: bot preview then «✅ Выбрать навсегда» with fingerprint (QuestBranchChooseAction.php:113-183); `/play` preview with description and permanence warning (native_tasks.php:227-252); shared core QuestChainService.php:382
2. delivered: fork offered only to characters who completed its fork point, disappears after one choice (QuestChainService.php:314-361); second choice refused under lock (:440)
3. delivered: demo quests and child rows deleted by title (2027-01-06-100000_DeleteW11DemoBranchQuests.php:45-61)
4. delivered: `/guide` section `forks` behind the flag, no numbers (GuideCatalog.php:559-586); tip `QuestForks` gated in TipService.php:42
5. delivered: GAME_DESCRIPTION.md and vault lore describe forks as live
6. partly: the flip is a release step that has not happened yet; nothing in the branch turns the flag on
7. delivered (by presence only): announcement.md exists; content not read (specs folder)

## Findings
(none)

## Past findings (round 2 and later)
F1: fixed - refused choice returns `section=available`, success `section=active` (Play.php:386-390, WebNativeScreenService.php:1362-1387); PlayViewControllerTest.php:1413
F2: fixed - fingerprint hashes label, description and `min_level`, re-read under the lock (QuestChainService.php:425-442, :492-501); QuestChainServiceTest.php:417-451
