# D3-ON #2: turn on «Сердце острова» (W13) (brief)
**Date:** 2026-11-28 · **Owner:** Andrei

## Request (verbatim)
> Начинай

Answering: "Следующее по D3-ON — «Сердце острова», финал этой цепочки и есть развилка на три пути. Перед включением нужно твоё решение по наградам: 45 000 золота за цепочку на игрока, и уйдут они в основном ветеранам. Рекомендую начать с него, тогда анонс развилок пойдёт вместе с ним. Начинать?"

Source: `docs/specs/d3-flags-1127/report.md` row 2 — `world.strategic.islandheart.max_spawns`=0; code
`WorldObjectGeneratorHandler.php:247`, loot `StrategicLootHandler.php:118,246`; cost: «45 000 золота на игрока за
цепочку (`2026-06-04-170000_W13SeedIslandCapstoneQuests.php:42-120`: 5 000 + 8 000 + 12 000 + финал 20 000) —
достанется в первую очередь ветеранам L100+ … сумма или ограничение — ваше решение до флипа, сверка с краном золота
(D8/F25); проверить гейт L20 на открытии; баг лута стратобъектов (H6, шаг 1) — до включения; guide и совет».
ROADMAP tail: «текст `GameSettings` в `W13SeedIslandHeartSpawnGameSettings.php:36` обещает +500, путь выдачи сверить».
Announcement of forks (D3-ON.1, held) goes out together with this one.

## Answers
- 2026-11-28, gold: «Halve to 22,500 (Recommended)» — "Both positions together: 2,500 + 4,000 + 6,000 + 10,000. One migration on quests.reward, no new code; the amounts stay editable in admin (quest rows). Downside: still a payout for levels rather than actions, just smaller."
- 2026-11-28, respawn: «48 h for «Сердце» only (Recommended)» — "A narrow change: the generator respects `respawn_time` only for IslandHeart, so the texts «редкое» / 48 h become true. One object in the world (max_spawns=1). Bunker and the others keep their current behaviour. Downside: a special case in the generator; the others go to a separate defect."
- Prod facts (SELECT 2026-11-28): 16 active (14 d) characters at L≥20, 49 in total; world gold 270M; Heart `contents` already fixed by H6.

## Asks
1. The chain pays 22,500 in total: 2,500 on discovery, 4,000 at L25, 6,000 at L28, 10,000 for the chosen finale path.
2. With `max_spawns` above 0, an «Сердце острова» object appears in the world where the design says, and a player
   can find it and start the chain; the L20 gate holds and a lower player sees a lock with the reason.
2a. At most one Heart exists at a time (`max_spawns`=1), and after it is looted the next one appears only after its
   `respawn_time` (48 h); other strategic objects keep their current respawn.
2b. Concurrent taps on «Обыскать» can never pay the chain's gold twice.
3. Every step of the chain L20→30 completes and pays what the quest says; the finale fork (three paths) works with
   the D3-ON.1 preview → confirm in both clients.
4. Every reward promised in texts (`GameSettings` texts, quest texts, guide, tips, lore) matches what the code pays
   (including the «+500» promise).
5. `/guide` and tip verdicts; canon and lore describe «Сердце острова» as live.
6. Flip order as D3-ON.1: preprod first with Tier-3 in both clients, then prod via the admin panel on the owner's
   word; the forks announcement plus an «Сердце острова» line is shown to the owner before sending.

- 2026-11-29, rollout: «Merge and roll out (Recommended)».
