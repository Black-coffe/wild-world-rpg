# Announcement draft: quest forks + «Сердце острова» (D3-ON #1 + #2)

Status: **draft for the owner.** Not sent. One message replaces the held D3-ON.1 draft
(`docs/specs/d3-on-branching-1128/announcement.md`): the forks text is reused, the Heart is added. It goes out
through `/admin/send-message` only after the owner approves the text, and only when on prod both
`quests.branching_enabled` is on and `world.strategic.islandheart.max_spawns` is 1 or more (a promise made before
the flip would be a lie). Legacy Markdown, no balance numbers (no gold, no level, no hours), each path is named the
way it looks in the client where it exists.

---

🌋 *Сердце острова бьётся — и квесты теперь разветвляются*

Где-то в вулканах острова проснулось *Сердце острова* — редкая находка на всю пустошь. С него начинается сюжетная цепочка для опытных выживших, а в её конце — выбор, какой станет судьба острова.

📍 *Как найти Сердце:*
• В какой стороне вулканы, подскажет легенда карты: в Telegram *«🌍 Мир»* → *«❓ Легенда»* — напротив 🌋 вулкана написано направление.
• Иди в *«🗺️ Поход»*: рядом с Сердцем поймаешь «Слабый сигнал в эфире» с направлением и расстоянием.
• На самой клетке жми *«🔍 Обыскать: Сердце острова»*. Не дорос — на кнопке будет замок с нужным уровнем, а Сердце дождётся тебя на месте.
• Кто-то успел первым? Новое Сердце появится не сразу — и снова где-то в вулканах.

🔀 *Развилки квестов открыты.* Некоторые цепочки теперь заканчиваются выбором: после ключевого квеста тебе предложат несколько путей, а пройти можно только один.

📍 *Где выбрать:* *«📋 Дела»* → доступные квесты. В Telegram — *«📜 Квесты»* → *«📅 Доступные»*, в веб-игре на wildworld.fun — сразу *«📜 Доступные»*. Развилка стоит в списке первой.

• Нажми на путь — сначала увидишь, что он значит и какие пути закроются. *«◀️ Назад»* ничего не решает.
• Путь берёт только кнопка *«✅ Выбрать навсегда»*. Переиграть потом нельзя.
• Путь не по уровню висит с замком — подрасти, и он откроется.

⚑ *Фракционные эпилоги.* Прошёл финал цепочки своей фракции и получил её оружие? Тебя ждёт развилка: какой дорогой фракция пойдёт дальше. Оружие остаётся при тебе. Если ты прошёл цепочку раньше — выбор уже ждёт в доступных квестах.

Подробнее — /guide → *«🌋 Сердце острова»* и *«🔀 Развилки»*.

---

Checks before sending:
- On prod `quests.branching_enabled` is on and `world.strategic.islandheart.max_spawns` ≥ 1; a Heart row is
  `active` in `biome_world_object_map`; both `/guide` sections open there.
- Each path above matches the live screens (Tier-3 on preprod): the legend line for 🌋 in Telegram, the march
  signal, the move-screen button and its lock in both clients, the fork in both clients.
- The legend is Telegram-only (`/play` has no «❓ Легенда»), so that line names Telegram; the other Heart lines hold
  in both clients.
- Markdown: 36 `*`, even; no `_`. No digits in the message body; 1 609 characters (under the 4 096 message limit).
- Not sent by the builder: the owner sends it after approval.
