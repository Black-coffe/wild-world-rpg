# Announcement draft: quest forks (D3-ON #1)

Status: **draft for the owner.** Not sent. It goes out through `/admin/send-message` only after the owner
approves the text and only after `quests.branching_enabled` is on on prod (a fork promised before the flip would
be a lie). Legacy Markdown, no balance numbers, the path is named for both clients.

---

🔀 *Развилки квестов открыты*

Некоторые цепочки квестов теперь заканчиваются выбором: после ключевого квеста тебе предложат несколько путей, а пройти можно только один.

📍 *Как добраться:* открой *«📋 Дела»* → доступные квесты. В Telegram — *«📜 Квесты»* → *«📅 Доступные»*, в веб-игре на wildworld.fun — сразу *«📜 Доступные»*. Развилка стоит в списке первой.

• Нажми на путь — сначала увидишь, что он значит и какие пути закроются. *«◀️ Назад»* ничего не решает.
• Путь берёт только кнопка *«✅ Выбрать навсегда»*. Переиграть потом нельзя.
• Путь не по уровню висит с замком — подрасти, и он откроется.

⚑ *Фракционные эпилоги.* Прошёл финал цепочки своей фракции и получил её оружие? Тебя ждёт развилка: какой дорогой фракция пойдёт дальше. Оружие остаётся при тебе. Если ты прошёл цепочку раньше — выбор уже ждёт в доступных квестах.

Подробнее — /guide → *«🔀 Развилки»*.

---

Checks before sending:
- The flag is on on prod, and the `/guide` section «🔀 Развилки» opens there.
- The path above matches the live screens in both clients (Tier-3 on preprod).
- Markdown: 20 `*`, even; no `_`.
