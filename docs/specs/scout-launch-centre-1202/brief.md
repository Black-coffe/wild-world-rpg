# Robot explorer: patch centred on the launch point (brief)
**Date:** 2026-12-02 · **Owner:** Andrei

## Request (verbatim)
> Heads up · Робот без координат открывает пятно вокруг того места, где игрок стоит в момент окончания разведки, а не там, откуда запускал.
>
> **Пятно робота появляется там, где игрок в конце разведки**
> - Робот без координат открывает пятно вокруг клетки игрока. Берётся клетка в момент, **когда разведка заканчивается**, а не когда робота запустили.
> - Разведка идёт часами, и игрок за это время может уйти далеко, например в поход. Тогда пятно откроется на новом месте, а не возле базы, откуда стартовали.
> - Старая «змейка» тоже брала позицию игрока в конце, так что это не новый баг. Но вы этот момент не обсуждали, а ревью отметило его лишь мимоходом.
> - **Стоит решить сейчас, до тега на прод**, какое поведение нужно. Если пятно должно быть у места запуска, клетку старта можно сохранять при запуске.

(The note above came from a side agent and was forwarded by the owner; the owner's own decision is in Answers.)

## Answers
- 2026-12-02: owner chose «Точка запуска (Рекомендую)» — on launch remember the player's cell, the patch opens around it; the launch confirmation names the point; texts say «вокруг точки запуска»; old tasks keep the current behaviour.

## Asks
1. A launch without coordinates saves the player's cell at launch in the task; on completion the patch is centred on that saved cell even if the player has moved since.
2. Tasks started before this change (no saved cell) keep working: centre = the player's current cell, as now.
3. The launch confirmation names the launch point (X, Y); the robot screen, the result message, the guide line and the robot tip say the patch opens around the launch point, not «around you» at the end. Texts stay valid legacy Markdown and the robot screen caption stays ≤ 1024.
4. The already-seeded tip on prod is updated by an idempotent migration (keyed by `title_en`), no duplicate tip.
5. Guide/tips verdicts recorded.
