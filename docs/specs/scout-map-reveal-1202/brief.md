# Robot-scout discovered cells do not show on the map (brief)
**Date:** 2026-12-02 · **Owner:** Andrei

## Request (verbatim)
> Такое ощущение, что на карте не отображаются места, открытые роботом-исследователем. В тексте пишется, что открыто 720 клеток, но новых пятен на карте не появляется.

## Answers
- 2026-12-02: owner chose «Пятно вокруг (Рекомендую)» — both modes reveal a compact patch growing in rings from the centre (random mode: the player's cell; coordinates mode: the given point); already-explored cells are skipped and not counted; the text gives exactly the number added and names the centre; the «рандомно» button is renamed (e.g. «🚀 Разведать вокруг»).

- 2026-12-02: on old snake lines squashing the explored-map picture, owner chose «Окно вокруг игрока (Рекомендую)» — data untouched; the picture draws a fixed square around the player (size in GameSettings, e.g. 200×200), caption «показан район вокруг тебя, всего разведано N».

## Asks
1. Cells that the robot-scout reports as discovered become visible on the player's map (the same map screen the player opens), so the count in the text and the revealed area agree.
2. The number in the robot's text matches the cells actually newly revealed for the player (no claim of "720 opened" when nothing new appears).
3. Both launch modes reveal one compact patch in rings around the centre (player's cell for the no-coordinates launch, the given point for the coordinates launch); after a launch the new cells near the player are visible on the 12×12 map.
4. Already-explored cells are skipped and never counted; when fewer new cells than planned are found within the radius cap, the text says so honestly (nearby is already explored, try other coordinates) instead of claiming the planned number.
5. The radius cap is an admin-tunable GameSettings key with rationale/effect/above/below and soft/hard bounds (ADR-024); no hardcoded balance number.
6. The result message names the centre of the patch and the number of newly opened cells; it stays valid legacy Markdown.
7. The «🚀 Запустить рандомно» button and the robot screen text no longer promise a random point: they say the robot scouts around the player.
8. Verdicts on guide and tips are recorded, including "no — because"; a «yes» ships in this work.
9. The explored-map picture draws a fixed square window centred on the player (clamped to map edges), its size an admin-tunable GameSettings key; explored cells are never deleted; the caption says the area around the player is shown and gives the total explored count (total, not windowed), readable in media-off; checked in the bot and in /play if /play shows this picture.
