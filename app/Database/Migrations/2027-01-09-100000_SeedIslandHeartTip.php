<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Совет «Сердце острова» (TIPS-COVERAGE, ADR-134; ADR-067 W13; спека d3-on-islandheart-1128 S4, ask 5).
 *
 * Где искать единственное Сердце (вулканы; сторона — в легенде карты, она есть только в Telegram:
 * `MapLegendAction` → `BiomeCompassService`), что в Походе к нему ловится сигнал (`ObjectSignalService`), что на
 * клетке стоит кнопка «🔍 Обыскать: Сердце острова», а ниже порога — замок с уровнем и Сердце остаётся на месте
 * (`StrategicObjectService::searchButtonLabel` / `levelLock`), что после находки новое появляется не сразу
 * (`WorldObjectGeneratorHandler::RESPAWN_HONOURED`), и что финал — развилка, выбор навсегда. Сосед — раздел
 * `/guide` «🌋 Сердце острова» (`heart`). Не дубль `ObjectSignal` (тот — про сигналы к редким объектам вообще, без
 * Сердца, порога и цепочки).
 *
 * Совет в `TipService::FLAGGED_TIPS` под `world.strategic.islandheart.max_spawns`: пока Сердце не спавнится (0),
 * он не выдаётся. Без чисел (награды — `quests.reward`, порог — `quests.min_level`, срок — `respawn_time`; всё
 * правится в админке), media-off самодостаточен, markdown-safe (парные *), категория «эндгейм» из 14 ENUM.
 * Idempotent по title_en='IslandHeart'. game_tips — KEEP (WipeManifest), схема не меняется.
 */
class SeedIslandHeartTip extends Migration
{
    public const TITLE_EN = 'IslandHeart';
    public const TITLE_RU = '🌋 Сердце острова';
    public const TIP_TYPE = 'эндгейм';
    public const CONTENT  = '🌋 *Сердце острова.* Где-то в вулканах бьётся единственное на острове Сердце — с него '
        . 'начинается сюжетная цепочка для опытных выживших. В какой стороне вулканы, я подскажу в легенде карты: '
        . 'в Telegram *🌍 Мир* → *❓ Легенда*. В Походе рядом с Сердцем поймаешь слабый сигнал с направлением. '
        . 'На самой клетке жми *🔍 Обыскать: Сердце острова*. Не дорос — увидишь замок с нужным уровнем, а Сердце '
        . 'дождётся тебя на месте. Кто-то успел первым — новое появится не сразу и снова где-то в вулканах. '
        . 'Цепочка растёт вместе с твоим уровнем и кончается развилкой: путь судьбы острова выбираешь навсегда.';

    public function up(): void
    {
        if (! empty($this->db->table('game_tips')->where('title_en', self::TITLE_EN)->get()->getRowArray())) {
            return;
        }
        $now = date('Y-m-d H:i:s');

        $this->db->table('game_tips')->insert([
            'title_ru'   => self::TITLE_RU,
            'title_en'   => self::TITLE_EN,
            'tip_type'   => self::TIP_TYPE,
            'content'    => self::CONTENT,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $this->db->table('game_tips')->where('title_en', self::TITLE_EN)->delete();
    }
}
