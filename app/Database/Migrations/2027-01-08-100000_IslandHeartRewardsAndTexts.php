<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * d3-on-islandheart-1128 S3 (asks 1, 4) — цепочка «Сердце острова» платит 22 500 вместо 45 000, а тексты
 * настройки `world.strategic.islandheart.max_spawns` говорят то, что делает код.
 *
 * Награды (решение владельца 2026-11-28, «Halve to 22,500»): находка 2 500, Пробуждение (25 ур.) 4 000,
 * Откровение (28 ур.) 6 000, каждый из трёх финалов «судьба острова» 10 000. Это строки контента `quests.reward`,
 * они правятся в админке квестов — новых чисел баланса нет. Строка меняется, только если в ней ещё стоит прежняя
 * сумма сида W13: награду, которую админ уже поменял, миграция не трогает. down() — обратно по тому же правилу.
 *
 * Тексты настройки: сид W13 обещал «Discovery → +500», а Сердца нет в карте фракций (`EndgameScoring`), и
 * находка этих очков не даёт. Новые тексты описывают поведение после S1/S2 этой спеки: обыскать можно с 20 уровня
 * (порог — `min_level` корневого квеста), ниже — замок на кнопке и отказ без лута, Сердце остаётся на месте;
 * обысканное Сердце возвращается через `respawn_time` объекта (48 ч); на мире одно Сердце. Значение настройки
 * не меняется (0): включение — отдельный шаг через админку. down() возвращает тексты сида, если в строке стоят
 * тексты этой миграции.
 *
 * Схема не меняется — WipeManifest не затронут. Идемпотентно.
 */
class IslandHeartRewardsAndTexts extends Migration
{
    public const SETTING_KEY = 'world.strategic.islandheart.max_spawns';

    /** title_en → [сумма сида W13, новая сумма]. */
    public const REWARDS = [
        'StrategicCaptureIslandHeart' => [5000, 2500],
        'IslandHeartAwakening'        => [8000, 4000],
        'IslandHeartRevelation'       => [12000, 6000],
        'IslandFateBeacon'            => [20000, 10000],
        'IslandFateSanctuary'         => [20000, 10000],
        'IslandFateUnity'             => [20000, 10000],
    ];

    /** Тексты и рекомендованный диапазон сида `2026-06-04-160000_W13SeedIslandHeartSpawnGameSettings`. */
    public const OLD_TEXTS = [
        'rationale_text'    => 'Сколько «Сердец острова» (faction-agnostic ландмарк-капстон главы 1, ADR-067 W13) одновременно на карте. Default 0 = DORMANT: объект не спавнится, островная story-arc не запускается. Активация в конце ROADMAP (флип на 1-3) вместе с branching killswitch и консолидированным анонсом.',
        'effect_text'       => 'WorldObjectGeneratorHandler докидывает IslandHeart до этого числа в biome_world_object_map (биом 8, Вулканические). Discovery → +500 + лут + авто-завершение StrategicCaptureIslandHeart → advanceChain → арка (Пробуждение → Откровение → ветвящийся финал «судьба острова»).',
        'above_effect_text' => 'При 5+ «Сердце острова» теряет уникальность капстона (должно быть редким, почти-единственным финальным открытием главы).',
        'below_effect_text' => 'При 0 (текущий default) — dormant: капстон выключен до активации. После активации 1-2 достаточно (rare endgame-открытие на 1000×1000).',
        'recommended_min'   => '0',
        'recommended_max'   => '3',
    ];

    public const NEW_TEXTS = [
        'rationale_text'    => 'Сколько «Сердец острова» (капстон главы 1, ADR-067 W13, вне фракций) одновременно на карте. Решение владельца 2026-11-28: одно Сердце на мир. Обысканное Сердце не возвращается сразу: генератор ждёт respawn_time объекта (48 ч) и только потом ставит новое — это редкая находка, а не точка фарма. 0 = выключено: Сердце не появляется, цепочка не запускается.',
        'effect_text'       => 'WorldObjectGeneratorHandler держит на карте до этого числа «Сердец острова» (биом 8, Вулканические). Обыскать Сердце можно с 20 уровня (порог — min_level квеста StrategicCaptureIslandHeart). Ниже порога кнопка показывает замок «Сердце острова (нужно: 20 уровень)», а поиск (кнопкой и в Походе) отвечает отказом с причиной: лута, золота и цепочки нет, Сердце остаётся на месте. Находка: лут объекта, прибавка опыта и характеристик, завершение квеста StrategicCaptureIslandHeart (обычные +100 очков фракции персонажа, как за любой квест) и старт цепочки: Пробуждение (25 ур.) → Откровение (28 ур.) → финал «судьба острова» на выбор из трёх (30 ур.). Сама находка очков фракции не даёт: Сердца нет в карте фракций. Золото платят квесты (quests.reward, правится в админке квестов): 2 500 + 4 000 + 6 000 + 10 000 за финал = 22 500 за цепочку. Обысканное Сердце появляется снова через respawn_time объекта (48 ч).',
        'above_effect_text' => 'При 2+ Сердце перестаёт быть редким: за 48 ч его находят сразу несколько игроков, цепочка открывается почти без поиска, и золото цепочки (22 500 на персонажа) уходит быстрее.',
        'below_effect_text' => 'При 0 — выключено: Сердце не появляется, новые игроки не могут начать цепочку «Сердце острова».',
        'recommended_min'   => '0',
        'recommended_max'   => '1',
    ];

    public function up(): void
    {
        $this->applyRewards(1);
        $this->applyTexts(self::OLD_TEXTS, self::NEW_TEXTS, false);
    }

    public function down(): void
    {
        $this->applyRewards(0);
        $this->applyTexts(self::NEW_TEXTS, self::OLD_TEXTS, true);
    }

    /**
     * @param int $to 1 — новые суммы, 0 — суммы сида; строка меняется, только если в ней другая из пары.
     */
    private function applyRewards(int $to): void
    {
        if (! $this->db->tableExists('quests', false)) {
            return;
        }
        $from = 1 - $to;
        foreach (self::REWARDS as $titleEn => $pair) {
            $this->db->table('quests')
                ->where('title_en', $titleEn)
                ->where('reward', $pair[$from])
                ->update(['reward' => $pair[$to]]);
        }
    }

    /**
     * @param array<string, string> $from тексты, которые заменяются
     * @param array<string, string> $to   тексты, которые пишутся
     * @param bool                  $onlyIfFrom true — писать, только если в строке стоят все тексты `$from`
     */
    private function applyTexts(array $from, array $to, bool $onlyIfFrom): void
    {
        if (! $this->db->tableExists('game_settings', false)) {
            return;
        }
        $row = $this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->get()->getRowArray();
        if (! is_array($row)) {
            return;
        }

        $set = [];
        foreach ($to as $column => $text) {
            if (! array_key_exists($column, $row)) {
                continue;
            }
            if ($onlyIfFrom && $row[$column] !== $from[$column]) {
                return;
            }
            if ($row[$column] !== $text) {
                $set[$column] = $text;
            }
        }
        if ($set === []) {
            return;
        }
        if (array_key_exists('updated_at', $row)) {
            $set['updated_at'] = date('Y-m-d H:i:s');
        }
        $this->db->table('game_settings')->where('setting_key', self::SETTING_KEY)->update($set);
    }
}
