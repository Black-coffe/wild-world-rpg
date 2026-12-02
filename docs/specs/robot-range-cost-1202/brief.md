# Robot explorer: distance cost for a far coordinates launch (brief)
**Date:** 2026-12-02 · **Owner:** Andrei

## Request (verbatim)
> Есть важный момент. Например, человек стоит в нижней левой части карты, а робота хочет отправить в верхнюю правую часть карты. В таком случае нужно, чтобы перемещение от этой точки дрона туда забирало его заряд, батарею, выносливость. И, например, вместо того, чтобы он изучил 100 ячеек, он изучит только 10. И причём чем дальше он удаляется от точки пользователя, тем меньше количество ячеек и тем меньше времени он там может провести. То есть должна быть какая-то механика, и чтобы это не использовали как такой официальный читинг. Вот здесь тебе нужно тройное грелевание моделей внутри, договориться к чему-то, эту механику заложить, протестировать, сделать смок-тесты, на тестовом препроде погонять и только потом выкатываем в прод.

## Answers
- 2026-12-02: crossgrill (fable, opus, sonnet; verdict in crossgrill-verdict.md). Owner chose «Пол 10% (Рекомендую)»: distance from the player's cell at launch (Chebyshev) cuts the number of cells (hours and durability unchanged); up to 10 cells no penalty; share falls linearly to 10% at 150 cells; beyond 150 the launch is refused before durability is spent; before launch the player sees «дорога съест X%, откроет ≈M из N» and confirms; everything in GameSettings with an off switch.
- 2026-12-02: on time and durability of a far launch, owner chose «Дорога съедает часы (Рекомендую)»: the task runs its full term and spends full durability, but part of the hours is «в пути»; the preview and the result say «в пути X ч, на месте Y ч»; cells are proportional to hours on site, at least 1.

## Asks
1. A coordinates launch computes d = max(|dx|,|dy|) from the player's cell at launch to the target. share = 1 for d ≤ range_free; otherwise share = max(min_share, 1 − (1 − min_share)·(d − range_free)/(range_max − range_free)). Opened cells = floor(N × share), where N is today's planned count (hours × rate × tier).
2. d > range_max: the launch is refused with the reason, the distance and the allowed range; no task, no durability spent.
3. Before the launch the player sees the distance, how much «заряда» the road eats (X%), «откроет ≈M из N» and confirms with a button (or cancels); nothing is spent before the confirm. The confirm re-checks everything (range, durability, free slot).
4. d and share are stored in task_settings at launch; completion uses the stored share; tasks without it use 1.0 (in-flight tasks unchanged). The no-coordinates «around» launch is unchanged (d = 0).
5. The result message says how much the road ate when share < 1.
6. GameSettings with rationale/effect/above/below, soft and hard bounds: robots.exploration.range_enabled (true), range_free (10), range_max (150), range_min_share (0.10). range_enabled=false → no penalty and no cap (today's behaviour).
7. Closing the round-1 minors of scout-launch-centre-1202: a test that the «around» launch writes launch_cell; neutral confirmation wording when no launch_cell is saved.
8. Guide/tips verdicts recorded; «да» ships here. Texts are legacy Markdown, captions ≤1024.
9. Preprod Tier-3 smoke (near, far, beyond cap) before the prod tag.
10. The preview and the result message state the split of the run: «в пути X ч, на месте Y ч», where on-site hours = H × share and road hours = H − on-site; the task term and durability stay full. A launch within range never opens 0 cells because of rounding (at least 1 when the plan is ≥ 1).
