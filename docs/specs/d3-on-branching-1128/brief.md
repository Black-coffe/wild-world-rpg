# D3-ON #1: turn on quest forks W11 and faction epilogues W12 (brief)
**Date:** 2026-11-28 · **Owner:** Andrei

## Request (verbatim)
> /vulyk:go Дальше по плану замер B16 и D3-ON.

> Question: "D3-ON: which flag to turn on first? Each one gets its own spec. (Checked with Sonnet: agrees with the forks first, and points out that #2's 45,000-gold decision is only postponed, not removed; demo quests and Tier-3 in both clients go before the flip.)"
> Answer: "#1 Quest forks W11/W12 (Recommended)" — "The code is ready, canon already says «готовится», and it unblocks «Сердце острова». Before the flip: hide the demo quests, a /guide section and a tip, an announcement, Tier-3 in the bot and on /play. Downside: the biggest of the four, and the player's choice is permanent."

Source: `docs/specs/d3-flags-1127/report.md` row 1 — `quests.branching_enabled`; code `QuestChainService.php:227-236`,
`/play` native `WebNativeScreenService.php:1296,1341`; cost: «проверить, не всплывут ли демо-квесты
`W11SeedDemoBranchQuests` (L2) — скрыть или удалить; раздел `/guide` и совет; анонс; Tier-3 в обоих клиентах».

## Answers
<empty for now>

## Asks
1. With the flag on, a player reaches a quest fork, sees both options with what each choice means and that it is
   permanent, picks one, and the chain continues on the chosen branch — in the bot and on `/play`.
2. Faction epilogues (W12) appear for the right players; a player who already finished the chain gets the retro
   choice once, and it cannot be taken twice.
3. Demo quests from `W11SeedDemoBranchQuests` never reach a live player after the flip.
4. `/guide` has a section on forks and epilogues (no balance numbers); a tip seed explains forks in Robi's tone.
5. `GAME_DESCRIPTION.md` and vault lore describe forks and epilogues as live, not «готовится».
6. The flag is switched on on prod through the admin panel only after a green preprod Tier-3 in both clients;
   preprod gets the same switch first (parity).
7. An announcement to players about forks is prepared for the owner to approve before it is sent.

- 2026-11-28, rollout: «Merge, Tier-3 in Telegram Web (Recommended)»; prod flag: «Me, via chrome-devtools (Recommended)».
