<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Совет «Развилки квестов» (TIPS-COVERAGE, ADR-134; ADR-067 W11/W12; спека d3-on-branching-1128 S4, ask 4) и
 * честные тексты флага `quests.branching_enabled` в админке.
 *
 * Совет: где найти развилку в обоих клиентах (в Telegram «📋 Дела» → «📜 Квесты» → «📅 Доступные», в веб-игре
 * «📋 Дела» → «📜 Доступные»), что тап по пути — только превью, а выбор — кнопкой «✅ Выбрать навсегда», и что
 * фракционные цепочки кончаются такой развилкой-эпилогом. Сосед — раздел `/guide` «🔀 Развилки» (`forks`); совет
 * короче и про действие. Не дубль `QuestChains` (тот — про звенья A → B → C, не про выбор). Совет в
 * `TipService::FLAGGED_TIPS`: пока флаг выключен, он не выдаётся.
 *
 * Тексты флага: сид W11 (`W11SeedQuestBranchingGameSettings`) писал «Ship dormant … активация в конце ROADMAP» и
 * описывал выбор одним тапом — с превью → подтверждением (S2) и включением (D3-ON) это неправда. Миграция
 * переписывает четыре текста; значение флага не трогает — его включают в админке отдельным шагом. down()
 * возвращает тексты W11.
 *
 * Idempotent по title_en='QuestForks'. Без чисел баланса, media-off самодостаточен, markdown-safe (парные *),
 * категория «квесты» из 14 ENUM. game_tips и game_settings — KEEP (WipeManifest), схема не меняется.
 */
class SeedQuestForksTip extends Migration
{
    public const TITLE_EN = 'QuestForks';
    public const TITLE_RU = '🔀 Развилки квестов';
    public const TIP_TYPE = 'квесты';
    public const CONTENT  = '🔀 *Развилки квестов.* Некоторые цепочки в конце разветвляются: после ключевого квеста '
        . 'я предложу несколько путей, а пройти можно только один. Ищи их в *📋 Дела* среди доступных квестов: '
        . 'в Telegram — *📜 Квесты* → *📅 Доступные*, в веб-игре — сразу *📜 Доступные*. Нажми на путь — я сначала '
        . 'покажу, что он значит и какие пути закроются; передумал — жми ◀️ Назад. Решает только кнопка '
        . '*✅ Выбрать навсегда*, и переиграть потом нельзя. Фракционные цепочки тоже кончаются такой развилкой — '
        . 'эпилогом, а оружие, добытое раньше, остаётся при тебе. Не дорос до пути — он висит с замком и ждёт тебя.';

    private const SETTING_KEY = 'quests.branching_enabled';

    /** Тексты флага в админке под живые развилки (колонка → текст). Без эмодзи: кодировка колонок game_settings не сверена. */
    public const SETTING_TEXTS = [
        'rationale_text'    => 'Выключатель ветвящихся квест-цепочек (ADR-067): развилки W11 и фракционные эпилоги W12 — один флаг. true — после квеста-развилки (квесты с общим branch_group и одним prerequisite_quest) игрок видит пути с описанием, тап открывает превью (что путь значит, какие закроются), выбор — только кнопкой «Выбрать навсегда»; остальные ветки закрываются навсегда. false — развилки не предлагаются. Включается после Tier-3 на preprod в обоих клиентах (d3-on-branching-1128).',
        'effect_text'       => 'QuestChainService::branchingEnabled — единственный читатель. true → pendingBranchOptions/pendingBranchesForCharacter отдают ветки (описание, замок по min_level) в «Доступные» бота и /play и уведомление о развилке (QuestObjectiveHandler); chooseBranch фиксирует выбор под блокировкой, сверяя отпечаток развилки из превью. Раздел /guide «Развилки» (forks) и совет QuestForks видны только при true.',
        'above_effect_text' => 'true (вкл): игроки видят и проходят развилки и фракционные эпилоги W12; кто прошёл точку развилки до включения, получает выбор один раз. Выбор игрока необратим.',
        'below_effect_text' => 'false (выкл, default): мгновенно без редеплоя — развилки, раздел /guide и совет о них скрыты; уже сделанный выбор не откатывается. Линейные цепочки V11/V12/V13 не затронуты (branch_group=null авто-назначается как прежде).',
    ];

    /** Тексты сида W11 — для down(). */
    private const W11_TEXTS = [
        'rationale_text'    => 'Killswitch ветвящихся квест-цепочек (ADR-067). true — квест-развилка (несколько квестов с общим branch_group и prerequisite_quest) предлагает игроку выбрать ОДИН путь, остальные ветки навсегда закрываются. false — dormant: branch_group квесты не предлагаются. Ship dormant (W11 foundation), активация в конце ROADMAP с анонсом.',
        'effect_text'       => 'QuestChainService::branchingEnabled. true → pendingBranchOptions/pendingBranchesForCharacter возвращают опции выбора (AvailableQuests hub + уведомление QuestObjectiveHandler рендерят кнопки развилки); chooseBranch фиксирует выбор. false → пусто (развилки невидимы).',
        'above_effect_text' => 'true (вкл): игроки видят и проходят развилки — реиграбельность, агентность, разные награды веток (W12 фракционные ветви, W13 story-arc).',
        'below_effect_text' => 'false (выкл, текущий default): мгновенный dormant без редеплоя; линейные цепочки V11/V12/V13 не затронуты (branch_group=null авто-назначается как прежде).',
    ];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        if (empty($this->db->table('game_tips')->where('title_en', self::TITLE_EN)->get()->getRowArray())) {
            $this->db->table('game_tips')->insert([
                'title_ru'   => self::TITLE_RU,
                'title_en'   => self::TITLE_EN,
                'tip_type'   => self::TIP_TYPE,
                'content'    => self::CONTENT,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->writeSettingTexts(self::SETTING_TEXTS);
    }

    public function down(): void
    {
        $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->delete();
        $this->writeSettingTexts(self::W11_TEXTS);
    }

    /** @param array<string, string> $texts */
    private function writeSettingTexts(array $texts): void
    {
        if (empty($this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->get()->getRowArray())) {
            return; // строки нет — флаг посеет W11; здесь только тексты
        }
        $this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->update($texts);
    }
}
