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
<empty for now>

## Asks
1. The owner decides the chain's gold (amount or limit) before the flip; the decision is applied and recorded.
2. With `max_spawns` above 0, an «Сердце острова» object appears in the world where the design says, and a player
   can find it and start the chain; the L20 gate holds and a lower player sees a lock with the reason.
3. Every step of the chain L20→30 completes and pays what the quest says; the finale fork (three paths) works with
   the D3-ON.1 preview → confirm in both clients.
4. Every reward promised in texts (`GameSettings` texts, quest texts, guide, tips, lore) matches what the code pays
   (including the «+500» promise).
5. `/guide` and tip verdicts; canon and lore describe «Сердце острова» as live.
6. Flip order as D3-ON.1: preprod first with Tier-3 in both clients, then prod via the admin panel on the owner's
   word; the forks announcement plus an «Сердце острова» line is shown to the owner before sending.
