# Relics option A: honest texts + yield lever (brief)
**Date:** 2026-11-28 · **Owner:** Andrei

## Request (verbatim)
> /vulyk:go Дальше рекомендую спеку варианта A: честные тексты о реликвиях и множитель добычи в GameSettings для персонажа и роботов.

Earlier choice (`docs/specs/relic-economy-1127/brief.md` ## Answers, 2026-11-27): «A: честный канон + рычаг (Рекомендую)».
Option A as the owner chose it (`docs/specs/relic-economy-1127/report.md` §6 A, quoted):
> Rewrite the relic texts (collection, lore, site, `GAME_DESCRIPTION.md`) to «тяжёлая добыча глубоких пещер для
> ветеранов»; add `GameSettings` key for relic gather yield (e.g. `gather.relic_yield_multiplier`, default 1.0 = as now,
> full rationale/above/below, hard bounds), so the owner can tune it from the admin panel later. Existing stock untouched.
> […] 🟡, ADR-198 is accepted with an amendment. […]
> Scope inside A: the lever sits on the common grant path so it also covers robot gathering

## Answers
<empty for now>

## Asks
1. One `GameSettings` key scales the gather yield of relics 69/70/71, with rationale / effect / above / below texts,
   soft and hard bounds, default 1.0, visible and resettable in `/admin/game-settings/<category>`.
2. At 1.0 character gather and robot gathering yield exactly what they yield today (no income change on release).
3. Below 1.0 both character gather and robot gathering yield proportionally fewer relics; other resources unchanged.
4. Every player-facing relic text says what is true: heavy loot of deep caves for veterans, behind levels 55/75/100,
   not «раз в жизни» / «редчайшая event-находка» — collection, relic descriptions if they say otherwise, site pages,
   `GAME_DESCRIPTION.md`, vault lore; same check for the S10 «event-only» resources' «Кустарной замены не существует»
   claim if gather also yields them.
5. Both clients (bot and `/play`) show the corrected texts.
6. ADR-198 gets an amendment recording option A and the lever; tech-writing notes for touched code; guide and tips
   verdicts stated.
7. Existing relic stock untouched.
